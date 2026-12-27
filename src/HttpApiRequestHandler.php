<?php

declare(strict_types=1);

namespace Wwwision\DCBEventStoreHttpServer;

use Composer\InstalledVersions;
use Exception;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Wwwision\DCBEventStore\EventStore;
use Wwwision\DCBEventStore\Exceptions\ConditionalAppendFailed;
use Wwwision\DCBEventStore\Query\Query;
use Wwwision\DCBEventStore\ReadOptions;
use Wwwision\DCBEventStore\SequencedEvent\SequencedEvent;
use Wwwision\DCBEventStoreHttpServer\Internal\AppendRequest;
use Wwwision\DCBEventStoreHttpServer\Internal\Messages;
use Wwwision\DCBEventStoreHttpServer\Internal\Problem;
use Wwwision\DCBEventStoreHttpServer\Internal\ReadRequest;

/**
 * Offers an {@see EventStore} via the DCB HTTP API
 *
 * @see https://github.com/dcb-events/dcb-http-api
 */
final class HttpApiRequestHandler implements RequestHandlerInterface
{
    private const string PACKAGE_NAME = 'wwwision/dcb-eventstore-http-server';

    private readonly HttpApiOptions $options;

    public function __construct(
        private readonly EventStore $eventStore,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly StreamFactoryInterface $streamFactory,
        HttpApiOptions|null $options = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $this->options = $options ?? HttpApiOptions::create();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $this->checkHost($request);
            if ($this->isPreflight($request)) {
                return $this->withCorsHeaders($request, $this->preflightResponse($request));
            }
            $this->checkToken($request);
            $response = $this->jsonResponse(200, 'application/json', $this->route($request));
        } catch (Problem $problem) {
            if ($problem->getPrevious() !== null) {
                $this->logger->error('The event store failed: {reason}', ['reason' => $problem->getPrevious()->getMessage(), 'exception' => $problem->getPrevious()]);
            }
            $response = $this->jsonResponse($problem->status, 'application/problem+json', $problem->toArray());
            foreach ($problem->headers as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
        }
        return $this->withCorsHeaders($request, $response);
    }

    /**
     * @return array<string, mixed>
     */
    private function route(ServerRequestInterface $request): array
    {
        $path = $request->getUri()->getPath();
        if ($this->options->basePath !== '') {
            if ($path !== $this->options->basePath && !str_starts_with($path, "{$this->options->basePath}/")) {
                throw Problem::notFound();
            }
            $path = substr($path, strlen($this->options->basePath));
        }
        if (preg_match('~^/events/([^/]+)$~D', $path, $matches) === 1) {
            self::checkMethod($request, 'GET');
            return $this->event(rawurldecode($matches[1]));
        }
        [$method, $action] = match ($path) {
            '', '/' => ['GET', $this->info(...)],
            '/head' => ['GET', fn() => ['head' => $this->head()]],
            '/read' => ['POST', fn() => $this->read(ReadRequest::fromJson(self::jsonBody($request)))],
            '/append' => ['POST', fn() => $this->append($request)],
            '/subscribe' => ['POST', static fn() => throw Problem::notSupported('This event store has no subscriptions')],
            default => throw Problem::notFound(),
        };
        self::checkMethod($request, $method);
        return $action();
    }

    /**
     * @return array<string, mixed>
     */
    private function info(): array
    {
        return [
            'protocol' => 'dcb-http-api',
            'version' => '0.1',
            'server' => ['name' => self::PACKAGE_NAME, ...self::version()],
            'store' => ['name' => $this->options->storeName],
            'capabilities' => [
                'append' => $this->options->allowAppend,
                'idempotentAppend' => false,
                'readBackwards' => true,
                'subscribe' => false,
                'eventId' => false,
                'metadata' => true,
                'contentType' => false,
                'binaryData' => $this->options->binaryData,
            ],
            'limits' => ['pageSize' => ReadRequest::LIMIT_MAX],
        ];
    }

    /**
     * @return array{version?: string}
     */
    private static function version(): array
    {
        $version = InstalledVersions::isInstalled(self::PACKAGE_NAME) ? InstalledVersions::getPrettyVersion(self::PACKAGE_NAME) : null;
        return $version === null ? [] : ['version' => $version];
    }

    private function head(): string|null
    {
        try {
            $head = $this->eventStore->head();
        } catch (Exception $e) {
            throw Problem::storeUnavailable($e);
        }
        return $head === null ? null : (string) $head->value;
    }

    /**
     * @return array<string, mixed>
     */
    private function read(ReadRequest $request): array
    {
        // before the events, so that it is never later than what the read has seen
        $head = $this->head();
        $after = $request->after?->value;
        $nothingLeft = $after === ($request->backwards ? 0 : PHP_INT_MAX);
        $events = [];
        if ($request->query !== null && !$nothingLeft) {
            $events = $this->readEvents($request->query, ReadOptions::create(
                // "from" is inclusive, "after" is not
                from: $after === null ? null : ($request->backwards ? $after - 1 : $after + 1),
                // one more, to know whether there is a next page
                limit: $request->limit + 1,
                backwards: $request->backwards,
            ));
        }
        $page = array_slice($events, 0, $request->limit);
        return [
            'events' => array_map(Messages::sequencedEventToArray(...), $page),
            'next' => count($events) > count($page) ? (string) $page[count($page) - 1]->position->value : null,
            'head' => $head,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function event(string $position): array
    {
        $position = Messages::position($position);
        $event = $this->readEvents(Query::all(), ReadOptions::create(from: $position, limit: 1))[0] ?? null;
        if ($event === null || !$event->position->equals($position)) {
            throw Problem::eventNotFound();
        }
        return Messages::sequencedEventToArray($event);
    }

    /**
     * @return array<string, mixed>
     */
    private function append(ServerRequestInterface $request): array
    {
        if (!$this->options->allowAppend) {
            throw Problem::notSupported('This server is read-only');
        }
        $appendRequest = AppendRequest::fromJson(self::jsonBody($request), $this->options->binaryData);
        try {
            $position = $this->eventStore->append($appendRequest->events, $appendRequest->condition);
        } catch (ConditionalAppendFailed) {
            throw Problem::appendConditionFailed();
        } catch (InvalidArgumentException $e) {
            // for example data that the database can't store unchanged
            throw Problem::invalidRequest($e->getMessage());
        } catch (Exception $e) {
            throw Problem::storeUnavailable($e);
        }
        return ['position' => (string) $position->value];
    }

    /**
     * @return list<SequencedEvent>
     */
    private function readEvents(Query $query, ReadOptions $options): array
    {
        try {
            // the events are fetched lazily, so the iteration can fail, too
            return iterator_to_array($this->eventStore->read($query, $options), false);
        } catch (Exception $e) {
            throw Problem::storeUnavailable($e);
        }
    }

    private static function checkMethod(ServerRequestInterface $request, string $allowedMethod): void
    {
        if ($request->getMethod() !== $allowedMethod) {
            throw Problem::methodNotAllowed($allowedMethod);
        }
    }

    private static function jsonBody(ServerRequestInterface $request): string
    {
        $mediaType = trim(explode(';', $request->getHeaderLine('Content-Type'))[0]);
        if (strcasecmp($mediaType, 'application/json') !== 0) {
            throw Problem::unsupportedMediaType();
        }
        return (string) $request->getBody();
    }

    private function checkHost(ServerRequestInterface $request): void
    {
        if ($this->options->allowedHosts === null) {
            return;
        }
        $host = preg_replace('/:\d*$/D', '', $request->getHeaderLine('Host'));
        if (!in_array(strtolower((string) $host), array_map(strtolower(...), $this->options->allowedHosts), true)) {
            throw Problem::forbiddenHost();
        }
    }

    private function checkToken(ServerRequestInterface $request): void
    {
        if ($this->options->token === null) {
            return;
        }
        $isBearer = preg_match('/^Bearer +(.+)$/Di', $request->getHeaderLine('Authorization'), $matches) === 1;
        if (!$isBearer || !hash_equals($this->options->token, $matches[1])) {
            throw Problem::unauthorized();
        }
    }

    private function isPreflight(ServerRequestInterface $request): bool
    {
        return $this->options->allowedOrigins !== [] && $request->getMethod() === 'OPTIONS' && $request->hasHeader('Access-Control-Request-Method');
    }

    private function preflightResponse(ServerRequestInterface $request): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(204);
        if (!$this->isAllowedOrigin($request)) {
            return $response;
        }
        $response = $response
            ->withHeader('Access-Control-Allow-Methods', 'GET, POST')
            ->withHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type');
        // lets public web pages call a server in the local network
        return $request->hasHeader('Access-Control-Request-Private-Network') ? $response->withHeader('Access-Control-Allow-Private-Network', 'true') : $response;
    }

    private function withCorsHeaders(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if ($this->options->allowedOrigins === []) {
            return $response;
        }
        $response = $response->withAddedHeader('Vary', 'Origin');
        return $this->isAllowedOrigin($request) ? $response->withHeader('Access-Control-Allow-Origin', $request->getHeaderLine('Origin')) : $response;
    }

    private function isAllowedOrigin(ServerRequestInterface $request): bool
    {
        return in_array($request->getHeaderLine('Origin'), $this->options->allowedOrigins, true);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function jsonResponse(int $status, string $contentType, array $body): ResponseInterface
    {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        return $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', $contentType)
            ->withBody($this->streamFactory->createStream($json));
    }
}

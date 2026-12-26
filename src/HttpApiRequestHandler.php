<?php

declare(strict_types=1);

namespace Wwwision\DCBEventStoreHttpServer;

use Closure;
use Exception;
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
    private readonly HttpApiOptions $options;

    /**
     * @param EventAppender|null $appender If specified, clients can append events. Otherwise, the API is read-only
     */
    public function __construct(
        private readonly EventStore $eventStore,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly StreamFactoryInterface $streamFactory,
        HttpApiOptions|null $options = null,
        private readonly EventAppender|null $appender = null,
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
            'store' => ['name' => $this->options->storeName],
            'capabilities' => [
                'append' => $this->appender !== null,
                'idempotentAppend' => false,
                'readBackwards' => true,
                'subscribe' => false,
            ],
        ];
    }

    private function head(): string|null
    {
        $last = $this->readEvents(Query::all(), ReadOptions::create(limit: 1, backwards: true))[0] ?? null;
        return $last === null ? null : (string) $last->position->value;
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
        $appender = $this->appender ?? throw Problem::notSupported('This server is read-only');
        $appendRequest = AppendRequest::fromJson(self::jsonBody($request));
        $position = self::callStore(static fn() => $appender->append($appendRequest->events, $appendRequest->condition));
        return ['position' => (string) $position->value];
    }

    /**
     * @return list<SequencedEvent>
     */
    private function readEvents(Query $query, ReadOptions $options): array
    {
        // the events are fetched lazily, so the iteration can fail, too
        return self::callStore(fn() => iterator_to_array($this->eventStore->read($query, $options), false));
    }

    /**
     * @template T
     * @param Closure(): T $call
     * @return T
     */
    private static function callStore(Closure $call): mixed
    {
        try {
            return $call();
        } catch (ConditionalAppendFailed) {
            throw Problem::appendConditionFailed();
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

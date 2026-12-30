<?php

declare(strict_types=1);

namespace Wwwision\DCBEventStoreHttpServer;

use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;
use Wwwision\DCBEventStore\SequencedEvent\SequencedEvent;

/**
 * Options for the {@see HttpApiRequestHandler}
 */
final class HttpApiOptions
{
    /**
     * @param list<string> $allowedOrigins
     * @param list<string>|null $allowedHosts
     * @param (Closure(SequencedEvent, ServerRequestInterface): (SequencedEvent|null))|null $redact
     */
    private function __construct(
        public readonly string $basePath,
        public readonly string $storeName,
        public readonly bool $allowAppend,
        public readonly bool $binaryData,
        public readonly string|null $token,
        public readonly array $allowedOrigins,
        public readonly array|null $allowedHosts,
        public readonly Closure|null $redact,
    ) {}

    /**
     * NOTE: this method is meant to be used with named arguments, since additional parameters might be added in the future
     *
     * @param string $basePath Path under which the API is mounted, for example "/dcb"
     * @param string $storeName Name of the event store that is displayed to clients
     * @param bool $allowAppend Whether clients can append events. Otherwise, the API is read-only
     * @param string|null $token Bearer token that clients have to send. Without one, the handler answers everyone who can reach it
     * @param list<string> $allowedOrigins Origins of web pages that may use the API (CORS), for example "https://tool.example"
     * @param list<string>|null $allowedHosts If specified, only requests to one of these host names (without port) are answered. Should be set for servers on the loopback interface, to prevent DNS rebinding
     * @param bool $binaryData Whether the event store can keep event data that isn't valid UTF-8. Should be disabled for dcb-eventstore-doctrine on MySQL, MariaDB and PostgreSQL
     * @param (Closure(SequencedEvent, ServerRequestInterface): (SequencedEvent|null))|null $redact Decides what clients get to see of an event: it returns the event, possibly with other data, tags or metadata, or NULL to hide it. The second argument is the request, for example to find out who is signed in
     */
    public static function create(
        string $basePath = '',
        string $storeName = 'dcb-eventstore',
        bool $allowAppend = false,
        #[SensitiveParameter]
        string|null $token = null,
        array $allowedOrigins = [],
        array|null $allowedHosts = null,
        bool $binaryData = true,
        Closure|null $redact = null,
    ): self {
        if ($token === '') {
            throw new InvalidArgumentException('The token must not be empty', 1798289401);
        }
        foreach ($allowedOrigins as $origin) {
            if (preg_match('~^[a-z][a-z0-9+.-]*://[^/*\s,A-Z]+$~D', $origin) !== 1) {
                throw new InvalidArgumentException(sprintf('Expected an origin such as https://tool.example, in lower case and without a path or wildcard, given: "%s"', $origin), 1798289402);
            }
        }
        $basePath = trim($basePath, '/');
        return new self($basePath === '' ? '' : "/$basePath", $storeName, $allowAppend, $binaryData, $token, $allowedOrigins, $allowedHosts, $redact);
    }
}

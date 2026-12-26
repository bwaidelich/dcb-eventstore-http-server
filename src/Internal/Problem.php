<?php

declare(strict_types=1);

namespace Wwwision\DCBEventStoreHttpServer\Internal;

use RuntimeException;
use Throwable;

/**
 * An error that is answered with problem details (RFC 9457)
 *
 * @internal
 */
final class Problem extends RuntimeException
{
    /**
     * @param array<string, string> $headers
     */
    private function __construct(
        public readonly int $status,
        public readonly string $name,
        public readonly string $title,
        public readonly string|null $detail = null,
        public readonly array $headers = [],
        Throwable|null $previous = null,
    ) {
        parent::__construct($detail ?? $title, 0, $previous);
    }

    public static function invalidRequest(string $detail): self
    {
        return new self(400, 'invalid-request', 'Invalid request', $detail);
    }

    public static function unauthorized(): self
    {
        return new self(401, 'unauthorized', 'Unauthorized', headers: ['WWW-Authenticate' => 'Bearer']);
    }

    public static function forbiddenHost(): self
    {
        return new self(403, 'forbidden', 'Forbidden', 'The Host header names a host that is not allowed');
    }

    public static function notFound(): self
    {
        return new self(404, 'not-found', 'Not found');
    }

    public static function eventNotFound(): self
    {
        return new self(404, 'event-not-found', 'Event not found');
    }

    public static function methodNotAllowed(string $allowedMethod): self
    {
        return new self(405, 'method-not-allowed', 'Method not allowed', headers: ['Allow' => $allowedMethod]);
    }

    public static function appendConditionFailed(): self
    {
        return new self(409, 'append-condition-failed', 'Append condition failed');
    }

    public static function unsupportedMediaType(): self
    {
        return new self(415, 'unsupported-media-type', 'Unsupported media type', 'The request body has to be application/json');
    }

    public static function notSupported(string $detail): self
    {
        return new self(501, 'not-supported', 'Not supported', $detail);
    }

    /**
     * The reason can name internal hosts, so it is only meant for the log
     */
    public static function storeUnavailable(Throwable $reason): self
    {
        return new self(503, 'store-unavailable', 'Store unavailable', previous: $reason);
    }

    /**
     * @return array<string, string|int>
     */
    public function toArray(): array
    {
        $result = [
            'type' => 'https://dcb.events/http-api/problems/' . $this->name,
            'title' => $this->title,
            'status' => $this->status,
        ];
        if ($this->detail !== null) {
            $result['detail'] = $this->detail;
        }
        return $result;
    }
}

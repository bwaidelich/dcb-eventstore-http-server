<?php

declare(strict_types=1);

namespace Wwwision\DCBEventStoreHttpServer\Internal;

use Wwwision\DCBEventStore\Query\Query;
use Wwwision\DCBEventStore\SequencedEvent\SequencePosition;

/**
 * @internal
 */
final class ReadRequest
{
    private const int LIMIT_DEFAULT = 100;
    private const int LIMIT_MAX = 1000;

    /**
     * @param Query|null $query NULL if no event can match
     */
    private function __construct(
        public readonly Query|null $query,
        public readonly SequencePosition|null $after,
        public readonly bool $backwards,
        public readonly int $limit,
    ) {}

    /**
     * @throws Problem
     */
    public static function fromJson(string $json): self
    {
        $message = JsonObject::fromJson($json, ['query', 'after', 'backwards', 'limit']);
        return new self(
            $message->has('query') ? Messages::query($message->object('query', ['items', 'all'])) : Query::all(),
            $message->has('after') ? Messages::position($message->string('after')) : null,
            $message->has('backwards') && $message->bool('backwards'),
            $message->has('limit') ? min($message->positiveInteger('limit'), self::LIMIT_MAX) : self::LIMIT_DEFAULT,
        );
    }
}

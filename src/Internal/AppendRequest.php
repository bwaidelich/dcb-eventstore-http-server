<?php

declare(strict_types=1);

namespace Wwwision\DCBEventStoreHttpServer\Internal;

use Wwwision\DCBEventStore\AppendCondition\AppendCondition;
use Wwwision\DCBEventStore\Event\Events;

/**
 * @internal
 */
final class AppendRequest
{
    private function __construct(
        public readonly Events $events,
        public readonly AppendCondition|null $condition,
    ) {}

    /**
     * @throws Problem
     */
    public static function fromJson(string $json, bool $binaryData): self
    {
        $message = JsonObject::fromJson($json, ['events', 'condition']);
        $events = array_map(static fn(JsonObject $event) => Messages::event($event, $binaryData), $message->objects('events', ['id', 'type', 'tags', 'data', 'dataBase64', 'contentType', 'metadata']));
        $condition = null;
        if ($message->has('condition')) {
            $conditionMessage = $message->object('condition', ['failIfEventsMatch', 'after']);
            $query = Messages::query($conditionMessage->object('failIfEventsMatch', ['items', 'all']));
            $after = $conditionMessage->has('after') ? Messages::position($conditionMessage->string('after')) : null;
            // a condition that no event can violate is none
            $condition = $query === null ? null : AppendCondition::create($query, $after);
        }
        return new self(Events::fromArray($events), $condition);
    }
}

<?php

declare(strict_types=1);

namespace Wwwision\DCBEventStoreHttpServer\Internal;

use DateTimeZone;
use InvalidArgumentException;
use Wwwision\DCBEventStore\Event\Event;
use Wwwision\DCBEventStore\Event\EventMetadata;
use Wwwision\DCBEventStore\Event\EventType;
use Wwwision\DCBEventStore\Event\Tag;
use Wwwision\DCBEventStore\Query\Query;
use Wwwision\DCBEventStore\Query\QueryItem;
use Wwwision\DCBEventStore\SequencedEvent\SequencedEvent;
use Wwwision\DCBEventStore\SequencedEvent\SequencePosition;

/**
 * Converts between the messages of the HTTP API and the types of the event store
 *
 * @internal
 */
final class Messages
{
    /**
     * @throws Problem
     */
    public static function position(string $value): SequencePosition
    {
        $position = (int) $value;
        // only the spelling that this server uses is a position
        if ((string) $position !== $value || $position < 0) {
            throw Problem::invalidRequest(sprintf('"%s" is not a position', $value));
        }
        return SequencePosition::fromInteger($position);
    }

    /**
     * @return Query|null NULL if no event can match, because {@see EventType} and {@see Tag} don't allow the requested values
     * @throws Problem
     */
    public static function query(JsonObject $message): Query|null
    {
        if ($message->has('all') === $message->has('items')) {
            throw $message->problem('A query is either {"items": [...]} or {"all": true}');
        }
        if ($message->has('all')) {
            return $message->bool('all') ? Query::all() : throw $message->problem('"all" must be true');
        }
        $items = array_filter(array_map(self::queryItem(...), $message->objects('items', ['types', 'tags'])));
        return $items === [] ? null : Query::fromItems(...$items);
    }

    private static function queryItem(JsonObject $message): QueryItem|null
    {
        $types = $message->has('types') ? $message->nonEmptyStrings('types') : null;
        $tags = $message->has('tags') ? $message->nonEmptyStrings('tags') : null;
        if ($types === null && $tags === null) {
            throw $message->problem('A query item needs types or tags');
        }
        if ($types !== null) {
            if (in_array('', $types, true)) {
                throw $message->problem('An event type must not be empty');
            }
            // an event has one of the types, so those that can't exist don't matter
            $types = array_filter($types, static fn(string $type) => self::isValid(static fn() => EventType::fromString($type)));
            if ($types === []) {
                return null;
            }
        }
        // but it has all the tags
        foreach ($tags ?? [] as $tag) {
            if (!self::isValid(static fn() => Tag::fromString($tag))) {
                return null;
            }
        }
        return QueryItem::create($types, $tags);
    }

    /**
     * @param callable(): mixed $create
     */
    private static function isValid(callable $create): bool
    {
        try {
            $create();
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @param bool $binaryData Whether the event store can keep data that isn't valid UTF-8
     * @throws Problem
     */
    public static function event(JsonObject $message, bool $binaryData): Event
    {
        if ($message->has('data') === $message->has('dataBase64')) {
            throw $message->problem('An event needs either data or dataBase64');
        }
        if ($message->has('data')) {
            $data = $message->string('data');
        } else {
            $dataBase64 = $message->string('dataBase64');
            $data = base64_decode($dataBase64, true);
            if ($data === false || base64_encode($data) !== $dataBase64) {
                throw $message->problem('dataBase64 is not valid Base64');
            }
        }
        $contentType = $message->has('contentType') ? $message->string('contentType') : null;
        if ($contentType !== null && preg_match('~^[^\s/;,]+/[^\s/;,]+(\s*;.*)?$~D', $contentType) !== 1) {
            throw $message->problem('contentType is not a media type');
        }
        $id = $message->has('id') ? $message->string('id') : null;
        if ($id === '') {
            throw $message->problem('An event id must not be empty');
        }
        try {
            $event = Event::create(
                type: $message->string('type'),
                data: $data,
                tags: $message->strings('tags'),
                metadata: $message->has('metadata') ? EventMetadata::fromArray($message->stringMap('metadata')) : null,
            );
        } catch (InvalidArgumentException $e) {
            throw $message->problem($e->getMessage());
        }
        // the event store has no place for these, and they must not be dropped silently
        if ($id !== null) {
            throw Problem::notSupported('This event store cannot keep event ids');
        }
        $isUtf8 = self::isUtf8($data);
        $defaultContentType = $isUtf8 ? 'application/json' : 'application/octet-stream';
        if ($contentType !== null && strcasecmp($contentType, $defaultContentType) !== 0) {
            throw Problem::notSupported("This event store cannot keep content types, so only $defaultContentType is allowed for this data");
        }
        if (!$isUtf8 && !$binaryData) {
            throw Problem::notSupported('This event store cannot keep data that is not valid UTF-8');
        }
        return $event;
    }

    /**
     * @return array<string, mixed>
     */
    public static function sequencedEventToArray(SequencedEvent $sequencedEvent): array
    {
        $event = $sequencedEvent->event;
        $data = $event->data->value;
        $result = [
            'type' => $event->type->value,
            // not Tags::toStrings(), which returns numeric tags as integers
            'tags' => array_map(static fn(Tag $tag) => $tag->value, iterator_to_array($event->tags, false)),
            ...(self::isUtf8($data) ? ['data' => $data] : ['dataBase64' => base64_encode($data)]),
        ];
        if ($event->metadata->value !== []) {
            // the event store allows any JSON as value, the HTTP API only strings
            $result['metadata'] = (object) array_map(static fn(mixed $value) => is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $event->metadata->value);
        }
        return [
            'position' => (string) $sequencedEvent->position->value,
            'recordedAt' => $sequencedEvent->recordedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
            'event' => $result,
        ];
    }

    private static function isUtf8(string $value): bool
    {
        return preg_match('//u', $value) === 1;
    }
}

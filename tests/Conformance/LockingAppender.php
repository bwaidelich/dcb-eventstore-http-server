<?php

declare(strict_types=1);

namespace Wwwision\DCBEventStoreHttpServer\Tests\Conformance;

use RuntimeException;
use Wwwision\DCBEventStore\AppendCondition\AppendCondition;
use Wwwision\DCBEventStore\Event\Events;
use Wwwision\DCBEventStore\EventStore;
use Wwwision\DCBEventStore\Query\Query;
use Wwwision\DCBEventStore\ReadOptions;
use Wwwision\DCBEventStore\SequencedEvent\SequencePosition;
use Wwwision\DCBEventStoreHttpServer\EventAppender;

/**
 * Reads the position after the append, with a lock that keeps the other workers of the test server from writing in between
 *
 * NOTE: Only for tests! The position is wrong if anything else writes to the event store
 */
final class LockingAppender implements EventAppender
{
    public function __construct(
        private readonly EventStore $eventStore,
        private readonly string $lockFile,
    ) {}

    public function append(Events $events, AppendCondition|null $condition): SequencePosition
    {
        $lock = fopen($this->lockFile, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException("Failed to lock $this->lockFile", 1798289403);
        }
        try {
            $this->eventStore->append($events, $condition);
            $last = $this->eventStore->read(Query::all(), ReadOptions::create(limit: 1, backwards: true))->first();
        } finally {
            fclose($lock);
        }
        return $last->position ?? throw new RuntimeException('The event store is empty after an append', 1798289404);
    }
}

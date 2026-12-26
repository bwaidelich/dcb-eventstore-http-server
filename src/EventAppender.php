<?php

declare(strict_types=1);

namespace Wwwision\DCBEventStoreHttpServer;

use Wwwision\DCBEventStore\AppendCondition\AppendCondition;
use Wwwision\DCBEventStore\Event\Events;
use Wwwision\DCBEventStore\EventStore;
use Wwwision\DCBEventStore\Exceptions\ConditionalAppendFailed;
use Wwwision\DCBEventStore\SequencedEvent\SequencePosition;

/**
 * Appends events and returns the position of the last one, which the HTTP API demands but {@see EventStore::append()} doesn't provide
 *
 * NOTE: Reading the position after the append is only correct if nothing else can write in between
 */
interface EventAppender
{
    /**
     * @throws ConditionalAppendFailed If specified $condition is violated
     */
    public function append(Events $events, AppendCondition|null $condition): SequencePosition;
}

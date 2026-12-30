<?php

declare(strict_types=1);

namespace Wwwision\DCBEventStoreHttpServer\Tests;

use Closure;
use Composer\InstalledVersions;
use DateTimeImmutable;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Wwwision\DCBEventStore\AppendCondition\AppendCondition;
use Wwwision\DCBEventStore\Event\Event;
use Wwwision\DCBEventStore\Event\Events;
use Wwwision\DCBEventStore\EventStore;
use Wwwision\DCBEventStore\InMemoryEventStore\InMemoryEventStore;
use Wwwision\DCBEventStore\Query\Query;
use Wwwision\DCBEventStore\ReadOptions;
use Wwwision\DCBEventStore\SequencedEvent\SequencedEvent;
use Wwwision\DCBEventStore\SequencedEvent\SequencedEvents;
use Wwwision\DCBEventStore\SequencedEvent\SequencePosition;
use Wwwision\DCBEventStoreHttpServer\HttpApiOptions;
use Wwwision\DCBEventStoreHttpServer\HttpApiRequestHandler;

#[CoversNamespace('Wwwision\DCBEventStoreHttpServer')]
final class HttpApiRequestHandlerTest extends TestCase
{
    private EventStore $eventStore;

    protected function setUp(): void
    {
        $this->eventStore = InMemoryEventStore::create(new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-26T14:00:00.123+01:00');
            }
        });
    }

    public function test_info_describes_a_read_only_store_by_default(): void
    {
        self::assertAnswer(200, [
            'protocol' => 'dcb-http-api',
            'version' => '0.1',
            'server' => ['name' => 'wwwision/dcb-eventstore-http-server', 'version' => InstalledVersions::getPrettyVersion('wwwision/dcb-eventstore-http-server')],
            'store' => ['name' => 'Some store'],
            'capabilities' => ['append' => false, 'idempotentAppend' => false, 'readBackwards' => true, 'subscribe' => false, 'eventId' => false, 'metadata' => true, 'contentType' => false, 'binaryData' => true],
            'limits' => ['pageSize' => 1000],
        ], $this->send('GET', '/', options: HttpApiOptions::create(storeName: 'Some store')));
    }

    public function test_an_empty_store_has_no_head(): void
    {
        self::assertAnswer(200, ['head' => null], $this->send('GET', '/head'));
        self::assertAnswer(200, ['events' => [], 'next' => null, 'head' => null], $this->send('POST', '/read', '{}'));
    }

    public function test_an_event_is_returned_with_all_its_members(): void
    {
        // numeric tags are integers in Tags::toStrings()
        $this->eventStore->append(Event::create('SomeType', '{"a": 1.0}', ['b:1', '123'], ['user' => 'ä', 'nested' => ['x' => 1], 'number' => 2]));
        self::assertAnswer(200, [
            'position' => '1',
            'recordedAt' => '2026-12-26T13:00:00.123Z',
            'event' => [
                'type' => 'SomeType',
                'tags' => ['123', 'b:1'],
                'data' => '{"a": 1.0}',
                'metadata' => ['user' => 'ä', 'nested' => '{"x":1}', 'number' => '2'],
            ],
        ], $this->send('GET', '/events/1'));
    }

    public function test_binary_data_is_returned_as_base64(): void
    {
        $this->eventStore->append(Event::create('T', "\xff\x00"));
        self::assertAnswer(200, [
            'position' => '1',
            'recordedAt' => '2026-12-26T13:00:00.123Z',
            'event' => ['type' => 'T', 'tags' => [], 'dataBase64' => '/wA='],
        ], $this->send('GET', '/events/1'));
    }

    public function test_an_unknown_position_is_not_found(): void
    {
        $this->appendNumbered(1);
        self::assertProblem(404, 'event-not-found', $this->send('GET', '/events/2'));
        self::assertProblem(404, 'event-not-found', $this->send('GET', '/events/0'));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function invalidPositions(): iterable
    {
        yield from [['x'], ['01'], ['%2B1'], ['-1'], ['-0'], ['1.0'], ['1%0A'], ['9223372036854775808']];
    }

    #[DataProvider('invalidPositions')]
    public function test_an_invalid_position_is_rejected(string $position): void
    {
        self::assertProblem(400, 'invalid-request', $this->send('GET', "/events/$position"));
    }

    /**
     * @return iterable<array{string, list<string>, string|null}>
     */
    public static function reads(): iterable
    {
        yield ['{}', ['1', '2', '3', '4', '5'], null];
        yield ['{"query": {"all": true}, "limit": 1e30}', ['1', '2', '3', '4', '5'], null];
        yield ['{"limit": 2}', ['1', '2'], '2'];
        yield ['{"limit": 2, "after": "2"}', ['3', '4'], '4'];
        yield ['{"limit": 2, "after": "3"}', ['4', '5'], null];
        yield ['{"after": "0"}', ['1', '2', '3', '4', '5'], null];
        yield ['{"after": "9223372036854775807"}', [], null];
        yield ['{"backwards": true, "limit": 2}', ['5', '4'], '4'];
        yield ['{"backwards": true, "after": "3"}', ['2', '1'], null];
        yield ['{"backwards": true, "after": "1"}', [], null];
        yield ['{"backwards": true, "after": "0"}', [], null];
        yield ['{"query": {"items": [{"types": ["T1"]}, {"tags": ["n:3"]}]}}', ['1', '3'], null];
        yield ['{"query": {"items": [{"types": ["T1"], "tags": ["n:3"]}]}}', [], null];
    }

    /**
     * @param list<string> $expectedPositions
     */
    #[DataProvider('reads')]
    public function test_read(string $body, array $expectedPositions, string|null $expectedNext): void
    {
        $this->appendNumbered(5);
        $answer = self::decode($this->send('POST', '/read', $body));
        self::assertIsArray($answer['events'] ?? null);
        self::assertSame($expectedPositions, array_column($answer['events'], 'position'));
        self::assertSame($expectedNext, $answer['next']);
        self::assertSame('5', $answer['head']);
    }

    public function test_events_can_be_hidden_and_redacted(): void
    {
        $this->eventStore->append(Events::fromArray([
            Event::create('ResetRequested', '{"token":"s3cret"}', ['token:s3cret', 'user:1']),
            Event::create('Internal', '{}', ['user:1']),
            Event::create('Registered', '{"name":"Ann"}', ['user:1']),
        ]));
        $options = HttpApiOptions::create(redact: static fn(SequencedEvent $event) => match ($event->event->type->value) {
            'Internal' => null,
            'ResetRequested' => new SequencedEvent(SequencePosition::fromInteger(99), $event->recordedAt, Event::create($event->event->type, '{"token":"…"}', ['user:1'])),
            default => $event,
        });
        $redacted = ['position' => '1', 'recordedAt' => '2026-12-26T13:00:00.123Z', 'event' => ['type' => 'ResetRequested', 'tags' => ['user:1'], 'data' => '{"token":"…"}']];
        $unchanged = ['position' => '3', 'recordedAt' => '2026-12-26T13:00:00.123Z', 'event' => ['type' => 'Registered', 'tags' => ['user:1'], 'data' => '{"name":"Ann"}']];

        self::assertAnswer(200, ['events' => [$redacted, $unchanged], 'next' => null, 'head' => '3'], $this->send('POST', '/read', '{}', options: $options));
        self::assertAnswer(200, ['events' => [$unchanged], 'next' => '3', 'head' => '3'], $this->send('POST', '/read', '{"backwards": true, "limit": 1}', options: $options));
        self::assertAnswer(200, $redacted, $this->send('GET', '/events/1', options: $options));
        self::assertProblem(404, 'event-not-found', $this->send('GET', '/events/2', options: $options));
        // nor do queries tell that there is something
        $nothing = ['events' => [], 'next' => null, 'head' => '3'];
        self::assertAnswer(200, $nothing, $this->send('POST', '/read', '{"query": {"items": [{"tags": ["token:s3cret"]}]}, "limit": 1}', options: $options));
        self::assertAnswer(200, $nothing, $this->send('POST', '/read', '{"query": {"items": [{"types": ["Internal"]}]}, "limit": 1}', options: $options));
    }

    /**
     * @return iterable<array{string, list<string>, string|null}>
     */
    public static function readsWithHiddenEvents(): iterable
    {
        // every third event is visible
        yield ['{"limit": 2}', ['3', '6'], '6'];
        yield ['{"limit": 2, "after": "6"}', ['9'], null];
        yield ['{"limit": 3}', ['3', '6', '9'], null];
        yield ['{"limit": 1, "after": "9"}', [], null];
        yield ['{"limit": 2, "backwards": true}', ['9', '6'], '6'];
        yield ['{"limit": 2, "backwards": true, "after": "6"}', ['3'], null];
    }

    /**
     * @param list<string> $expectedPositions
     */
    #[DataProvider('readsWithHiddenEvents')]
    public function test_hidden_events_do_not_shorten_pages(string $body, array $expectedPositions, string|null $expectedNext): void
    {
        $this->appendNumbered(10);
        $options = HttpApiOptions::create(redact: static fn(SequencedEvent $event) => $event->position->value % 3 === 0 ? $event : null);
        $answer = self::decode($this->send('POST', '/read', $body, options: $options));
        self::assertIsArray($answer['events'] ?? null);
        self::assertSame($expectedPositions, array_column($answer['events'], 'position'));
        self::assertSame($expectedNext, $answer['next']);
    }

    public function test_a_read_ends_even_if_very_many_events_are_hidden(): void
    {
        $this->appendNumbered(9100);
        $options = HttpApiOptions::create(redact: static fn(SequencedEvent $event) => $event->position->value === 9100 ? $event : null);
        // 2 and 9 times 1000 events are read
        $answer = self::decode($this->send('POST', '/read', '{"limit": 1}', options: $options));
        self::assertSame([[], '9002'], [$answer['events'], $answer['next']]);
        $answer = self::decode($this->send('POST', '/read', '{"limit": 1, "after": "9002"}', options: $options));
        self::assertIsArray($answer['events']);
        self::assertSame(['9100'], array_column($answer['events'], 'position'));
        self::assertNull($answer['next']);
    }

    public function test_what_is_visible_can_depend_on_the_request(): void
    {
        $this->eventStore->append(Events::fromArray([
            Event::create('OrderPlaced', '{}', ['order:1']),
            Event::create('InvoiceSent', '{}', ['order:1']),
        ]));
        $factory = new HttpFactory();
        // one handler for all requests, as in a long running process
        $handler = new HttpApiRequestHandler($this->eventStore, $factory, $factory, HttpApiOptions::create(
            redact: static fn(SequencedEvent $event, ServerRequestInterface $request) => match ($request->getAttribute('role')) {
                'admin' => $event,
                'support' => $event->event->type->value === 'OrderPlaced' ? $event : null,
                default => null,
            },
        ));
        foreach (['admin' => ['1', '2'], 'support' => ['1'], 'unknown' => []] as $role => $expectedPositions) {
            $read = new ServerRequest('POST', '/read', ['Content-Type' => 'application/json'], '{}');
            $answer = self::decode($handler->handle($read->withAttribute('role', $role)));
            self::assertIsArray($answer['events'] ?? null);
            self::assertSame($expectedPositions, array_column($answer['events'], 'position'));
            $event = $handler->handle((new ServerRequest('GET', '/events/2'))->withAttribute('role', $role));
            self::assertSame($role === 'admin' ? 200 : 404, $event->getStatusCode());
        }
    }

    public function test_nothing_is_returned_if_redacting_fails(): void
    {
        $this->appendNumbered(1);
        $options = HttpApiOptions::create(redact: static fn() => throw new RuntimeException('secret'));
        foreach ([$this->send('POST', '/read', '{}', options: $options), $this->send('GET', '/events/1', options: $options)] as $response) {
            self::assertStringNotContainsString('secret', (string) $response->getBody());
            self::assertProblem(503, 'store-unavailable', $response);
        }
    }

    public function test_types_and_tags_that_the_event_store_does_not_allow_match_nothing(): void
    {
        $this->appendNumbered(2);
        $positions = function (string $items): array {
            $answer = self::decode($this->send('POST', '/read', '{"query": {"items": ' . $items . '}}'));
            self::assertIsArray($answer['events'] ?? null);
            return array_column($answer['events'], 'position');
        };
        $longType = str_repeat('x', 256);
        self::assertSame([], $positions('[{"tags": ["not allowed"]}]'));
        self::assertSame([], $positions('[{"tags": ["n:1", "not allowed"]}]'));
        self::assertSame([], $positions('[{"types": ["' . $longType . '"]}]'));
        self::assertSame(['1'], $positions('[{"types": ["' . $longType . '", "T1"]}]'));
        self::assertSame(['2'], $positions('[{"tags": ["not allowed"]}, {"tags": ["n:2"]}]'));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function invalidReads(): iterable
    {
        yield from [
            [''], ['{'], ['[]'], ['null'], ['{"unknown": 1}'], ['{"0": 1}'],
            ['{"limit": 0}'], ['{"limit": 1.5}'], ['{"limit": "1"}'], ['{"limit": null}'], ['{"backwards": 1}'],
            ['{"after": 1}'], ['{"after": ""}'], ['{"after": null}'],
            ['{"query": null}'], ['{"query": []}'], ['{"query": {}}'], ['{"query": {"all": false}}'], ['{"query": {"all": true, "items": [{"tags": ["a"]}]}}'],
            ['{"query": {"items": []}}'], ['{"query": {"items": {}}}'], ['{"query": {"items": [{}]}}'], ['{"query": {"items": [[]]}}'],
            ['{"query": {"items": [{"types": []}]}}'], ['{"query": {"items": [{"types": [""]}]}}'], ['{"query": {"items": [{"tags": []}]}}'],
            ['{"query": {"items": [{"tags": [1]}]}}'], ['{"query": {"items": [{"tags": "a"}]}}'], ['{"query": {"items": [{"tags": ["a"], "type": "T"}]}}'],
        ];
    }

    #[DataProvider('invalidReads')]
    public function test_invalid_reads_are_rejected(string $body): void
    {
        self::assertProblem(400, 'invalid-request', $this->send('POST', '/read', $body));
    }

    public function test_other_media_types_are_rejected(): void
    {
        self::assertProblem(415, 'unsupported-media-type', $this->send('POST', '/read', '{}', ['Content-Type' => 'text/plain']));
        self::assertProblem(415, 'unsupported-media-type', $this->send('POST', '/read', '{}', ['Content-Type' => '']));
        self::assertSame(200, $this->send('POST', '/read', '{}', ['Content-Type' => 'Application/JSON; charset=utf-8'])->getStatusCode());
    }

    public function test_missing_capabilities_are_answered_with_501(): void
    {
        self::assertProblem(501, 'not-supported', $this->send('POST', '/append', '{"events": [{"type": "T", "tags": [], "data": ""}]}'));
        self::assertProblem(501, 'not-supported', $this->send('POST', '/subscribe', '{}'));
        self::assertNull($this->eventStore->read(Query::all())->first());
    }

    public function test_unknown_paths_and_methods(): void
    {
        self::assertProblem(404, 'not-found', $this->send('GET', '/unknown'));
        $response = $this->send('GET', '/read');
        self::assertProblem(405, 'method-not-allowed', $response);
        self::assertSame('POST', $response->getHeaderLine('Allow'));
    }

    public function test_append(): void
    {
        $body = '{"events": [{"type": "T", "tags": ["a"], "data": "x", "metadata": {"k": "v"}, "contentType": "application/json"}, {"type": "T", "tags": [], "dataBase64": "/w=="}],'
            . '"condition": {"failIfEventsMatch": {"items": [{"tags": ["a"]}]}}}';
        self::assertAnswer(200, ['position' => '2'], $this->send('POST', '/append', $body, append: true));
        self::assertProblem(409, 'append-condition-failed', $this->send('POST', '/append', $body, append: true));
        self::assertAnswer(200, ['position' => '4'], $this->send('POST', '/append', str_replace('["a"]}]}', '["a"]}]}, "after": "2"', $body), append: true));
        $events = iterator_to_array($this->eventStore->read(Query::all()), false);
        self::assertCount(4, $events);
        self::assertSame(['k' => 'v'], $events[0]->event->metadata->value);
        self::assertSame("\xff", $events[1]->event->data->value);
    }

    public function test_a_condition_that_no_event_can_violate_is_met(): void
    {
        $body = '{"events": [{"type": "T", "tags": [], "data": ""}], "condition": {"failIfEventsMatch": {"items": [{"tags": ["not allowed"]}]}}}';
        self::assertAnswer(200, ['position' => '1'], $this->send('POST', '/append', $body, append: true));
        self::assertAnswer(200, ['position' => '2'], $this->send('POST', '/append', $body, append: true));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function invalidEvents(): iterable
    {
        yield from [
            ['{"type": "T", "data": ""}'],
            ['{"type": "", "tags": [], "data": ""}'],
            ['{"type": "T", "tags": ["not allowed"], "data": ""}'],
            ['{"type": "T", "tags": []}'],
            ['{"type": "T", "tags": [], "data": "", "dataBase64": ""}'],
            ['{"type": "T", "tags": [], "dataBase64": "***"}'],
            ['{"type": "T", "tags": [], "dataBase64": "/w"}'],
            ['{"type": "T", "tags": [], "data": "", "unknown": 1}'],
            ['{"type": "T", "tags": [], "data": "", "metadata": {"a": 1}}'],
            ['{"type": "T", "tags": [], "data": "", "metadata": []}'],
            ['{"type": "T", "tags": [], "data": "", "id": ""}'],
            ['{"type": "T", "tags": [], "data": "", "contentType": "json"}'],
            // can't be kept
            ['{"type": "T", "tags": [], "data": "", "metadata": {"0": "x"}}'],
        ];
    }

    /**
     * @return iterable<array{string}>
     */
    public static function unsupportedEvents(): iterable
    {
        yield from [
            ['{"type": "T", "tags": [], "data": "", "id": "x"}'],
            ['{"type": "T", "tags": [], "data": "", "contentType": "text/plain"}'],
            ['{"type": "T", "tags": [], "data": "", "contentType": "application/octet-stream"}'],
            ['{"type": "T", "tags": [], "dataBase64": "/w==", "contentType": "application/json"}'],
            ['{"type": "T", "tags": [], "dataBase64": "/w=="}'],
        ];
    }

    #[DataProvider('unsupportedEvents')]
    public function test_events_that_the_store_cannot_keep_are_not_supported(string $event): void
    {
        $body = '{"events": [{"type": "T", "tags": [], "data": ""}, ' . $event . ']}';
        $options = HttpApiOptions::create(allowAppend: true, binaryData: false);
        self::assertProblem(501, 'not-supported', $this->send('POST', '/append', $body, options: $options));
        self::assertNull($this->eventStore->read(Query::all())->first());
    }

    #[DataProvider('invalidEvents')]
    public function test_invalid_events_are_rejected_and_nothing_is_appended(string $event): void
    {
        self::assertProblem(400, 'invalid-request', $this->send('POST', '/append', '{"events": [{"type": "T", "tags": [], "data": ""}, ' . $event . ']}', append: true));
        self::assertNull($this->eventStore->read(Query::all())->first());
    }

    public function test_a_failure_of_the_store_is_logged_but_not_disclosed(): void
    {
        $this->eventStore = new class implements EventStore {
            public function read(Query $query, ReadOptions|null $options = null): SequencedEvents
            {
                return SequencedEvents::create(static function () {
                    yield new SequencedEvent(SequencePosition::fromInteger(1), new DateTimeImmutable(), Event::create('T', ''));
                    throw new RuntimeException('secret host');
                });
            }

            public function head(): SequencePosition
            {
                return SequencePosition::fromInteger(1);
            }

            public function append(Events|Event $events, AppendCondition|null $condition = null): SequencePosition
            {
                throw new RuntimeException('secret host');
            }
        };
        $logger = new class extends AbstractLogger {
            /** @var array<mixed> */
            public array $reasons = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->reasons[] = $context['reason'] ?? null;
            }
        };
        $factory = new HttpFactory();
        $response = (new HttpApiRequestHandler($this->eventStore, $factory, $factory, logger: $logger))->handle(new ServerRequest('POST', '/read', ['Content-Type' => 'application/json'], '{}'));
        self::assertProblem(503, 'store-unavailable', $response);
        self::assertStringNotContainsString('secret', (string) $response->getBody());
        self::assertSame(['secret host'], $logger->reasons);
        self::assertProblem(503, 'store-unavailable', $this->send('POST', '/append', '{"events": [{"type": "T", "tags": [], "data": ""}]}', append: true));
    }

    public function test_events_that_the_store_rejects_are_invalid(): void
    {
        $this->eventStore = new class implements EventStore {
            public function read(Query $query, ReadOptions|null $options = null): SequencedEvents
            {
                return SequencedEvents::fromArray([]);
            }

            public function head(): SequencePosition|null
            {
                return null;
            }

            public function append(Events|Event $events, AppendCondition|null $condition = null): SequencePosition
            {
                throw new InvalidArgumentException('Not storable');
            }
        };
        self::assertProblem(400, 'invalid-request', $this->send('POST', '/append', '{"events": [{"type": "T", "tags": [], "data": ""}]}', append: true));
    }

    public function test_base_path(): void
    {
        $options = HttpApiOptions::create(basePath: '/some/path/');
        foreach (['/some/path', '/some/path/', '/some/path/head'] as $path) {
            self::assertSame(200, $this->send('GET', $path, options: $options)->getStatusCode(), $path);
        }
        foreach (['/', '/head', '/some/pathhead'] as $path) {
            self::assertProblem(404, 'not-found', $this->send('GET', $path, options: $options));
        }
    }

    public function test_token(): void
    {
        $options = HttpApiOptions::create(token: 's3cret');
        foreach ([[], ['Authorization' => 'Bearer wrong'], ['Authorization' => 's3cret'], ['Authorization' => 'Basic s3cret']] as $headers) {
            $response = $this->send('GET', '/', headers: $headers, options: $options);
            self::assertProblem(401, 'unauthorized', $response);
            self::assertSame('Bearer', $response->getHeaderLine('WWW-Authenticate'));
        }
        self::assertSame(200, $this->send('GET', '/', headers: ['Authorization' => 'bearer s3cret'], options: $options)->getStatusCode());
    }

    public function test_allowed_hosts(): void
    {
        $options = HttpApiOptions::create(allowedHosts: ['localhost', '[::1]']);
        foreach (['localhost', 'LOCALHOST:8080', '[::1]:8080', '[::1]'] as $host) {
            self::assertSame(200, $this->send('GET', '/', headers: ['Host' => $host], options: $options)->getStatusCode(), $host);
        }
        foreach (['evil.example', 'localhost.evil.example:8080', ''] as $host) {
            self::assertProblem(403, 'forbidden', $this->send('GET', '/', headers: ['Host' => $host], options: $options));
        }
    }

    public function test_cors(): void
    {
        $preflight = ['Access-Control-Request-Method' => 'POST', 'Origin' => 'https://tool.example'];
        self::assertFalse($this->send('GET', '/', headers: $preflight)->hasHeader('Access-Control-Allow-Origin'), 'off by default');

        // a preflight request carries no token
        $options = HttpApiOptions::create(token: 's3cret', allowedOrigins: ['https://tool.example']);
        $response = $this->send('OPTIONS', '/read', headers: $preflight, options: $options);
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('https://tool.example', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('Authorization, Content-Type', $response->getHeaderLine('Access-Control-Allow-Headers'));
        self::assertSame('https://tool.example', $this->send('GET', '/', headers: ['Origin' => 'https://tool.example'], options: $options)->getHeaderLine('Access-Control-Allow-Origin'), 'errors are readable, too');

        $response = $this->send('OPTIONS', '/read', headers: ['Origin' => 'https://evil.example'] + $preflight, options: $options);
        self::assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
        self::assertFalse($response->hasHeader('Access-Control-Allow-Headers'));
    }

    /**
     * @return iterable<array{Closure(): mixed}>
     */
    public static function invalidOptions(): iterable
    {
        yield [static fn() => HttpApiOptions::create(token: '')];
        yield [static fn() => HttpApiOptions::create(allowedOrigins: ['*'])];
        yield [static fn() => HttpApiOptions::create(allowedOrigins: ['https://tool.example/'])];
    }

    /**
     * @param Closure(): mixed $create
     */
    #[DataProvider('invalidOptions')]
    public function test_invalid_options_are_rejected(Closure $create): void
    {
        $this->expectException(InvalidArgumentException::class);
        $create();
    }

    // ------------------------------

    private function appendNumbered(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $this->eventStore->append(Event::create("T$i", (string) $i, "n:$i"));
        }
    }

    /**
     * @param array<string, string> $headers
     */
    private function send(string $method, string $path, string|null $body = null, array $headers = [], HttpApiOptions|null $options = null, bool $append = false): ResponseInterface
    {
        $factory = new HttpFactory();
        if ($body !== null) {
            $headers += ['Content-Type' => 'application/json'];
        }
        return (new HttpApiRequestHandler($this->eventStore, $factory, $factory, $options ?? HttpApiOptions::create(allowAppend: $append)))
            ->handle(new ServerRequest($method, "http://localhost$path", $headers, $body));
    }

    /**
     * @return array<mixed>
     */
    private static function decode(ResponseInterface $response): array
    {
        $answer = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        return $answer;
    }

    /**
     * @param array<string, mixed> $expected
     */
    private static function assertAnswer(int $status, array $expected, ResponseInterface $response): void
    {
        self::assertSame($expected, self::decode($response));
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
    }

    private static function assertProblem(int $status, string $name, ResponseInterface $response): void
    {
        $problem = self::decode($response);
        self::assertSame("https://dcb.events/http-api/problems/$name", $problem['type'] ?? null);
        self::assertSame($status, $problem['status'] ?? null);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
    }
}

# DCB Event Store HTTP server

A [PSR-15](https://www.php-fig.org/psr/psr-15/) request handler that offers any [wwwision/dcb-eventstore](https://github.com/bwaidelich/dcb-eventstore) via the [DCB HTTP API](https://github.com/dcb-events/dcb-http-api). Tools that speak this API can then work with your events, for example those in MySQL/MariaDB, PostgreSQL or SQLite via [wwwision/dcb-eventstore-doctrine](https://github.com/bwaidelich/dcb-eventstore-doctrine).

> Draft, like the API it implements (version 0.1).

## Installation

```shell
composer require wwwision/dcb-eventstore-http-server
```

It works with any [PSR-7](https://www.php-fig.org/psr/psr-7/) implementation and any [adapter](https://github.com/bwaidelich/dcb-eventstore#adapters) for `dcb-eventstore`. The examples use these:

```shell
composer require wwwision/dcb-eventstore-doctrine guzzlehttp/psr7 laminas/laminas-httphandlerrunner
```

## Usage

### Standalone server

This is a complete, read-only server for an existing event table:

```php
<?php
// index.php

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use Laminas\HttpHandlerRunner\Emitter\SapiEmitter;
use Wwwision\DCBEventStoreDoctrine\DoctrineEventStore;
use Wwwision\DCBEventStoreHttpServer\HttpApiOptions;
use Wwwision\DCBEventStoreHttpServer\HttpApiRequestHandler;

require __DIR__ . '/vendor/autoload.php';

$connection = DriverManager::getConnection((new DsnParser())->parse(getenv('DCB_DSN')));
$factory = new HttpFactory();
$handler = new HttpApiRequestHandler(
    DoctrineEventStore::create($connection, eventTableName: 'events'),
    responseFactory: $factory,
    streamFactory: $factory,
    options: HttpApiOptions::create(
        storeName: 'My event store',
        allowedHosts: ['127.0.0.1', 'localhost'],
    ),
);
(new SapiEmitter())->emit($handler->handle(ServerRequest::fromGlobals()));
```

Adjust the name of the event table and start it with the web server that is built into PHP:

```shell
DCB_DSN='pdo-mysql://user:password@127.0.0.1:3306/database' php -S 127.0.0.1:8080 index.php
```

For PostgreSQL the DSN starts with `pdo-pgsql://`. The built-in web server is only meant for local use. In production, route all requests to `index.php` with a web server like nginx, and read [Security](#security) first.

### Requests

The [specification](https://github.com/dcb-events/dcb-http-api/blob/main/specification.md) describes all requests. These are the ones to start with:

```shell
# What the server supports
curl http://127.0.0.1:8080/

# The 10 latest events
curl http://127.0.0.1:8080/read --json '{"backwards": true, "limit": 10}'

# All events of one course that are of one of two types
curl http://127.0.0.1:8080/read --json '{"query": {"items": [{"types": ["CourseDefined", "StudentSubscribed"], "tags": ["course:c1"]}]}}'

# A single event
curl http://127.0.0.1:8080/events/1

# The position of the last event
curl http://127.0.0.1:8080/head
```

A read is answered like this:

```json
{
  "events": [
    {
      "position": "1",
      "recordedAt": "2026-12-26T13:00:00.000Z",
      "event": {
        "type": "CourseDefined",
        "tags": ["course:c1"],
        "data": "{\"id\":\"c1\",\"capacity\":10}"
      }
    }
  ],
  "next": null,
  "head": "3"
}
```

- **Pages:** a response has 100 events by default and 1000 at most. If `next` is not `null`, repeat the request with `"after": "<next>"` to get the next page.
- **New events:** there are no subscriptions, so repeat a read with `after` set to the last position you have seen.
- **Errors** are [problem details](https://www.rfc-editor.org/rfc/rfc9457), for example with the status `400` for a misspelled member of the request.

### Appending events

The API is read-only unless you allow clients to append:

```php
HttpApiOptions::create(allowAppend: true);
```

This defines a course, unless it exists already. In that case the answer is a `409`, and nothing is appended:

```shell
curl http://127.0.0.1:8080/append --json '{
  "events": [{"type": "CourseDefined", "tags": ["course:c2"], "data": "{\"capacity\":10}"}],
  "condition": {"failIfEventsMatch": {"items": [{"types": ["CourseDefined"], "tags": ["course:c2"]}]}}
}'
```

The answer contains the position of the last appended event, for example `{"position":"4"}`.

### In an existing application

Set `basePath` and route all requests below that path to the handler. The API is then protected by whatever protects the route. Tools like the [DCB Explorer](https://github.com/bwaidelich/dcb-explorer#in-your-own-application) can be part of the same application and use its login.

With [Slim](https://www.slimframework.com/):

```php
$handler = new HttpApiRequestHandler($eventStore, $factory, $factory, HttpApiOptions::create(basePath: '/dcb'));

$app->any('/dcb[/{path:.*}]', fn(ServerRequestInterface $request) => $handler->handle($request));
```

With Symfony and its [PSR-7 bridge](https://symfony.com/doc/current/components/psr7.html) (`composer require symfony/psr-http-message-bridge`):

```php
use GuzzleHttp\Psr7\HttpFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Wwwision\DCBEventStore\EventStore;
use Wwwision\DCBEventStoreHttpServer\HttpApiOptions;
use Wwwision\DCBEventStoreHttpServer\HttpApiRequestHandler;

final class DcbHttpApiController
{
    public function __construct(private readonly EventStore $eventStore) {}

    #[Route('/dcb{path}', requirements: ['path' => '(/.*)?'])]
    public function __invoke(Request $request): Response
    {
        $factory = new HttpFactory();
        $handler = new HttpApiRequestHandler($this->eventStore, $factory, $factory, HttpApiOptions::create(basePath: '/dcb'));
        $psrRequest = (new PsrHttpFactory($factory, $factory, $factory, $factory))->createRequest($request);
        return (new HttpFoundationFactory())->createResponse($handler->handle($psrRequest));
    }
}
```

### Keeping events or parts of them back

Events can contain what not even an administrator should see, for example the token of a link to reset a password. `redact` is called for every event before a client gets it. It returns the event, possibly with other data, tags or metadata, or `null` to hide it:

```php
use Wwwision\DCBEventStore\Event\Event;
use Wwwision\DCBEventStore\Event\Tag;
use Wwwision\DCBEventStore\SequencedEvent\SequencedEvent;

HttpApiOptions::create(
    redact: static function (SequencedEvent $sequencedEvent): SequencedEvent|null {
        $event = $sequencedEvent->event;
        return match ($event->type->value) {
            'PaymentDetailsChanged' => null,
            'PasswordResetRequested' => new SequencedEvent(
                $sequencedEvent->position,
                $sequencedEvent->recordedAt,
                Event::create(
                    $event->type,
                    ['token' => '[redacted]'] + json_decode($event->data->value, true, flags: JSON_THROW_ON_ERROR),
                    array_filter(iterator_to_array($event->tags), static fn(Tag $tag) => !str_starts_with($tag->value, 'token:')),
                    $event->metadata,
                ),
            ),
            default => $sequencedEvent,
        };
    },
);
```

- **New event types are visible** in this example. If that is too risky, list those that may be seen, and return `null` by default.
- **Queries** match what is left of an event, so nobody can find out about a tag by asking for it.
- **What still shows** is that there is something: the positions have gaps, and `/head` counts hidden events, too.
- **Pages** are filled up with later events. After 10 reads from the event store a page can be shorter, or empty, although `next` is not `null`.
- **If it throws an exception**, the whole request is answered with a `503`.
- **`allowAppend`** weakens this, because the condition of an append is checked against the original events.

#### Depending on the user

`redact` gets the PSR-7 request as second argument. If your authentication adds the user to it as an attribute, each role can see something else:

```php
use Psr\Http\Message\ServerRequestInterface;

HttpApiOptions::create(
    redact: static function (SequencedEvent $sequencedEvent, ServerRequestInterface $request): SequencedEvent|null {
        $visibleTypes = match ($request->getAttribute('role')) {
            'admin' => ['CustomerRegistered', 'OrderPlaced', 'OrderShipped'],
            'support' => ['OrderPlaced', 'OrderShipped'],
            default => [],
        };
        return in_array($sequencedEvent->event->type->value, $visibleTypes, true) ? $sequencedEvent : null;
    },
);
```

- **Use attributes only.** They are set by your application, whereas a client can send any header, cookie or parameter.
- **Without a known role** nothing should be visible, as in this example.
- **In a controller** that creates the PSR-7 request itself, add the attribute there: `$handler->handle($psrRequest->withAttribute('role', $role))`.

### For web pages

Browsers only let web pages of another origin use the API if that origin is allowed:

```php
HttpApiOptions::create(
    token: getenv('DCB_TOKEN'),
    allowedOrigins: ['https://tool.example', 'http://localhost:5173'],
);
```

```js
const response = await fetch('https://events.example/read', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
  body: JSON.stringify({ backwards: true, limit: 50 }),
});
const { events, next, head } = await response.json();
```

If the handler is part of an application, make sure that its authentication lets `OPTIONS` requests through, because browsers send those without credentials.

### Finding out why the event store fails

If the event store fails, clients get a `503` without a reason, because that could disclose internals. Pass a [PSR-3](https://www.php-fig.org/psr/psr-3/) logger to log it:

```php
new HttpApiRequestHandler($eventStore, $factory, $factory, logger: $logger);
```

## Security

**The API exposes every event in the store.** The handler has no protection by default, because it can't know how it is reached. Set a `token` or put it behind the authentication of your application, and use TLS, unless it only listens on the loopback interface.

All options of `HttpApiOptions::create()`:

| Option | Default | |
|---|---|---|
| `basePath` | | Path under which the API is mounted, for example `/dcb` |
| `storeName` | `dcb-eventstore` | Name that is displayed to clients |
| `allowAppend` | `false` | Whether clients can append events |
| `binaryData` | `true` | Whether the event store can keep data that isn't valid UTF-8. Set this to `false` for `dcb-eventstore-doctrine` on MySQL, MariaDB and PostgreSQL |
| `token` | none | Bearer token that clients have to send |
| `allowedOrigins` | none | Origins of web pages that may use the API (CORS), for example `https://tool.example` |
| `redact` | none | Changes or hides events before clients get them, see [above](#keeping-events-or-parts-of-them-back) |
| `allowedHosts` | all | Host names that are answered. Set this for servers on the loopback interface, to prevent DNS rebinding |

If clients get a `401` although they send the correct token, the web server might not pass the `Authorization` header to PHP. Apache with PHP-FPM needs `CGIPassAuth On` for that.

## What is supported

| Capability | |
|---|---|
| Reading, also backwards | ✓ |
| Appending | ✓, if `allowAppend` is set |
| Subscriptions | – |

- **Event ids and content types** can't be stored, so an append with an `id`, or with a `contentType` other than the default, is rejected with `501`.
- **Metadata** values that aren't strings are returned as JSON, because the API only knows strings.
- **Event types and tags** have to comply with the rules of `dcb-eventstore`. A query for others matches nothing.
- **Order:** the API demands that no event appears behind one that was read already. `dcb-eventstore-doctrine` guarantees this from version 7.0. The handler can't make up for an event store that doesn't.
- **Event data** has to be valid UTF-8 for MySQL/MariaDB and PostgreSQL, and PostgreSQL doesn't allow NUL bytes. Appends with other data are rejected. With `binaryData: false` clients know this beforehand for invalid UTF-8.

## Tests

`composer test` runs static analysis, code style check and unit tests. The conformance tests need Node.js 22 and a checkout of [dcb-http-api](https://github.com/dcb-events/dcb-http-api). They write to the table `events` of the database:

```shell
(cd ../dcb-http-api/conformance && npm ci)
tests/Conformance/run.sh ../dcb-http-api
DCB_TEST_DATABASE=mariadb DCB_TEST_DSN='pdo-mysql://…' tests/Conformance/run.sh ../dcb-http-api
```

## License

See [LICENSE](./LICENSE)

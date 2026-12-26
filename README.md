# DCB Event Store HTTP server

A [PSR-15](https://www.php-fig.org/psr/psr-15/) request handler that offers any [wwwision/dcb-eventstore](https://github.com/bwaidelich/dcb-eventstore) via the [DCB HTTP API](https://github.com/dcb-events/dcb-http-api). Tools that speak this API can then work with your events, for example those in MySQL/MariaDB, PostgreSQL or SQLite via [wwwision/dcb-eventstore-doctrine](https://github.com/bwaidelich/dcb-eventstore-doctrine).

> Draft, like the API it implements (version 0.1).

## Usage

The handler works with any PSR-7 implementation. This example is a complete server:

```shell
composer require wwwision/dcb-eventstore-http-server wwwision/dcb-eventstore-doctrine guzzlehttp/psr7 laminas/laminas-httphandlerrunner
```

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
    options: HttpApiOptions::create(allowedHosts: ['127.0.0.1', 'localhost']),
);
(new SapiEmitter())->emit($handler->handle(ServerRequest::fromGlobals()));
```

```shell
DCB_DSN='pdo-mysql://user:password@127.0.0.1:3306/database' php -S 127.0.0.1:8080 index.php
curl http://127.0.0.1:8080/read --json '{"backwards": true, "limit": 10}'
```

In an existing application, route all requests below a path to the handler and set `basePath`.

## Security

**The API exposes every event in the store.** The handler has no protection by default, because it can't know how it is reached. Set a `token` or put it behind the authentication of your application, and use TLS, unless it only listens on the loopback interface.

| Option | Default | |
|---|---|---|
| `basePath` | | Path under which the API is mounted, for example `/dcb` |
| `storeName` | `dcb-eventstore` | Name that is displayed to clients |
| `token` | none | Bearer token that clients have to send |
| `allowedOrigins` | none | Origins of web pages that may use the API (CORS), for example `https://tool.example` |
| `allowedHosts` | all | Host names that are answered. Set this for servers on the loopback interface, to prevent DNS rebinding |

Failures of the event store are answered with `503` without a reason. Pass a PSR-3 `logger` to find out more.

## What is supported

| Capability | |
|---|---|
| Reading, also backwards | ✓ |
| Appending | Only with an `EventAppender`, see below |
| Subscriptions | – |

- **Appending** is off by default. The API has to return the position of the last appended event, but `EventStore::append()` returns nothing, and reading the position afterwards is wrong if someone else writes in between. If you can determine it reliably, implement `EventAppender` and pass it to the handler.
- **Event ids and content types** can't be stored, so an append with an `id`, or with a `contentType` other than the default, is rejected.
- **Metadata** values that aren't strings are returned as JSON, because the API only knows strings.
- **Event types and tags** have to comply with the rules of `dcb-eventstore`. A query for others matches nothing.
- **Order:** the API demands that no event appears behind one that was read already. `dcb-eventstore-doctrine` guarantees this from version 7.0. The handler can't make up for an event store that doesn't.

### Known limitations of dcb-eventstore-doctrine

The [conformance tests](https://github.com/dcb-events/dcb-http-api/tree/main/conformance) found these with version 7.0.1:

- MySQL/MariaDB compare event types case-insensitively, in queries and append conditions. `foo` matches `Foo`, too.
- MariaDB replaces bytes in event data that aren't valid UTF-8 with `?`. MySQL and PostgreSQL reject such data.
- PostgreSQL cuts event data at the first NUL byte.

## Tests

`composer test` runs static analysis, code style check and unit tests. The conformance tests need Node.js 22 and a checkout of [dcb-http-api](https://github.com/dcb-events/dcb-http-api). They write to the table `events` of the database:

```shell
(cd ../dcb-http-api/conformance && npm ci)
tests/Conformance/run.sh ../dcb-http-api
DCB_TEST_DATABASE=mariadb DCB_TEST_DSN='pdo-mysql://…' tests/Conformance/run.sh ../dcb-http-api
```

## License

See [LICENSE](./LICENSE)

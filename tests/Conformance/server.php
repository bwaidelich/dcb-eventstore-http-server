<?php

/**
 * Serves a Doctrine event store for the conformance tests, see run.sh
 */

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use Laminas\HttpHandlerRunner\Emitter\SapiEmitter;
use Psr\Log\AbstractLogger;
use Wwwision\DCBEventStoreDoctrine\DoctrineEventStore;
use Wwwision\DCBEventStoreHttpServer\HttpApiOptions;
use Wwwision\DCBEventStoreHttpServer\HttpApiRequestHandler;

require __DIR__ . '/../../vendor/autoload.php';

$connection = DriverManager::getConnection((new DsnParser())->parse((string) getenv('DCB_TEST_DSN')));
$eventStore = DoctrineEventStore::create($connection, eventTableName: 'events');
if (PHP_SAPI === 'cli') {
    $eventStore->setup();
    exit;
}

$factory = new HttpFactory();
$handler = new HttpApiRequestHandler(
    $eventStore,
    $factory,
    $factory,
    HttpApiOptions::create(
        allowAppend: true,
        token: 'secret',
        allowedHosts: ['127.0.0.1'],
        binaryData: (getenv('DCB_TEST_DATABASE') ?: 'sqlite') === 'sqlite',
    ),
    logger: new class extends AbstractLogger {
        public function log($level, string|Stringable $message, array $context = []): void
        {
            $reason = $context['reason'] ?? '';
            error_log("$message " . (is_string($reason) ? $reason : ''));
        }
    },
);
(new SapiEmitter())->emit($handler->handle(ServerRequest::fromGlobals()));

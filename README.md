# sediment/monolog

A Monolog 3 handler that ships logs to a [sediment](../../README.md) log server over HTTPS.

```php
use Monolog\Logger;
use Monolog\Processor\UidProcessor;
use Sediment\Monolog\SedimentHandler;

$log = new Logger('shop', [
    new SedimentHandler('https://logs.example.com', getenv('SEDIMENT_TOKEN'), spool: '/var/tmp/sediment-spool'),
], [new UidProcessor()]);

$log->error('payment declined', ['user' => 42, 'code' => 'card_declined']);
```

A log call appends to an array. Records go to `/api/ingest` as one gzipped NDJSON request when
1000 are waiting, at 1 MiB, once the oldest is a second old, at the end of the PHP request
(`close()`), and when a worker resets its logger between jobs (`reset()`).

- **Once, however often it is sent.** Each request carries a producer name and a batch number. A
  failed request is retried with the same number, and the server stores a batch once.
- **Nothing lost while sediment is away.** With `spool`, a batch that cannot be sent is written to
  that folder and sent first next time, with its own number. Every process sharing the folder
  then waits `downSeconds` before trying again, so requests don't pile up on a dead server.
- **Cheap under PHP-FPM.** The last batch goes after the response, through
  `fastcgi_finish_request()` (Symfony and Laravel call it). On PHP 8.5+ the connection and its TLS
  session outlive the request, so the next request sends without a handshake.
- **Secrets masked.** Passwords, tokens, cookies, `Authorization` and API keys in context and extra
  become `[redacted]` by key name before anything leaves the process. The server's redaction
  rules apply on top.
- **Never in the way.** The handler never throws into the application. Trouble goes to PHP's
  error log, once per kind and process.

The records are Monolog's `JsonFormatter` output: sediment reads `datetime`, `level_name`,
`channel`, and `context` and `extra` as attributes. The UidProcessor's `uid` (or a `trace` or
`request_id` in context) becomes the trace, which groups a request's events in sediment's UI.

## Options

All of them are named constructor arguments, so Laravel's `handler_with` and Symfony's service
`arguments` can set any of them.

| Option | Default | What |
|---|---|---|
| `url` | | The sediment server, `https://logs.example.com` |
| `token` | | An ingest token (`sed_...`); it decides the service |
| `level` | `Debug` | The least level sent |
| `producer` | host name + `-php` | Names this sender for deduplication; keep it stable |
| `maxRecords` | 1000 | Send when this many records are waiting |
| `maxBytes` | 1 MiB | Send when the waiting records reach this size |
| `flushSeconds` | 1.0 | Send when the oldest waiting record is this old, checked as records come |
| `timeout` / `connectTimeout` | 3.0 / 1.0 | Seconds per request / for connecting |
| `attempts` | 3 | Tries per batch (with backoff and jitter) before it is spooled |
| `spool` | none | A folder for unsent batches; without one they are dropped |
| `spoolBytes` | 16 MiB | The most the spool holds; the oldest batches go first |
| `downSeconds` | 5.0 | After a failure, how long to spool without trying |
| `maxRecordBytes` | 1 MiB | A bigger record is dropped here (the server would refuse it) |
| `mask` | true | Mask secret-looking keys |

`stats()` answers how many batches were sent and spooled and how many records were dropped.

## Laravel

```php
// config/logging.php
'sediment' => [
    'driver' => 'monolog',
    'handler' => Sediment\Monolog\SedimentHandler::class,
    'handler_with' => [
        'url' => env('SEDIMENT_URL'),
        'token' => env('SEDIMENT_TOKEN'),
        'spool' => storage_path('sediment-spool'),
    ],
    'processors' => [Monolog\Processor\UidProcessor::class],
    'level' => env('LOG_LEVEL', 'debug'),
],
```

Laravel sets a line formatter on every handler; this one ignores formatters that are not a
`JsonFormatter`.

## Symfony

```yaml
# config/services.yaml
services:
    Sediment\Monolog\SedimentHandler:
        arguments:
            $url: '%env(SEDIMENT_URL)%'
            $token: '%env(SEDIMENT_TOKEN)%'
            $spool: '%kernel.project_dir%/var/sediment-spool'

# config/packages/monolog.yaml
monolog:
    handlers:
        sediment:
            type: service
            id: Sediment\Monolog\SedimentHandler
```

Messenger workers reset the logger between messages, which sends what is waiting.

## Tests

```sh
composer install
php tests/run.php
```

The tests run the handler against a stub server (`tests/stub.php` under `php -S`).
`scripts/monolog-check.sh` in the sediment repository runs it against a real server.

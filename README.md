# sediment/monolog

Monolog 2 and 3 for a [sediment](../../README.md) log server: a handler that ships records over
HTTPS, a formatter that writes them as sediment events, and two processors that put the request
id and the things being worked on (an order, a campaign, a user) on every record.

```php
use Monolog\Logger;
use Sediment\Monolog\RequestProcessor;
use Sediment\Monolog\ScopeProcessor;
use Sediment\Monolog\SedimentHandler;

$log = new Logger('shop', [
    new SedimentHandler('https://logs.example.com', getenv('SEDIMENT_TOKEN'),
        spool: '/var/tmp/sediment-spool', filter: 'heavy', resource: ['env' => 'prod']),
], [new RequestProcessor(), new ScopeProcessor()]);

$log->error('payment declined', ['user' => 42, 'code' => 'card_declined']);
```

A log call appends to an array. Records go to `/api/ingest` as one gzipped batch when 1000 are
waiting, at 1 MiB, once the oldest is a second old, at the end of the PHP request (`close()`), and
when a worker resets its logger between jobs (`reset()`).

- **Sediment events, made here.** Sediment's server knows no logger: `SedimentFormatter` turns a
  record into an event. The message and level as they are, the time with microseconds, the
  channel, context and extra as attributes (the context wins), an exception as
  `exception.class`, `exception.message`, `exception.code`, `exception.file`, `exception.line`,
  `exception.trace` and `exception.previous`, and the first `trace`, `trace_id`, `request_id`,
  `req` (or the UidProcessor's `uid`) as the trace.
- **Where it came from.** Every batch carries a resource: the host name, the process id, the
  SAPI, and whatever `resource` adds (`env`, `version`, `app`). The server gives it to each
  event, so it costs a few bytes per batch, not per record.
- **Once, however often it is sent.** Each batch carries a producer name and a batch number. A
  failed request is retried with the same number, and the server stores a batch once.
- **Nothing lost while sediment is away.** With `spool`, a batch that cannot be sent is written to
  that folder (with its resource) and sent first next time, as it was. Every process sharing the
  folder then waits `downSeconds` before trying again, so requests don't pile up on a dead server.
- **Secrets filtered.** `filter: 'quick'` (the default) masks the values of secret-looking keys
  (password, token, secret, authorization, cookie, api key, in nested arrays and camelCase too).
  `'heavy'` also searches the message and every text value for secrets written into the text:
  `access_token=...` in URLs, `Bearer ...`, secret pairs in JSON, `print_r` dumps, `user:pass@`,
  JWTs, private keys, known token shapes. `'off'` sends everything. The server's own filter and
  rules apply on top.
- **Cheap under PHP-FPM.** The last batch goes after the response, through
  `fastcgi_finish_request()` (Symfony and Laravel call it). On PHP 8.5+ the connection and its TLS
  session outlive the request, so the next request sends without a handshake.
- **Never in the way.** The handler never throws into the application. Trouble goes to PHP's
  error log, once per kind and process.

## Request ids

`RequestProcessor` puts `RequestId::current()` on every record as its trace, so sediment shows a
request's logs together. The id is the request's `X-Request-Id` header when it has a usable one
(nginx can set it: `fastcgi_param HTTP_X_REQUEST_ID $request_id;`), else a new one, and it goes
back to the client as the `X-Request-Id` response header: whoever saw a failure can look its logs
up. In a web request the processor also adds `http.method`, `http.path` (without the query string)
and `http.ip`; in the CLI `cli.command`.

Call `RequestId::begin($id)` where a request or job starts, before any output, so the response
header can still be sent. A long-running worker calls it (or `RequestId::reset()`) for every job.

## Scopes: everything about one order, campaign or user

`ScopeProcessor` adds the attributes in `Scope` to every record, so a request about campaign 58397
logs `campaign=58397` everywhere without each log call passing it, and sediment finds all of it
with one filter (its Bloom filters keep that cheap over months).

```php
Scope::set('user', $user->id);                                   // the rest of the request
Scope::run(['campaign' => $campaign->id, 'order' => $campaign->orderId],
    fn () => $publisher->publish($campaign));                    // just this call
Scope::clear();                                                  // between jobs in a worker
```

Use the same names everywhere (`user`, `order`, `campaign`), since they are what you filter by.

## The TCP intake

For apps that cannot add a handler that makes requests, Monolog's stock `LogEntriesHandler` sends
one line per record over a TCP connection it keeps open, to sediment's line intake (behind TLS on
port 443). `SedimentFormatter` makes those lines sediment events; there is no batch on this path,
so the resource goes into every event:

```php
$tcp = new LogEntriesHandler(getenv('SEDIMENT_TOKEN'), useSSL: true, host: 'intake.logs.example.com',
    persistent: true, connectionTimeout: 1.0, writingTimeout: 1.0);
$tcp->setFormatter(new SedimentFormatter('quick', ['instance' => gethostname(), 'env' => 'prod']));
$log = new Logger('shop', [new WhatFailureGroupHandler([$tcp])], [new RequestProcessor()]);
```

Nothing is acknowledged on this path: what is in flight when the server crashes is lost.

## Options

All of them are named constructor arguments, so Laravel's `handler_with` and Symfony's service
`arguments` can set any of them.

| Option | Default | What |
|---|---|---|
| `url` | | The sediment server, `https://logs.example.com` |
| `token` | | An ingest token (`sed_...`); it decides the service |
| `level` | debug | The least level sent |
| `producer` | host name + `-php` | Names this sender for deduplication; keep it stable |
| `filter` | `quick` | `off`, `quick` or `heavy` |
| `resource` | `[]` | What every event shares; host, pid and SAPI are added |
| `maxRecords` | 1000 | Send when this many records are waiting |
| `maxBytes` | 1 MiB | Send when the waiting records reach this size |
| `flushSeconds` | 1.0 | Send when the oldest waiting record is this old, checked as records come |
| `timeout` / `connectTimeout` | 3.0 / 1.0 | Seconds per request / for connecting |
| `attempts` | 3 | Tries per batch (with backoff and jitter) before it is spooled |
| `spool` | none | A folder for unsent batches; without one they are dropped |
| `spoolBytes` | 16 MiB | The most the spool holds; the oldest batches go first |
| `downSeconds` | 5.0 | After a failure, how long to spool without trying |
| `maxRecordBytes` | 1 MiB | A bigger record is dropped here (the server would refuse it) |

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
        'resource' => ['env' => env('APP_ENV')],
    ],
    'processors' => [Sediment\Monolog\RequestProcessor::class, Sediment\Monolog\ScopeProcessor::class],
    'level' => env('LOG_LEVEL', 'debug'),
],
```

Laravel sets a line formatter on every handler; this one ignores formatters that are not a
`SedimentFormatter`.

## Symfony

```yaml
# config/services.yaml
services:
    Sediment\Monolog\SedimentHandler:
        arguments:
            $url: '%env(SEDIMENT_URL)%'
            $token: '%env(SEDIMENT_TOKEN)%'
            $spool: '%kernel.project_dir%/var/sediment-spool'
    Sediment\Monolog\RequestProcessor:
        tags: [monolog.processor]
    Sediment\Monolog\ScopeProcessor:
        tags: [monolog.processor]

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
php tests/run.php                   # Monolog 3
../../scripts/monolog2-check.sh     # the same tests on Monolog 2.11
```

The tests run the handler against a stub server (`tests/stub.php` under `php -S`).
`scripts/monolog-check.sh` in the sediment repository runs it against a real server.

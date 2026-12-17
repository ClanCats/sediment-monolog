# sediment/monolog

Monolog 2 and 3 for the [sediment](https://github.com/ClanCats/sediment) log server. A handler that batches records and ships them over HTTPS, retries without doubling and spools to disk while sediment is away, plus processors that put a request id and the order, user or campaign you are working on onto every record.

PHP 8.1 or newer, with the `curl` and `zlib` extensions.

## Installing

The package is not on Packagist yet. Until it is, you may install it from a checkout of sediment with a Composer path repository:

```json
{
    "repositories": [{"type": "path", "url": "../sediment/client/php"}],
    "require": {"sediment/monolog": "*@dev"}
}
```

## Usage

```php
use Monolog\Logger;
use Sediment\Monolog\RequestProcessor;
use Sediment\Monolog\ScopeProcessor;
use Sediment\Monolog\SedimentHandler;

$log = new Logger('shop', [
    new SedimentHandler(
        'https://logs.example.com',
        getenv('SEDIMENT_TOKEN'),
        spool: '/var/tmp/sediment-spool',
        resource: ['env' => 'prod'],
    ),
], [new RequestProcessor(), new ScopeProcessor()]);

$log->error('payment declined', ['order' => 58397, 'code' => 'card_declined']);
```

A log call only appends to an array. Records go out as one gzipped batch at the end of the request (after the response, under PHP-FPM), or sooner when 1000 are waiting, they reach 1 MiB, or the oldest is a second old. The handler never throws into your application.

### Laravel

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
    'processors' => [Sediment\Monolog\RequestProcessor::class, Sediment\Monolog\ScopeProcessor::class],
],
```

### Symfony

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

## Documentation

Request ids, scopes, secret filtering, the TCP intake with Monolog's `LogEntriesHandler`, and every option are in [PHP and Monolog](https://clancats.github.io/sediment/guide/php) (also in the repository as [`docs/guide/php.md`](../../docs/guide/php.md)).

## Tests

```bash
composer install
php tests/run.php                   # Monolog 3
../../scripts/monolog2-check.sh     # the same tests on Monolog 2
```

The tests run the handler against a stub server (`tests/stub.php` under `php -S`). `scripts/monolog-check.sh` in the sediment repository runs it against a real server.

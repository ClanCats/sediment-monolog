<?php

declare(strict_types=1);

// The handler against a stub server: batching, retries with the same batch number, refused
// batches, the spool and its resend, sediment events with their resource, filtering, the request
// id and scope processors, and never throwing. `php tests/run.php`; with SEDIMENT_AUTOLOAD set to
// another autoloader (scripts/monolog2-check.sh) the same tests run against Monolog 2.

require getenv('SEDIMENT_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';

use Monolog\Formatter\LineFormatter;
use Monolog\Logger;
use Sediment\Monolog\Filter;
use Sediment\Monolog\RequestId;
use Sediment\Monolog\RequestProcessor;
use Sediment\Monolog\Scope;
use Sediment\Monolog\ScopeProcessor;
use Sediment\Monolog\SedimentFormatter;
use Sediment\Monolog\SedimentHandler;

$failures = 0;
$current = '';

function check(bool $ok, string $what): void
{
    global $failures, $current;
    if (!$ok) {
        $failures++;
        fwrite(STDERR, "  FAIL {$current}: {$what}\n");
    }
}

final class Stub
{
    public string $dir;
    public string $url;
    private $proc;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/sediment-stub-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $this->url = "http://127.0.0.1:{$port}";
        $this->proc = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/stub.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['STUB_DIR' => $this->dir] + getenv(),
        );
        for ($i = 0; $i < 100; $i++) {
            if (@fsockopen('127.0.0.1', $port)) {
                return;
            }
            usleep(20000);
        }
        throw new RuntimeException('the stub server did not start');
    }

    public function answer(string $statuses): void
    {
        file_put_contents("{$this->dir}/mode", $statuses);
        foreach (glob("{$this->dir}/req-*.json") ?: [] as $f) {
            unlink($f);
        }
    }

    /** @return list<array{path: string, status: int, headers: array<string, string>, body: string}> */
    public function requests(): array
    {
        $files = glob("{$this->dir}/req-*.json") ?: [];
        sort($files);
        return array_map(fn ($f) => json_decode(file_get_contents($f), true), $files);
    }

    public function stop(): void
    {
        proc_terminate($this->proc);
        proc_close($this->proc);
    }
}

function handler(Stub $stub, array $options = []): SedimentHandler
{
    return new SedimentHandler(...['url' => $stub->url, 'token' => 'sed_test_token', 'producer' => 'test-1'] + $options);
}

/** @return array<string, mixed> the batch a request body holds */
function batch(string $body): array
{
    return json_decode($body, true);
}

/** @return list<array<string, mixed>> */
function records(string $body): array
{
    return batch($body)['events'];
}

function spooled(string $dir): array
{
    $files = glob("{$dir}/*.json.gz") ?: [];
    sort($files);
    return $files;
}

$stub = new Stub();
$spool = sys_get_temp_dir() . '/sediment-spool-' . bin2hex(random_bytes(4));

$tests = [
    'batches_by_count_and_on_close' => function () use ($stub) {
        $stub->answer('200');
        $h = handler($stub, ['maxRecords' => 3]);
        $log = new Logger('shop', [$h]);
        for ($i = 0; $i < 7; $i++) {
            $log->info("line {$i}", ['n' => $i]);
        }
        check(count($stub->requests()) === 2, 'two full batches sent on the way');
        $h->close();
        $reqs = $stub->requests();
        check(count($reqs) === 3, 'the last record on close');
        $r = $reqs[0];
        check($r['path'] === '/v1/ingest', 'posted to /v1/ingest');
        check($r['headers']['authorization'] === 'Bearer sed_test_token', 'bearer token');
        check($r['headers']['content-encoding'] === 'gzip', 'gzipped');
        check($r['headers']['content-type'] === 'application/json', 'a JSON batch');
        $b = batch($r['body']);
        check($b['producer'] === 'test-1', 'producer');
        check($b['batch'] > 0, 'a batch number');
        check($b['batch'] !== batch($reqs[1]['body'])['batch'], 'a new number per batch');
        check($b['resource']['instance'] === gethostname() && $b['resource']['pid'] === getmypid() && $b['resource']['php.sapi'] === PHP_SAPI, 'the resource names host, pid and SAPI');
        $first = $b['events'];
        check(count($first) === 3 && $first[0]['msg'] === 'line 0', 'three records, in order');
        check($first[0]['level'] === 'info' && $first[0]['attrs']['channel'] === 'shop' && $first[0]['attrs']['n'] === 0, 'sediment event shape');
        check(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}[+-]\d\d:\d\d$/', $first[0]['t']) === 1, 'RFC 3339 time with microseconds');
        check(count(records($reqs[2]['body'])) === 1, 'one record left for close');
        check($h->stats()['sent'] === 3, 'three sent');
    },
    'a_retry_keeps_its_batch_number' => function () use ($stub) {
        $stub->answer('503,500,200');
        $h = handler($stub);
        (new Logger('a', [$h]))->error('boom');
        $h->close();
        $reqs = $stub->requests();
        check(count($reqs) === 3, 'three tries');
        check(count(array_unique(array_map(fn ($r) => batch($r['body'])['batch'], $reqs))) === 1, 'one batch number for all tries');
        check($h->stats() === ['sent' => 1, 'dropped' => 0, 'spooled' => 0], 'sent once');
    },
    'a_refused_batch_is_dropped_not_retried' => function () use ($stub, $spool) {
        $stub->answer('400');
        $h = handler($stub, ['spool' => $spool]);
        (new Logger('a', [$h]))->info('bad');
        $h->close();
        check(count($stub->requests()) === 1, 'one try');
        check(spooled($spool) === [], 'nothing spooled');
        check($h->stats()['dropped'] === 1, 'counted as dropped');
    },
    'unsent_batches_are_spooled_and_resent_with_their_number' => function () use ($stub, $spool) {
        $stub->answer('503');
        $h = handler($stub, ['spool' => $spool, 'attempts' => 2]);
        (new Logger('a', [$h]))->warning('kept for later');
        $h->close();
        $files = spooled($spool);
        check(count($files) === 1, 'one batch in the spool');
        $number = batch($stub->requests()[0]['body'])['batch'] ?? 0;
        check(file_exists("{$spool}/.down"), 'the spool remembers the server is down');

        // while it is down, new batches go straight to the spool
        $stub->answer('200');
        $h2 = handler($stub, ['spool' => $spool]);
        (new Logger('a', [$h2]))->info('while down');
        $h2->close();
        check(count($stub->requests()) === 0, 'nothing sent while down');
        check(count(spooled($spool)) === 2, 'spooled instead');

        unlink("{$spool}/.down");
        $h3 = handler($stub, ['spool' => $spool]);
        (new Logger('a', [$h3]))->info('back');
        $h3->close();
        $reqs = $stub->requests();
        check(count($reqs) === 3, 'both spooled batches, then the new one');
        check((batch($reqs[0]['body'])['batch'] ?? 0) === $number, 'the oldest first, with its own number');
        check(records($reqs[0]['body'])[0]['msg'] === 'kept for later', 'its records');
        check(records($reqs[2]['body'])[0]['msg'] === 'back', 'then the new one');
        check(spooled($spool) === [], 'the spool is empty');
    },
    'the_spool_drops_its_oldest_when_full' => function () use ($stub, $spool) {
        $stub->answer('500');
        foreach (spooled($spool) as $f) {
            unlink($f);
        }
        @unlink("{$spool}/.down");
        for ($i = 0; $i < 3; $i++) {
            $h = handler($stub, ['spool' => $spool, 'attempts' => 1, 'downSeconds' => 0.0, 'spoolBytes' => 450]);
            (new Logger('a', [$h]))->info(str_repeat("batch {$i} ", 20));
            $h->close();
        }
        $files = spooled($spool);
        check(count($files) < 3 && count($files) >= 1, 'the oldest went');
        $left = records(gzdecode(file_get_contents(end($files))));
        check(str_starts_with($left[0]['msg'], 'batch 2'), 'the newest stays');
    },
    'quota_and_token_answers_are_spooled_without_retrying' => function () use ($stub, $spool) {
        foreach ([429, 401, 403] as $status) {
            foreach (spooled($spool) as $f) {
                unlink($f);
            }
            @unlink("{$spool}/.down");
            $stub->answer((string) $status);
            $h = handler($stub, ['spool' => $spool, 'attempts' => 4]);
            (new Logger('a', [$h]))->info("answered {$status}");
            $h->close();
            check(count($stub->requests()) === 1, "{$status}: one try, no retries");
            check(count(spooled($spool)) === 1, "{$status}: spooled for later");
            check($h->stats()['dropped'] === 0, "{$status}: nothing dropped");
        }
        foreach (spooled($spool) as $f) {
            unlink($f);
        }
        @unlink("{$spool}/.down");
    },
    'a_body_the_server_will_never_take_is_dropped' => function () use ($stub, $spool) {
        foreach ([413, 415, 422] as $status) {
            $stub->answer((string) $status);
            $h = handler($stub, ['spool' => $spool, 'attempts' => 4]);
            (new Logger('a', [$h]))->info("answered {$status}");
            $h->close();
            check(count($stub->requests()) === 1, "{$status}: one try");
            check(spooled($spool) === [], "{$status}: not spooled");
            check($h->stats()['dropped'] === 1, "{$status}: dropped");
        }
    },
    'a_record_over_the_limit_is_dropped_alone' => function () use ($stub) {
        $stub->answer('200');
        $h = handler($stub, ['maxRecordBytes' => 300]);
        $log = new Logger('a', [$h]);
        $log->info(str_repeat('x', 1000));
        $log->info('small');
        $h->close();
        $reqs = $stub->requests();
        check(count($reqs) === 1 && count(records($reqs[0]['body'])) === 1, 'only the small one sent');
        check($h->stats()['dropped'] === 1, 'the big one counted');
    },
    'a_web_request_names_its_method_path_and_address' => function () use ($stub) {
        $stub->answer('200');
        $saved = $_SERVER;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/v1/jobs/58397?access_token=abc';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $_SERVER['HTTP_X_REQUEST_ID'] = 'req-from-proxy';
        RequestId::reset();
        $h = handler($stub);
        $log = new Logger('a', [$h]);
        $log->pushProcessor(new RequestProcessor());
        $log->info('handled');
        $h->close();
        $_SERVER = $saved;
        RequestId::reset();
        $e = records($stub->requests()[0]['body'])[0];
        check($e['trace'] === 'req-from-proxy', 'the proxy\'s request id is the trace');
        check($e['attrs']['http.method'] === 'POST' && $e['attrs']['http.ip'] === '203.0.113.9', 'method and address');
        check($e['attrs']['http.path'] === '/v1/jobs/58397', 'the path without its query string');
    },
    'other_trace_keys_and_values_json_cannot_hold' => function () use ($stub) {
        $stub->answer('200');
        $h = handler($stub);
        $log = new Logger('a', [$h]);
        $deep = ['v' => 'bottom'];
        for ($i = 0; $i < 12; $i++) {
            $deep = ['d' => $deep];
        }
        $log->info('values', [
            'request_id' => 'r-9',
            'when' => new DateTimeImmutable('2026-12-17T10:00:00.5+01:00'),
            'nan' => NAN,
            'inf' => -INF,
            'many' => range(1, 600),
            'deep' => $deep,
            'thing' => new ArrayObject([1]),
        ]);
        $h->close();
        $e = records($stub->requests()[0]['body'])[0];
        check($e['trace'] === 'r-9', 'request_id is the trace');
        check($e['attrs']['when'] === '2026-12-17T10:00:00.500000+01:00', 'a date as RFC 3339 text');
        check($e['attrs']['nan'] === 'NAN' && $e['attrs']['inf'] === '-INF', 'NaN and infinity as text');
        check(count($e['attrs']['many']) === 501 && str_contains($e['attrs']['many']['...'], 'cut'), 'arrays cut at 500 items');
        check(str_contains(json_encode($e['attrs']['deep']), '[too deep]'), 'deep values cut');
        check($e['attrs']['thing'] === '[object ArrayObject]', 'other objects by class');
    },
    'nothing_throws_when_the_server_is_gone' => function () {
        $h = new SedimentHandler('http://127.0.0.1:9', 'sed_x_y', attempts: 2, connectTimeout: 0.2);
        $log = new Logger('a', [$h]);
        $log->error('nobody listens');
        $h->close();
        check($h->stats()['dropped'] === 1, 'dropped without a spool');
    },
    'secrets_are_masked_and_other_formatters_ignored' => function () use ($stub) {
        $stub->answer('200');
        $h = handler($stub);
        $h->setFormatter(new LineFormatter());
        (new Logger('a', [$h]))->info('login', ['user' => 'ada', 'password' => 'hunter2', 'headers' => ['Authorization' => 'Bearer x', 'X-Api-Key' => 'k']]);
        $h->close();
        $r = records($stub->requests()[0]['body'])[0];
        check($r['attrs']['user'] === 'ada', 'plain keys stay');
        check($r['attrs']['password'] === '[redacted]', 'password masked');
        check($r['attrs']['headers']['Authorization'] === '[redacted]' && $r['attrs']['headers']['X-Api-Key'] === '[redacted]', 'nested secrets masked');
    },
    'a_heavy_filter_masks_secrets_in_the_text' => function () use ($stub) {
        $stub->answer('200');
        $h = handler($stub, ['filter' => 'heavy']);
        (new Logger('a', [$h]))->error('GET /v1/x?access_token=abcdef123456&y=1 failed', ['body' => '{"password":"hunter2","user":"ada"}']);
        $h->close();
        $r = records($stub->requests()[0]['body'])[0];
        check($r['msg'] === 'GET /v1/x?access_token=[redacted]&y=1 failed', 'the token in the URL');
        check($r['attrs']['body'] === '{"password":"[redacted]","user":"ada"}', 'a secret pair in a JSON string');
        $f = new Filter('heavy');
        check($f->text('Authorization: Bearer abcDEF123456ghi') === 'Authorization: Bearer [redacted]', 'bearer');
        check($f->text('dsn mysql://pjas:hunter2@db-01/pjas') === 'dsn mysql://pjas:[redacted]@db-01/pjas', 'url credentials');
        check($f->text('[apiToken:protected] => s3cr3tvalue99 [took:protected] => 2658') === '[apiToken:protected] => [redacted] [took:protected] => 2658', 'print_r');
        check($f->text('Pipeline execution failed: fetching adform orders. ID: 4379936') === 'Pipeline execution failed: fetching adform orders. ID: 4379936', 'ordinary text stays');
        check((new Filter('quick'))->secret('accessToken') && !(new Filter('quick'))->secret('campaign'), 'camelCase keys');
        check((new Filter('off'))->value('password', 'x') === 'x', 'off masks nothing');
        check((new Filter(' HEAVY '))->level === 'heavy' && (new Filter('none'))->level === 'off', 'level names as the Echo filter reads them');
    },
    // the cases the Echo filter runs too (client/filter/tests/cases.json), so both mask alike;
    // a copy of this package without the sediment repository around it has none
    'the_shared_filter_cases_mask_as_the_echo_filter_does' => function () {
        $file = __DIR__ . '/../../filter/tests/cases.json';
        if (!is_file($file)) {
            return;
        }
        $cases = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)['cases'];
        check(count($cases) > 40, 'the cases were read');
        foreach ($cases as $c) {
            $got = (new Filter($c['level'], $c['extra'] ?? []))->text($c['in']);
            check($got === $c['out'], "{$c['level']}: {$c['in']}\n       want: {$c['out']}\n        got: {$got}");
        }
    },
    'an_exception_becomes_attributes' => function () use ($stub) {
        $stub->answer('200');
        $h = handler($stub);
        $inner = new LogicException('empty response', 7);
        (new Logger('a', [$h]))->error('publish failed', ['exception' => new RuntimeException('pipeline failed', 3, $inner)]);
        $h->close();
        $a = records($stub->requests()[0]['body'])[0]['attrs'];
        check($a['exception.class'] === 'RuntimeException' && $a['exception.message'] === 'pipeline failed' && $a['exception.code'] === 3, 'class, message, code');
        check($a['exception.file'] === __FILE__ && is_int($a['exception.line']) && str_contains($a['exception.trace'], '#0'), 'file, line, trace');
        check(str_starts_with($a['exception.previous'][0], 'LogicException: empty response at '), 'the previous one');
    },
    'the_request_id_is_the_trace_and_scope_adds_attributes' => function () use ($stub) {
        $stub->answer('200');
        RequestId::reset();
        $id = RequestId::begin('req-from-nginx-1');
        check($id === 'req-from-nginx-1', 'a usable incoming id is kept');
        check(RequestId::begin('bad id with spaces') !== 'bad id with spaces', 'an unusable one is replaced');
        RequestId::begin('req-2');
        $h = handler($stub);
        $log = new Logger('a', [$h], [new RequestProcessor(), new ScopeProcessor()]);
        Scope::set('user', 61);
        Scope::run(['campaign' => 58397], fn () => $log->info('publishing', ['order' => 85492]));
        $log->info('after', ['user' => 7]);
        $h->close();
        $rs = records($stub->requests()[0]['body']);
        check($rs[0]['trace'] === 'req-2' && $rs[1]['trace'] === 'req-2', 'the request id is the trace');
        check($rs[0]['attrs']['campaign'] === 58397 && $rs[0]['attrs']['user'] === 61 && $rs[0]['attrs']['order'] === 85492, 'scope and context together');
        check(!isset($rs[1]['attrs']['campaign']), 'the inner scope ended');
        check($rs[1]['attrs']['user'] === 7, "the record's own context wins");
        check(str_starts_with($rs[0]['attrs']['cli.command'], 'run.php'), 'where it ran');
        Scope::clear();
    },
    'the_formatter_alone_writes_lines_for_the_tcp_intake' => function () {
        $f = new SedimentFormatter('quick', ['instance' => 'web-1', 'env' => 'prod']);
        $h = new Monolog\Handler\TestHandler();
        $h->setFormatter($f);
        (new Logger('shop', [$h]))->warning('slow', ['ms' => 812, 'token' => 'abc']);
        $line = $h->getRecords()[0]['formatted'];
        check(str_ends_with($line, "\n"), 'one line');
        $e = json_decode($line, true);
        check($e['instance'] === 'web-1' && $e['attrs']['env'] === 'prod' && $e['level'] === 'warning', 'resource and level');
        check($e['attrs']['token'] === '[redacted]' && $e['attrs']['ms'] === 812, 'filtered');
    },
    'an_old_record_flushes_on_the_next_one' => function () use ($stub) {
        $stub->answer('200');
        $h = handler($stub, ['flushSeconds' => 0.1]);
        $log = new Logger('a', [$h]);
        $log->info('first');
        check(count($stub->requests()) === 0, 'not yet');
        usleep(150000);
        $log->info('second');
        check(count($stub->requests()) === 1, 'both went once the first was old');
        $h->reset();
        check(count($stub->requests()) === 1, 'reset with nothing waiting sends nothing');
    },
];

foreach ($tests as $name => $test) {
    $current = $name;
    $before = $failures;
    $test();
    echo ($failures === $before ? 'ok   ' : 'FAIL ') . $name . "\n";
}
$stub->stop();
foreach ([$stub->dir, $spool] as $d) {
    foreach (array_merge(glob("{$d}/*") ?: [], glob("{$d}/.down") ?: []) as $f) {
        @unlink($f);
    }
    @rmdir($d);
}
echo $failures === 0 ? count($tests) . " tests passed\n" : "{$failures} checks failed\n";
exit($failures === 0 ? 0 : 1);

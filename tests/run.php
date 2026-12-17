<?php

declare(strict_types=1);

// The handler against a stub server: batching, retries with the same batch number, refused
// batches, the spool and its resend, masking, and never throwing. `php tests/run.php`.

require __DIR__ . '/../vendor/autoload.php';

use Monolog\Formatter\LineFormatter;
use Monolog\Logger;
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

/** @return list<array<string, mixed>> */
function records(string $ndjson): array
{
    return array_map(fn ($l) => json_decode($l, true), array_values(array_filter(explode("\n", $ndjson))));
}

function spooled(string $dir): array
{
    $files = glob("{$dir}/*.ndjson.gz") ?: [];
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
        check($r['path'] === '/api/ingest', 'posted to /api/ingest');
        check($r['headers']['authorization'] === 'Bearer sed_test_token', 'bearer token');
        check($r['headers']['content-encoding'] === 'gzip', 'gzipped');
        check($r['headers']['content-type'] === 'application/x-ndjson', 'ndjson');
        check($r['headers']['x-sediment-producer'] === 'test-1', 'producer');
        check((int) $r['headers']['x-sediment-batch'] > 0, 'a batch number');
        check($r['headers']['x-sediment-batch'] !== $reqs[1]['headers']['x-sediment-batch'], 'a new number per batch');
        $first = records($r['body']);
        check(count($first) === 3 && $first[0]['message'] === 'line 0', 'three records, in order');
        check($first[0]['level_name'] === 'INFO' && $first[0]['channel'] === 'shop' && $first[0]['context']['n'] === 0, 'JsonFormatter shape');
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
        check(count(array_unique(array_map(fn ($r) => $r['headers']['x-sediment-batch'], $reqs))) === 1, 'one batch number for all tries');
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
        $number = $stub->requests()[0]['headers']['x-sediment-batch'] ?? '';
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
        check(($reqs[0]['headers']['x-sediment-batch'] ?? '') === $number, 'the oldest first, with its own number');
        check(records($reqs[0]['body'])[0]['message'] === 'kept for later', 'its records');
        check(records($reqs[2]['body'])[0]['message'] === 'back', 'then the new one');
        check(spooled($spool) === [], 'the spool is empty');
    },
    'the_spool_drops_its_oldest_when_full' => function () use ($stub, $spool) {
        $stub->answer('500');
        foreach (spooled($spool) as $f) {
            unlink($f);
        }
        @unlink("{$spool}/.down");
        for ($i = 0; $i < 3; $i++) {
            $h = handler($stub, ['spool' => $spool, 'attempts' => 1, 'downSeconds' => 0.0, 'spoolBytes' => 200]);
            (new Logger('a', [$h]))->info(str_repeat("batch {$i} ", 20));
            $h->close();
        }
        $files = spooled($spool);
        check(count($files) < 3 && count($files) >= 1, 'the oldest went');
        $left = records(gzdecode(file_get_contents(end($files))));
        check(str_starts_with($left[0]['message'], 'batch 2'), 'the newest stays');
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
        check($r['context']['user'] === 'ada', 'plain keys stay');
        check($r['context']['password'] === '[redacted]', 'password masked');
        check($r['context']['headers']['Authorization'] === '[redacted]' && $r['context']['headers']['X-Api-Key'] === '[redacted]', 'nested secrets masked');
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

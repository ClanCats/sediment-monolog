<?php

declare(strict_types=1);

namespace Sediment\Monolog;

use CurlHandle;
use CurlSharePersistentHandle;
use Monolog\Formatter\FormatterInterface;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * What `SedimentHandler` does with formatted records, the same under Monolog 2 and 3.
 */
trait ShipsBatches
{
    private const SPOOL_SUFFIX = '.json.gz';

    private static ?CurlSharePersistentHandle $share = null;

    private string $endpoint;
    private string $producer;

    /** @var array<string, mixed> */
    private array $resource = [];
    private string $formatterFilter = 'quick';

    /** @var list<string> */
    private array $lines = [];
    private int $bytes = 0;
    private ?float $oldest = null;
    private ?CurlHandle $curl = null;
    private float $downUntil = 0.0;
    private bool $flushing = false;
    private bool $closed = false;

    /** @var array<string, true> */
    private static array $complained = [];

    /** @var array{sent: int, dropped: int, spooled: int} */
    private array $stats = ['sent' => 0, 'dropped' => 0, 'spooled' => 0];

    private string $token = '';
    private int $maxRecords = 1000;
    private int $maxBytes = 1048576;
    private float $flushSeconds = 1.0;
    private float $timeout = 3.0;
    private float $connectTimeout = 1.0;
    private int $attempts = 3;
    private ?string $spool = null;
    private int $spoolBytes = 16777216;
    private float $downSeconds = 5.0;
    private int $maxRecordBytes = 1048576;

    /**
     * The handler's set-up, shared by its Monolog 2 and Monolog 3 forms.
     *
     * @param array<string, mixed> $resource
     */
    private function setUp(string $url, ?string $producer, string $filter, array $resource): void
    {
        $this->endpoint = rtrim($url, '/') . '/api/ingest';
        $this->producer = $producer ?? ((gethostname() ?: 'unknown') . '-php');
        $this->resource = $resource + ['instance' => gethostname() ?: 'unknown', 'pid' => getmypid(), 'php.sapi' => PHP_SAPI];
        $this->formatterFilter = $filter;
        // flushes at the end of the request too when nothing closes the logger; this runs after
        // fastcgi_finish_request(), which Symfony and Laravel call, so nobody waits for it
        register_shutdown_function(function (): void {
            $this->close();
        });
    }

    /**
     * Takes one formatted event (a JSON line).
     */
    private function push(string $line): void
    {
        $line = rtrim($line, "\n");
        if ($line === '') {
            return;
        }
        if (strlen($line) > $this->maxRecordBytes) {
            $this->stats['dropped']++;
            $this->complain('too-big', sprintf('a record of %d bytes was dropped (the limit is %d)', strlen($line), $this->maxRecordBytes));
            return;
        }
        $this->closed = false;
        $this->oldest ??= microtime(true);
        $this->lines[] = $line;
        $this->bytes += strlen($line) + 1;
        if (
            count($this->lines) >= $this->maxRecords
            || $this->bytes >= $this->maxBytes
            || microtime(true) - $this->oldest >= $this->flushSeconds
        ) {
            $this->flush();
        }
    }

    /**
     * Sends what is waiting now: spooled batches first, then the records in memory.
     */
    public function flush(): void
    {
        if ($this->flushing) {
            return;
        }
        $this->flushing = true;
        try {
            $this->resend();
            if ($this->lines !== []) {
                $batch = random_int(1, PHP_INT_MAX);
                // the resource travels in the body, so a spooled batch keeps the one it was made with
                $body = '{"producer":' . json_encode($this->producer) . ',"batch":' . $batch
                    . ',"resource":' . json_encode($this->resource, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)
                    . ',"events":[' . implode(',', $this->lines) . ']}';
                $this->lines = [];
                $this->bytes = 0;
                $this->oldest = null;
                $packed = gzencode($body, 1);
                if ($packed === false) {
                    $this->stats['dropped']++;
                    $this->complain('gzip', 'a batch could not be compressed and was dropped');
                    return;
                }
                if ($this->down() || $this->deliver($packed, $batch) === Outcome::Failed) {
                    $this->keep($packed, $batch);
                }
            }
        } catch (\Throwable $e) {
            $this->complain('error', 'sending failed: ' . $e->getMessage());
        } finally {
            $this->flushing = false;
        }
    }

    public function close(): void
    {
        if (!$this->closed) {
            $this->closed = true;
            $this->flush();
        }
        parent::close();
    }

    public function reset(): void
    {
        $this->flush();
        parent::reset();
    }

    /**
     * Only sediment events go to sediment: a formatter that is not a SedimentFormatter (Laravel
     * sets a LineFormatter on every handler) is ignored.
     */
    public function setFormatter(FormatterInterface $formatter): static
    {
        if ($formatter instanceof SedimentFormatter) {
            return parent::setFormatter($formatter);
        }
        return $this;
    }

    /**
     * Batches sent, records dropped and batches spooled by this handler.
     *
     * @return array{sent: int, dropped: int, spooled: int}
     */
    public function stats(): array
    {
        return $this->stats;
    }

    protected function getDefaultFormatter(): FormatterInterface
    {
        return new SedimentFormatter($this->formatterFilter);
    }

    /**
     * Posts one gzipped batch, retrying with backoff and jitter on what a retry can fix.
     */
    private function deliver(string $packed, int $batch): Outcome
    {
        $wait = 0.1;
        for ($try = 1; $try <= $this->attempts; $try++) {
            $status = $this->post($packed, $batch);
            if ($status >= 200 && $status < 300) {
                $this->stats['sent']++;
                $this->downUntil = 0.0;
                return Outcome::Sent;
            }
            if ($status === 400 || $status === 413 || $status === 415) {
                // the server will never take this body: retrying or spooling it is pointless
                $this->stats['dropped']++;
                $this->complain("refused-{$status}", "the server refused a batch with HTTP {$status}; it was dropped");
                return Outcome::Dropped;
            }
            if ($status === 401 || $status === 403) {
                $this->complain("auth-{$status}", "the server refused the token with HTTP {$status}");
                break;
            }
            if ($try < $this->attempts) {
                usleep((int) (($wait / 2 + mt_rand() / mt_getrandmax() * $wait / 2) * 1e6));
                $wait *= 2;
            }
        }
        $this->downUntil = microtime(true) + $this->downSeconds;
        $this->markDown();
        return Outcome::Failed;
    }

    /**
     * One POST; the HTTP status, or 0 when there was no answer.
     */
    private function post(string $packed, int $batch): int
    {
        $ch = $this->curl ??= $this->open();
        curl_setopt_array($ch, [
            CURLOPT_URL => $this->endpoint,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $packed,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->token,
                'Content-Type: application/json',
                'Content-Encoding: gzip',
                // no "100 Continue" round trip before the body
                'Expect:',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) ($this->timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($this->connectTimeout * 1000),
        ]);
        curl_exec($ch);
        if (curl_errno($ch) !== 0) {
            $this->complain('curl', 'the server could not be reached: ' . curl_error($ch));
            return 0;
        }
        return (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    }

    private function open(): CurlHandle
    {
        $ch = curl_init();
        // PHP 8.5+: connections, TLS sessions and DNS answers outlive the request, so an FPM
        // worker sends its next batch without a new handshake
        if (function_exists('curl_share_init_persistent')) {
            try {
                self::$share ??= curl_share_init_persistent([CURL_LOCK_DATA_DNS, CURL_LOCK_DATA_CONNECT, CURL_LOCK_DATA_SSL_SESSION]);
                curl_setopt($ch, CURLOPT_SHARE, self::$share);
            } catch (\Throwable) {
                // an older libcurl: one connection per request it is
            }
        }
        return $ch;
    }

    /**
     * Whether a recent failure says not to try now; with a spool, other processes' failures count.
     */
    private function down(): bool
    {
        $now = microtime(true);
        if ($now < $this->downUntil) {
            return true;
        }
        if ($this->spool !== null) {
            $until = @file_get_contents($this->spool . '/.down');
            if ($until !== false && $now < (float) $until) {
                return true;
            }
        }
        return false;
    }

    private function markDown(): void
    {
        if ($this->spool !== null && $this->ensureSpool()) {
            @file_put_contents($this->spool . '/.down', (string) $this->downUntil, LOCK_EX);
        }
    }

    /**
     * Keeps a batch that could not be sent in the spool, or drops it without one.
     */
    private function keep(string $packed, int $batch): void
    {
        if ($this->spool === null || !$this->ensureSpool()) {
            $this->stats['dropped']++;
            $this->complain('dropped', 'the server is unreachable and no spool is set: a batch was dropped');
            return;
        }
        $name = sprintf('%s/%020d-%d%s', $this->spool, hrtime(true), $batch, self::SPOOL_SUFFIX);
        $tmp = $name . '.tmp';
        if (@file_put_contents($tmp, $packed) === false || !@rename($tmp, $name)) {
            @unlink($tmp);
            $this->stats['dropped']++;
            $this->complain('spool-write', "a batch could not be written to {$this->spool} and was dropped");
            return;
        }
        $this->stats['spooled']++;
        $this->trimSpool();
    }

    /**
     * Sends spooled batches, oldest first, with their own batch numbers, until one fails. Two
     * processes sending the same file are harmless: the server stores the batch once.
     */
    private function resend(): void
    {
        if ($this->spool === null || $this->down()) {
            return;
        }
        $files = glob($this->spool . '/*' . self::SPOOL_SUFFIX) ?: [];
        sort($files);
        foreach (array_slice($files, 0, 50) as $file) {
            $packed = @file_get_contents($file);
            if ($packed === false) {
                // another process sent it meanwhile
                continue;
            }
            $batch = (int) substr(basename($file, self::SPOOL_SUFFIX), 21);
            if ($batch <= 0) {
                @unlink($file);
                continue;
            }
            if ($this->deliver($packed, $batch) === Outcome::Failed) {
                return;
            }
            @unlink($file);
        }
    }

    private function trimSpool(): void
    {
        $files = glob($this->spool . '/*' . self::SPOOL_SUFFIX) ?: [];
        sort($files);
        $sizes = [];
        $total = 0;
        foreach ($files as $f) {
            $sizes[$f] = (int) @filesize($f);
            $total += $sizes[$f];
        }
        foreach ($files as $f) {
            if ($total <= $this->spoolBytes) {
                break;
            }
            if (@unlink($f)) {
                $total -= $sizes[$f];
                $this->stats['dropped']++;
                $this->complain('spool-full', "the spool {$this->spool} is full: the oldest batches are being dropped");
            }
        }
    }

    private function ensureSpool(): bool
    {
        return is_dir((string) $this->spool) || @mkdir((string) $this->spool, 0775, true) || is_dir((string) $this->spool);
    }

    /**
     * Writes `$message` to PHP's error log the first time `$kind` happens in this process.
     */
    private function complain(string $kind, string $message): void
    {
        if (isset(self::$complained[$kind])) {
            return;
        }
        self::$complained[$kind] = true;
        error_log('sediment: ' . $message);
    }

}

if (class_exists(LogRecord::class)) {
/**
     * Ships Monolog records to a sediment log server, as sediment events (`SedimentFormatter`).
     * Works with Monolog 2 and 3.
     *
     * Records are kept in memory and sent together, as one gzipped request to `/api/ingest`: when 1000
     * have collected, when they reach 1 MiB, when the oldest is a second old (checked as records
     * come), and always on `close()` (end of the PHP request) and `reset()` (between queue jobs in
     * Laravel and Symfony workers). Logging a record costs an array append.
     *
     * Each batch carries a producer name, a batch number and a resource (host, process id, SAPI and
     * whatever `resource` adds); a failed request is retried with the same number, so the server stores
     * a batch once however often it arrives. What still cannot be sent goes to the `spool` folder when
     * one is given and is sent first next time, as it was. The handler never throws into the
     * application: anything that goes wrong is written once to PHP's error log.
     *
     * Options (named arguments, in any order after `url` and `token`):
     *
     * - `level`, `bubble`: as every Monolog handler.
     * - `producer`: stays the same for this sender; default host name + "-php".
     * - `filter`: `off`, `quick` (default) or `heavy`, how hard secrets are kept out (see `Filter`).
     * - `resource`: what every event of this handler shares, `['env' => 'prod', 'version' => '1.4']`.
     * - `maxRecords` (1000), `maxBytes` (1 MiB), `flushSeconds` (1.0): when a batch goes.
     * - `timeout` (3.0), `connectTimeout` (1.0), `attempts` (3): how one batch is tried.
     * - `spool` (null), `spoolBytes` (16 MiB), `downSeconds` (5.0): what happens while the server is away.
     * - `maxRecordBytes` (1 MiB): a bigger record is dropped here (the server refuses it anyway).
     */
    class SedimentHandler extends AbstractProcessingHandler
    {
        use ShipsBatches;

        /**
         * @param array<string, mixed> $resource
         */
        public function __construct(
            string $url,
            string $token,
            int|string|Level $level = Level::Debug,
            bool $bubble = true,
            ?string $producer = null,
            int $maxRecords = 1000,
            int $maxBytes = 1048576,
            float $flushSeconds = 1.0,
            float $timeout = 3.0,
            float $connectTimeout = 1.0,
            int $attempts = 3,
            ?string $spool = null,
            int $spoolBytes = 16777216,
            float $downSeconds = 5.0,
            int $maxRecordBytes = 1048576,
            string $filter = 'quick',
            array $resource = [],
        ) {
            parent::__construct($level, $bubble);
            [$this->token, $this->maxRecords, $this->maxBytes, $this->flushSeconds, $this->timeout, $this->connectTimeout, $this->attempts, $this->spool, $this->spoolBytes, $this->downSeconds, $this->maxRecordBytes]
                = [$token, $maxRecords, $maxBytes, $flushSeconds, $timeout, $connectTimeout, $attempts, $spool, $spoolBytes, $downSeconds, $maxRecordBytes];
            new Filter($filter);
            $this->setUp($url, $producer, $filter, $resource);
        }

        protected function write(LogRecord $record): void
        {
            $this->push((string) $record->formatted);
        }
    }
} else {
/**
     * Ships Monolog records to a sediment log server, as sediment events (`SedimentFormatter`).
     * Works with Monolog 2 and 3.
     *
     * Records are kept in memory and sent together, as one gzipped request to `/api/ingest`: when 1000
     * have collected, when they reach 1 MiB, when the oldest is a second old (checked as records
     * come), and always on `close()` (end of the PHP request) and `reset()` (between queue jobs in
     * Laravel and Symfony workers). Logging a record costs an array append.
     *
     * Each batch carries a producer name, a batch number and a resource (host, process id, SAPI and
     * whatever `resource` adds); a failed request is retried with the same number, so the server stores
     * a batch once however often it arrives. What still cannot be sent goes to the `spool` folder when
     * one is given and is sent first next time, as it was. The handler never throws into the
     * application: anything that goes wrong is written once to PHP's error log.
     *
     * Options (named arguments, in any order after `url` and `token`):
     *
     * - `level`, `bubble`: as every Monolog handler.
     * - `producer`: stays the same for this sender; default host name + "-php".
     * - `filter`: `off`, `quick` (default) or `heavy`, how hard secrets are kept out (see `Filter`).
     * - `resource`: what every event of this handler shares, `['env' => 'prod', 'version' => '1.4']`.
     * - `maxRecords` (1000), `maxBytes` (1 MiB), `flushSeconds` (1.0): when a batch goes.
     * - `timeout` (3.0), `connectTimeout` (1.0), `attempts` (3): how one batch is tried.
     * - `spool` (null), `spoolBytes` (16 MiB), `downSeconds` (5.0): what happens while the server is away.
     * - `maxRecordBytes` (1 MiB): a bigger record is dropped here (the server refuses it anyway).
     */
    class SedimentHandler extends AbstractProcessingHandler
    {
        use ShipsBatches;

        /**
         * @param int|string           $level
         * @param array<string, mixed> $resource
         */
        public function __construct(
            string $url,
            string $token,
            $level = \Monolog\Logger::DEBUG,
            bool $bubble = true,
            ?string $producer = null,
            int $maxRecords = 1000,
            int $maxBytes = 1048576,
            float $flushSeconds = 1.0,
            float $timeout = 3.0,
            float $connectTimeout = 1.0,
            int $attempts = 3,
            ?string $spool = null,
            int $spoolBytes = 16777216,
            float $downSeconds = 5.0,
            int $maxRecordBytes = 1048576,
            string $filter = 'quick',
            array $resource = [],
        ) {
            parent::__construct($level, $bubble);
            [$this->token, $this->maxRecords, $this->maxBytes, $this->flushSeconds, $this->timeout, $this->connectTimeout, $this->attempts, $this->spool, $this->spoolBytes, $this->downSeconds, $this->maxRecordBytes]
                = [$token, $maxRecords, $maxBytes, $flushSeconds, $timeout, $connectTimeout, $attempts, $spool, $spoolBytes, $downSeconds, $maxRecordBytes];
            new Filter($filter);
            $this->setUp($url, $producer, $filter, $resource);
        }

        /**
         * @param array<string, mixed> $record
         */
        protected function write(array $record): void
        {
            $this->push((string) $record['formatted']);
        }
    }
}

<?php

declare(strict_types=1);

namespace Sediment\Monolog;

use CurlHandle;
use CurlSharePersistentHandle;
use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Ships Monolog records to a sediment log server.
 *
 * Records are kept in memory and sent together, as one gzipped NDJSON request to
 * `/api/ingest`: when 1000 have collected, when they reach 1 MiB, when the oldest is a second
 * old (checked as records come), and always on `close()` (end of the PHP request) and
 * `reset()` (between queue jobs in Laravel and Symfony workers). Logging a record costs an
 * array append.
 *
 * Each request carries a producer name and a batch number, and a failed request is retried
 * with the same number, so the server stores a batch once however often it arrives. What
 * still cannot be sent goes to the `spool` folder when one is given and is sent first next
 * time, with its original number. The handler never throws into the application: anything
 * that goes wrong is written once to PHP's error log.
 */
class SedimentHandler extends AbstractProcessingHandler
{
    private const SECRET = '/(password|passwd|secret|^token$|_token$|authorization|cookie|api_?key|private_?key)/';
    private const SPOOL_SUFFIX = '.ndjson.gz';

    private static ?CurlSharePersistentHandle $share = null;

    private string $endpoint;
    private string $producer;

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

    /**
     * @param string  $url            The sediment server, e.g. https://logs.example.com
     * @param string  $token          An ingest token (sed_...): it decides the service
     * @param ?string $producer       Stays the same for this sender; default: host name + "-php"
     * @param int     $maxRecords     Send when this many records are waiting
     * @param int     $maxBytes       Send when the waiting records reach this many bytes
     * @param float   $flushSeconds   Send when the oldest waiting record is this old (checked on each record)
     * @param float   $timeout        Seconds one request may take
     * @param float   $connectTimeout Seconds connecting may take
     * @param int     $attempts       Tries per batch before it is spooled (or dropped)
     * @param ?string $spool          A folder for batches that could not be sent; null drops them
     * @param int     $spoolBytes     The most the spool holds; the oldest batches go first
     * @param float   $downSeconds    After a batch failed, how long to send nothing new (and only spool)
     * @param int     $maxRecordBytes A record bigger than this is dropped here (the server refuses it anyway)
     * @param bool    $mask           Replace secret-looking keys in context and extra with "[redacted]"
     */
    public function __construct(
        string $url,
        private string $token,
        int|string|Level $level = Level::Debug,
        bool $bubble = true,
        ?string $producer = null,
        private int $maxRecords = 1000,
        private int $maxBytes = 1048576,
        private float $flushSeconds = 1.0,
        private float $timeout = 3.0,
        private float $connectTimeout = 1.0,
        private int $attempts = 3,
        private ?string $spool = null,
        private int $spoolBytes = 16777216,
        private float $downSeconds = 5.0,
        private int $maxRecordBytes = 1048576,
        private bool $mask = true,
    ) {
        parent::__construct($level, $bubble);
        $this->endpoint = rtrim($url, '/') . '/api/ingest';
        $this->producer = $producer ?? ((gethostname() ?: 'unknown') . '-php');
        // flushes at the end of the request too when nothing closes the logger; this runs after
        // fastcgi_finish_request(), which Symfony and Laravel call, so nobody waits for it
        register_shutdown_function(function (): void {
            $this->close();
        });
    }

    public function handle(LogRecord $record): bool
    {
        if (!$this->isHandling($record)) {
            return false;
        }
        if ($this->mask) {
            $record = $record->with(context: self::masked($record->context), extra: self::masked($record->extra));
        }
        return parent::handle($record);
    }

    protected function write(LogRecord $record): void
    {
        $line = (string) $record->formatted;
        if ($line === '') {
            return;
        }
        if (!str_ends_with($line, "\n")) {
            $line .= "\n";
        }
        if (strlen($line) > $this->maxRecordBytes) {
            $this->stats['dropped']++;
            $this->complain('too-big', sprintf('a record of %d bytes was dropped (the limit is %d)', strlen($line), $this->maxRecordBytes));
            return;
        }
        $this->closed = false;
        $this->oldest ??= microtime(true);
        $this->lines[] = $line;
        $this->bytes += strlen($line);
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
                $body = implode('', $this->lines);
                $this->lines = [];
                $this->bytes = 0;
                $this->oldest = null;
                $packed = gzencode($body, 1);
                if ($packed === false) {
                    $this->stats['dropped']++;
                    $this->complain('gzip', 'a batch could not be compressed and was dropped');
                    return;
                }
                $batch = random_int(1, PHP_INT_MAX);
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
     * Only JSON goes to sediment: a formatter that is not a JsonFormatter (Laravel sets a
     * LineFormatter on every handler) is ignored.
     */
    public function setFormatter(FormatterInterface $formatter): static
    {
        if ($formatter instanceof JsonFormatter) {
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
        $f = new JsonFormatter(JsonFormatter::BATCH_MODE_NEWLINES, true);
        $f->includeStacktraces(true);
        return $f;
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
                'Content-Type: application/x-ndjson',
                'Content-Encoding: gzip',
                'X-Sediment-Producer: ' . $this->producer,
                'X-Sediment-Batch: ' . $batch,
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

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function masked(array $data): array
    {
        foreach ($data as $key => $value) {
            $k = strtolower(str_replace('-', '_', (string) $key));
            if (preg_match(self::SECRET, $k) === 1) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = self::masked($value);
            }
        }
        return $data;
    }
}


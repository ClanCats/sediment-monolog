<?php

declare(strict_types=1);

namespace Sediment\Monolog;

/**
 * Keeps secrets out of log events, at the same three levels and with the same rules as sediment's
 * own filter (sediment-filter), so an event is masked the same wherever it is filtered:
 *
 * - `off`: nothing is masked.
 * - `quick`: values of secret-looking keys, in nested arrays too. A key is secret when, with
 *   camelCase split and `-` read as `_`, lowercased, it contains `password` or `secret`, is one of
 *   the secret words or ends in `_` and one of them (`db_password`, `x_api_key`, `accessToken`).
 * - `heavy`: quick, plus secrets written into the text: `token=...` in URLs and forms, `Bearer ...`,
 *   secret pairs in JSON (escaped JSON too) and in `print_r` dumps, `user:pass@` in URLs, JWTs,
 *   private key blocks and well-known token shapes. Only the secret part is replaced.
 */
final class Filter
{
    public const MASK = '[redacted]';

    private const WORDS = ['passwd', 'pwd', 'token', 'authorization', 'auth', 'cookie', 'api_key', 'apikey', 'private_key', 'session', 'credentials', 'credential', 'signature'];

    private const HEAVY = [
        // key=value in URLs, query strings and forms
        '/(?<![\w])(?:[\w.-]*(?:token|secret|password|passwd|pwd|api_?key|apikey|credential|signature)s?|auth|sig)=\K(?!\[redacted\])[^&\s"\'<>,;)\\\\]+/i',
        // key: value, key = value and print_r's [key] => value
        '/(?<![\w"])[\w.-]*(?:token|secret|password|passwd|pwd|api_?key|apikey|credential|signature)s?(?::protected|:private)?\]?\s*(?:=>|:|=)\s*\K(?!\[redacted\])[^\s,;&"\'<>)(\\\\]+/i',
        // "key": "value" in JSON, and \"key\":\"value\" in JSON written into a string
        '/\\\\*"[\w.-]*(?:token|secret|password|passwd|pwd|api_?key|apikey|authorization|cookie|credential|signature)s?\\\\*"\s*:\s*\\\\*"\K(?!\[redacted\])[^"\\\\]*(?=\\\\*")/i',
        // credentials in an Authorization header or written after one: a word of its own, and the
        // value must look like one (a digit, an upper-case letter, + / or =), so `Basic
        // configuration` and `token refreshed` stay
        '/(?<![A-Za-z0-9_-])(?i:bearer|basic|digest|token)\s+\K(?!\[redacted\])(?=[A-Za-z0-9._~+\/=-]*[A-Z0-9+\/=])[A-Za-z0-9._~+\/=-]{8,}/',
        // the password of user:password@host in a URL
        '/[a-z][a-z0-9+.-]*:\/\/[^\/\s:@"]+:\K(?!\[redacted\])[^\/\s@"]+(?=@)/i',
        // JSON web tokens
        '/eyJ[A-Za-z0-9_-]{6,}\.[A-Za-z0-9_-]{6,}\.[A-Za-z0-9_-]{6,}/i',
        // private keys
        '/-----BEGIN[A-Z ]*PRIVATE KEY-----[^-]*-----END[A-Z ]*PRIVATE KEY-----/i',
        // well-known token shapes: AWS, GitHub, Slack, Stripe, Google, OpenAI/Anthropic, sediment
        // (a word of their own: `disk-usage-...` holds no `sk-` token, `parsed_response_...` no `sed_` one)
        '/(?<![A-Za-z0-9_-])(?:AKIA[0-9A-Z]{16}|gh[pousr]_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{30,}|xox[abprs]-[A-Za-z0-9-]{10,}|[sr]k_(?:live|test)_[A-Za-z0-9]{16,}|AIza[0-9A-Za-z_-]{35}|sk-[A-Za-z0-9_-]{20,}|sed_[A-Za-z0-9_-]{16,})/i',
        // Slack webhook paths
        '/hooks\.slack\.com\/services\/\K(?!\[redacted\])[A-Za-z0-9\/]+/i',
    ];

    /** @var list<string> */
    private array $extra = [];

    /** @var list<string> HEAVY, and `key=value` for the extra keys */
    private array $heavy = self::HEAVY;

    public readonly string $level;

    /**
     * @param string       $level `off` (or `none`), `quick` or `heavy`, case and spaces ignored
     * @param list<string> $extra keys to mask besides the built-in secret words: their values,
     *                            and, heavy, `key=value` in text
     */
    public function __construct(string $level = 'quick', array $extra = [])
    {
        $name = strtolower(trim($level));
        if ($name === 'none') {
            $name = 'off';
        }
        if (!in_array($name, ['off', 'quick', 'heavy'], true)) {
            throw new \InvalidArgumentException("the filter level is off, quick or heavy, not '{$level}'");
        }
        $this->level = $name;
        $names = [];
        foreach ($extra as $k) {
            $this->extra[] = self::norm($k);
            // the key as given or in its norm form, as the Echo filter names it; other characters
            // than these are left to the key filter
            foreach (array_unique([strtolower($k), self::norm($k)]) as $form) {
                if (preg_match('/^[a-z0-9_.-]+$/', $form) === 1) {
                    $names[] = preg_quote($form, '/');
                }
            }
        }
        if ($names !== []) {
            $this->heavy[] = '/(?<![\w])(?:' . implode('|', $names) . ')=\K(?!\[redacted\])[^&\s"\'<>,;)\\\\]+/i';
        }
    }

    /**
     * Whether the value of `$key` is masked (never at level off).
     */
    public function secret(string|int $key): bool
    {
        if ($this->level === 'off' || is_int($key)) {
            return false;
        }
        $k = self::norm($key);
        if (str_contains($k, 'password') || str_contains($k, 'secret') || in_array($k, $this->extra, true) || in_array($k, self::WORDS, true)) {
            return true;
        }
        foreach (self::WORDS as $w) {
            if (str_ends_with($k, "_{$w}")) {
                return true;
            }
        }
        return false;
    }

    /**
     * Free text with the secrets written into it masked; only a heavy filter looks.
     */
    public function text(string $s): string
    {
        if ($this->level !== 'heavy' || strlen($s) < 8) {
            return $s;
        }
        $out = preg_replace($this->heavy, self::MASK, $s);
        return is_string($out) ? $out : $s;
    }

    /**
     * The value of attribute `$key`: the mask when the key is secret, arrays looked into, strings
     * searched by a heavy filter.
     */
    public function value(string|int $key, mixed $value): mixed
    {
        if ($this->level === 'off') {
            return $value;
        }
        if ($this->secret($key)) {
            return self::MASK;
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->value($k, $v);
            }
            return $out;
        }
        if (is_string($value)) {
            return $this->text($value);
        }
        return $value;
    }

    /**
     * `$key` with camelCase split, `-` read as `_`, lowercased.
     */
    public static function norm(string $key): string
    {
        return strtolower(str_replace('-', '_', (string) preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $key)));
    }
}

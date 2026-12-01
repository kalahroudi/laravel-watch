<?php

namespace Kalahroudi\Watch\Recorder;

use Closure;

final class Redactor
{
    /** @var list<Closure(Entry): Entry> */
    private array $custom = [];

    /**
     * @param  list<string>  $keys
     */
    public function __construct(private readonly array $keys) {}

    public function using(Closure $callback): void
    {
        $this->custom[] = $callback;
    }

    public function redact(Entry $entry): Entry
    {
        $entry = $entry->with(['payload' => $this->clean($entry->payload)]);

        foreach ($this->custom as $callback) {
            $entry = $callback($entry);
        }

        return $entry;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    private function clean(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            if ($this->isSensitive((string) $key)) {
                $clean[$key] = '***';
            } elseif (is_array($value)) {
                $clean[$key] = $this->clean($value);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    private function isSensitive(string $key): bool
    {
        $key = strtolower($key);

        foreach ($this->keys as $needle) {
            $needle = strtolower(trim((string) $needle));

            if ($needle === '') {
                continue;
            }

            // Whole-key/segment match only: "token" and "api_token" are
            // sensitive, plural counters like "input_tokens" are not.
            $offset = 0;

            while (($position = strpos($key, $needle, $offset)) !== false) {
                $end = $position + strlen($needle);

                $segmentStart = $position === 0 || ! ctype_alnum($key[$position - 1]);
                $segmentEnd = $end >= strlen($key) || ! ctype_alnum($key[$end]);

                if ($segmentStart && $segmentEnd) {
                    return true;
                }

                $offset = $position + 1;
            }
        }

        return false;
    }
}

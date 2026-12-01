<?php

namespace Kalahroudi\Watch\Ingest;

use Illuminate\Support\Str;
use Kalahroudi\Watch\Recorder\Entry;

final class SpoolIngester implements Ingester
{
    private ?string $path = null;

    public function ingest(array $entries): void
    {
        $lines = '';

        foreach ($entries as $entry) {
            $json = json_encode($entry->toArray(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

            if ($json !== false) {
                $lines .= $json."\n";
            }
        }

        if ($lines === '') {
            return;
        }

        $directory = storage_path('watch/spool');

        if (! is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }

        if (@file_put_contents($this->path(), $lines, FILE_APPEND | LOCK_EX) === false && config('watch.debug', false)) {
            error_log('[watch] failed to append to spool file '.$this->path);
        }
    }

    private function path(): string
    {
        return $this->path ??= storage_path('watch/spool/'.getmypid().'-'.Str::ulid().'.ndjson');
    }
}

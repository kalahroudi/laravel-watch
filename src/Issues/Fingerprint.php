<?php

namespace Kalahroudi\Watch\Issues;

final class Fingerprint
{
    public static function make(string $type, string ...$parts): string
    {
        return sha1($type.'|'.implode('|', $parts));
    }

    public static function exception(string $class, string $file, int $line): string
    {
        return self::make('exception', $class, $file, (string) $line);
    }

    public static function performance(string $name): string
    {
        return self::make('performance', $name);
    }

    public static function job(string $class): string
    {
        return self::make('job', $class);
    }

    public static function slowQuery(string $groupHash): string
    {
        return self::make('slow_query', $groupHash);
    }

    public static function nPlusOne(string $groupHash, string $rootName): string
    {
        return self::make('n_plus_one', $groupHash, $rootName);
    }
}

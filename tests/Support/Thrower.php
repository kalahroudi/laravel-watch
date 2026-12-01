<?php

namespace Kalahroudi\Watch\Tests\Support;

use LogicException;

final class Thrower
{
    public static function boom(string $message = 'boom'): never
    {
        throw new LogicException($message);
    }

    public static function other(): never
    {
        throw new LogicException('other');
    }
}

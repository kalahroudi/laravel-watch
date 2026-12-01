<?php

namespace Kalahroudi\Watch\Facades;

use Illuminate\Support\Facades\Facade;

final class Watch extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Kalahroudi\Watch\Watch::class;
    }
}

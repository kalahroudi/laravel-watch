<?php

namespace Kalahroudi\Watch\Storage\Models;

use Illuminate\Database\Eloquent\Model as Eloquent;

abstract class Model extends Eloquent
{
    public function getConnectionName(): ?string
    {
        return config('watch.storage.connection') ?? parent::getConnectionName();
    }
}

<?php

namespace Kalahroudi\Watch\Tests\Support;

use Illuminate\Mail\Mailable;

final class TestMailable extends Mailable
{
    public function build(): self
    {
        return $this->subject('Welcome aboard')->html('<p>hello</p>');
    }
}

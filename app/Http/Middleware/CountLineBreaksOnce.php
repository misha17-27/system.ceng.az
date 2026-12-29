<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TransformsRequest;

/** A line break in a box is one letter for whoever types it, and the browser sends two. A text that just fits into its box must not be too long here. */
class CountLineBreaksOnce extends TransformsRequest
{
    protected function transform($key, $value): mixed
    {
        return is_string($value) ? str_replace("\r\n", "\n", $value) : $value;
    }
}

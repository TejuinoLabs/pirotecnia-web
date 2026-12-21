<?php

namespace Tests\Support;

/** Tests opt in to real CSRF validation; production middleware remains unchanged. */
final class EnforcedPosCsrf extends \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken
{
    protected function runningUnitTests()
    {
        return false;
    }
}

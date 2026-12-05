<?php

namespace App\Services\Events;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/** A bearer link scoped to the customer contract; never an internal event-details URL. */
class PublicContractLink
{
    public function url(int $eventId): string
    {
        $token = rtrim(strtr(Crypt::encryptString('customer-contract:v1:'.$eventId), '+/', '-_'), '=');

        return route('contracts.public', ['token' => $token]);
    }

    public function eventId(string $token): int
    {
        abort_unless(strlen($token) >= 80 && strlen($token) <= 1024 && preg_match('/^[A-Za-z0-9_-]+$/D', $token), 404);
        try {
            $value = Crypt::decryptString(strtr($token, '-_', '+/'));
        } catch (DecryptException) {
            abort(404);
        }
        abort_unless(preg_match('/^customer-contract:v1:([1-9][0-9]*)$/D', $value, $match), 404);

        return (int) $match[1];
    }
}

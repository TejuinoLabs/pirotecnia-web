<?php

namespace App\Exceptions;

final class EncryptedDataUnavailable extends \RuntimeException
{
    public function __construct(public readonly string $reference)
    {
        parent::__construct('No se puede verificar la integridad de esta información cifrada. No se realizaron cambios.');
    }
}

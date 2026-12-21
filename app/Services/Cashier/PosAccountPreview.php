<?php

namespace App\Services\Cashier;

/** Internal control flow: the preview transaction must never commit. */
final class PosAccountPreview extends \RuntimeException
{
    public function __construct(public readonly array $result)
    {
        parent::__construct('POS account preview rollback');
    }
}

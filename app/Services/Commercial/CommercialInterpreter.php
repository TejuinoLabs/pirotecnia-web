<?php

namespace App\Services\Commercial;

interface CommercialInterpreter
{
    public function interpret(array $conversation, ?array $current, array $evidence): array;
}

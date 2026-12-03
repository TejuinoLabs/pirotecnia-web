<?php

namespace App\Services\IntelligentInventory;

/** External interpretation only: no domain writes, catalog IDs, permissions or tools. */
interface CaptureInterpreter
{
    public function interpret(array $conversation, ?array $current, array $evidence): array;
}

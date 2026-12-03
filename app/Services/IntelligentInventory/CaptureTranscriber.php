<?php

namespace App\Services\IntelligentInventory;

interface CaptureTranscriber
{
    public function transcribe(string $path): string;
}

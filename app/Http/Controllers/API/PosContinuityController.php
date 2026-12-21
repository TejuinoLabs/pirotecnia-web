<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Cashier\PosContinuityService;
use Illuminate\Http\Request;

final class PosContinuityController extends Controller
{
    public function __construct(private PosContinuityService $continuity) {}

    public function session(Request $r): array
    {
        return ['data' => $this->continuity->session($r)];
    }

    public function bootstrap(Request $r): array
    {
        return ['data' => $this->continuity->bootstrap($r)];
    }

    public function result(Request $r, string $uuid): array
    {
        return ['data' => $this->continuity->result($r, $uuid)];
    }

    public function incident(Request $r): array
    {
        return ['data' => $this->continuity->incident($r)];
    }
}

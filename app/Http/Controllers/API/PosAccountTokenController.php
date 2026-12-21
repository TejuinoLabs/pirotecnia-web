<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Cashier\PosAccountTokenService;
use Illuminate\Http\Request;

final class PosAccountTokenController extends Controller
{
    public function __construct(private PosAccountTokenService $tokens) {}

    public function index(Request $r): array
    {
        return ['data' => $this->tokens->listing($r->user(), $r->all())];
    }

    public function store(Request $r): array
    {
        return ['data' => $this->tokens->generate($r->user(), $r->all())];
    }

    public function scan(Request $r): array
    {
        return ['data' => $this->tokens->scan($r->user(), validator($r->all(), ['code' => 'required|string|max:80'])->validate()['code'])];
    }

    public function change(Request $r, int $token): array
    {
        return ['data' => $this->tokens->change($r->user(), $token, $r->all())];
    }

    public function pdf(Request $r)
    {
        return $this->tokens->pdf($r->user(), $r->all());
    }
}

<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Cashier\PosAccountService;
use App\Services\Cashier\PosDraftService;
use Illuminate\Http\Request;

final class PosAccountController extends Controller
{
    public function __construct(private PosAccountService $accounts) {}

    public function adopt(Request $r, string $uuid): array
    {
        return ['data' => $this->accounts->adoptExisting($r->user(), $uuid)];
    }

    public function recipients(Request $r, string $uuid): array
    {
        return ['data' => $this->accounts->recipients($r->user(), $uuid)];
    }

    public function reorganize(Request $r): array
    {
        return ['data' => app(\App\Services\Cashier\PosAccountTransferService::class)->execute($r->user(), $r->all())];
    }

    public function bootstrap(Request $r): array
    {
        return ['data' => $this->accounts->bootstrap($r->user())];
    }

    public function index(Request $r): array
    {
        return ['data' => $this->accounts->listing($r->user(), $r->all())];
    }

    public function store(Request $r): array
    {
        return ['data' => $this->accounts->create($r->user(), $r->all())];
    }

    public function show(Request $r, string $uuid): array
    {
        return ['data' => $this->accounts->detail($r->user(), $uuid)];
    }

    public function save(Request $r, string $uuid): array
    {
        $this->accounts->get($r->user(), $uuid, 'edit');

        return ['data' => app(PosDraftService::class)->save($r->user(), $uuid, $r->all())];
    }

    public function activate(Request $r, string $uuid): array
    {
        return ['data' => $this->accounts->activate($r->user(), $uuid)];
    }

    public function change(Request $r, string $uuid, string $action): array
    {
        return ['data' => $this->accounts->change($r->user(), $uuid, $action, $r->all())];
    }

    public function receipt(Request $r, string $uuid)
    {
        return app(\App\Services\Cashier\CashierReceiptPdf::class)->render($this->accounts->receipt($r->user(), $uuid));
    }

    public function history(Request $r, string $uuid): array
    {
        return ['data' => $this->accounts->history($r->user(), $uuid)];
    }

    public function inventory(Request $r, string $uuid): array
    {
        return ['data' => $this->accounts->inventory($r->user(), $uuid)];
    }
}

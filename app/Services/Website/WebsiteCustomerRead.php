<?php

namespace App\Services\Website;

use App\Models\User;
use App\Models\WebsiteEventRequest;
use Illuminate\Support\Facades\DB;

/** Explicit customer projections; never returns operational models, costs, staff or receipts. */
class WebsiteCustomerRead
{
    public function requests(User $user)
    {
        $client = app(WebsitePlatformService::class)->clientId($user);

        return WebsiteEventRequest::where(fn ($q) => $q->where('user_id', $user->id)->when($client, fn ($q) => $q->orWhere('client_id', $client)));
    }

    public function orders(User $user)
    {
        $client = app(WebsitePlatformService::class)->clientId($user);

        return DB::table('sales')->where('customer_id', $client ?? 0)->whereNotIn('status', ['cancelled', 'canceled', 'draft'])->orderByDesc('date')->orderByDesc('id')->select(['id', 'date', 'total', 'status'])->paginate(15);
    }

    public function account(User $user, int $id, int $page = 1): array
    {
        $source = app(\App\Services\Commercial\StatementService::class)->customerStatement($id, $user, ['page' => $page]);
        $totals = collect($source)->only(['balance_cents', 'due_cents', 'credit_cents', 'paid_cents', 'season_paid_cents', 'amounts_are_partial', 'pending_valuation_count'])->all();
        $rows = collect($source['timeline']['data'])->reject(fn ($row) => in_array($row['operation_status'], ['cancelled', 'rejected', 'draft', 'reverted'], true))->map(fn ($row) => collect($row)->only(['folio', 'business_date', 'operation_type', 'amount_cents', 'balance_cents'])->all())->values()->all();

        return ['account' => collect($source['account'])->only(['id', 'name', 'type', 'mode'])->all(), 'totals' => $totals, 'timeline' => ['data' => $rows] + collect($source['timeline'])->except('data')->all(), 'custody' => collect($source['custody'])->map(fn ($row) => collect($row)->only(['product_name', 'business_date', 'mode', 'remaining_milli', 'remaining_cents', 'unit_price_cents'])->all())->all()];
    }
}

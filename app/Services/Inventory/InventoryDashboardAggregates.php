<?php

namespace App\Services\Inventory;

use Illuminate\Support\Facades\DB;

class InventoryDashboardAggregates
{
    public function summary(): array
    {
        $summary = app(InventoryDashboardService::class)->summary();
        $adminIds = DB::table('roles')->whereIn('name', ['root', 'admin'])->pluck('id');
        $admins = DB::table('users')->where(fn ($q) => $q->whereIn('role_id', $adminIds)->orWhere('status', '!=', 'active'))->pluck('id')->merge(DB::table('user_role')->whereIn('role_id', $adminIds)->pluck('user_id'));

        return ['upcoming_events' => $summary['upcoming_events'], 'active_employees' => DB::table('employees')->where('status', 'active')->where(fn ($q) => $q->whereNull('user_id')->orWhereNotIn('user_id', $admins))->count(), 'low_stock_products' => $summary['low_stock_products'], 'unknown_stock_products' => $summary['unknown_stock_products'], 'partial_stock_products' => $summary['partial_stock_products'], 'pending_reconciliation_products' => $summary['pending_reconciliation_products'], 'deficit_events' => $summary['deficit_events'], 'pending_purchases' => $summary['pending_purchases'], 'inventory_value' => $summary['inventory_value']];
    }
}

<?php

namespace App\Services\Sales;

use App\Models\Product;
use App\Models\User;
use App\Services\Cashier\PosAccess;
use App\Services\Cashier\SalePaymentFilter;
use App\Services\Inventory\InventoryAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Read-only report over current sale revisions; physical references never merge implicitly. */
final class ProductSalesReport
{
    public const SORTS = ['most' => 'Más vendidos por cantidad', 'least' => 'Menos vendidos con ventas', 'amount' => 'Mayor importe de partidas', 'frequency' => 'En más ventas', 'name' => 'Nombre del producto'];

    public function read(User $actor, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.view');
        $filters = validator($input, [
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => ['nullable', 'date_format:Y-m-d', ...(filled($input['date_from'] ?? null) ? ['after_or_equal:date_from'] : [])],
            'q' => 'nullable|string|max:255', 'product_id' => 'nullable|integer|exists:products,id',
            'location_id' => 'nullable|integer|exists:inventory_locations,id',
            'payment_method' => ['nullable', Rule::in(SalePaymentFilter::METHODS)],
            'sort' => ['nullable', Rule::in(array_keys(self::SORTS))], 'view' => 'nullable|in:summary,detail',
            'page' => 'nullable|integer|min:1',
        ])->validate();
        $filters['sort'] ??= 'most';
        $filters['view'] ??= 'summary';
        $sales = DB::table('sales')->where('sales.status', 'completed');
        if (app(PosAccess::class)->scoped($actor)) {
            $sales->whereIn('sales.warehouse_location_id', app(PosAccess::class)->ids($actor, 'sales.view'));
        }
        $locations = DB::table('inventory_locations')->whereIn('id', (clone $sales)->select('warehouse_location_id'))->orderBy('name')->get(['id', 'name']);
        $sales->when($filters['date_from'] ?? null, fn ($q, $v) => $q->where('sales.date', '>=', $v))
            ->when($filters['date_to'] ?? null, fn ($q, $v) => $q->where('sales.date', '<=', $v))
            ->when($filters['location_id'] ?? null, fn ($q, $v) => $q->where('sales.warehouse_location_id', $v));
        if (! empty($filters['payment_method'])) {
            app(SalePaymentFilter::class)->apply($sales, $filters['payment_method']);
        }
        $lines = $sales->join('operational_sale_items as items', function ($join) {
            $join->on('items.sale_id', '=', 'sales.id')->on('items.sale_revision', '=', 'sales.edit_revision');
        })->leftJoin('products as stock', 'stock.id', '=', 'items.product_id')
            ->leftJoin('products as catalog', 'catalog.id', '=', 'stock.catalog_parent_id')
            ->leftJoin('product_presentations as presentation', 'presentation.inventory_product_id', '=', 'items.product_id')
            ->where('items.quantity', '>', 0)
            ->when($filters['product_id'] ?? null, fn ($q, $v) => $q->where('items.product_id', $v))
            ->when(filled($filters['q'] ?? null), fn ($q) => $q->where(function ($q) use ($filters) {
                foreach (['stock.name', 'stock.catalog_name', 'stock.sku', 'catalog.name', 'catalog.catalog_name', 'presentation.name', 'presentation.sku', 'items.product_name'] as $i => $field) {
                    $i === 0 ? $q->where($field, 'like', '%'.$filters['q'].'%') : $q->orWhere($field, 'like', '%'.$filters['q'].'%');
                }
            }));
        $summary = (clone $lines)->selectRaw('COUNT(DISTINCT items.product_id) AS products, COUNT(DISTINCT sales.id) AS sales, ROUND(COALESCE(SUM(items.subtotal), 0) * 100, 0) AS line_amount_cents')->first();
        $summary = array_map(intval(...), (array) $summary);
        if ($filters['view'] === 'detail') {
            $rows = (clone $lines)->select('items.id', 'items.sale_id', 'items.product_id', 'items.unit', 'items.presentation_label', 'items.price_tier', 'sales.date')
                ->selectRaw('items.product_name AS historical_name, presentation.name AS reference_label, ROUND(items.quantity * 1000, 0) AS quantity_milli, ROUND(items.quantity * items.presentation_units * 1000, 0) AS equivalent_milli, ROUND(items.subtotal * 100, 0) AS line_amount_cents')
                ->orderByDesc('sales.date')->orderByDesc('sales.id')->orderBy('items.id')->paginate(30)->withQueryString();
        } else {
            $grouped = (clone $lines)->select('items.product_id')
                ->selectRaw('MAX(items.product_name) AS historical_name, MAX(presentation.name) AS reference_label, MAX(COALESCE(NULLIF(catalog.catalog_name, \'\'), NULLIF(stock.catalog_name, \'\'), catalog.name, stock.name, items.product_name)) AS sort_name, MAX(items.inventory_pack_size) AS pack_size, MAX(stock.unit) AS stock_unit, MAX(stock.open_unit_name) AS open_unit, ROUND(SUM(items.quantity * items.presentation_units) * 1000, 0) AS equivalent_milli, COUNT(DISTINCT sales.id) AS sales_count, ROUND(SUM(items.subtotal) * 100, 0) AS line_amount_cents, MIN(sales.date) AS first_sale, MAX(sales.date) AS last_sale')
                ->groupBy('items.product_id');
            [$column, $direction] = match ($filters['sort']) {
                'least' => ['equivalent_milli', 'asc'], 'amount' => ['line_amount_cents', 'desc'],
                'frequency' => ['sales_count', 'desc'], 'name' => ['sort_name', 'asc'], default => ['equivalent_milli', 'desc'],
            };
            $rows = $grouped->orderBy($column, $direction)->orderBy('items.product_id')->paginate(30)->withQueryString();
        }
        // Fetch current catalog identities once per page; never use an old sale name as today's catalog name.
        $stocks = Product::whereIn('id', $rows->pluck('product_id'))->get()->keyBy('id');
        $parents = Product::whereIn('id', $stocks->pluck('catalog_parent_id')->filter()->unique())->get()->keyBy('id');
        $rows->through(function ($row) use ($stocks, $parents, $filters) {
            $stock = $stocks->get($row->product_id);
            $catalog = $stock?->catalog_parent_id ? $parents->get($stock->catalog_parent_id) : $stock;
            $catalog ??= $stock;
            $row->name = $catalog ? ($catalog->catalog_name ?: $catalog->display_name) : $row->historical_name;
            $row->sku = $stock?->sku ?? '';
            $row->active = (bool) $stock?->active;
            $row->equivalent_milli = (int) $row->equivalent_milli;
            $row->line_amount_cents = (int) $row->line_amount_cents;
            if ($filters['view'] === 'summary') {
                $row->sales_count = (int) $row->sales_count;
                $row->equivalent_unit = (int) $row->pack_size > 1 ? ($row->open_unit ?: 'unidades') : ($row->stock_unit ?: 'unidades');
            } else {
                $row->quantity_milli = (int) $row->quantity_milli;
            }

            return (array) $row;
        });

        return ['filters' => $filters, 'summary' => $summary, 'rows' => $rows, 'locations' => $locations, 'sortOptions' => self::SORTS];
    }
}

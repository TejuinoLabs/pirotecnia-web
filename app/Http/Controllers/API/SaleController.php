<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Cashier\SalePaymentFilter;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\SaleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SaleController extends Controller
{
    public function index(Request $request)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'sales.view');
        $data = $request->validate([
            'status' => ['nullable', 'in:draft,completed,cancelled,legacy'],
            'payment_method' => ['nullable', \Illuminate\Validation\Rule::in(SalePaymentFilter::METHODS)],
            'q' => ['nullable', 'string', 'max:255'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
        ]);

        $query = DB::table('sales')->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($data['q'] ?? null, fn ($query, $search) => $query->where('client_name', 'like', '%'.$search.'%'))
            ->when($data['date_from'] ?? null, fn ($query, $date) => $query->where('date', '>=', $date))
            ->when($data['date_to'] ?? null, fn ($query, $date) => $query->where('date', '<=', $date));
        if (! empty($data['payment_method'])) {
            app(SalePaymentFilter::class)->apply($query, $data['payment_method']);
        }
        $metrics = (clone $query)->selectRaw("COUNT(*) as records, COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0) as completed, COALESCE(SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END), 0) as drafts, ROUND(COALESCE(SUM(CASE WHEN status = 'completed' THEN total ELSE 0 END), 0) * 100, 0) as total_cents")->first();

        $metrics = array_map(intval(...), (array) $metrics);
        $metrics['average_ticket_cents'] = $metrics['completed'] > 0
            ? intdiv($metrics['total_cents'], $metrics['completed'])
                + (2 * ($metrics['total_cents'] % $metrics['completed']) >= $metrics['completed'] ? 1 : 0)
            : null;

        return $query->orderByDesc('id')->paginate(15)->withQueryString()->toArray() + [
            'metrics' => $metrics,
        ];
    }

    public function show(Request $request, int $id)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'sales.view');

        $data = app(SaleService::class)->show($id);
        $data['can_correct'] = app(InventoryAccess::class)->allows($request->user(), 'sales.manage') && app(\App\Services\Authorization\AuthorizationService::class)->roles($request->user())->whereIn('name', ['root', 'admin'])->isNotEmpty();

        return $data;
    }

    public function editor(Request $r, int $id)
    {
        return response()->json(['data' => app(\App\Services\Cashier\SaleCorrectionService::class)->context($r->user(), $id)])->header('Cache-Control', 'private, no-store');
    }

    public function correct(Request $r, int $id)
    {
        $service = app(\App\Services\Cashier\SaleCorrectionService::class);
        $service->authorize($r->user());
        $data = $service->validate($r->all());
        $result = app(IdempotencyService::class)->run($r->user()->id, $r->header('Idempotency-Key'), 'sale:'.$id.':correction', $data, fn () => $service->save($r->user(), $id, $data));

        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'sales.manage');
        $data = app(SaleService::class)->validate($request->all());
        $result = app(IdempotencyService::class)->run($request->user()->id, $request->header('Idempotency-Key'), 'sale:create', $data, fn () => app(SaleService::class)->save($data, $request->user()->id));

        return response()->json($result, 201);
    }

    public function update(Request $request, int $id)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'sales.manage');
        $data = app(SaleService::class)->validate($request->all(), DB::table('cashier_receipts')->where('sale_id', $id)->exists());

        return app(IdempotencyService::class)->run($request->user()->id, $request->header('Idempotency-Key'), 'sale:'.$id.':update', $data, fn () => app(SaleService::class)->save($data, $request->user()->id, $id));
    }

    public function checkouts(Request $r)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'sales.view');
        $accounts = app(\App\Services\Commercial\CommercialAccess::class)->accounts($r->user())->select('id');
        $rows = DB::table('pos_checkouts as p')->join('pos_drafts as d', 'd.id', '=', 'p.draft_id')->whereIn('d.season_id', DB::table('commercial_seasons')->whereIn('account_id', $accounts)->select('id'))->orderByDesc('p.id')->paginate(15, ['p.uuid', 'p.receipt', 'p.created_at'])->through(function ($row) {
            $receipt = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->receipt), true, flags: JSON_THROW_ON_ERROR);

            return ['uuid' => $row->uuid, 'created_at' => $row->created_at, 'folio' => $receipt['folio'], 'customer_name' => $receipt['customer']['name'], 'amount_cents' => $receipt['amount_cents'], 'totals_by_mode' => $receipt['totals_by_mode']];
        });

        return ['data' => $rows];
    }

    public function checkoutPdf(Request $r, string $uuid)
    {
        $data = app(\App\Services\Cashier\PosCheckoutService::class)->show($r->user(), $uuid, true);

        return \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.pos-checkout', $data)->setPaper('a4')->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false])->download('Operacion-'.$data['receipt']['folio'].'.pdf')->withHeaders(['Cache-Control' => 'private, no-store']);
    }

    public function customer(Request $request, int $id)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'sales.manage');
        $data = $request->validate(['client_name' => ['required', 'string', 'max:255'], 'client_address' => ['nullable', 'string', 'max:255'], 'client_phone' => ['nullable', 'string', 'max:100'], 'client_email' => ['nullable', 'email', 'max:255'], 'client_permit' => ['nullable', 'string', 'max:100']]);

        return app(\App\Services\Cashier\CashierCustomerService::class)->update($request->user(), $id, $data);
    }

    public function pdf(Request $request, int $id)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'sales.view');

        return app(\App\Services\Cashier\CashierReceiptPdf::class)->download($request->user(), $id, true);
    }

    public function destroy(Request $request, int $id)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'sales.manage');

        return app(SaleService::class)->cancel($id, $request->user()->id);
    }
}

<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Cashier\CashierService;
use App\Services\Cashier\PosAccess as InventoryAccess;
use Illuminate\Http\Request;

class CashierController extends Controller
{
    public function __construct(private CashierService $cashier) {}

    public function page(Request $request)
    {
        $access = app(InventoryAccess::class);
        abort_unless($access->allows($request->user(), 'sales.view_own') || $access->allows($request->user(), 'sales.cancel.approve') || $access->allows($request->user(), 'finance.cash.view') || ($access->scoped($request->user()) && $access->allows($request->user(), 'sales.view')), 403);

        return view('panel.cashier.index', ['canRecord' => $access->allows($request->user(), 'sales.record_own'), 'canReview' => $access->allows($request->user(), 'sales.cancel.approve')]);
    }

    public function shareReceipt(Request $r): array
    {
        return ['data' => app(\App\Services\Cashier\PublicReceiptService::class)->share($r->user(), $r->all())];
    }

    public function receivables(Request $r): array
    {
        return ['data' => app(\App\Services\Cashier\PosSaleReceivableService::class)->pending($r->user())];
    }

    public function settleReceivable(Request $r, int $sale): array
    {
        return ['data' => app(\App\Services\Cashier\PosSaleReceivableService::class)->settle($r->user(), $sale, $r->all())];
    }

    public function customers(Request $r)
    {
        return ['data' => app(\App\Services\Cashier\PosCustomerService::class)->search($r->user(), $r->all())];
    }

    public function customer(Request $r, int $customer)
    {
        return ['data' => array_intersect_key((array) app(\App\Services\Cashier\PosCustomerService::class)->customer($r->user(), $customer), array_flip(['id', 'name', 'phone', 'email', 'address', 'client_type_id', 'active']))];
    }

    public function editCustomer(Request $r, int $customer)
    {
        return ['data' => app(\App\Services\Cashier\PosCustomerService::class)->editable($r->user(), $customer)];
    }

    public function saveCustomer(Request $r, ?int $customer = null)
    {
        return ['data' => app(\App\Services\Cashier\PosCustomerService::class)->save($r->user(), $r->all(), $customer)];
    }

    public function currentSeasonPayment(Request $r)
    {
        return ['data' => ['payment' => app(\App\Services\Cashier\PosSeasonPaymentService::class)->current($r->user())]];
    }

    public function seasonPayment(Request $r)
    {
        return ['data' => app(\App\Services\Cashier\PosSeasonPaymentService::class)->record($r->user(), $r->all())];
    }

    public function checkout(Request $r, string $uuid)
    {
        return ['data' => app(\App\Services\Cashier\PosCheckoutService::class)->show($r->user(), $uuid)];
    }

    public function checkouts(Request $r)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'sales.view_own');

        return ['data' => \Illuminate\Support\Facades\DB::table('pos_checkouts')->where('owner_id', $r->user()->id)->whereIn('location_id', $this->cashier->locations($r->user())->select('id'))->latest('id')->paginate(15, ['uuid', 'created_at'])];
    }

    public function checkoutPdf(Request $r, string $uuid)
    {
        $data = app(\App\Services\Cashier\PosCheckoutService::class)->show($r->user(), $uuid);

        return \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.pos-checkout', $data)->setPaper('a4')->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false])->download('Operacion-'.$data['receipt']['folio'].'.pdf')->withHeaders(['Cache-Control' => 'private, no-store']);
    }

    public function drafts(Request $request)
    {
        return ['data' => ['drafts' => app(\App\Services\Cashier\PosDraftService::class)->drafts($request->user())]];
    }

    public function legacyDrafts(Request $request)
    {
        return ['data' => ['drafts' => app(\App\Services\Cashier\PosDraftService::class)->legacy($request->user())]];
    }

    public function transitionDraft(Request $request, string $uuid, string $action)
    {
        $service = app(\App\Services\Cashier\PosDraftService::class);

        return ['data' => match ($action) {
            'suspend' => $service->suspend($request->user(), $uuid),
            'resume' => $service->resume($request->user(), $uuid),
            'claim' => $service->claim($request->user(), $uuid),
        }];
    }

    public function consignment(Request $request, int $operation)
    {
        $op = \Illuminate\Support\Facades\DB::table('commercial_operations')->where('id', $operation)->first();
        abort_unless($op, 404);

        return ['data' => app(\App\Services\Commercial\OperationService::class)->present(app(\App\Services\Commercial\OperationService::class)->load($op->account_id, $operation, $request->user()))];
    }

    public function assignPrices(Request $request, int $operation)
    {
        $op = \Illuminate\Support\Facades\DB::table('commercial_operations')->where('id', $operation)->first();
        abort_unless($op, 404);

        return ['data' => app(\App\Services\Commercial\DeferredPricingService::class)->assign($request->user(), $op->account_id, $operation, $request->all())];
    }

    public function currentDraft(Request $request)
    {
        return ['data' => ['draft' => app(\App\Services\Cashier\PosDraftService::class)->current($request->user())]];
    }

    public function openDraft(Request $request)
    {
        return response()->json(['data' => app(\App\Services\Cashier\PosDraftService::class)->open($request->user(), $request->all())], 201);
    }

    public function draft(Request $request, string $uuid)
    {
        return ['data' => app(\App\Services\Cashier\PosDraftService::class)->show($request->user(), $uuid)];
    }

    public function saveDraft(Request $request, string $uuid)
    {
        return ['data' => app(\App\Services\Cashier\PosDraftService::class)->save($request->user(), $uuid, $request->all())];
    }

    public function confirmDraft(Request $request, string $uuid)
    {
        return ['data' => app(\App\Services\Cashier\PosDraftService::class)->confirm($request->user(), $uuid, $request->all())];
    }

    public function cancelDraft(Request $request, string $uuid)
    {
        return ['data' => app(\App\Services\Cashier\PosDraftService::class)->cancel($request->user(), $uuid)];
    }

    public function presentations(Request $r, int $product)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'sales.record_own');
        app(InventoryAccess::class)->authorize($r->user(), 'prices.view');
        $f = $r->validate(['client_type_id' => ['nullable', 'integer', 'exists:client_types,id'], 'location_id' => ['required', 'integer']]);
        abort_unless($this->cashier->locations($r->user())->where('id', $f['location_id'])->exists(), 404);
        $stock = \App\Models\Product::findOrFail($product);
        $rows = \Illuminate\Support\Facades\DB::table('product_presentations')->where('product_id', $stock->catalog_parent_id ?: $stock->id)->where('is_active', true)->get();
        $options = [];
        foreach ($rows as $row) {
            $p = \App\Models\Product::find($row->inventory_product_id);
            if (! $p || ! $p->active || ! $p->is_sellable || $p->tracks_individual_assets) {
                continue;
            }
            $offer = app(\App\Services\Cashier\PosPriceService::class)->offer($p, $row->id, 'unit', $f['client_type_id'] ?? null);
            $availability = app(\App\Services\Inventory\InventoryAvailabilityService::class)->stock($p, $f['location_id'], demandProjection: []);
            $options[] = array_merge($offer, ['key' => 'presentation:'.$row->id.':unit', 'product_id' => $p->id, 'name' => $stock->display_name, 'available_units' => $availability['available_stock'] * max(1, $p->inventory_pack_size), 'physical_stock' => $availability['physical_stock'], 'tracks_inventory' => (bool) $p->tracks_inventory]);
        }

        return ['data' => ['options' => $options]];
    }

    public function resolveBarcode(Request $request)
    {
        return response()->json(['data' => app(\App\Services\Cashier\PosBarcodeResolver::class)->resolve($request->user(), $request->all())])->header('Cache-Control', 'private, no-store');
    }

    public function context(Request $request)
    {
        $context = app(\App\Services\Cashier\PosPriceService::class)->context($this->cashier->context($request->user(), $request->all()), $request->filled('client_type_id') ? (int) $request->input('client_type_id') : null);
        $request->validate(['sale_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now(config('mobile.event_timezone'))->toDateString()]]);
        $seasonYear = (int) now(config('mobile.event_timezone'))->format('Y');
        $context['season_year'] = $seasonYear;
        $context['delivery_receivables_enabled'] = app(\App\Services\Cashier\PosSaleReceivableService::class)->available();
        $context['season_name'] = 'Temporada '.$seasonYear;
        $commercial = app(\App\Services\Commercial\CommercialAccess::class);
        $context['commercial_seasons'] = app(\App\Services\Commercial\SeasonService::class)->forPointOfSale($request->user());
        $context['can_record_season_payment'] = $commercial->staff($request->user(), 'finance');
        $context['can_discount'] = app(InventoryAccess::class)->allows($request->user(), app(\App\Services\Cashier\PosAccess::class)->scoped($request->user()) ? 'sales.discounts.request' : 'sales.discounts.authorize');
        $context['can_request_exceptions'] = app(\App\Services\Cashier\PosAccess::class)->scoped($request->user()) && app(InventoryAccess::class)->allows($request->user(), 'sales.record_own');
        $context['can_edit_confirmed_sales'] = app(InventoryAccess::class)->allows($request->user(), 'sales.manage') && app(InventoryAccess::class)->allows($request->user(), 'sales.correct');
        $context['can_manage_public_catalog'] = app(InventoryAccess::class)->allows($request->user(), 'settings.manage');
        $context['can_create_customer'] = app(InventoryAccess::class)->allows($request->user(), 'customers.manage') || app(InventoryAccess::class)->allows($request->user(), 'sales.customers.create');

        return ['data' => $context];
    }

    public function index(Request $request)
    {
        return ['data' => $this->cashier->index($request->user(), $request->all())];
    }

    public function show(Request $request, int $sale)
    {
        return ['data' => $this->cashier->show($request->user(), $sale)];
    }

    public function requestStock(Request $request)
    {
        return ['data' => $this->cashier->requestStock($request->user(), $request->all())];
    }

    public function catalogCandidates(Request $request)
    {
        return ['data' => app(\App\Services\Cashier\PosCatalogCaptureService::class)->candidates($request->user(), $request->all())];
    }

    public function captureCatalog(Request $request)
    {
        return response()->json(['data' => app(\App\Services\Cashier\PosCatalogCaptureService::class)->create($request->user(), $request->all())], 201);
    }

    public function savePrice(Request $request)
    {
        return ['data' => $this->cashier->savePrice($request->user(), $request->all())];
    }

    public function pdf(Request $request, int $sale)
    {
        return app(\App\Services\Cashier\CashierReceiptPdf::class)->download($request->user(), $sale);
    }

    public function store(Request $request)
    {
        return response()->json(['data' => $this->cashier->create($request->user(), $request->all())], 201);
    }

    public function requestCancellation(Request $request, int $sale)
    {
        return ['data' => $this->cashier->requestCancellation($request->user(), $sale, $request->all())];
    }

    public function requests(Request $request)
    {
        return ['data' => $this->cashier->requests($request->user())];
    }

    public function decide(Request $request, int $cancellation, string $action)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);

        return ['data' => $this->cashier->decide($request->user(), $cancellation, $action, $data['reason'])];
    }

    public function operationsState(Request $r)
    {
        return ['data' => app(\App\Services\Cashier\PosShiftService::class)->state($r->user())];
    }

    public function configureRegister(Request $r)
    {
        return ['data' => app(\App\Services\Cashier\PosShiftService::class)->registers($r->user(), $r->all())];
    }

    public function openShift(Request $r)
    {
        return ['data' => app(\App\Services\Cashier\PosShiftService::class)->open($r->user(), $r->all())];
    }

    public function shifts(Request $r)
    {
        return ['data' => ['shifts' => app(\App\Services\Cashier\PosShiftService::class)->listing($r->user())]];
    }

    public function shift(Request $r, int $shift)
    {
        return ['data' => app(\App\Services\Cashier\PosShiftService::class)->show($r->user(), $shift)];
    }

    public function closeShift(Request $r, int $shift)
    {
        return ['data' => app(\App\Services\Cashier\PosShiftService::class)->close($r->user(), $shift, $r->all())];
    }

    public function reviewShift(Request $r, int $shift)
    {
        return ['data' => app(\App\Services\Cashier\PosShiftService::class)->review($r->user(), $shift, $r->all())];
    }

    public function authorizationRequests(Request $r)
    {
        return ['data' => ['requests' => app(\App\Services\Cashier\PosAuthorizationService::class)->pending($r->user())]];
    }

    public function requestAuthorization(Request $r, string $uuid)
    {
        return ['data' => app(\App\Services\Cashier\PosAuthorizationService::class)->request($r->user(), $uuid, $r->all())];
    }

    public function decideAuthorization(Request $r, int $authorization)
    {
        return ['data' => app(\App\Services\Cashier\PosAuthorizationService::class)->decide($r->user(), $authorization, $r->all())];
    }

    public function exportShifts(Request $r)
    {
        $location = $r->validate(['location_id' => 'required|integer|exists:inventory_locations,id'])['location_id'];
        abort_unless(app(\App\Services\Cashier\PosAccess::class)->at($r->user(), 'finance.export', $location) && app(\App\Services\Cashier\PosAccess::class)->at($r->user(), 'finance.cash.view', $location), 403);
        app(\App\Services\Inventory\AuditService::class)->record($r->user()->id, 'pos_cuts_exported', 'inventory_location', $location, ['location_id' => $location]);

        return response()->streamDownload(function () use ($location) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Turno', 'Estado', 'Apertura centavos', 'Esperado centavos', 'Contado centavos'], ',', '"', '');
            foreach (\Illuminate\Support\Facades\DB::table('pos_shifts')->where('location_id', $location)->orderBy('id')->cursor() as $row) {
                fputcsv($out, [$row->id, $row->status, $row->opening_cents, $row->expected_cents, $row->counted_cents], ',', '"', '');
            }
            fclose($out);
        }, 'cortes.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function pendingPayments(Request $r)
    {
        return ['data' => ['payments' => app(\App\Services\Cashier\PosSeasonPaymentService::class)->pending($r->user())]];
    }

    public function approvePayment(Request $r, int $operation)
    {
        return ['data' => app(\App\Services\Cashier\PosSeasonPaymentService::class)->approve($r->user(), $operation, $r->all())];
    }
}

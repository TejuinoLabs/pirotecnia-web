<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Cashier\CashierService;
use App\Services\Inventory\InventoryAccess;
use Illuminate\Http\Request;

class CashierController extends Controller
{
    public function __construct(private CashierService $cashier) {}

    public function page(Request $request)
    {
        $access = app(InventoryAccess::class);
        abort_unless($access->allows($request->user(), 'sales.view_own') || $access->allows($request->user(), 'sales.cancel.approve'), 403);

        return view('panel.cashier.index', ['canRecord' => $access->allows($request->user(), 'sales.record_own'), 'canReview' => $access->allows($request->user(), 'sales.cancel.approve')]);
    }

    public function customers(Request $r)
    {
        return ['data' => app(\App\Services\Cashier\PosCustomerService::class)->search($r->user(), $r->all())];
    }

    public function customer(Request $r, int $customer)
    {
        return ['data' => (array) app(\App\Services\Cashier\PosCustomerService::class)->customer($r->user(), $customer)];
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

    public function context(Request $request)
    {
        $context = app(\App\Services\Cashier\PosPriceService::class)->context($this->cashier->context($request->user(), $request->all()), $request->filled('client_type_id') ? (int) $request->input('client_type_id') : null);
        $request->validate(['sale_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now(config('mobile.event_timezone'))->toDateString()]]);
        $seasonYear = (int) now(config('mobile.event_timezone'))->format('Y');
        $context['season_year'] = $seasonYear;
        $context['season_name'] = 'Temporada '.$seasonYear;
        $commercial = app(\App\Services\Commercial\CommercialAccess::class);
        $context['commercial_seasons'] = app(\App\Services\Commercial\SeasonService::class)->forPointOfSale($request->user());
        $context['can_record_season_payment'] = $commercial->staff($request->user(), 'finance');
        $context['can_discount'] = app(\App\Services\Authorization\AuthorizationService::class)->roles($request->user())->whereIn('name', ['root', 'admin'])->isNotEmpty();
        $context['can_create_customer'] = app(InventoryAccess::class)->allows($request->user(), 'customers.manage');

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
}

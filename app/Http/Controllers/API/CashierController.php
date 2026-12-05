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

    public function context(Request $request)
    {
        return ['data' => $this->cashier->context($request->user(), $request->all())];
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

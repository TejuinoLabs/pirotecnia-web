<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Purchases\PurchaseCaptureCatalog;
use App\Services\Purchases\PurchaseCaptureDrafts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class PurchaseCaptureController extends Controller
{
    public function page(Request $request, PurchaseCaptureDrafts $drafts, PurchaseCaptureCatalog $catalog)
    {
        $drafts->authorize($request->user());
        $locations = app(\App\Services\AuthorizationScopes\WarehouseScope::class)->locations($request->user(), DB::table('inventory_locations'))->where('active', true)->whereIn('type', ['warehouse', 'stand'])->get(['id', 'name']);

        return response()->view('panel.purchases.quick', ['captureConfig' => ['user' => $request->user()->id, 'organization' => $drafts->organization(), 'locations' => $locations, 'can_create_product' => $catalog->canCreate($request->user()), 'product_roles' => $catalog->canCreate($request->user()) ? DB::table('product_roles')->orderBy('name')->get(['id', 'name']) : [], 'vision' => (bool) config('purchase_capture.vision_enabled') && (bool) config('intelligent_inventory.api_key')]])->header('Cache-Control', 'private, no-store');
    }

    public function catalog(Request $request, PurchaseCaptureDrafts $drafts, PurchaseCaptureCatalog $catalog)
    {
        $drafts->authorize($request->user());

        return response()->json(['data' => $catalog->search($request->validate(['q' => 'required|string|max:150'])['q'])])->header('Cache-Control', 'private, no-store');
    }

    public function createProduct(Request $request, PurchaseCaptureDrafts $drafts, PurchaseCaptureCatalog $catalog)
    {
        $drafts->authorize($request->user());

        return response()->json(['data' => $catalog->create($request->user(), $request->all())])->header('Cache-Control', 'private, no-store');
    }

    public function matches(Request $request, PurchaseCaptureDrafts $drafts, PurchaseCaptureCatalog $catalog)
    {
        $drafts->authorize($request->user());
        $data = $request->validate(['items' => 'required|array|min:1|max:200', 'items.*.description' => 'required|string|max:1000', 'items.*.presentation' => 'nullable|string|max:255']);

        return response()->json(['data' => $catalog->matchMany($data['items'])])->header('Cache-Control', 'private, no-store');
    }

    public function suppliers(Request $request, PurchaseCaptureDrafts $drafts, PurchaseCaptureCatalog $catalog)
    {
        $drafts->authorize($request->user());

        return response()->json(['data' => $catalog->suppliers($request->validate(['q' => 'required|string|max:150'])['q'])])->header('Cache-Control', 'private, no-store');
    }

    public function handle(Request $request, PurchaseCaptureDrafts $drafts, PurchaseCaptureCatalog $catalog, ?string $draft = null, ?string $action = null)
    {
        $drafts->authorize($request->user());
        $request->validate(['before' => 'nullable|uuid']);
        if ($action === 'attach') {
            $request->validate(['document' => 'required|file']);
        }
        $result = match ($action) {
            'confirm' => $drafts->confirm($request->user(), $draft, $request->validate(['revision' => 'required|integer|min:1'])['revision']),
            'attach' => $drafts->attach($request->user(), $draft, $request->validate(['revision' => 'required|integer|min:1'])['revision'], $request->file('document')),
            'extract' => $drafts->extract($request->user(), $draft, $request->validate(['revision' => 'required|integer|min:1'])['revision']),
            default => $draft ? ($request->isMethod('GET') ? $drafts->view($drafts->record($request->user(), $draft)) : $drafts->save($request->user(), $draft, $request->all())) : $drafts->recent($request->user(), $request->query('before')),
        };

        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }

    public function purchaseDocument(Request $request, PurchaseCaptureDrafts $drafts, int $purchase)
    {
        app(\App\Services\Inventory\InventoryAccess::class)->authorize($request->user(), 'purchases.view');
        $record = DB::table('purchase_capture_drafts')->where('purchase_id', $purchase)->where('organization', $drafts->organization())->whereNotNull('file_path')->firstOrFail();
        abort_unless(Storage::disk('local')->exists($record->file_path), 404);

        return response()->file(Storage::disk('local')->path($record->file_path), ['Content-Type' => $record->file_mime, 'Cache-Control' => 'private, no-store', 'Content-Security-Policy' => "default-src 'none'; sandbox", 'X-Content-Type-Options' => 'nosniff'])->setPrivate();
    }

    public function document(Request $request, PurchaseCaptureDrafts $drafts, string $draft)
    {
        $record = $drafts->record($request->user(), $draft);
        abort_unless($record->file_path && Storage::disk('local')->exists($record->file_path), 404);

        return response()->file(Storage::disk('local')->path($record->file_path), ['Content-Type' => $record->file_mime, 'Cache-Control' => 'private, no-store', 'Content-Security-Policy' => "default-src 'none'; sandbox", 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer'])->setPrivate();
    }
}

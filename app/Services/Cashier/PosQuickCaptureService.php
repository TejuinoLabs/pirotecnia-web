<?php

namespace App\Services\Cashier;

use App\Models\Product;
use App\Models\User;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use App\Services\Cashier\PosAccess as InventoryAccess;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryException;
use App\Services\Products\ProductPresentationCatalog;
use App\Services\Products\ProductSearch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Resolution of provisional lines captured during a sale.
 *
 * A provisional line is not a catalog product: it never creates products,
 * presentations or stock movements on its own. Resolution is explicit and
 * audited, always keeps the originally captured wording, and shows candidate
 * matches so duplicates are never created by an approximate match.
 */
class PosQuickCaptureService
{
    /** Candidate matches for a captured name. Never assigns automatically. */
    public function suggest(User $actor, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $data = Validator::make($input, ['q' => ['nullable', 'string', 'max:255'], 'exclude_product_id' => ['nullable', 'integer']])->validate();
        $term = trim((string) ($data['q'] ?? ''));
        if ($term === '') {
            return ['term' => '', 'candidates' => []];
        }
        $query = Product::query()->where('active', true)->whereNull('catalog_parent_id');
        app(ProductSearch::class)->apply($query, $term, true, false);
        $rows = $query->orderBy('name')->limit(10)->get();

        return [
            'term' => $term,
            'candidates' => $rows->map(fn (Product $p) => [
                'product_id' => $p->id,
                'name' => $p->catalog_name ?: $p->display_name,
                'sku' => $p->sku,
                'unit' => $p->unit,
                'search_match' => $p->search_match ?? null,
                'price_options' => collect(app(ProductPresentationService::class)->offers($p))
                    ->map(fn ($o) => ['price_tier' => $o['key'], 'label' => $o['label'], 'unit_price' => $o['unit_price'], 'units' => $o['units']])
                    ->values()->all(),
            ])->all(),
        ];
    }

    /**
     * Links a provisional line to an existing catalog product and presentation.
     * The captured wording is preserved; price and availability are refreshed by
     * the projection instead of being copied.
     */
    public function link(User $actor, string $uuid, int $lineId, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $data = Validator::make($input, [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'presentation_id' => ['nullable', 'integer', 'exists:product_presentations,id'],
            'price_tier' => ['nullable', 'in:unit,package,wholesale_package,distributor'],
            'keep_manual_price' => ['sometimes', 'boolean'],
        ])->validate();

        return DB::transaction(function () use ($actor, $uuid, $lineId, $data) {
            [$draft, $line] = $this->line($actor, $uuid, $lineId, true);
            $product = Product::findOrFail($data['product_id']);
            $tier = $data['price_tier'] ?? 'unit';
            $offer = app(ProductPresentationCatalog::class)->offer($product, isset($data['presentation_id']) ? (int) $data['presentation_id'] : null, $tier);
            $price = Fixed::parse($offer['unit_price']);
            $keepManual = (bool) ($data['keep_manual_price'] ?? false) && $line->unit_price !== null;
            $values = [
                'product_id' => $product->id,
                'presentation_id' => $offer['presentation_id'] ?? null,
                'price_tier' => $tier,
                'presentation_label' => $offer['presentation'] ?? $offer['label'] ?? null,
                'display_name' => $product->catalog_name ?: $product->display_name,
                'provisional' => false,
                'reference_price' => Fixed::money($price),
                'unit_price' => $keepManual ? $line->unit_price : ($price > 0 ? Fixed::money($price) : null),
                'price_state' => $keepManual ? 'manual' : ($price > 0 ? 'registered' : 'pending'),
                'resolved_at' => now(),
                'resolved_by' => $actor->id,
            ];
            InventoryData::update('pos_draft_items', $line->id, $values);
            DB::table('pos_regularization_issues')->where('draft_item_id', $line->id)->where('status', 'open')
                ->update(['status' => 'resolved', 'resolved_by' => $actor->id, 'resolved_at' => now(), 'updated_at' => now()]);
            InventoryData::update('pos_drafts', $draft->id, ['revision' => (int) $draft->revision + 1, 'last_activity_at' => now()]);
            app(AuditService::class)->record($actor->id, 'pos_provisional_linked', 'pos_draft_item', $line->id, [
                'draft_uuid' => $draft->uuid, 'product_id' => $product->id,
                'presentation_id' => $offer['presentation_id'] ?? null, 'price_tier' => $tier,
                'captured_name' => $line->captured_name, 'unit_price' => $values['unit_price'],
            ], ['product_id' => $line->product_id, 'presentation_id' => $line->presentation_id, 'unit_price' => $line->unit_price]);

            return $this->revisionPayload($actor, $draft->id);
        });
    }

    /** Corrects the captured wording; the previous value stays in the audit trail. */
    public function rename(User $actor, string $uuid, int $lineId, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $data = Validator::make($input, ['captured_name' => ['required', 'string', 'max:255']])->validate();

        return DB::transaction(function () use ($actor, $uuid, $lineId, $data) {
            [$draft, $line] = $this->line($actor, $uuid, $lineId, true);
            $name = trim($data['captured_name']);
            $values = ['captured_name' => $name];
            if ($line->product_id === null) {
                $values['display_name'] = $name;
            }
            InventoryData::update('pos_draft_items', $line->id, $values);
            InventoryData::update('pos_drafts', $draft->id, ['revision' => (int) $draft->revision + 1, 'last_activity_at' => now()]);
            app(AuditService::class)->record($actor->id, 'pos_captured_name_corrected', 'pos_draft_item', $line->id,
                ['draft_uuid' => $draft->uuid, 'captured_name' => $name], ['captured_name' => $line->captured_name]);

            return $this->revisionPayload($actor, $draft->id);
        });
    }

    /**
     * Registers a missing presentation through the authorised catalog flow and
     * links the line to it. Requires products.manage, exactly like the catalog.
     */
    public function createPresentation(User $actor, string $uuid, int $lineId, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:255'],
            'price' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'unit' => ['required', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
            'tracks_inventory' => ['sometimes', 'boolean'],
        ])->validate();

        return DB::transaction(function () use ($actor, $uuid, $lineId, $data) {
            [$draft, $line] = $this->line($actor, $uuid, $lineId, true);
            if ($line->product_id === null) {
                throw new InventoryException('Vincula primero el artículo a un producto para agregarle una presentación.', 'PRODUCT_REQUIRED', [], 422);
            }
            $root = Product::findOrFail($line->product_id);
            $root = $root->catalog_parent_id ?: $root->id;
            $data['sku'] = trim((string) ($data['sku'] ?? '')) ?: app(\App\Services\Inventory\ProductCatalogService::class)->generateSku();
            $payload = array_filter([
                'name' => $data['name'], 'sku' => $data['sku'], 'price' => $data['price'], 'unit' => $data['unit'],
                'is_active' => $data['is_active'] ?? true, 'tracks_inventory' => $data['tracks_inventory'] ?? null,
            ], fn ($v) => $v !== null);
            app(ProductPresentationCatalog::class)->save($actor, (int) $root, $payload);
            app(AuditService::class)->record($actor->id, 'pos_presentation_created_from_sale', 'product', (int) $root,
                ['draft_uuid' => $draft->uuid, 'line_id' => $line->id, 'captured_name' => $line->captured_name, 'sku' => $data['sku'], 'name' => $data['name']]);

            return $this->revisionPayload($actor, $draft->id);
        });
    }

    private function line(User $actor, string $uuid, int $lineId, bool $lock = false): array
    {
        $draft = DB::table('pos_drafts')->where('uuid', $uuid)->where('owner_id', $actor->id)->first();
        abort_unless($draft, 404, 'El borrador no existe o pertenece a otro usuario.');
        if (! in_array($draft->status, PosDraftService::EDITABLE, true)) {
            throw new InventoryException('El borrador ya no admite cambios.', 'DRAFT_NOT_EDITABLE', [], 409);
        }
        $query = DB::table('pos_draft_items')->where('id', $lineId)->where('draft_id', $draft->id);
        $line = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($line, 404, 'El renglón no pertenece a este borrador.');

        return [$draft, $line];
    }

    private function revisionPayload(User $actor, int $draftId): array
    {
        $draft = InventoryData::get('pos_drafts', $draftId);

        return app(PosDraftPresenter::class)->present($actor, $draft);
    }
}

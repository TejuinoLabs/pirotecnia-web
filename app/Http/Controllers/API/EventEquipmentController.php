<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Inventory\EventAssetIdentityService;
use App\Services\Inventory\EventKitService;
use Illuminate\Http\Request;

class EventEquipmentController extends Controller
{
    public function asset(Request $r, int $asset, EventAssetIdentityService $s)
    {
        return $this->output($s->show($r->user(), $asset));
    }

    public function uploadPhoto(Request $r, int $asset, EventAssetIdentityService $s)
    {
        $state = $s->show($r->user(), $asset);
        abort_unless($state['allowed_actions']['photo'], 403);
        $data = $r->validate(['request_id' => ['required', 'uuid'], 'expected_version' => ['required', 'integer', 'min:1'], 'file' => ['required', 'file', 'max:10240', 'mimetypes:image/jpeg,image/png,image/webp']]);
        $file = $r->file('file');
        $payload = ['expected_version' => $data['expected_version'], 'sha256' => hash_file('sha256', $file->getRealPath())];
        $created = null;
        try {
            $result = app(\App\Services\Inventory\IdempotencyService::class)->run($r->user()->id, $data['request_id'], 'event-asset:'.$asset.':photo', $payload, function () use ($r, $asset, $s, $data, $file, $payload, &$created) {
                $state = $s->show($r->user(), $asset);
                \App\Services\Mobile\MobileContract::conflict((int) $state['asset']['version'] === (int) $data['expected_version'], 'Cambió el activo; revisa su fotografía.', 'IDENTITY_VERSION_CONFLICT');
                $created = app(\App\Services\Admin\AdminMediaService::class)->upload($file, 'image', $r->user()->id)['id'];
                \App\Services\Inventory\InventoryData::update('inventory_assets', $asset, ['photo_media_id' => $created, 'version' => $data['expected_version'] + 1]);
                app(\App\Services\Inventory\AuditService::class)->record($r->user()->id, 'asset_photo_recorded', 'inventory_asset', $asset, ['photo_media_id' => $created, 'sha256' => $payload['sha256']]);

                return $s->show($r->user(), $asset);
            }, conflictStatus: 409);
        } catch (\Throwable $e) {
            if ($created) {
                foreach (['jpg', 'png', 'webp'] as $extension) {
                    \Illuminate\Support\Facades\Storage::disk('local')->delete('admin-media/'.$created.'.'.$extension);
                }
            }
            throw $e;
        }

        return $this->output($result, $data['request_id']);
    }

    public function photo(Request $r, int $asset, EventAssetIdentityService $s)
    {
        $state = $s->show($r->user(), $asset);
        $media = \Illuminate\Support\Facades\DB::table('admin_media')->where('id', $state['asset']['photo_media_id'])->first();
        abort_unless($media && \Illuminate\Support\Facades\Storage::disk('local')->exists($media->path), 404);

        return \Illuminate\Support\Facades\Storage::disk('local')->response($media->path, 'activo-'.$asset, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Type' => $media->mime_type]);
    }

    public function maintenance(Request $r, int $asset, EventAssetIdentityService $s)
    {
        $data = $r->validate(['request_id' => ['required', 'uuid'], 'expected_version' => ['required', 'integer', 'min:1'], 'location_id' => ['required', 'integer', 'exists:inventory_locations,id'], 'condition' => ['required', 'in:good,maintenance,inspection,damaged'], 'notes' => ['required', 'string', 'max:2000']]);

        return $this->output($s->maintenance($r->user(), $asset, $data), $data['request_id']);
    }

    public function revoke(Request $r, int $tag, EventAssetIdentityService $s)
    {
        $data = $r->validate(['request_id' => ['required', 'uuid'], 'expected_version' => ['required', 'integer', 'min:1'], 'notes' => ['required', 'string', 'max:2000']]);

        return $this->output($s->revoke($r->user(), $tag, $data), $data['request_id']);
    }

    public function options(Request $r)
    {
        $access = app(\App\Services\Inventory\InventoryAccess::class);
        $warehouse = app(\App\Services\Authorization\EventAccess::class)->any($r->user(), 'events.prepare') || app(\App\Services\Authorization\EventAccess::class)->any($r->user(), 'inventory.return') || $access->allows($r->user(), 'equipment.maintenance.manage');
        abort_unless($warehouse || $access->allows($r->user(), 'mobile.receive'), 403);
        $filters = $r->validate(['q' => ['nullable', 'string', 'max:100'], 'event_id' => ['nullable', 'integer', 'exists:events,id'], 'kind' => ['nullable', 'in:people,products,staff']]);
        if (($filters['kind'] ?? null) === 'products') {
            if ($r->filled('event_id')) {
                $access->authorizeEvent($r->user(), 'events.prepare', $r->integer('event_id'));
            } else {
                abort_unless(app(\App\Services\Authorization\EventAccess::class)->any($r->user(), 'events.prepare'), 403);
            }
            $q = \Illuminate\Support\Facades\DB::table('products')->where('active', true)->where('tracks_inventory', true)->where('is_event_usable', true);
            if (filled($filters['q'] ?? null)) {
                $q->where('name', 'like', '%'.$filters['q'].'%');
            }

            return response()->json(\App\Services\Mobile\MobileContract::page($q->orderBy('name')->orderBy('id')->paginate(25, ['id', 'name', 'unit', 'is_returnable', 'requires_document_review', 'tracks_individual_assets', 'hybrid_asset_tracking']), fn ($p) => (array) $p))->header('Cache-Control', 'private, no-store');
        }
        $allStaff = ($filters['kind'] ?? null) === 'staff';
        if ($allStaff) {
            $access->authorize($r->user(), 'inventory.adjust');
        }
        $people = $allStaff ? \App\Models\User::query()->where('users.status', 'active') : app(\App\Services\Authorization\AuthorizationService::class)->usersWithPermission('mobile.receive');
        if (! empty($filters['event_id'])) {
            if ($r->filled('event_id')) {
                $access->authorizeEvent($r->user(), 'events.prepare', $r->integer('event_id'));
            } else {
                abort_unless(app(\App\Services\Authorization\EventAccess::class)->any($r->user(), 'events.prepare'), 403);
            }
            app(\App\Services\AuthorizationScopes\WarehouseScope::class)->event($r->user(), $filters['event_id']);
            $people->whereIn('users.id', \Illuminate\Support\Facades\DB::table('employees as e')->join('employee_event as a', 'a.employee_id', '=', 'e.id')->where('e.status', 'active')->where('a.event_id', $filters['event_id'])->select('e.user_id'));
        }
        if (filled($filters['q'] ?? null)) {
            $people->where('users.name', 'like', '%'.$filters['q'].'%');
        }
        $page = $people->orderBy('users.name')->orderBy('users.id')->paginate(25, ['users.id', 'users.name']);

        return response()->json(['data' => ['people' => $page->items(), 'people_meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage()], 'locations' => $warehouse ? app(\App\Services\AuthorizationScopes\WarehouseScope::class)->locations($r->user(), \Illuminate\Support\Facades\DB::table('inventory_locations'))->when(app(\App\Services\Authorization\AuthorizationService::class)->scoped($r->user()), fn ($q) => $q->whereIn('id', app(\App\Services\Inventory\InventoryAccess::class)->warehouseIds($r->user())))->where('active', true)->orderBy('id')->get(['id', 'name', 'type']) : []]])->header('Cache-Control', 'private, no-store');
    }

    private function output(array $data, ?string $operation = null)
    {
        return response()->json(['data' => $data] + ($operation ? ['operation_id' => $operation] : []))->header('Cache-Control', 'private, no-store');
    }

    private function components(): array
    {
        return ['components' => ['required', 'array', 'max:200'], 'components.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'], 'components.*.quantity' => ['required', 'numeric', 'min:0', 'decimal:0,3']];
    }

    public function template(Request $r, EventKitService $s, ?int $template = null)
    {
        $data = $r->validate(['request_id' => ['required', 'uuid'], 'expected_version' => [$template ? 'required' : 'sometimes', 'integer', 'min:1'], 'name' => ['required', 'string', 'max:150']] + $this->components());

        return $this->output($s->template($r->user(), $data, $template), $data['request_id']);
    }

    public function templates(Request $r, EventKitService $s)
    {
        return response()->json($s->templates($r->user()))->header('Cache-Control', 'private, no-store');
    }

    public function assets(Request $r)
    {
        $access = app(\App\Services\Inventory\InventoryAccess::class);
        abort_unless($access->allows($r->user(), 'inventory.view') || $access->allows($r->user(), 'equipment.maintenance.manage'), 403);
        $data = $r->validate(['q' => ['nullable', 'string', 'max:100']]);
        $q = \Illuminate\Support\Facades\DB::table('inventory_assets as a')->join('products as p', 'p.id', '=', 'a.product_id')->select('a.*', 'p.name', 'p.unit');
        if (app(\App\Services\AuthorizationScopes\WarehouseScope::class)->restricted($r->user())) {
            $q->whereIn('a.location_id', app(\App\Services\AuthorizationScopes\WarehouseScope::class)->ids($r->user()));
        }
        if (filled($data['q'] ?? null)) {
            $q->where(fn ($q) => $q->where('a.code', 'like', '%'.$data['q'].'%')->orWhere('a.serial_number', 'like', '%'.$data['q'].'%')->orWhere('p.name', 'like', '%'.$data['q'].'%'));
        }

        return response()->json(\App\Services\Mobile\MobileContract::page($q->orderBy('a.id')->paginate(25), fn ($a) => \App\Services\Mobile\MobileContract::dates((array) $a)) + ['allowed_actions' => ['individualize' => $access->allows($r->user(), 'inventory.adjust')]])->header('Cache-Control', 'private, no-store');
    }

    public function kits(Request $r, EventKitService $s)
    {
        return response()->json($s->page($r->user(), $r->validate(['history' => ['sometimes', 'boolean']])))->header('Cache-Control', 'private, no-store');
    }

    public function kit(Request $r, int $kit, EventKitService $s)
    {
        return $this->output($s->show($r->user(), $kit));
    }

    public function create(Request $r, EventKitService $s)
    {
        $data = $r->validate(['request_id' => ['required', 'uuid'], 'template_id' => ['required', 'integer', 'exists:event_kit_templates,id'], 'warehouse_location_id' => ['required', 'integer', 'exists:inventory_locations,id'], 'notes' => ['nullable', 'string', 'max:2000']] + $this->components());

        return $this->output($s->create($r->user(), $data), $data['request_id']);
    }

    public function review(Request $r, int $kit, EventKitService $s)
    {
        $data = $r->validate(['request_id' => ['required', 'uuid'], 'expected_version' => ['required', 'integer', 'min:1'], 'condition' => ['required', 'in:good,inspection,damaged,maintenance'], 'notes' => ['required', 'string', 'max:2000']] + $this->components());

        return $this->output($s->review($r->user(), $kit, $data), $data['request_id']);
    }

    public function individualize(Request $r, EventAssetIdentityService $s)
    {
        $data = $r->validate(['request_id' => ['required', 'uuid'], 'product_id' => ['required', 'integer', 'exists:products,id'], 'location_id' => ['required', 'integer', 'exists:inventory_locations,id'], 'expected_quantity' => ['required', 'numeric', 'min:0', 'decimal:0,3'], 'notes' => ['required', 'string', 'max:2000'], 'units' => ['required', 'array', 'min:1', 'max:200'], 'units.*.code' => ['sometimes', 'string', 'max:100', 'distinct'], 'units.*.serial_number' => ['nullable', 'string', 'max:150', 'distinct']]);

        return $this->output($s->individualize($r->user(), $data), $data['request_id']);
    }

    public function tag(Request $r, EventAssetIdentityService $s)
    {
        $data = $r->validate(['request_id' => ['required', 'uuid'], 'asset_id' => ['required_without:kit_id', 'prohibits:kit_id', 'integer', 'exists:inventory_assets,id'], 'kit_id' => ['required_without:asset_id', 'prohibits:asset_id', 'integer', 'exists:event_kits,id'], 'expected_version' => ['required', 'integer', 'min:1'], 'kind' => ['required', 'in:qr,nfc,manual'], 'value' => ['required_if:kind,nfc', 'string', 'max:250'], 'replace_tag_id' => ['sometimes', 'integer', 'exists:inventory_identity_tags,id'], 'notes' => ['required_with:replace_tag_id', 'nullable', 'string', 'max:2000']]);

        return $this->output($s->tag($r->user(), $data), $data['request_id']);
    }

    public function resolve(Request $r, EventAssetIdentityService $s)
    {
        $data = $r->validate(['value' => ['required', 'string', 'max:250']]);

        return $this->output($s->resolve($r->user(), $data['value']));
    }
}

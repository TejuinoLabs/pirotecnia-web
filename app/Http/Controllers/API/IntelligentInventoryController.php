<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\IntelligentInventory\CaptureService;
use App\Services\IntelligentInventory\CatalogResolver;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class IntelligentInventoryController extends Controller
{
    public function __construct(private CaptureService $captures) {}

    public function index(Request $r)
    {
        $this->captures->access($r->user());

        return response()->json(['data' => DB::table('inventory_capture_drafts')->when(! app(InventoryAccess::class)->allows($r->user(), 'inventory.capture.review'), fn ($q) => $q->where(fn ($own) => $own->where('user_id', $r->user()->id)->orWhere(fn ($assigned) => $assigned->where('status', 'confirmed')->where('proposal->responsible_id', $r->user()->id))))->latest('id')->paginate(15)->through(fn ($d) => $this->captures->present($d))]);
    }

    public function store(Request $r)
    {
        return response()->json(['data' => $this->captures->create($r->user(), $r->all())], 201);
    }

    public function show(Request $r, int $draft)
    {
        return response()->json(['data' => $this->captures->present($this->captures->owned($draft, $r->user()))]);
    }

    public function process(Request $r, int $draft)
    {
        $d = $r->validate(['version' => ['required', 'integer', 'min:1'], 'correction' => ['nullable', 'string', 'max:12000']]);

        return response()->json(['data' => $this->captures->process($draft, $r->user(), $d['version'], $d['correction'] ?? null)]);
    }

    public function update(Request $r, int $draft)
    {
        $d = $r->validate(['version' => ['required', 'integer', 'min:1'], 'proposal' => ['required', 'array']]);

        return response()->json(['data' => $this->captures->save($draft, $r->user(), $d['version'], $d['proposal'])]);
    }

    public function confirm(Request $r, int $draft)
    {
        $d = $r->validate(['version' => ['required', 'integer', 'min:1']]);

        return response()->json(['data' => $this->captures->confirm($draft, $r->user(), $d['version'])]);
    }

    public function cancel(Request $r, int $draft)
    {
        $d = $r->validate(['version' => ['required', 'integer', 'min:1']]);

        return response()->json(['data' => $this->captures->cancel($draft, $r->user(), $d['version'])]);
    }

    public function upload(Request $r, int $draft)
    {
        $data = $r->validate(['version' => ['required', 'integer', 'min:1'], 'file' => ['required', 'file', 'max:10240', 'mimetypes:application/pdf,image/jpeg,image/png,image/webp,audio/mpeg,audio/mp4,audio/x-m4a,audio/wav,audio/x-wav,audio/webm,video/webm,audio/ogg,video/mp4']]);
        $file = $r->file('file');
        $mime = $file->getMimeType();
        if (str_starts_with($mime, 'image/')) {
            $size = @getimagesize($file->getRealPath());
            abort_unless($size && $size[0] <= 12000 && $size[1] <= 12000 && $size[0] * $size[1] <= 40000000, 422, 'Imagen demasiado grande o ilegible.');
        }
        $hash = hash_file('sha256', $file->getRealPath());
        $path = null;
        try {
            return DB::transaction(function () use ($draft, $r, $data, $file, $mime, $hash, &$path) {
                $row = $this->captures->owned($draft, $r->user(), true);
                $this->captures->editable($row, $data['version']);
                if (! DB::table('inventory_capture_evidence')->where('draft_id', $draft)->where('sha256', $hash)->exists()) {
                    Data::assert(DB::table('inventory_capture_evidence')->where('draft_id', $draft)->count() < 5, 'Máximo cinco archivos por borrador.');
                    Data::assert(DB::table('inventory_capture_evidence')->where('draft_id', $draft)->sum('size') + $file->getSize() <= 20 * 1024 * 1024, 'Máximo 20 MB de evidencia por captura.');
                    $path = $file->store('inventory-captures/'.$draft, 'local');
                    Data::assert((bool) $path, 'No se pudo almacenar la evidencia.');
                    Data::insert('inventory_capture_evidence', ['draft_id' => $draft, 'path' => $path, 'mime' => $mime, 'size' => $file->getSize(), 'sha256' => $hash]);
                    Data::update('inventory_capture_drafts', $draft, ['version' => $data['version'] + 1, 'status' => 'draft']);
                }

                return response()->json(['data' => $this->captures->present(Data::get('inventory_capture_drafts', $draft))]);
            });
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }
    }

    public function evidence(Request $r, int $evidence)
    {
        $file = Data::get('inventory_capture_evidence', $evidence);
        $draft = Data::get('inventory_capture_drafts', $file->draft_id);
        $this->captures->access($r->user());
        $this->captures->owned($draft->id, $r->user());
        abort_unless(Storage::disk('local')->exists($file->path), 410);

        return Storage::disk('local')->response($file->path, 'evidence-'.$evidence, ['Content-Type' => $file->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function context(Request $r)
    {
        $this->captures->access($r->user());
        $r->validate(['q' => ['nullable', 'string', 'max:255']]);
        $view = app(InventoryAccess::class)->allows($r->user(), 'inventory.view');
        $people = DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')->where('employees.status', 'active')->where('users.status', 'active');
        $events = DB::table('events')->whereNotIn('status', ['closed', 'cancelled']);
        if (! $view) {
            $people->where('users.id', $r->user()->id);
            $events->whereIn('events.id', DB::table('employee_event')->join('employees', 'employees.id', '=', 'employee_id')->where('employees.user_id', $r->user()->id)->select('event_id'));
        }
        $products = Product::where('active', true)->where('tracks_inventory', true);
        if ($r->filled('q')) {
            $products->where('name', 'like', '%'.$r->input('q').'%');
        }
        $custodies = DB::table('inventory_capture_custodies')->whereColumn('returned_quantity', '<', 'quantity');
        if (! $view) {
            $custodies->where('responsible_id', $r->user()->id);
        }

        return response()->json(['data' => [
            'products' => $products->orderBy('name')->limit(500)->get(['id', 'name', 'unit', 'tracks_individual_assets', 'requires_document_review', 'is_returnable']),
            'locations' => DB::table('inventory_locations')->where('active', true)->whereIn('type', ['warehouse', 'stand'])->get(['id', 'name']),
            'people' => $people->distinct()->get(['users.id', 'users.name']),
            'events' => $events->orderBy('event_date')->limit(100)->get(['events.id', 'client_name', 'event_date']),
            'custodies' => $custodies->orderBy('id')->limit(500)->get(),
            'assets' => DB::table('inventory_assets')->when(! $view, fn ($q) => $q->where('responsible_id', $r->user()->id))->orderBy('code')->limit(500)->get(),
            'can_compensate' => app(InventoryAccess::class)->allows($r->user(), 'inventory.adjust'),
            'can_manage' => app(InventoryAccess::class)->allows($r->user(), 'packages.manage'),
            'can_confirm' => collect(['inventory.capture.receive', 'inventory.adjust', 'inventory.dispatch', 'inventory.return'])->contains(fn ($p) => app(InventoryAccess::class)->allows($r->user(), $p)),
        ]]);
    }

    public function alias(Request $r)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'packages.manage');
        $d = $r->validate(['product_id' => ['required', 'integer', 'exists:products,id'], 'name' => ['required', 'string', 'max:255']]);
        $name = CatalogResolver::normalize($d['name']);
        Data::assert($name !== '', 'Alias vacío.');
        abort_if(DB::table('inventory_product_aliases')->where('normalized', $name)->exists(), 422, 'El alias ya existe.');
        $id = Data::insert('inventory_product_aliases', ['product_id' => $d['product_id'], 'normalized' => $name, 'created_by' => $r->user()->id]);
        app(AuditService::class)->record($r->user()->id, 'alias_approved', 'inventory_alias', $id, $d);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function asset(Request $r)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'packages.manage');
        $d = $r->validate(['product_id' => ['required', 'integer', 'exists:products,id'], 'code' => ['required', 'string', 'max:255', 'unique:inventory_assets,code'],
            'serial_number' => ['nullable', 'string', 'max:255', 'unique:inventory_assets,serial_number'], 'brand' => ['nullable', 'string', 'max:255'], 'model' => ['nullable', 'string', 'max:255']]);
        $id = DB::transaction(function () use ($r, $d) {
            $product = Product::whereKey($d['product_id'])->lockForUpdate()->firstOrFail();
            Data::assert($product->is_returnable && $product->tracks_individual_assets && $product->active, 'El catálogo debe estar clasificado como retornable e individual.');
            $id = Data::insert('inventory_assets', $d);
            app(AuditService::class)->record($r->user()->id, 'asset_registered', 'inventory_asset', $id, $d);

            return $id;
        });

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function correction(Request $r, int $draft)
    {
        $data = $r->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);

        return response()->json(['data' => $this->captures->requestCorrection($draft, $r->user(), $data['reason'])]);
    }

    public function compensate(Request $r, int $draft)
    {
        return response()->json(['data' => $this->captures->compensate($draft, $r->user())]);
    }

    public function incident(Request $r, int $draft)
    {
        return response()->json(['data' => $this->captures->incident($draft, $r->user(), $r->all())]);
    }

    public function resolveIncident(Request $r, int $incident)
    {
        $data = $r->validate(['resolution' => ['required', 'string', 'min:5', 'max:2000']]);

        return response()->json(['data' => $this->captures->resolveIncident($incident, $r->user(), $data['resolution'])]);
    }
}

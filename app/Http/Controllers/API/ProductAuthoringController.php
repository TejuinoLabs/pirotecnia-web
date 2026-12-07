<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryTransaction;
use App\Services\Products\ProductAuthoringService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductAuthoringController extends Controller
{
    public function __construct(private ProductAuthoringService $service) {}

    public function page(Request $r, ?int $id = null)
    {
        $this->service->permit($r->user());
        if ($id) {
            $p = Product::findOrFail($id);
            if ($p->catalog_parent_id) {
                return redirect()->route('products.edit', ['id' => $p->catalog_parent_id]);
            }
        }

        return view('panel.products.authoring', ['productId' => $id]);
    }

    public function context(Request $r)
    {
        return ['data' => $this->service->context($r->user())];
    }

    public function show(Request $r, int $id)
    {
        return ['data' => $this->service->project($r->user(), $id)];
    }

    public function save(Request $r, int $id, string $section)
    {
        return ['data' => $this->service->saveSection($r->user(), $id, $section, $r->all())];
    }

    public function validateSection(Request $r, string $section)
    {
        return ['data' => $this->service->validateSection($r->user(), $section, $r->all())];
    }

    public function drafts(Request $r)
    {
        $r->validate(['product_id' => ['nullable', 'integer', 'exists:products,id']]);

        return ['data' => $this->service->drafts($r->user(), $r->filled('product_id') ? $r->integer('product_id') : null)];
    }

    public function draft(Request $r, string $uuid)
    {
        return ['data' => $this->service->draft($r->user(), $uuid)];
    }

    public function saveDraft(Request $r, string $uuid)
    {
        return ['data' => $this->service->saveDraft($r->user(), $uuid, $r->all())];
    }

    public function publish(Request $r, string $uuid)
    {
        return ['data' => $this->service->publish($r->user(), $uuid, $r->all())];
    }

    public function history(Request $r, int $id)
    {
        return ['data' => $this->service->history($r->user(), $id, $r->integer('page', 1))];
    }

    public function media(Request $r)
    {
        $this->service->permit($r->user());
        $v = $r->validate(['file' => ['required', 'file', 'max:10240']]);

        return response()->json(app(\App\Services\Admin\AdminMediaService::class)->upload($r->file('file'), 'image', $r->user()->id), 201);
    }

    public function attributeRoles(Request $r, int $definition)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'rules.manage');
        abort_unless(DB::table('attribute_definitions')->where('id', $definition)->exists(), 404);
        $v = $r->validate(['role_ids' => ['present', 'array', 'max:100'], 'role_ids.*' => ['required', 'integer', 'distinct', 'exists:product_roles,id']]);
        app(InventoryTransaction::class)->run(function () use ($definition, $v, $r) {
            DB::table('product_attribute_roles')->where('attribute_definition_id', $definition)->delete();
            foreach ($v['role_ids'] as $role) {
                DB::table('product_attribute_roles')->insert(['attribute_definition_id' => $definition, 'product_role_id' => $role]);
            }
            app(\App\Services\Inventory\AuditService::class)->record($r->user()->id, 'attribute_roles_updated', 'attribute_definition', $definition, $v);
        });

        return ['data' => ['role_ids' => $v['role_ids']]];
    }
}

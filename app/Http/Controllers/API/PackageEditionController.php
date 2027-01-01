<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Product;
use App\Models\ProductPresentation;
use App\Services\Packages\PackageConfiguration;
use App\Services\Packages\PackageEditions;
use Illuminate\Http\Request;

class PackageEditionController extends Controller
{
    public function index(Request $r, PackageEditions $service)
    {
        $service->authorize($r->user());
        $v = $r->validate(['q' => 'nullable|string|max:255', 'kind' => 'nullable|in:standard,specific,configurable,custom', 'status' => 'nullable|in:active,draft,inactive,archived', 'public' => 'nullable|in:0,1', 'page' => 'sometimes|integer|min:1']);
        $q = Package::query()->with('commercialProfile')->when(filled($v['q'] ?? null), fn ($q) => $q->where('name', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $v['q']).'%'))->when($v['kind'] ?? null, fn ($q, $kind) => $q->where('package_kind', $kind))->when($v['status'] ?? null, fn ($q, $status) => $q->where('status', $status));
        if (isset($v['public'])) {
            if ($v['public'] === '1') {
                $q->whereHas('commercialProfile', fn ($q) => $q->where('status', 'published'));
            } else {
                $q->whereDoesntHave('commercialProfile', fn ($q) => $q->where('status', 'published'));
            }
        }
        $page = $q->orderBy('name')->orderBy('id')->paginate(25);
        $page->through(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'kind' => $p->package_kind ?? 'legacy', 'price' => (string) $p->price, 'status' => $p->status, 'public' => $p->commercialProfile?->status === 'published', 'category' => $p->commercialProfile?->visual_category, 'updated_at' => $p->updated_at, 'current_version_id' => $p->current_version_id, 'url' => route('packages.edit', $p->id)]);

        return response()->json($page)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $r, int $package, PackageEditions $s)
    {
        return $this->result($s->show($r->user(), $package));
    }

    public function create(Request $r, PackageEditions $s)
    {
        return $this->result($s->save($r->user(), null, $r->all()), $r->input('request_id'));
    }

    public function save(Request $r, int $package, PackageEditions $s)
    {
        return $this->result($s->save($r->user(), $package, $r->all()), $r->input('request_id'));
    }

    public function action(Request $r, int $package, string $action, PackageEditions $s)
    {
        $data = match ($action) {
            'rebase' => $s->rebase($r->user(), $package, $r->all()),'publish' => $s->publish($r->user(), $package, $r->all()),'duplicate' => $s->duplicate($r->user(), $package, $r->all()),'archive' => $s->archive($r->user(), $package, $r->all()),default => abort(404)
        };

        return $this->result($data, $r->input('request_id'));
    }

    public function version(Request $r, int $package, int $version, PackageEditions $s)
    {
        $s->authorize($r->user());
        $v = PackageVersion::whereKey($version)->where('package_id', $package)->firstOrFail();

        return $this->result(['version' => $v->only(['id', 'number', 'status', 'created_at', 'published_at', 'created_by', 'published_by']), 'content' => app(PackageConfiguration::class)->editable($v->content)]);
    }

    public function products(Request $r, PackageEditions $s)
    {
        $s->authorize($r->user());
        $v = $r->validate(['q' => 'nullable|string|max:255', 'page' => 'sometimes|integer|min:1']);
        $page = app(\App\Services\Products\ProductSearch::class)->apply(Product::where('active', true), $v['q'] ?? '')->orderBy('name')->paginate(20);
        $presentations = ProductPresentation::whereIn('inventory_product_id', $page->pluck('id'))->where('is_active', true)->get()->groupBy('inventory_product_id');
        $page->through(fn ($p) => ['id' => $p->id, 'name' => $p->display_name, 'sku' => $p->sku, 'unit' => $p->unit, 'returnable' => (bool) $p->is_returnable, 'presentations' => ($presentations[$p->id] ?? collect())->map(fn ($v) => ['id' => $v->id, 'name' => $v->name])->all()]);

        return $this->result($page->toArray());
    }

    public function preview(Request $r, int $package, PackageEditions $service)
    {
        $state = $service->show($r->user(), $package);
        $c = $state['content']['commercial'];
        $profile = \App\Models\WebsiteCommercialProfile::where('package_id', $package)->with(['media', 'eventTypes'])->first();
        $data = $profile ? app(\App\Services\Website\Organizer\PackageShowcase::class)->project($profile, true) : ['id' => null, 'package_id' => $package, 'event_types' => [], 'media' => [], 'features' => [], 'cover' => null, 'video' => null];
        $priceProfile = new \App\Models\WebsiteCommercialProfile(['price_mode' => $c['price_mode'], 'show_price' => in_array($c['price_mode'], ['fixed', 'from']), 'price_cents' => $c['price'] === null ? null : \App\Services\Commercial\Fixed::parse($c['price'])]);
        $data = array_replace($data, ['name' => $c['name'], 'summary' => $c['summary'] ?? null, 'description' => $c['description'] ?? null, 'commercial_terms' => $c['terms'] ?? null, 'duration' => $c['duration'] ?? null, 'price' => \App\Services\Website\Organizer\CommercialPrice::project($priceProfile), 'options' => collect($state['content']['options'])->where('active', true)->map(fn ($o) => collect($o)->only(['key', 'kind', 'group', 'name', 'description', 'required'])->all() + ['price_delta_cents' => in_array($c['price_mode'], ['fixed', 'from']) ? \App\Services\Commercial\Fixed::parse($o['price_delta'], signed: true) : null])->all(), 'url' => url()->current()]);

        return response()->view('public-site.organizer.package', ['profile' => $data, 'related' => collect(), 'preview' => true])->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    private function result(array $data, ?string $id = null)
    {
        return response()->json(['data' => $data] + ($id ? ['operation_id' => $id] : []))->header('Cache-Control', 'private, no-store');
    }
}

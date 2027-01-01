<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVisualEffect;
use App\Models\ShowDesign;
use App\Models\ShowDesignTemplate;
use App\Services\Authorization\AuthorizationService;
use App\Services\Authorization\EventAccess;
use App\Services\Shows\ShowDesigner;
use App\Services\Shows\VisualEffects;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class ShowDesignController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('viewAny', ShowDesign::class);
        abort_unless(Schema::hasTable('show_designs'), 503, 'Actualiza el esquema del diseñador de espectáculos.');

        return response()->view('panel.shows.index')->header('Cache-Control', 'private, no-store');
    }

    public function editor(Request $request, ShowDesign $design)
    {
        return response()->view('panel.shows.editor', ['initial' => app(ShowDesigner::class)->show($request->user(), $design), 'presentation' => $request->routeIs('shows.presentation')])->header('Cache-Control', 'private, no-store');
    }

    public function listing(Request $request, ShowDesigner $service)
    {
        $v = $request->validate(['q' => 'nullable|string|max:100', 'status' => 'nullable|in:draft,review,approved,archived', 'page' => 'nullable|integer|min:1']);
        $query = $service->query($request->user())->when($v['q'] ?? null, fn ($q, $text) => $q->where('name', 'like', '%'.$text.'%'))->when($v['status'] ?? null, fn ($q, $status) => $q->where('status', $status));
        $rows = $query->orderByDesc('updated_at')->paginate(20);
        $events = DB::table('events')->whereIn('id', $rows->pluck('event_id')->filter())->pluck('date', 'id');
        $packages = DB::table('packages')->whereIn('id', $rows->pluck('package_id')->filter())->pluck('name', 'id');
        $authors = DB::table('users')->whereIn('id', $rows->pluck('created_by'))->pluck('name', 'id');
        $rows->setCollection($rows->getCollection()->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'event' => $d->event_id ? 'Evento #'.$d->event_id.' · '.($events[$d->event_id] ?? '') : null, 'package' => $packages[$d->package_id] ?? null, 'author' => $authors[$d->created_by] ?? '', 'created_at' => $d->created_at->toIso8601String(), 'updated_at' => $d->updated_at->toIso8601String(), 'duration_ms' => $d->duration_ms, 'status' => $d->status, 'revision' => $d->revision, 'thumbnail_url' => $d->thumbnail_path ? route('shows.thumbnail', $d) : null, 'url' => route('shows.editor', $d), 'presentation_url' => route('shows.presentation', $d)]));

        return $this->json(['designs' => $rows, 'can_create' => Gate::allows('create', ShowDesign::class)]);
    }

    public function context(Request $request)
    {
        Gate::authorize('viewAny', ShowDesign::class);
        $v = $request->validate(['q' => 'nullable|string|max:100', 'event_id' => 'nullable|integer|exists:events,id', 'package_id' => 'nullable|integer|exists:packages,id']);
        app(ShowDesigner::class)->related($request->user(), $v);
        $auth = app(AuthorizationService::class);
        $events = DB::table('events')->where(fn ($q) => $q->whereIn('id', app(EventAccess::class)->ids($request->user(), 'events.view'))->orWhereIn('id', app(EventAccess::class)->ids($request->user(), 'events.view_assigned')))->when($v['q'] ?? null, fn ($q, $text) => $q->where('id', ctype_digit($text) ? (int) $text : -1))->orderByDesc('id')->limit(30)->get(['id', 'date']);
        $products = $auth->allows($request->user(), 'products.view') ? Product::where('active', true)->when($v['q'] ?? null, fn ($q, $text) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$text.'%')->orWhere('sku', 'like', '%'.$text.'%')))->orderBy('name')->limit(40)->get(['id', 'name', 'sku']) : collect();
        $related = [];
        if ($v['event_id'] ?? null) {
            $related = DB::table('event_requirements')->where('event_id', $v['event_id'])->whereNotNull('product_id')->pluck('product_id')->all();
            if (Schema::hasTable('event_physical_preparation_items')) {
                $related = array_merge($related, DB::table('event_physical_preparation_items as p')->join('event_requirements as r', 'r.id', '=', 'p.event_requirement_id')->where('r.event_id', $v['event_id'])->pluck('p.product_id')->all());
            }
        }
        if ($v['package_id'] ?? null) {
            $related = array_merge($related, DB::table('package_requirements')->where('package_id', $v['package_id'])->where('active', true)->whereNotNull('product_id')->pluck('product_id')->all());
        }

        return $this->json(['events' => $events, 'packages' => $auth->allows($request->user(), 'packages.view') ? DB::table('packages')->orderBy('name')->limit(100)->get(['id', 'name']) : [], 'products' => $products, 'related_products' => $auth->allows($request->user(), 'products.view') ? Product::whereIn('id', array_unique($related))->orderBy('name')->get(['id', 'name', 'sku']) : [], 'effect_categories' => \App\Services\Shows\VisualEffects::CATEGORIES, 'effect_kinds' => \App\Services\Shows\Effects\EffectDefinition::KINDS, 'builder_available' => Schema::hasTable('effect_media_files'), 'decoder_available' => class_exists(\Imagick::class), 'can_create' => Gate::allows('create', ShowDesign::class), 'can_manage_effects' => Gate::allows('manageEffects', ShowDesign::class)]);
    }

    public function show(Request $request, ShowDesign $design, ShowDesigner $service)
    {
        return $this->json($service->show($request->user(), $design));
    }

    public function store(Request $request, ShowDesigner $service)
    {
        return $this->json($service->create($request->user(), $request->all()), 201);
    }

    public function save(Request $request, ShowDesign $design, ShowDesigner $service)
    {
        return $this->json($service->save($request->user(), $design->id, $request->all()));
    }

    public function versions(ShowDesign $design)
    {
        Gate::authorize('view', $design);

        return $this->json(DB::table('show_design_versions')->where('show_design_id', $design->id)->orderByDesc('revision')->limit(30)->get(['revision', 'created_by', 'created_at']));
    }

    public function restore(Request $request, ShowDesign $design, int $revision, ShowDesigner $service)
    {
        $v = $request->validate(['request_id' => 'required|uuid', 'expected_revision' => 'required|integer|min:1']);

        return $this->json($service->restore($request->user(), $design, $revision, $v));
    }

    public function thumbnail(ShowDesign $design)
    {
        Gate::authorize('view', $design);
        abort_unless($design->thumbnail_path && Storage::disk('local')->exists($design->thumbnail_path), 404);

        return response()->file(Storage::disk('local')->path($design->thumbnail_path), ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-cache', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function effects(Request $request, VisualEffects $service)
    {
        Gate::authorize('viewAny', ShowDesign::class);
        $v = $request->validate(['q' => 'nullable|string|max:100', 'category' => 'nullable|in:'.implode(',', VisualEffects::CATEGORIES), 'product_id' => 'nullable|integer|min:1', 'inactive' => 'sometimes|boolean', 'page' => 'nullable|integer|min:1', 'kind' => 'nullable|in:'.implode(',', \App\Services\Shows\Effects\EffectDefinition::KINDS), 'favorites' => 'sometimes|boolean']);
        $modern = Schema::hasTable('effect_media_files');
        $query = ProductVisualEffect::query();
        if ($modern) {
            $query->with(['mediaFiles', 'components'])->when(! ($v['favorites'] ?? false), fn ($q) => $q->whereNull('superseded_by'))->when($v['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind))->when($v['favorites'] ?? false, fn ($q) => $q->whereIn('id', DB::table('effect_favorites')->where('user_id', $request->user()->id)->select('effect_id')));
        }
        $rows = $query->when(! ($v['inactive'] ?? false), fn ($q) => $q->where('active', true))->when($v['q'] ?? null, fn ($q, $text) => $q->where('name', 'like', '%'.$text.'%'))->when($v['category'] ?? null, fn ($q, $category) => $q->where('category', $category))->when($v['product_id'] ?? null, fn ($q, $id) => $q->where('product_id', $id))->orderBy('name')->paginate(24);
        $products = DB::table('products')->whereIn('id', $rows->pluck('product_id')->filter())->pluck('name', 'id');
        $favorites = $modern ? DB::table('effect_favorites')->where('user_id', $request->user()->id)->whereIn('effect_id', $rows->pluck('id'))->pluck('effect_id')->all() : [];
        $rows->setCollection($rows->getCollection()->map(fn ($e) => $service->project($e, false) + ['product_name' => $products[$e->product_id] ?? null, 'favorite' => in_array($e->id, $favorites)]));

        return $this->json($rows);
    }

    public function starters(VisualEffects $service)
    {
        Gate::authorize('viewAny', ShowDesign::class);

        return $this->json($service->starters());
    }

    public function installStarter(Request $request, string $key, VisualEffects $service)
    {
        $v = $request->validate(['request_id' => 'required|uuid']);

        return $this->json($service->starter($request->user(), $key, $v['request_id']), 201);
    }

    public function effect(ProductVisualEffect $effect, VisualEffects $service)
    {
        Gate::authorize('viewAny', ShowDesign::class);

        return $this->json($service->project($effect));
    }

    public function upload(Request $request, VisualEffects $service)
    {
        $request->validate(['animation' => 'required|file|max:5120']);

        return $this->json($service->upload($request->user(), $request->file('animation'), $request->all()), 201);
    }

    public function updateEffect(Request $request, ProductVisualEffect $effect, VisualEffects $service)
    {
        Gate::authorize('manageEffects', ShowDesign::class);
        $input = array_replace(app(\App\Services\Shows\Effects\EffectBuilder::class)->capture($effect), $request->all());

        return $this->json(app(\App\Services\Shows\Effects\EffectBuilder::class)->save($request->user(), $input, null, $effect));
    }

    public function effectFile(ProductVisualEffect $effect, string $file)
    {
        Gate::authorize('viewAny', ShowDesign::class);
        if (in_array($file, ['pcm', 'image', 'original', 'thumbnail'], true) && isset($effect->kind)) {
            if ($media = $effect->mediaFiles()->where('role', $file)->first()) {
                abort_unless(Storage::disk('local')->exists($media->path), 404);
                if ($file === 'original') {
                    return response()->download(Storage::disk('local')->path($media->path), 'recurso-original.'.(['audio/wav' => 'wav', 'audio/mpeg' => 'mp3', 'audio/ogg' => 'ogg'][$media->mime] ?? 'bin'), ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store']);
                }

                return response()->file(Storage::disk('local')->path($media->path), ['Content-Type' => $media->mime, 'Cache-Control' => 'private, max-age=86400, immutable', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"])->setPrivate();
            }
        }
        abort_unless(in_array($file, ['source', 'thumbnail']) || (preg_match('/^atlas-(\d+)$/D', $file, $match) && (int) $match[1] < $effect->atlas_count), 404);
        $path = $effect->directory.'/'.($file === 'source' ? 'source.gif' : $file.'.png');
        abort_unless(Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), ['Content-Type' => $file === 'source' ? 'image/gif' : 'image/png', 'Cache-Control' => 'private, max-age=86400, immutable', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"])->setPrivate();
    }

    public function templates(Request $request, ShowDesigner $service)
    {
        Gate::authorize('viewAny', ShowDesign::class);

        return $this->json(ShowDesignTemplate::where('active', true)->orderByDesc('id')->limit(100)->get(['id', 'name', 'composition']));
    }

    public function template(Request $request, ShowDesigner $service)
    {
        return $this->json($service->template($request->user(), $request->all()), 201);
    }

    private function json(mixed $data, int $status = 200)
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }
}

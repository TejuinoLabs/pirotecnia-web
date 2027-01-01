<?php

namespace App\Services\Shows;

use App\Models\ShowDesign;
use App\Models\ShowDesignTemplate;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Authorization\EventAccess;
use App\Services\Inventory\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Visual-only transactions. Never calls stock, event preparation, contracts or payment operations. */
final class ShowDesigner
{
    public function query(User $actor)
    {
        Gate::forUser($actor)->authorize('viewAny', ShowDesign::class);
        $access = app(EventAccess::class);
        $query = ShowDesign::query()->where(fn ($q) => $q->whereNull('event_id')->orWhereIn('event_id', $access->ids($actor, 'events.view'))->orWhereIn('event_id', $access->ids($actor, 'events.view_assigned')));
        if (! app(AuthorizationService::class)->allows($actor, 'packages.view')) {
            $query->whereNull('package_id');
        }

        return $query;
    }

    public function related(User $actor, array $document): void
    {
        if ($document['event_id'] ?? null) {
            $event = app(EventAccess::class);
            abort_unless($event->allows($actor, 'events.view', $document['event_id']) || $event->allows($actor, 'events.view_assigned', $document['event_id']), 403, 'No tienes acceso al evento relacionado.');
        }
        if ($document['package_id'] ?? null) {
            app(AuthorizationService::class)->authorize($actor, 'packages.view');
        }
    }

    public function show(User $actor, ShowDesign $design): array
    {
        Gate::forUser($actor)->authorize('view', $design);
        $tracks = DB::table('show_design_tracks')->where('show_design_id', $design->id)->orderBy('position')->get(['id', 'name', 'position', 'color'])->map(fn ($r) => (array) $r)->all();
        $items = DB::table('show_design_items')->where('show_design_id', $design->id)->orderBy('z_index')->orderBy('id')->get()->map(function ($row) {
            $item = (array) $row;
            unset($item['show_design_id'], $item['created_at'], $item['updated_at']);
            foreach (['x', 'y', 'rotation', 'scale', 'opacity', 'anchor_x', 'anchor_y', 'gain'] as $key) {
                $item[$key] = (float) $item[$key];
            }
            foreach (['visible', 'locked', 'flip_x', 'muted'] as $key) {
                $item[$key] = (bool) $item[$key];
            }

            return $item;
        })->all();
        $document = ['name' => $design->name, 'event_id' => $design->event_id, 'package_id' => $design->package_id, 'status' => $design->status, 'duration_ms' => $design->duration_ms, 'settings' => $design->settings, 'tracks' => $tracks, 'items' => $items];

        return ['id' => $design->id, 'revision' => $design->revision, 'current_revision' => $design->revision, 'document' => $document, 'updated_at' => $design->updated_at->toIso8601String(), 'can_edit' => Gate::forUser($actor)->allows('update', $design), 'can_approve' => Gate::forUser($actor)->allows('approve', $design), 'can_manage_effects' => Gate::forUser($actor)->allows('manageEffects', ShowDesign::class), 'presentation_url' => route('shows.presentation', $design), 'editor_url' => route('shows.editor', $design)];
    }

    public function create(User $actor, array $input): array
    {
        Gate::forUser($actor)->authorize('create', ShowDesign::class);
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'name' => 'required|string|max:160', 'event_id' => 'nullable|integer|exists:events,id', 'package_id' => 'nullable|integer|exists:packages,id', 'source_id' => 'nullable|integer|exists:show_designs,id|prohibits:template_id', 'source_revision' => 'required_with:source_id|integer|min:1', 'template_id' => 'nullable|integer|exists:show_design_templates,id'])->validate();
        $this->related($actor, $v);
        $hash = hash('sha256', json_encode($v, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $v, $hash) {
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
            if ($old = ShowDesign::where('created_by', $actor->id)->where('request_id', $v['request_id'])->first()) {
                abort_unless(hash_equals($old->request_hash, $hash), 409, 'La solicitud de creación corresponde a otro diseño.');

                return $this->show($actor, $old);
            }
            $document = ['name' => trim($v['name']), 'event_id' => $v['event_id'] ?? null, 'package_id' => $v['package_id'] ?? null, 'status' => 'draft', 'duration_ms' => 30000, 'settings' => ShowDocument::settings(), 'tracks' => [['id' => (string) Str::uuid(), 'name' => 'Pista 1', 'position' => 0, 'color' => '#d90083']], 'items' => []];
            if ($v['source_id'] ?? null) {
                $source = ShowDesign::whereKey($v['source_id'])->lockForUpdate()->firstOrFail();
                $saved = $this->show($actor, $source);
                abort_unless($source->revision === (int) $v['source_revision'], 409, 'El diseño de origen cambió. Recárgalo antes de duplicarlo.');
                $copy = $saved['document'];
                $document = array_replace($document, array_intersect_key($copy, array_flip(['duration_ms', 'settings', 'tracks', 'items'])));
            } elseif ($v['template_id'] ?? null) {
                $template = ShowDesignTemplate::whereKey($v['template_id'])->where('active', true)->firstOrFail();
                $document = array_replace($document, $template->composition);
            }
            $document = $this->newIds($document);
            $document = app(ShowDocument::class)->validate($document);
            $design = ShowDesign::create(array_diff_key($document, ['tracks' => true, 'items' => true]) + ['revision' => 1, 'created_by' => $actor->id, 'updated_by' => $actor->id, 'request_id' => $v['request_id'], 'request_hash' => $hash]);
            $this->rows($design, $document);
            $this->version($actor, $design, $document, $v['request_id'], $hash);
            app(AuditService::class)->record($actor->id, 'show_design_created', 'show_design', $design->id, ['revision' => 1]);

            return $this->show($actor, $design);
        }, 3);
    }

    public function save(User $actor, int $id, array $input, ?array $historical = null): array
    {
        $design = ShowDesign::findOrFail($id);
        Gate::forUser($actor)->authorize('update', $design);
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'expected_revision' => 'required|integer|min:1', 'document' => 'required|array:name,event_id,package_id,status,duration_ms,settings,tracks,items', 'thumbnail' => 'nullable|string|max:280000'])->validate();
        $hash = hash('sha256', json_encode($v, JSON_THROW_ON_ERROR));
        $thumbnail = null;
        try {
            return DB::transaction(function () use ($actor, $id, $v, $hash, &$thumbnail, $historical) {
                $design = ShowDesign::whereKey($id)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor)->authorize('update', $design);
                if ($old = DB::table('show_design_versions')->where('created_by', $actor->id)->where('request_id', $v['request_id'])->first()) {
                    abort_unless((int) $old->show_design_id === $id && hash_equals($old->request_hash, $hash), 409, 'La solicitud ya corresponde a otro guardado.');
                    $snapshot = json_decode($old->snapshot, true, flags: JSON_THROW_ON_ERROR);

                    return array_replace($this->show($actor, $design), ['revision' => (int) $old->revision, 'document' => $snapshot['document']]);
                }
                abort_unless($design->revision === (int) $v['expected_revision'], 409, 'El diseño cambió en otra sesión. Conservamos tu borrador; recarga o guárdalo como una nueva versión.');
                $existing = DB::table('show_design_items')->where('show_design_id', $id)->pluck('effect_id', 'id')->map(fn ($value) => (int) $value)->all();
                $document = app(ShowDocument::class)->validate($v['document'], $historical ?? $existing);
                $this->related($actor, $document);
                if ($document['status'] === 'approved') {
                    Gate::forUser($actor)->authorize('approve', $design);
                }
                if (! empty($v['thumbnail'])) {
                    $thumbnail = $this->thumbnail($v['thumbnail']);
                }
                $this->rows($design, $document);
                $design->fill(array_diff_key($document, ['tracks' => true, 'items' => true]));
                $design->revision++;
                $design->updated_by = $actor->id;
                if ($thumbnail) {
                    $design->thumbnail_path = $thumbnail;
                }
                $design->save();
                $this->version($actor, $design, $document, $v['request_id'], $hash);
                app(AuditService::class)->record($actor->id, 'show_design_saved', 'show_design', $id, ['revision' => $design->revision, 'items' => count($document['items']), 'status' => $design->status]);

                return $this->show($actor, $design);
            }, 3);
        } finally {
            if ($thumbnail && ! ShowDesign::where('thumbnail_path', $thumbnail)->exists()) {
                Storage::disk('local')->delete($thumbnail);
            }
        }
    }

    public function restore(User $actor, ShowDesign $design, int $revision, array $input): array
    {
        Gate::forUser($actor)->authorize('update', $design);
        $version = DB::table('show_design_versions')->where('show_design_id', $design->id)->where('revision', $revision)->firstOrFail();
        $doc = json_decode($version->snapshot, true, flags: JSON_THROW_ON_ERROR)['document'];
        $doc['status'] = 'draft';
        $historical = array_column($doc['items'], 'effect_id', 'id');

        return $this->save($actor, $design->id, array_replace($input, ['document' => $doc]), $historical);
    }

    public function template(User $actor, array $input): array
    {
        Gate::forUser($actor)->authorize('create', ShowDesign::class);
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'name' => 'required|string|max:160', 'document' => 'required|array:name,event_id,package_id,status,duration_ms,settings,tracks,items'])->validate();
        $hash = hash('sha256', json_encode($v, JSON_THROW_ON_ERROR));
        $doc = app(ShowDocument::class)->validate($v['document']);
        $composition = array_intersect_key($doc, array_flip(['duration_ms', 'settings', 'tracks', 'items']));

        return DB::transaction(function () use ($actor, $v, $hash, $composition) {
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
            $template = ShowDesignTemplate::where('created_by', $actor->id)->where('request_id', $v['request_id'])->first();
            if ($template) {
                abort_unless(hash_equals($template->request_hash, $hash), 409, 'Esta solicitud ya corresponde a otra plantilla.');
            } else {
                $template = ShowDesignTemplate::create(['name' => trim($v['name']), 'created_by' => $actor->id, 'request_id' => $v['request_id'], 'request_hash' => $hash, 'composition' => $composition]);
            }

            return ['id' => $template->id, 'name' => $template->name, 'composition' => $template->composition];
        }, 3);
    }

    private function rows(ShowDesign $design, array $document): void
    {
        $now = now();
        foreach (['tracks' => 'show_design_tracks', 'items' => 'show_design_items'] as $key => $table) {
            abort_if(DB::table($table)->whereIn('id', array_column($document[$key], 'id'))->where('show_design_id', '!=', $design->id)->exists(), 409, 'Una instancia o pista pertenece a otro diseño. Duplica la composición para obtener sus propios identificadores.');
        }
        DB::table('show_design_items')->where('show_design_id', $design->id)->whereNotIn('id', array_column($document['items'], 'id'))->delete();
        foreach ($document['tracks'] as $track) {
            DB::table('show_design_tracks')->updateOrInsert(['id' => $track['id'], 'show_design_id' => $design->id], $track + ['created_at' => $now, 'updated_at' => $now]);
        }
        foreach ($document['items'] as $item) {
            DB::table('show_design_items')->updateOrInsert(['id' => $item['id'], 'show_design_id' => $design->id], $item + ['created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('show_design_tracks')->where('show_design_id', $design->id)->whereNotIn('id', array_column($document['tracks'], 'id'))->delete();
    }

    private function version(User $actor, ShowDesign $design, array $document, string $request, string $hash): void
    {
        DB::table('show_design_versions')->insert(['show_design_id' => $design->id, 'revision' => $design->revision, 'created_by' => $actor->id, 'request_id' => $request, 'request_hash' => $hash, 'snapshot' => json_encode(['document' => $document, 'thumbnail_path' => $design->thumbnail_path], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function newIds(array $document): array
    {
        $map = [];
        $groups = [];
        foreach ($document['tracks'] as &$track) {
            $old = $track['id'];
            $track['id'] = (string) Str::uuid();
            $map[$old] = $track['id'];
        }unset($track);
        foreach ($document['items'] as &$item) {
            $item['id'] = (string) Str::uuid();
            $item['track_id'] = $map[$item['track_id']];
            if ($item['group_id'] ?? null) {
                $groups[$item['group_id']] ??= (string) Str::uuid();
                $item['group_id'] = $groups[$item['group_id']];
            }
        }unset($item);

        return $document;
    }

    private function thumbnail(string $value): string
    {
        abort_unless(preg_match('/^data:image\/png;base64,([a-zA-Z0-9+\/=]+)$/D', $value, $match), 422, 'La miniatura debe ser PNG.');
        $bytes = base64_decode($match[1], true);
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        abort_unless($info && $info[2] === IMAGETYPE_PNG && $info[0] <= 640 && $info[1] <= 360, 422, 'La miniatura supera 640 × 360 o no es PNG.');
        $image = @imagecreatefromstring($bytes);
        abort_unless($image, 422, 'La miniatura no se pudo leer.');
        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);
        $path = 'show-design-covers/'.Str::uuid().'.png';
        abort_unless(Storage::disk('local')->put($path, $png), 503, 'No se pudo conservar la miniatura.');

        return $path;
    }
}

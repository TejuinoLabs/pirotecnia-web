<?php

namespace App\Services\Packages;

use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\User;
use App\Models\WebsiteCommercialProfile;
use App\Services\Admin\AdminMediaService;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryTransaction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Private durable import, explicit duplicate decisions, then a separate public decision. */
final class PackageCatalogImport
{
    public function authorize(User $actor): void
    {
        app(PackageEditions::class)->authorize($actor);
        abort_unless(Schema::hasTable('package_catalog_imports') && Schema::hasColumn('website_commercial_profiles', 'package_projection'), 503, 'Actualiza el esquema para importar catálogos PDF.');
    }

    public static function nameKey(string $name): string
    {
        $name = preg_replace('/^paquete\s+/iu', '', Str::squish($name));

        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($name))));
    }

    public function upload(User $actor, UploadedFile $file, string $id): array
    {
        $this->authorize($actor);
        Validator::make(['document' => $file, 'request_id' => $id], ['document' => 'required|file|mimes:pdf|max:5120', 'request_id' => 'required|uuid'])->validate();
        $hash = hash_file('sha256', $file->getRealPath());
        if ($known = DB::table('package_catalog_imports')->where('id', $id)->first()) {
            abort_unless($known->created_by === $actor->id, 404);
            abort_unless(hash_equals($known->sha256, $hash), 409, 'La clave de carga pertenece a otro archivo.');

            return $this->show($actor, $id);
        }
        $folder = 'package-catalog-imports/'.Str::uuid();
        $path = $folder.'/source.pdf';
        abort_unless(Storage::disk('local')->put($path, file_get_contents($file->getRealPath())), 422, 'No se pudo guardar el catálogo.');
        try {
            $data = app(PackageCatalogReader::class)->read(Storage::disk('local')->path($path));
            $cover = null;
            if (! empty($data['cover_bytes'])) {
                $cover = $folder.'/cover.png';
                abort_unless(Storage::disk('local')->put($cover, $data['cover_bytes']), 422, 'No se pudo conservar la portada.');
            }
            unset($data['cover_bytes']);
            $filename = Str::lower(Str::ascii($file->getClientOriginalName()));
            $wedding = (bool) preg_match('/\bbodas?\b/', $filename);
            $xv = (bool) preg_match('/\bxv\b/', $filename);
            $data['event_types'] = \App\Models\EventType::orderBy('name')->get(['id', 'name'])->filter(function ($type) use ($wedding, $xv) {
                $key = self::nameKey($type->name);

                return ($wedding && in_array($key, ['boda', 'bodas'])) || ($xv && preg_match('/^xv(?:\s|$)/', $key));
            })->values()->toArray();

            // Stable operation ID makes a lost upload response recoverable, without deduplicating future intentional imports.
            $inserted = DB::table('package_catalog_imports')->insertOrIgnore(['id' => $id, 'created_by' => $actor->id, 'sha256' => $hash, 'filename' => Str::limit(basename($file->getClientOriginalName()), 250, ''), 'document_path' => $path, 'cover_path' => $cover, 'extraction' => json_encode($data, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
            if (! $inserted) {
                Storage::disk('local')->deleteDirectory($folder);
                $known = DB::table('package_catalog_imports')->where('id', $id)->firstOrFail();
                abort_unless($known->created_by === $actor->id && hash_equals($known->sha256, $hash), 409, 'La carga ya corresponde a otro archivo.');
            }
            app(AuditService::class)->record($actor->id, 'package_catalog_read', 'package_catalog_import', 0, ['import_id' => $id, 'sha256' => $hash, 'services' => count($data['items'])]);

            return $this->show($actor, $id);
        } catch (\Throwable $error) {
            if (! DB::table('package_catalog_imports')->where('document_path', $path)->exists()) {
                Storage::disk('local')->deleteDirectory($folder);
            }
            throw $error;
        }
    }

    public function show(User $actor, string $id): array
    {
        $row = $this->owned($actor, $id);
        $data = InventoryData::json($row->extraction);
        $index = $this->names();
        foreach ($data['items'] as &$item) {
            $matches = $index[self::nameKey($item['name'])] ?? [];
            $item['duplicates'] = array_values($matches);
        }unset($item);

        return ['id' => $id, 'filename' => $row->filename, 'status' => $row->status, 'revision' => $row->revision, 'items' => $data['items'], 'warnings' => $data['warnings'], 'event_types' => $data['event_types'] ?? [], 'pages' => $data['pages'] ?? null, 'terms' => $data['terms'], 'has_cover' => (bool) $row->cover_path, 'cover_url' => $row->cover_path ? url('/inventory/operations/packages/catalog-imports/'.$id.'/cover') : null, 'result' => InventoryData::json($row->result), 'landing_decision' => $row->landing_decision === null ? null : (bool) $row->landing_decision, 'can_publish' => $this->canPublish($actor)];
    }

    public function confirm(User $actor, string $id, array $input): array
    {
        $this->owned($actor, $id);
        $v = Validator::make($input, ['revision' => 'required|integer|min:1', 'decisions' => 'required|array|list|min:1|max:50', 'decisions.*' => 'array:index,action,name,package_id,fingerprint,preserve_legacy_observation', 'decisions.*.index' => 'required|integer|distinct|min:0', 'decisions.*.action' => 'required|in:create,rename,update,skip', 'decisions.*.name' => 'required_unless:decisions.*.action,skip|nullable|string|max:255', 'decisions.*.package_id' => 'nullable|integer', 'decisions.*.fingerprint' => 'nullable|string|size:64', 'decisions.*.preserve_legacy_observation' => 'sometimes|boolean'])->validate();
        $hash = hash('sha256', json_encode($v, JSON_THROW_ON_ERROR));
        $uploads = [];
        try {
            app(InventoryTransaction::class)->run(function () use ($actor, $id, $v, $hash, &$uploads) {
                $row = $this->owned($actor, $id, true);
                if ($row->status !== 'review') {
                    abort_unless(hash_equals($row->confirmation_hash ?? '', $hash), 409, 'Esta importación ya fue confirmada con otras decisiones.');

                    return;
                }
                abort_unless($row->revision === $v['revision'], 409, 'La revisión del catálogo cambió. Recarga antes de importar.');
                $extraction = InventoryData::json($row->extraction);
                $items = $extraction['items'];
                abort_unless(count($items) === count($v['decisions']), 422, 'Decide cómo importar cada servicio detectado.');
                $index = $this->names();
                $selected = [];
                $plan = [];
                $targets = [];
                foreach ($v['decisions'] as $decision) {
                    abort_unless(isset($items[$decision['index']]), 422, 'Un servicio no pertenece a este archivo.');
                    $item = $items[$decision['index']];
                    if ($decision['action'] === 'skip') {
                        $plan[] = ['item' => $item, 'decision' => $decision];

                        continue;
                    }
                    $name = Str::squish($decision['name'] ?? '');
                    $key = self::nameKey($name);
                    abort_unless($key !== '', 422, 'Escribe un nombre válido para cada servicio.');
                    abort_if(isset($selected[$key]), 422, 'Dos servicios del archivo usarían el mismo nombre. Cambia uno.');
                    $selected[$key] = true;
                    $matches = $index[$key] ?? [];
                    if ($decision['action'] === 'update') {
                        $original = $index[self::nameKey($item['name'])] ?? [];
                        $target = $original[$decision['package_id'] ?? 0] ?? null;
                        abort_unless($target && hash_equals($target['fingerprint'], $decision['fingerprint'] ?? ''), 409, 'El paquete cambió o ya no coincide. Revisa los nombres repetidos.');
                        abort_if(! $target['can_update'], 409, $target['block_reason']);
                        abort_if(isset($targets[$target['id']]), 422, 'No actualices el mismo paquete desde dos renglones.');
                        $targets[$target['id']] = true;
                        // Existing duplicate names do not prevent updating the explicitly chosen record.
                        // Renaming into another package's name still introduces a new collision.
                        if ($key !== self::nameKey($target['name'])) {
                            foreach ($matches as $match) {
                                abort_if($match['id'] !== $target['id'], 409, 'El nuevo nombre «'.$name.'» coincide con otro paquete. Conserva el nombre del paquete seleccionado o escribe uno diferente.');
                            }
                        }
                        abort_if($target['legacy_contracts'] > 0 && empty($decision['preserve_legacy_observation']), 422, 'Confirma que se conservará la información disponible de los contratos antiguos, sin atribuirle una versión original.');
                    } else {
                        abort_if(count($matches) > 0, 409, 'El nombre «'.$name.'» ya existe. Actualiza el paquete coincidente o escribe otro nombre.');
                    }
                    $decision['name'] = $name;
                    $plan[] = ['item' => $item, 'decision' => $decision];
                }
                abort_unless(collect($plan)->contains(fn ($line) => $line['decision']['action'] !== 'skip'), 422, 'Selecciona al menos un servicio para importar.');
                $coverId = null;
                $results = [];
                $service = app(PackageEditions::class);
                foreach ($plan as $line) {
                    $item = $line['item'];
                    $d = $line['decision'];
                    if ($d['action'] === 'skip') {
                        $results[] = ['index' => $item['index'], 'name' => $item['name'], 'action' => 'skipped'];

                        continue;
                    }
                    $packageId = $d['action'] === 'update' ? $d['package_id'] : null;
                    $content = $this->content($actor, $packageId, $item, $d['name']);
                    $saved = $service->save($actor, $packageId, ['request_id' => (string) Str::uuid(), 'expected_revision' => 0, 'content' => $content]);
                    $packageId = $saved['package']['id'];
                    $published = $service->publish($actor, $packageId, ['request_id' => (string) Str::uuid(), 'expected_revision' => $saved['draft']['revision'], 'preserve_legacy_observation' => (bool) ($d['preserve_legacy_observation'] ?? false)], syncPublicProfile: false);
                    $profile = WebsiteCommercialProfile::where('package_id', $packageId)->lockForUpdate()->first();
                    if (! $profile) {
                        $c = $content['commercial'];
                        $profile = WebsiteCommercialProfile::create(['package_id' => $packageId, 'name' => $c['name'], 'slug' => Str::slug($c['name']) ?: 'paquete-'.$packageId, 'summary' => $c['summary'], 'description' => $c['description'], 'commercial_terms' => $c['terms'] ?? null, 'visual_category' => $c['category'] ?? null, 'price_cents' => \App\Services\Commercial\Fixed::parse($c['price']), 'price_mode' => $c['price_mode'], 'show_price' => true, 'status' => 'draft', 'revision' => 1, 'updated_by' => $actor->id]);
                    }
                    $media = [];
                    if ($row->cover_path && ! $profile->media()->whereNotNull('admin_media_id')->where('is_public', true)->exists()) {
                        if (! $coverId) {
                            $cover = app(AdminMediaService::class)->upload(new UploadedFile(Storage::disk('local')->path($row->cover_path), 'cover.png', null, null, true), 'image', $actor->id);
                            $coverId = $cover['id'];
                            $uploads[] = DB::table('admin_media')->where('id', $coverId)->value('path');
                        }
                        $media[] = $profile->media()->create(['admin_media_id' => $coverId, 'alt' => 'Identidad gráfica del catálogo importado', 'description' => 'Portada compartida del documento; no es una fotografía individual del servicio.', 'is_cover' => true, 'is_public' => false, 'sort_order' => 0])->id;
                    }
                    foreach ($item['video_urls'] as $videoIndex => $url) {
                        $known = $profile->media()->where('video_url', $url)->first();
                        if ($known) {
                            continue;
                        }
                        $video = app(\App\Services\Website\Organizer\VideoUrl::class)->normalize($url);
                        $media[] = $profile->media()->create(['video_url' => $video['url'], 'provider' => $video['provider'], 'alt' => Str::limit('Video de '.$d['name'].' · '.($videoIndex + 1), 250, ''), 'title' => 'Demostración del catálogo '.($videoIndex + 1), 'is_public' => false, 'sort_order' => 100])->id;
                    }
                    $results[] = ['index' => $item['index'], 'package_id' => $packageId, 'version_id' => $published['package']['current_version_id'], 'name' => $d['name'], 'action' => $d['action'] === 'update' ? 'updated' : 'created', 'media_ids' => $media, 'event_type_ids' => array_column($extraction['event_types'] ?? [], 'id'), 'profile_revision' => $profile->revision, 'url' => route('packages.edit', $packageId), 'was_public' => $profile->status === 'published'];
                }
                DB::table('package_catalog_imports')->where('id', $id)->update(['status' => 'imported', 'confirmation_hash' => $hash, 'result' => json_encode(['items' => $results], JSON_THROW_ON_ERROR), 'revision' => $row->revision + 1, 'updated_at' => now()]);
                app(AuditService::class)->record($actor->id, 'package_catalog_imported', 'package_catalog_import', 0, ['import_id' => $id, 'services' => count($results), 'publication' => 'pending_decision']);
            });
        } finally {
            foreach ($uploads as $path) {
                if (! DB::table('admin_media')->where('path', $path)->exists()) {
                    Storage::disk('local')->delete($path);
                }
            }
        }

        return $this->show($actor, $id);
    }

    public function landing(User $actor, string $id, array $input): array
    {
        $this->owned($actor, $id);
        $v = Validator::make($input, ['revision' => 'required|integer|min:1', 'publish' => 'required|boolean', 'rights_confirmed' => 'required_if:publish,true|accepted_if:publish,true'])->validate();
        if ($v['publish']) {
            app(AuthorizationService::class)->authorize($actor, 'website.packages.manage');
            app(AuthorizationService::class)->authorize($actor, 'website.publish');
        }
        $hash = hash('sha256', json_encode($v, JSON_THROW_ON_ERROR));
        app(InventoryTransaction::class)->run(function () use ($actor, $id, $v, $hash) {
            $row = $this->owned($actor, $id, true);
            if ($row->landing_decision !== null) {
                abort_unless(hash_equals($row->landing_hash ?? '', $hash), 409, 'Ya se registró otra decisión de publicación.');

                return;
            }
            abort_unless($row->status === 'imported' && $row->revision === $v['revision'], 409, 'Primero finaliza la importación y revisa su resultado.');
            $results = InventoryData::json($row->result);
            if ($v['publish']) {
                foreach ($results['items'] as &$item) {
                    if (! isset($item['package_id'])) {
                        continue;
                    }
                    $p = Package::whereKey($item['package_id'])->lockForUpdate()->firstOrFail();
                    $profile = WebsiteCommercialProfile::where('package_id', $p->id)->lockForUpdate()->firstOrFail();
                    abort_unless($p->current_version_id === $item['version_id'] && $profile->revision === $item['profile_revision'] && ! PackageVersion::where('package_id', $p->id)->where('status', 'draft')->exists(), 409, 'Un paquete o su ficha cambió después de importar. Revísalo en el editor antes de publicar.');
                    $content = app(PackageConfiguration::class)->editable(PackageVersion::findOrFail($p->current_version_id)->content);
                    $content['commercial']['public_visible'] = true;
                    $profile->eventTypes()->syncWithoutDetaching($item['event_type_ids'] ?? []);
                    $profile->media()->whereIn('id', $item['media_ids'])->update(['is_public' => true, 'rights_confirmed_at' => now()]);
                    $saved = app(PackageEditions::class)->save($actor, $p->id, ['request_id' => (string) Str::uuid(), 'expected_revision' => 0, 'content' => $content]);
                    $published = app(PackageEditions::class)->publish($actor, $p->id, ['request_id' => (string) Str::uuid(), 'expected_revision' => $saved['draft']['revision'], 'rights_confirmed' => true]);
                    $item['public_version_id'] = $published['package']['current_version_id'];
                    $item['published'] = true;
                }unset($item);
            }
            DB::table('package_catalog_imports')->where('id', $id)->update(['status' => 'completed', 'landing_decision' => $v['publish'], 'landing_hash' => $hash, 'result' => json_encode($results, JSON_THROW_ON_ERROR), 'revision' => $row->revision + 1, 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'package_catalog_publication_decided', 'package_catalog_import', 0, ['import_id' => $id, 'publish' => $v['publish']]);
        });

        return $this->show($actor, $id);
    }

    public function owned(User $actor, string $id, bool $lock = false): object
    {
        $this->authorize($actor);

        return DB::table('package_catalog_imports')->where('id', $id)->where('created_by', $actor->id)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
    }

    private function canPublish(User $actor): bool
    {
        $auth = app(AuthorizationService::class);

        return $auth->allows($actor, 'website.packages.manage') && $auth->allows($actor, 'website.publish');
    }

    private function names(): array
    {
        $packages = Package::with('commercialProfile')->get();
        $drafts = PackageVersion::where('status', 'draft')->get()->keyBy('package_id');
        $legacy = DB::table('event_package')->whereNull('contract_snapshot')->selectRaw('package_id,COUNT(*) AS total')->groupBy('package_id')->pluck('total', 'package_id');
        $index = [];
        foreach ($packages as $p) {
            $block = in_array($p->status, ['inactive', 'archived']) ? 'El paquete está inactivo o archivado. Actívalo en el editor o usa otro nombre.' : (isset($drafts[$p->id]) ? 'Tiene un borrador pendiente. Consérvalo y resuélvelo en el editor, o agrega con otro nombre.' : null);
            $match = ['id' => $p->id, 'name' => $p->name, 'status' => $p->status, 'fingerprint' => hash('sha256', json_encode([$p->id, $p->name, $p->price, $p->updated_at?->toJSON(), $p->current_version_id, $p->commercialProfile?->revision, $drafts[$p->id]->revision ?? null, (int) ($legacy[$p->id] ?? 0)], JSON_THROW_ON_ERROR)), 'can_update' => $block === null, 'block_reason' => $block, 'legacy_contracts' => (int) ($legacy[$p->id] ?? 0)];
            $names = [$p->name, $p->commercialProfile?->name, $drafts[$p->id]->content['commercial']['name'] ?? null];
            foreach (array_filter($names) as $name) {
                $index[self::nameKey($name)][$p->id] = $match;
            }
        }

        return $index;
    }

    private function content(User $actor, ?int $id, array $item, string $name): array
    {
        $content = $item['content'];
        $content['commercial']['name'] = $name;
        if (! $id) {
            return $content;
        }
        $existing = app(PackageEditions::class)->show($actor, $id)['content'];
        $existing['commercial'] = array_replace($existing['commercial'], $content['commercial']);
        if (! $existing['requirements']) {
            $existing['requirements'] = $content['requirements'];
        }
        foreach ($content['options'] as $new) {
            $match = null;
            foreach ($existing['options'] as $i => $option) {
                if (self::nameKey($option['name']) === self::nameKey($new['name'])) {
                    $match = $i;
                    break;
                }
            }
            if ($match === null) {
                $existing['options'][] = $new;
            } else {
                $existing['options'][$match] = array_replace($new, ['key' => $existing['options'][$match]['key'], 'group' => $existing['options'][$match]['group']]);
            }
        }
        if ($existing['options']) {
            $existing['kind'] = 'configurable';
        }

        return $existing;
    }
}

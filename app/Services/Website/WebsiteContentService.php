<?php

namespace App\Services\Website;

use App\Models\User;
use App\Models\WebsiteContent;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WebsiteContentService
{
    public const ACTIONS = ['draft', 'preview', 'review', 'approve', 'publish', 'unpublish', 'restore'];

    public static function requiredFields(string $section): array
    {
        $fields = array_map(fn ($key) => 'payload.'.$key, match ($section) {
            'general' => ['about_title', 'about_body'], 'hero' => ['hero_title', 'hero_subtitle'],
            'testimonials' => ['author'], 'legal' => ['slug'], 'social' => ['url'], 'seo' => ['seo_title', 'seo_description'], 'departments' => ['phone'], 'hours' => ['days', 'opens', 'closes'], 'locations' => ['address', 'kind'], default => [],
        });
        if (in_array($section, ['gallery', 'events', 'testimonials', 'faqs', 'legal', 'social', 'departments', 'hours', 'locations', 'claims', 'services', 'collaborators', 'directions', 'community'], true)) {
            $fields[] = 'title';
        }
        if (in_array($section, ['events', 'testimonials', 'faqs', 'legal', 'claims', 'services', 'collaborators', 'directions', 'community'], true)) {
            $fields[] = 'body';
        }

        return $fields;
    }

    public static function rulesFor(string $section, mixed $action = null): array
    {
        $fields = array_keys(PublicWebsiteService::fields($section));
        $rules = [
            'id' => ['nullable', 'integer', 'exists:website_contents,id'],
            'revision' => ['required', 'integer', 'min:0'],
            'request_id' => ['nullable', 'uuid'],
            'media_asset_id' => [Rule::prohibitedIf(! in_array($section, ['hero', 'general', 'gallery', 'events', 'seo', 'services', 'testimonials', 'collaborators', 'directions'], true)), 'nullable', 'uuid', 'exists:website_media_assets,id'],
            'section' => ['required', 'string', Rule::in(array_keys(PublicWebsiteService::SECTIONS))],
            'action' => ['required', 'string', Rule::in(self::ACTIONS)],
            'restore_version' => ['required_if:action,restore', 'nullable', 'integer'],
            'return_section' => ['nullable', Rule::in(array_keys(PublicWebsiteService::SECTIONS))],
            'return_edit' => ['nullable', 'integer'],
            'title' => ['nullable', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:15000'],
            'publication_evidence' => ['nullable', 'string', 'max:2000'],
            'rights_confirmed' => ['nullable', 'boolean'],
            'payload' => $fields ? ['nullable', 'array:'.implode(',', $fields)] : ['nullable', 'array', 'max:0'],
            'media' => [Rule::prohibitedIf(! in_array($section, ['hero', 'general', 'gallery', 'events', 'seo', 'services', 'testimonials', 'collaborators', 'directions'], true)), 'nullable', 'file', 'mimetypes:'.implode(',', $section === 'general' ? array_filter(PublicWebsiteService::MIMES, fn ($mime) => str_starts_with($mime, 'image/')) : PublicWebsiteService::MIMES), 'max:20480'],
            'remove_media' => ['nullable', 'boolean'],
        ];
        foreach ($fields as $field) {
            $rules['payload.'.$field] = ['nullable', 'string', 'max:'.(in_array($field, ['about_body', 'history', 'contact_hours']) ? '6000' : '1000')];
        }
        if (isset($rules['payload.url'])) {
            $rules['payload.url'] = ['nullable', 'url:https', 'max:1000'];
        }
        if (isset($rules['payload.video_url'])) {
            $rules['payload.video_url'] = ['nullable', 'string', 'max:2048'];
        }
        $rules['payload.sort_order'] = ['nullable', 'integer', 'between:0,100000'];
        $rules['payload.publish_at'] = ['nullable', 'date'];
        $rules['payload.publish_until'] = ['nullable', 'date'];
        if ($section === 'contact') {
            $rules['payload.contact_email'] = ['nullable', 'email:rfc', 'max:255'];
            $rules['payload.contact_phone'] = ['nullable', 'regex:/^\+?[0-9]{10,15}$/'];
        }
        if ($section === 'services') {
            $rules['payload.proposal_kind'] = ['nullable', 'in:personalizada,predeterminada,ambas'];
        }
        if ($section === 'departments') {
            $rules['payload.phone'] = ['nullable', 'regex:/^\+?[0-9]{10,15}$/'];
        }
        if (in_array($section, ['hours', 'locations'], true)) {
            $rules['payload.start_date'] = ['nullable', 'date_format:Y-m-d'];
            $rules['payload.end_date'] = ['nullable', 'date_format:Y-m-d', 'after_or_equal:payload.start_date'];
        }
        if ($section === 'hours') {
            $rules['payload.week'] = ['nullable', 'string', 'max:3000'];
            $rules['payload.closed'] = ['nullable', 'in:0,1'];
            $rules['payload.days'] = ['nullable', 'regex:/^[1-7](?:,[1-7])*$/D'];
            $rules['payload.month'] = ['nullable', 'integer', 'between:1,12'];
            foreach (['opens', 'closes', 'opens_second', 'closes_second'] as $time) {
                $rules['payload.'.$time] = ['nullable', 'date_format:H:i'];
            }
            $rules['payload.closes'][] = 'after:payload.opens';
            $rules['payload.opens_second'][] = 'required_with:payload.closes_second';
            $rules['payload.opens_second'][] = 'after:payload.closes';
            $rules['payload.closes_second'][] = 'required_with:payload.opens_second';
            $rules['payload.closes_second'][] = 'after:payload.opens_second';
        }
        if ($section === 'locations') {
            $rules['payload.kind'] = ['nullable', 'in:matriz,temporal'];
            $rules['payload.parking'] = ['nullable', 'in:si,no'];
        }
        if ($section === 'events') {
            $rules['payload.date'] = ['nullable', 'date_format:Y-m-d'];
        }
        if ($section === 'legal') {
            $rules['payload.slug'] = ['nullable', 'regex:/^[a-z0-9]+(?:[_-][a-z0-9]+)*$/', 'max:100'];
        }
        if ($section === 'seo') {
            $rules['payload.seo_title'] = ['nullable', 'string', 'max:100'];
            $rules['payload.seo_description'] = ['nullable', 'string', 'max:300'];
        }

        return in_array($action, ['unpublish', 'restore'], true) ? array_intersect_key($rules, array_flip(['id', 'request_id', 'revision', 'section', 'action', 'restore_version'])) : $rules;
    }

    public static function attributesFor(string $section): array
    {
        $names = ['id' => 'Registro', 'revision' => 'Revisión', 'section' => 'Sección', 'return_section' => 'Sección de destino', 'return_edit' => 'Registro de destino', 'action' => 'Acción de publicación', 'restore_version' => 'Versión a recuperar', 'title' => $section === 'faqs' ? 'Pregunta' : 'Título público', 'body' => $section === 'faqs' ? 'Respuesta' : 'Contenido público', 'payload' => 'Datos de la sección', 'media' => 'Fotografía o video', 'remove_media' => 'Retirar medio', 'publication_evidence' => 'Fuente, consentimiento y derechos', 'rights_confirmed' => 'Confirmación de derechos'];
        foreach (PublicWebsiteService::fields($section) as $field => $label) {
            $names['payload.'.$field] = $label;
        }
        $prefix = PublicWebsiteService::SECTIONS[$section] ?? 'Sitio web';

        return array_map(fn ($label) => $prefix.' · '.$label, $names);
    }

    public static function messages(): array
    {
        return ['required' => ':attribute: completa este campo.', 'required_if' => ':attribute: selecciona una versión para recuperar.', 'string' => ':attribute: introduce texto válido.', 'integer' => ':attribute: selecciona un registro válido.', 'boolean' => ':attribute: selecciona una opción válida.', 'max.string' => ':attribute: no puede superar :max caracteres.', 'max.file' => ':attribute: el archivo no puede superar 20 MB.', 'max.array' => ':attribute: no se admiten datos adicionales.', 'min' => ':attribute: el valor debe ser al menos :min.', 'in' => ':attribute: la opción seleccionada no corresponde a este flujo.', 'exists' => ':attribute: el registro ya no existe.', 'array' => ':attribute: se recibieron campos que no corresponden a esta sección.', 'url' => ':attribute: utiliza una dirección HTTPS válida.', 'email' => ':attribute: escribe un correo válido.', 'regex' => ':attribute: revisa el formato indicado.', 'date_format' => ':attribute: utiliza una fecha válida (año-mes-día).', 'mimetypes' => ':attribute: utiliza JPEG, PNG, WebP, AVIF, MP4 o WebM.', 'file' => ':attribute: selecciona un archivo válido.', 'uploaded' => ':attribute: el servidor no recibió el archivo completo; revisa su tamaño.', 'prohibited' => ':attribute: esta sección no admite archivos.'];
    }

    public static function requiresEvidence(WebsiteContent $content): bool
    {
        return (bool) $content->media_path || ! empty($content->payload['video_url']) || in_array($content->section, ['events', 'testimonials', 'legal', 'claims', 'collaborators', 'social', 'community'], true);
    }

    public function fingerprint(WebsiteContent $content): string
    {
        $payload = array_filter($content->payload ?? [], fn ($value) => $value !== null && $value !== '');
        ksort($payload);

        return hash('sha256', json_encode([$content->section, $content->title === '' ? null : $content->title, $content->body === '' ? null : $content->body, $payload, $content->media_path, $content->media_mime, $content->publication_evidence === '' ? null : $content->publication_evidence], JSON_THROW_ON_ERROR));
    }

    public function isApproved(WebsiteContent $content): bool
    {
        return $content->approved_by && $content->approved_at && $content->publication_confirmed && hash_equals((string) $content->approval_fingerprint, $this->fingerprint($content));
    }

    public function save(User $actor, array $data, ?UploadedFile $file = null): WebsiteContent
    {
        app(AuthorizationService::class)->authorize($actor, 'settings.manage');
        $section = is_string($data['section'] ?? null) ? $data['section'] : '';
        $data = Validator::make($data + ['action' => 'draft', 'media' => $file], self::rulesFor($section, $data['action'] ?? 'draft'), self::messages(), self::attributesFor($section))->validate();
        if ($section === 'hours' && ! empty($data['payload']['week'])) {
            $data['payload'] = $this->normalizeWeek($data['payload']);
        }
        if (! empty($data['request_id'])) {
            $data['request_id'] = strtolower($data['request_id']);
        }
        $newPath = null;
        $submissionHash = hash('sha256', json_encode([collect($data)->except(['request_id', 'media'])->all(), $actor->id, $file ? hash_file('sha256', $file->getRealPath()) : null], JSON_THROW_ON_ERROR));
        try {
            return DB::transaction(function () use ($actor, $data, $file, &$newPath, $submissionHash) {
                $submission = null;
                if (! empty($data['request_id'])) {
                    DB::table('website_manager_submissions')->insertOrIgnore(['uuid' => $data['request_id'], 'payload_hash' => $submissionHash, 'actor_id' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
                    $submission = DB::table('website_manager_submissions')->where('uuid', $data['request_id'])->lockForUpdate()->first();
                    abort_unless((int) $submission->actor_id === $actor->id && hash_equals($submission->payload_hash, $submissionHash), 409, 'La clave de envío corresponde a otros cambios. Recupera el envío anterior.');
                    if ($submission->content_id) {
                        return WebsiteContent::findOrFail($submission->content_id);
                    }
                }
                $action = $data['action'];
                $content = isset($data['id']) ? WebsiteContent::query()->lockForUpdate()->findOrFail($data['id']) : new WebsiteContent;
                if ($content->exists && ($content->revision !== (int) $data['revision'] || $content->section !== $data['section'])) {
                    $this->fail($data['section'], 'revision', 'Otra sesión guardó cambios o el registro pertenece a otra sección. Recarga y revisa antes de continuar.');
                }
                if (! $content->exists && in_array($action, ['publish', 'unpublish', 'restore'], true)) {
                    $this->fail($data['section'], 'action', 'Guarda el registro antes de utilizar esta acción.');
                }
                $singleton = in_array($data['section'], PublicWebsiteService::SINGLETONS, true);
                if (! $content->exists && $singleton && WebsiteContent::where('slot', $data['section'])->exists()) {
                    $this->fail($data['section'], 'section', 'Abre el registro existente; esta sección no se puede duplicar.');
                }
                $old = $content->exists ? $content->toArray() : [];
                $beforeFingerprint = $content->exists ? $this->fingerprint($content) : null;
                if ($action === 'restore') {
                    $version = $content->versions()->whereKey($data['restore_version'])->first();
                    if (! $version) {
                        $this->fail($data['section'], 'restore_version', 'La versión no pertenece a este registro.');
                    }
                    $snapshot = $version->snapshot;
                    foreach (['title', 'body', 'payload', 'publication_evidence', 'media_path', 'media_mime', 'media_width', 'media_height'] as $field) {
                        $value = $snapshot[$field] ?? null;
                        if ($field === 'payload' && is_string($value)) {
                            $value = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
                        }
                        $content->$field = $value;
                    }
                    $this->clearApproval($content);
                    $content->status = 'draft';
                } elseif ($action !== 'unpublish') {
                    $content->fill(['section' => $data['section'], 'slot' => $singleton ? $data['section'] : null, 'title' => $data['title'] ?? null, 'body' => $data['body'] ?? null, 'payload' => $data['payload'] ?? [], 'publication_evidence' => $data['publication_evidence'] ?? null]);
                    if ($data['remove_media'] ?? false) {
                        foreach (['media_path', 'media_mime', 'media_width', 'media_height'] as $field) {
                            $content->$field = null;
                        }
                        $content->payload = array_replace($content->payload ?? [], ['video_url' => null]);
                    }
                    if (! empty($data['media_asset_id'])) {
                        app(WebsiteMediaLibrary::class)->authorize($actor);
                        abort_if($file, 422, 'Selecciona un archivo o un recurso de biblioteca.');
                        $asset = \App\Models\WebsiteMediaAsset::whereKey($data['media_asset_id'])->whereNull('archived_at')->firstOrFail();
                        abort_if($data['section'] === 'general' && ! str_starts_with($asset->mime ?? '', 'image/'), 422, 'Selecciona una fotografía institucional para Nosotros.');
                        $content->fill(['media_path' => $asset->path, 'media_mime' => $asset->mime, 'media_width' => $asset->width, 'media_height' => $asset->height]);
                        $content->payload = array_replace($content->payload ?? [], ['video_url' => $asset->video_url, 'alt' => $content->payload['alt'] ?? $asset->alt]);
                    }
                    if (! empty($content->payload['video_url'])) {
                        try {
                            $video = app(\App\Services\Website\Organizer\VideoUrl::class)->normalize($content->payload['video_url']);
                        } catch (ValidationException $e) {
                            throw ValidationException::withMessages(['payload.video_url' => collect($e->errors())->flatten()->all()]);
                        }$content->payload = array_replace($content->payload, ['video_url' => $video['url']]);
                    }
                    if ($file) {
                        [$newPath,$mime,$width,$height] = $this->storeMedia($file);
                        $content->payload = array_replace($content->payload ?? [], ['video_url' => null]);
                        $content->fill(['media_path' => $newPath, 'media_mime' => $mime, 'media_width' => $width, 'media_height' => $height]);
                    }
                    if ($data['section'] === 'general') {
                        $payload = $content->payload ?? [];
                        unset($payload['video_url']);
                        $content->payload = $payload;
                    }
                    if ($action === 'preview' && $content->exists && hash_equals($beforeFingerprint, $this->fingerprint($content))) {
                        if ($submission) {
                            DB::table('website_manager_submissions')->where('uuid', $data['request_id'])->update(['content_id' => $content->id, 'updated_at' => now()]);
                        }

                        return $content->refresh();
                    }
                    if (! $this->isApproved($content) || in_array($action, ['draft', 'review'], true)) {
                        $this->clearApproval($content);
                    }
                    if (in_array($action, ['approve', 'publish'], true)) {
                        $this->validatePublication($content);
                    }
                    if ($action === 'approve') {
                        if (self::requiresEvidence($content) && ! ($data['rights_confirmed'] ?? false)) {
                            $this->fail($content->section, 'rights_confirmed', 'Confirma el consentimiento y los derechos para esta revisión; una aprobación anterior no autoriza cambios nuevos.');
                        }
                        $content->approved_by = $actor->id;
                        $content->approved_at = now();
                        $content->publication_confirmed = true;
                        $content->approval_fingerprint = $this->fingerprint($content);
                        $content->status = 'approved';
                    } elseif ($action === 'publish') {
                        if (! $this->isApproved($content)) {
                            $this->fail($content->section, 'action', 'Aprueba primero estos cambios. La versión pública anterior se conserva.');
                        }
                        if ($content->section === 'legal' && WebsiteContent::where('published_slug', $content->payload['slug'])->where('id', '!=', $content->id)->exists()) {
                            $this->fail($content->section, 'payload.slug', 'Otro documento publicado utiliza este identificador.');
                        }
                        $content->status = 'published';
                        $content->published_at = now();
                        $content->published_slug = $content->section === 'legal' ? $content->payload['slug'] : null;
                    } elseif ($action === 'review') {
                        $content->status = 'review';
                    } elseif ($action === 'draft' || ! $content->status || ! $this->isApproved($content)) {
                        $content->status = 'draft';
                    }
                } else {
                    if (\Illuminate\Support\Facades\Schema::hasTable('website_publication_schedules')) {
                        DB::table('website_publication_schedules')->where('content_id', $content->id)->delete();
                    }
                    $content->published_version_id = null;
                    $content->published_at = null;
                    $content->published_slug = null;
                    $content->status = 'draft';
                    $this->clearApproval($content);
                }
                $content->revision = $content->exists ? $content->revision + 1 : 1;
                $content->updated_by = $actor->id;
                $content->save();
                $version = $content->versions()->create(['number' => $content->revision, 'action' => $action, 'actor_id' => $actor->id, 'snapshot' => $content->getAttributes(), 'created_at' => now()]);
                if ($action === 'publish') {
                    $date = empty($content->payload['publish_at']) ? null : \Illuminate\Support\Carbon::parse($content->payload['publish_at'], config('public-website.timezone'));
                    if ($date && $date->isFuture()) {
                        DB::table('website_publication_schedules')->updateOrInsert(['content_id' => $content->id], ['version_id' => $version->id, 'publish_at' => $date->setTimezone(config('app.timezone')), 'expires_at' => empty($content->payload['publish_until']) ? null : \Illuminate\Support\Carbon::parse($content->payload['publish_until'], config('public-website.timezone'))->setTimezone(config('app.timezone')), 'scheduled_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
                        $content->status = 'scheduled';
                        $content->published_at = $old['published_at'] ?? null;
                        $content->published_slug = $old['published_slug'] ?? null;
                    } else {
                        $content->published_version_id = $version->id;
                        if (\Illuminate\Support\Facades\Schema::hasTable('website_publication_schedules')) {
                            DB::table('website_publication_schedules')->where('content_id', $content->id)->delete();
                        }
                    }
                    $content->save();
                }
                if ($submission) {
                    DB::table('website_manager_submissions')->where('uuid', $data['request_id'])->update(['content_id' => $content->id, 'updated_at' => now()]);
                }
                app(AuditService::class)->record($actor->id, 'website.'.$action, 'website_content', $content->id, $content->toArray(), $old);

                return $content;
            });
        } catch (\Throwable $error) {
            if ($newPath) {
                $this->deleteMediaFiles($newPath);
            }
            if ($error instanceof ValidationException) {
                $errors = [];
                foreach ($error->errors() as $field => $messages) {
                    foreach ($messages as $message) {
                        $prefix = PublicWebsiteService::SECTIONS[$data['section']].' · ';
                        $errors[$field][] = str_starts_with($message, $prefix) ? $message : (self::attributesFor($data['section'])[$field] ?? $prefix.'Archivo').': '.$message;
                    }
                }
                throw ValidationException::withMessages($errors);
            }
            throw $error;
        }
    }

    private function clearApproval(WebsiteContent $content): void
    {
        $content->approved_by = null;
        $content->approved_at = null;
        $content->approval_fingerprint = null;
        $content->publication_confirmed = false;
    }

    private function fail(string $section, string $field, string $cause): never
    {
        throw ValidationException::withMessages([$field => (self::attributesFor($section)[$field] ?? PublicWebsiteService::SECTIONS[$section].' · '.$field).': '.$cause]);
    }

    private function validatePublication(WebsiteContent $content): void
    {
        $errors = [];
        $payload = $content->payload ?? [];
        foreach (self::requiredFields($content->section) as $field) {
            if ($content->section === 'hours' && ! empty($payload['week']) && in_array($field, ['payload.days', 'payload.opens', 'payload.closes'], true)) {
                continue;
            }
            if ($content->section === 'hours' && ($payload['closed'] ?? '0') === '1' && in_array($field, ['payload.opens', 'payload.closes'], true)) {
                continue;
            }
            $value = str_starts_with($field, 'payload.') ? ($payload[substr($field, 8)] ?? '') : $content->$field;
            if (! trim((string) $value)) {
                $errors[$field] = 'Completa este campo para aprobar y publicar el contenido.';
            }
        }
        if ($content->section === 'hours' && ! empty($payload['week'])) {
            $week = json_decode($payload['week'], true);
            foreach ($week as $day => $hours) {
                if (! $hours['closed'] && (! $hours['opens'] || ! $hours['closes'])) {
                    $errors['payload.week'] = 'Completa apertura y cierre de cada día abierto antes de aprobar.';
                }if (! $hours['closed'] && ((bool) $hours['opens_second'] !== (bool) $hours['closes_second'])) {
                    $errors['payload.week'] = 'Completa ambas horas del segundo turno antes de aprobar.';
                }
            }
        }
        if ($content->section === 'gallery' && ! $content->media_path && empty($payload['video_url'])) {
            $errors['media'] = 'Selecciona una fotografía o video autorizado.';
        }
        if (($content->media_path || ! empty($payload['video_url'])) && ! trim((string) ($payload['alt'] ?? ''))) {
            $errors['payload.alt'] = 'Describe el medio para que el contenido sea accesible.';
        }
        if ($content->media_path && ! app(PublicWebsiteService::class)->mediaAvailable($content)) {
            $errors['media'] = 'El archivo ya no está disponible. Selecciónalo nuevamente.';
        }
        if ($content->section === 'seo' && $content->media_mime && ! str_starts_with($content->media_mime, 'image/')) {
            $errors['media'] = 'Selecciona una imagen para compartir; esta sección no admite video.';
        }
        if ($content->section === 'contact' && ! collect($payload)->filter(fn ($v) => trim((string) $v) !== '')->count()) {
            $errors['payload.contact_phone'] = 'Configura al menos un dato de contacto verificado.';
        }
        if (! empty($payload['publish_until']) && \Illuminate\Support\Carbon::parse($payload['publish_until'], config('public-website.timezone'))->lte(empty($payload['publish_at']) ? now(config('public-website.timezone')) : \Illuminate\Support\Carbon::parse($payload['publish_at'], config('public-website.timezone')))) {
            $errors['payload.publish_until'] = 'La fecha de retiro debe ser posterior al inicio de publicación.';
        }
        if (self::requiresEvidence($content) && ! trim((string) $content->publication_evidence)) {
            $errors['publication_evidence'] = 'Indica la referencia de la fuente, consentimiento y derechos aplicables a este contenido.';
        }
        foreach ($errors as $field => $message) {
            $errors[$field] = (self::attributesFor($content->section)[$field] ?? $field).': '.$message;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function normalizeWeek(array $payload): array
    {
        try {
            $week = json_decode($payload['week'], true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages(['payload.week' => 'Revisa el horario semanal. No se guardó información inválida.']);
        }
        $v = Validator::make(['week' => $week], ['week' => 'required|array:1,2,3,4,5,6,7|size:7', 'week.*' => 'array:closed,opens,closes,opens_second,closes_second', 'week.*.closed' => 'required|boolean', 'week.*.opens' => 'nullable|date_format:H:i', 'week.*.closes' => 'nullable|date_format:H:i|after:week.*.opens', 'week.*.opens_second' => 'nullable|date_format:H:i|after:week.*.closes', 'week.*.closes_second' => 'nullable|date_format:H:i|after:week.*.opens_second']);
        if ($v->fails()) {
            throw ValidationException::withMessages(['payload.week' => 'Revisa los siete días, los formatos de hora y que el cierre sea posterior a la apertura.']);
        }
        foreach ($week as &$hours) {
            $hours['closed'] = (bool) (int) $hours['closed'];
            foreach (['opens', 'closes', 'opens_second', 'closes_second'] as $key) {
                $hours[$key] = filled($hours[$key] ?? null) ? $hours[$key] : null;
            }if ($hours['closed']) {
                foreach (['opens', 'closes', 'opens_second', 'closes_second'] as $key) {
                    $hours[$key] = null;
                }
            }
        }
        unset($hours);
        $payload['week'] = json_encode($week, JSON_THROW_ON_ERROR);
        $payload['days'] = '1,2,3,4,5,6,7';

        return $payload;
    }

    public function storeMedia(UploadedFile $file): array
    {
        $mime = $file->getMimeType();
        if (! in_array($mime, PublicWebsiteService::MIMES, true) || $file->getSize() > 20 * 1024 * 1024) {
            throw ValidationException::withMessages(['media' => 'Formato o tamaño de archivo no permitido.']);
        }
        if (str_starts_with($mime, 'image/')) {
            $dimensions = @getimagesize($file->getRealPath());
            if (! $dimensions || $dimensions[0] * $dimensions[1] > 24000000 || ! function_exists('imagewebp')) {
                throw ValidationException::withMessages(['media' => 'Usa una imagen válida de hasta 24 megapíxeles; el servidor debe tener procesamiento WebP habilitado.']);
            }
            $image = @imagecreatefromstring(file_get_contents($file->getRealPath()));
            if (! $image) {
                throw ValidationException::withMessages(['media' => 'No fue posible procesar esta imagen.']);
            }
            if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                $orientation = (int) ((@exif_read_data($file->getRealPath(), 'IFD0')['Orientation']) ?? 1);
                if (in_array($orientation, [3, 4], true)) {
                    $image = imagerotate($image, 180, 0);
                } elseif (in_array($orientation, [5, 6], true)) {
                    $image = imagerotate($image, -90, 0);
                } elseif (in_array($orientation, [7, 8], true)) {
                    $image = imagerotate($image, 90, 0);
                }
                if (in_array($orientation, [2, 4, 5, 7], true)) {
                    imageflip($image, IMG_FLIP_HORIZONTAL);
                }
            }
            $ratio = min(1, 2400 / max(imagesx($image), imagesy($image)));
            $resized = imagescale($image, max(1, (int) round(imagesx($image) * $ratio)), max(1, (int) round(imagesy($image) * $ratio)));
            $path = 'website-media/'.Str::uuid().'.webp';
            try {
                $this->writeWebp($resized, $path);
                foreach ([640, 1280] as $width) {
                    if (imagesx($resized) > $width) {
                        $variant = imagescale($resized, $width);
                        $this->writeWebp($variant, str_replace('.webp', '-'.$width.'.webp', $path));
                    }
                }
            } catch (\Throwable $error) {
                $this->deleteMediaFiles($path);
                throw $error;
            }

            return [$path, 'image/webp', imagesx($resized), imagesy($resized)];
        }
        $extension = $mime === 'video/mp4' ? 'mp4' : 'webm';
        $path = $file->storeAs('website-media', Str::uuid().'.'.$extension, 'local');
        if (! $path) {
            throw ValidationException::withMessages(['media' => 'No fue posible guardar el video.']);
        }

        return [$path, $mime, null, null];
    }

    private function writeWebp(\GdImage $image, string $path): void
    {
        ob_start();
        $success = imagewebp($image, null, 82);
        $bytes = ob_get_clean();
        if (! $success || ! Storage::disk('local')->put($path, $bytes)) {
            throw ValidationException::withMessages(['media' => 'No fue posible optimizar o guardar la imagen.']);
        }
    }

    public function deleteMediaFiles(string $path): void
    {
        Storage::disk('local')->delete([$path, str_replace('.webp', '-640.webp', $path), str_replace('.webp', '-1280.webp', $path)]);
    }
}

<?php

namespace App\Http\Requests\Website;

use App\Services\Authorization\AuthorizationService;
use Illuminate\Foundation\Http\FormRequest;

class ExperienceEditorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && app(AuthorizationService::class)->allows($this->user(), 'website.packages.manage');
    }

    public function rules(): array
    {
        return self::editorRules();
    }

    public function messages(): array
    {
        return self::editorMessages();
    }

    public function attributes(): array
    {
        return self::editorAttributes();
    }

    public static function editorRules(): array
    {
        return [
            'revision' => 'required|integer|min:0', 'mode' => 'required|in:draft,publish',
            'name' => 'required|string|max:255', 'slug' => 'nullable|alpha_dash|max:180', 'summary' => 'required_if:mode,publish|nullable|string|max:1000', 'description' => 'nullable|string|max:10000',
            'feature_lines' => 'nullable|string|max:8000', 'included_lines' => 'nullable|string|max:8000', 'duration' => 'nullable|string|max:180',
            'personalization' => 'nullable|string|max:2000', 'observations' => 'nullable|string|max:2000', 'seo_title' => 'nullable|string|max:100', 'seo_description' => 'nullable|string|max:180',
            'price_mode' => 'required|in:fixed,from,quote,hidden', 'price' => ['nullable', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'],
            'commercial_terms' => 'nullable|string|max:5000', 'featured' => 'required|boolean', 'sort_order' => 'required|integer|between:0,100000',
            'event_type_ids' => 'sometimes|array|max:30', 'event_type_ids.*' => 'integer|distinct|exists:event_types,id',
            'editor_tab' => 'nullable|in:general,commercial,media,publication', 'visual_category' => ['nullable', 'string', \Illuminate\Validation\Rule::in(app(\App\Services\Website\Organizer\OrganizerConfiguration::class)->read()['visual_categories'])],
            'media_order' => 'sometimes|array|max:99', 'media_order.*' => 'string|max:100|distinct', 'cover_key' => 'sometimes|nullable|string|max:100', 'primary_video' => 'sometimes|nullable|string|max:100',
            'pending_media' => 'sometimes|array|max:44', 'pending_media.*' => 'array:key,alt,description,is_public', 'pending_media.*.key' => 'required|string|max:100|distinct', 'pending_media.*.alt' => 'required|string|max:255', 'pending_media.*.description' => 'nullable|string|max:1000', 'pending_media.*.is_public' => 'required|boolean',
            'video_url' => 'nullable|string|max:2048', 'additional_videos' => 'nullable|string|max:32000', 'rights_confirmed' => 'accepted_if:mode,publish',
            'video_asset_ids' => 'sometimes|array|max:12', 'video_asset_ids.*' => 'uuid|distinct|exists:website_media_assets,id', 'media_asset_ids' => 'sometimes|array|max:20', 'media_asset_ids.*' => 'uuid|distinct', 'media' => 'sometimes|array|max:55',
            'media.*' => 'array:id,alt,description,sort_order,is_cover,is_public,remove,video_url',
            'media.*.id' => 'required|integer', 'media.*.video_url' => 'sometimes|nullable|string|max:2048', 'media.*.alt' => 'required|string|max:255', 'media.*.description' => 'nullable|string|max:1000', 'media.*.sort_order' => 'required|integer|between:0,100000',
            'media.*.is_cover' => 'required|boolean', 'media.*.is_public' => 'sometimes|boolean', 'media.*.remove' => 'sometimes|boolean',
        ];
    }

    public static function editorMessages(): array
    {
        return ['rights_confirmed.accepted_if' => 'Confirma que revisaste los derechos de imagen y autorizaste el contenido antes de publicar.'] + \App\Support\SpanishValidation::messages();
    }

    public static function editorAttributes(): array
    {
        return ['name' => 'nombre comercial', 'summary' => 'descripción breve', 'description' => 'descripción detallada', 'feature_lines' => 'características', 'included_lines' => 'servicios incluidos', 'price' => 'importe en MXN', 'price_mode' => 'modalidad del precio', 'sort_order' => 'orden de aparición', 'visual_category' => 'categoría visual', 'rights_confirmed' => 'autorización de publicación', 'video_url' => 'enlace de video', 'additional_videos' => 'enlaces adicionales', 'media.*.alt' => 'texto alternativo del recurso', 'media.*.description' => 'descripción del recurso', 'pending_media.*.alt' => 'texto alternativo del recurso nuevo', 'cover_key' => 'portada', 'primary_video' => 'video principal', 'event_type_ids' => 'tipos de evento'] + \App\Support\SpanishValidation::attributes();
    }
}

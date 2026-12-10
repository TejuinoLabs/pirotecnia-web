<?php

namespace App\Http\Requests\Website;

use App\Services\Authorization\AuthorizationService;
use App\Services\Website\PublicWebsiteService;
use Illuminate\Foundation\Http\FormRequest;

class WebsiteContentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && app(AuthorizationService::class)->allows($this->user(), 'settings.manage');
    }

    public static function fields(string $section): array
    {
        return PublicWebsiteService::fields($section);
    }

    public function rules(): array
    {
        return \App\Services\Website\WebsiteContentService::rulesFor(is_string($this->input('section')) ? $this->input('section') : '', $this->input('action'));
    }

    public function attributes(): array
    {
        return \App\Services\Website\WebsiteContentService::attributesFor(is_string($this->input('section')) ? $this->input('section') : '');
    }

    public function messages(): array
    {
        return \App\Services\Website\WebsiteContentService::messages();
    }
}

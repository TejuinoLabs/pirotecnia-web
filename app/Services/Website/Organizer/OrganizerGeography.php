<?php

namespace App\Services\Website\Organizer;

use Illuminate\Validation\ValidationException;

final class OrganizerGeography
{
    private ?array $data = null;

    private function data(): array
    {
        return $this->data ??= json_decode(file_get_contents(resource_path('data/mexico-geography.json')), true, 512, JSON_THROW_ON_ERROR)['states'];
    }

    public function states(): array
    {
        return array_map(fn ($s) => ['id' => $s['id'], 'name' => $s['name']], $this->data());
    }

    public function municipalities(string $state): array
    {
        return collect($this->data())->firstWhere('id', $state)['municipalities'] ?? [];
    }

    public function resolve(string $state, string $municipality): array
    {
        $s = collect($this->states())->firstWhere('id', $state);
        $m = collect($this->municipalities($state))->firstWhere('id', $municipality);
        if (! $s || ! $m) {
            throw ValidationException::withMessages(['organizer.municipality_id' => 'Elige un estado y un municipio de su catálogo.']);
        }

        return ['state' => $s['name'], 'municipality' => $m['name']];
    }
}

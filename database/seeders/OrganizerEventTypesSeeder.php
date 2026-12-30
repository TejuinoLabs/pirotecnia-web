<?php

namespace Database\Seeders;

use App\Models\EventType;
use Illuminate\Database\Seeder;

class OrganizerEventTypesSeeder extends Seeder
{
    /** Add commercial choices to the existing catalog without changing any historical type or ID. */
    public function run(): void
    {
        foreach (['Boda', 'XV años', 'Cumpleaños', 'Fiesta patronal', 'Feria', 'Graduación', 'Evento empresarial', 'Festival', 'Revelación de género', 'Otro'] as $name) {
            if (! EventType::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
                (new EventType)->forceFill(['name' => $name, 'description' => $name])->save();
            }
        }
    }
}

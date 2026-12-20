<?php

namespace App\Services\Authorization;

/** Existing grants expand additively; explicit user denials still win. */
final class PreparationPermissions
{
    public const COMPATIBILITY = [
        'events.preparation.view' => 'events.prepare',
        'events.preparation.start' => 'events.prepare',
        'events.preparation.edit' => 'events.prepare',
        'events.preparation.quantities' => 'events.prepare',
        'events.preparation.availability' => 'events.prepare',
        'events.preparation.shortages' => 'events.prepare',
        'events.preparation.notes' => 'events.prepare',
        'events.preparation.equipment' => 'events.prepare',
        'events.preparation.kits' => 'events.prepare',
        'events.preparation.extras' => 'events.prepare',
        'events.preparation.finalize' => 'events.prepare',
        'events.preparation.deliver' => 'inventory.dispatch',
        'events.preparation.collect' => 'inventory.return',
        'events.preparation.intake' => 'inventory.return',
        'events.preparation.differences' => 'inventory.dispatch',
        'events.preparation.history' => 'events.prepare',
        'events.preparation.documents' => 'events.prepare',
        'events.sheet.view' => 'mobile.receive',
        'events.sheet.review' => 'mobile.receive',
    ];
}

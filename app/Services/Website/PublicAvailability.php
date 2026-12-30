<?php

namespace App\Services\Website;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Customer-safe availability response. Counts and operational records never leave this projection. */
class PublicAvailability
{
    public const LABELS = ['green' => 'Abierto a solicitudes', 'yellow' => 'Disponibilidad limitada', 'red' => 'Consultar disponibilidad', 'gray' => 'Fecha pasada'];

    public function between(Carbon $from, Carbon $until): array
    {
        $settings = app(WebsiteSettings::class)->read()['configuration'];
        $counts = DB::table('events')->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']))->whereBetween('event_date', [$from->copy()->startOfDay()->toDateTimeString(), $until->copy()->endOfDay()->toDateTimeString()])->selectRaw('DATE(event_date) as day, COUNT(*) as total')->groupByRaw('DATE(event_date)')->pluck('total', 'day');
        $overrides = DB::table('website_availability')->whereBetween('date', [$from->toDateString(), $until->toDateString()])->pluck('status', 'date');
        $today = now(config('public-website.timezone'))->toDateString();
        $days = [];
        for ($day = $from->copy()->startOfDay(); $day->lte($until); $day->addDay()) {
            $date = $day->toDateString();
            $count = (int) ($counts[$date] ?? 0);
            $state = $count >= $settings['consult_from'] ? 'red' : ($count >= $settings['limited_from'] ? 'yellow' : 'green');
            if (isset($overrides[$date])) {
                $manual = ['available' => 'green', 'limited' => 'yellow', 'unavailable' => 'red'][$overrides[$date]] ?? 'red';
                $severity = ['green' => 0, 'yellow' => 1, 'red' => 2];
                if ($severity[$manual] > $severity[$state]) {
                    $state = $manual;
                }
            }
            if ($date < $today) {
                $state = 'gray';
            }
            $days[$date] = ['date' => $date, 'state' => $state, 'label' => self::LABELS[$state]];
        }

        return $days;
    }
}

<?php

namespace App\Services\Technicians;

use App\Services\Commercial\Fixed;
use Illuminate\Support\Facades\DB;

/** Snapshot defaults only on new assignments; a proposal never creates an agreement. */
class AssignmentProposals
{
    public function defaults(int $employee): array
    {
        $rate = DB::table('technician_default_rates')->where('employee_id', $employee)->first();

        return ['salary' => $rate?->base_cents === null ? null : Fixed::money((int) $rate->base_cents), 'allowance_cents' => $rate?->allowance_cents === null ? null : (int) $rate->allowance_cents];
    }

    public function defaultsForDate(int $employee, ?string $eventDate): array
    {
        $unknown = ['salary' => null, 'allowance_cents' => null];
        if (! $eventDate) {
            return $unknown;
        }
        try {
            $zone = config('mobile.event_timezone', 'America/Mexico_City');
            if (\Carbon\CarbonImmutable::parse($eventDate, $zone)->isBefore(\Carbon\CarbonImmutable::now($zone))) {
                return $unknown;
            }
        } catch (\Throwable) {
            return $unknown;
        }

        return $this->defaults($employee);
    }

    public function snapshotNew(int $event, array $employeeIds): void
    {
        $eventDate = DB::table('events')->where('id', $event)->value('event_date');
        foreach ($employeeIds as $employee) {
            $values = $this->defaultsForDate((int) $employee, $eventDate);
            // Values already supplied explicitly, including zero, always win.
            $row = DB::table('employee_event')->where('event_id', $event)->where('employee_id', $employee)->first();
            if (! $row) {
                continue;
            }
            $updates = [];
            foreach ($values as $field => $value) {
                if ($row->$field === null && $value !== null) {
                    $updates[$field] = $value;
                }
            }
            if ($updates) {
                DB::table('employee_event')->where('event_id', $event)->where('employee_id', $employee)->update($updates);
            }
        }
    }
}

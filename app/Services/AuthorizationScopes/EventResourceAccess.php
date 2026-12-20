<?php

namespace App\Services\AuthorizationScopes;

use App\Models\User;
use App\Services\Inventory\InventoryAccess;
use App\Services\Mobile\TechnicianEventService;

/** A permission never substitutes for an event assignment on technician reads. */
class EventResourceAccess
{
    public function global(User $actor): bool
    {
        return app(InventoryAccess::class)->allows($actor, 'events.view');
    }

    public function authorize(User $actor, int $id): bool
    {
        abort_unless($actor->status === 'active', 403);
        $access = app(\App\Services\Authorization\EventAccess::class);
        if ($access->allows($actor, 'events.view', $id) || $access->allows($actor, 'events.supervise', $id) || $access->allows($actor, 'events.preparation.view', $id)) {
            app(WarehouseScope::class)->event($actor, $id);
            if (! app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor)) {
                return $this->global($actor);
            }

            return collect(['events.financial.manage', 'events.contract.view', 'events.profit.view', 'technicians.view'])->every(fn ($permission) => $access->allows($actor, $permission, $id));
        }
        app(TechnicianEventService::class)->authorize($actor, $id);

        return false;
    }

    public function operational(mixed $value): array
    {
        $data = json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        $private = ['price', 'full_price', 'fullPrice', 'balance', 'advance', 'discount', 'travel_expenses', 'travelExpenses', 'salary', 'purchase_cost', 'purchase_price', 'sale_price', 'unit_price', 'cost', 'subtotal', 'total', 'pdf_url', 'pdfUrl', 'contract_url', 'contractUrl', 'client_address', 'clientAddress', 'contract_description'];
        $strip = function (array $rows) use (&$strip, $private): array {
            foreach ($rows as $key => $item) {
                if (in_array($key, $private, true) || (is_string($key) && preg_match('/price|cost|salary|amount|advance|discount|balance|budget|pdf|payment|paid/i', $key))) {
                    unset($rows[$key]);
                } elseif (is_array($item)) {
                    $rows[$key] = $strip($item);
                }
            }

            return $rows;
        };
        $data = $strip($data);
        if (isset($data['employees'])) {
            $data['employees'] = array_map(fn ($employee) => array_intersect_key($employee, array_flip(['id', 'name', 'photo', 'experienceLevel', 'experience_level'])), $data['employees']);
        }

        return $data;
    }
}

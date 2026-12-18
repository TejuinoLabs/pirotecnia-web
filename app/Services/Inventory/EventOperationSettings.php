<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\Mobile\MobileContract;

class EventOperationSettings
{
    public function values(): array
    {
        return (array) InventoryData::get('event_operation_settings', 1);
    }

    public function update(User $actor, array $data): array
    {
        app(InventoryAccess::class)->authorize($actor, 'settings.manage');

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-operations:settings', $data, function () use ($actor, $data) {
            $row = InventoryData::get('event_operation_settings', 1, true);
            MobileContract::conflict((int) $row->version === (int) $data['expected_version'], 'Cambió la configuración. Revisa los plazos vigentes.', 'OPERATION_SETTINGS_CONFLICT');
            $values = collect($data)->only(['collection_reminder_hours', 'collection_escalation_hours', 'intake_reminder_hours', 'intake_escalation_hours', 'transfer_expiry_hours', 'high_value_threshold_cents'])->all();
            InventoryData::update('event_operation_settings', 1, $values + ['version' => $row->version + 1, 'updated_by' => $actor->id]);
            app(AuditService::class)->record($actor->id, 'event_operation_settings_updated', 'event_operation_settings', 1, $values, (array) $row);

            return $this->values();
        }, conflictStatus: 409);
    }
}

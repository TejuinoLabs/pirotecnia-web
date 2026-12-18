<?php

namespace App\Services\Authorization;

/** Logical roles reuse exact existing equivalents; legacy definitions remain unchanged. */
final class CanonicalRoles
{
    public const RESERVED = ['platform.admin', 'system.setup', 'mobile.protocol.manage'];

    public static function definitions(): array
    {
        $old = PermissionCatalog::profiles();
        $all = array_keys(PermissionCatalog::all());

        return [
            'root' => ['name' => 'root', 'label' => 'Root', 'permissions' => $all],
            // Legacy admin is broader than a general administrator, so it is not an equivalent.
            'general_admin' => ['name' => 'general_admin', 'label' => 'Administrador general', 'permissions' => array_values(array_diff($all, self::RESERVED))],
            'event_coordinator' => ['name' => 'operations_manager', 'label' => 'Coordinador de eventos', 'permissions' => $old['operations_manager']['permissions']],
            'warehouse_manager' => ['name' => 'warehouse_manager', 'label' => 'Encargado de almacén', 'permissions' => array_values(array_diff($old['warehouse_manager']['permissions'], ['products.manage']))],
            'technician' => ['name' => 'technician', 'label' => 'Técnico instalador', 'permissions' => $old['technician']['permissions']],
            'operations_supervisor' => ['name' => 'operations_supervisor', 'label' => 'Supervisor operativo', 'permissions' => ['checklists.view', 'events.view_assigned', 'compliance.incidents.review']],
            'cashier' => ['name' => 'cashier', 'label' => 'Vendedor / Cajero', 'permissions' => array_values(array_diff($old['cashier']['permissions'], ['sales.price.override', 'sales.catalog.capture']))],
            'branch_manager' => ['name' => 'branch_manager', 'label' => 'Encargado de sucursal', 'permissions' => ['inventory.view', 'sales.view', 'customers.view']],
            'finance_manager' => ['name' => 'finance_manager', 'label' => 'Finanzas', 'permissions' => $old['finance_manager']['permissions']],
            'customer' => ['name' => 'website_customer', 'label' => 'Cliente', 'permissions' => []],
            'distributor' => ['name' => 'commercial_partner', 'label' => 'Distribuidor', 'permissions' => []],
            'event_organizer' => ['name' => 'event_organizer', 'label' => 'Organizador de eventos', 'permissions' => []],
        ];
    }
}

<?php

namespace App\Services\Authorization;

class PermissionCatalog
{
    public static function all(): array
    {
        $names = ['technicians.reconcile', 'technicians.view', 'technicians.configure', 'technicians.pay', 'technicians.reverse', 'packages.manage', 'system.setup', 'events.create', 'platform.admin', 'dashboard.view', 'users.view', 'users.create', 'users.update', 'users.deactivate', 'roles.view', 'roles.manage', 'permissions.assign', 'employees.view', 'employees.manage', 'customers.view', 'customers.manage', 'events.view_assigned', 'events.assign_staff', 'events.financial.manage', 'products.view', 'products.manage', 'prices.view', 'equipment.view', 'equipment.manage', 'equipment.view_assigned', 'equipment.maintenance.manage', 'checklists.view', 'checklists.manage', 'settings.manage', 'packages.view', 'inventory.adjustments.request', 'inventory.adjustments.approve', 'commercial.receive', 'commercial.prices', 'commercial.manage', 'sales.view_own', 'sales.record_own', 'sales.price.override', 'sales.catalog.capture', 'sales.cancel.request', 'sales.cancel.approve', 'finance.dashboard.view', 'finance.reports.view', 'compliance.documents.view', 'compliance.incidents.review'];
        $names = array_merge($names, ['shows.view', 'shows.manage', 'shows.approve', 'shows.effects.manage']);
        $names = array_merge($names, ['website.media.manage', 'website.products.manage', 'website.packages.manage', 'website.portfolio.manage', 'website.publish', 'website.requests.view', 'website.requests.manage', 'website.requests.assign', 'website.quotes.manage', 'website.discounts.authorize', 'website.requests.convert', 'website.organizer.configure']);
        foreach (config('inventory.role_permissions', []) as $permissions) {
            $names = array_merge($names, $permissions);
        }
        $names = array_merge($names, ['inventory.capture.regulated', 'inventory.capture.confirm', 'inventory.override_protected', 'rules.manage', 'mobile.override', 'mobile.protocol.manage']);
        $names = array_merge($names, array_keys(PreparationPermissions::COMPATIBILITY));
        $names = array_merge($names, ['sales.discounts.authorize', 'sales.correct', 'sales.locations.all']);
        $names = array_merge($names, ['sales.shift.own', 'sales.registers.manage', 'sales.shift.validate', 'sales.shift.reopen', 'sales.price.capture', 'sales.customer_type.change', 'sales.discounts.request', 'sales.discounts.apply', 'sales.bonus', 'sales.credit', 'sales.consignment', 'sales.stock.exception', 'sales.payment.record', 'sales.payment.approve', 'sales.return.accept', 'sales.customers.create', 'finance.cash.view', 'finance.costs.view', 'finance.profit.view', 'finance.export', 'finance.reconcile', 'finance.allowance.record', 'finance.amounts.edit', 'finance.payment.record', 'finance.payment.approve']);
        $names = array_merge($names, array_values(EventPermissions::FIELDS), EventPermissions::ACTIONS, \App\Services\Inventory\InventoryAccess::OPERATIONS);
        $names = array_merge($names, array_map(fn ($action) => 'consignments.'.$action, \App\Services\Commercial\ConsignmentAccess::ACTIONS));
        $names = array_merge($names, array_map(fn ($action) => 'pos.accounts.'.$action, \App\Services\Cashier\PosAccountAccess::ACTIONS));
        $names = array_merge($names, \App\Services\Payments\PaymentIntegrationAccess::PERMISSIONS);
        $result = [];
        foreach (array_unique($names) as $name) {
            $result[$name] = ['name' => $name, 'module' => explode('.', $name)[0], 'sensitive' => (str_starts_with($name, 'shows.') && $name !== 'shows.view') || str_starts_with($name, 'payments.') || str_starts_with($name, 'consignments.') || str_starts_with($name, 'finance.') || in_array($name, ['sales.price.capture', 'sales.customer_type.change', 'sales.discounts.apply', 'sales.bonus', 'sales.credit', 'sales.consignment', 'sales.stock.exception', 'sales.payment.approve', 'sales.return.accept', 'sales.shift.validate', 'sales.shift.reopen', 'sales.registers.manage', 'sales.discounts.authorize', 'sales.correct', 'sales.locations.all', 'technicians.reconcile', 'technicians.configure', 'technicians.pay', 'technicians.reverse', 'platform.admin', 'roles.manage', 'permissions.assign', 'inventory.adjust', 'inventory.adjustments.approve', 'inventory.capture.regulated', 'commercial.finance', 'commercial.prices', 'sales.cancel.approve', 'rules.manage', 'events.prices.update', 'events.advance.record', 'events.contract.update', 'events.cancel.approve', 'events.after_preparation.approve', 'events.profit.view', ...\App\Services\Inventory\InventoryAccess::OPERATIONS])];
        }
        ksort($result);

        return $result;
    }

    public static function profiles(): array
    {
        $technician = ['events.view_assigned', 'equipment.view_assigned', 'inventory.capture', 'mobile.receive', 'mobile.record', 'mobile.correct_own', 'mobile.incident', 'mobile.return', 'mobile.attach', 'mobile.close'];

        return [
            'operations_manager' => ['label' => 'Coordinación de eventos', 'permissions' => ['events.view', 'events.manage', 'events.assign_staff', 'events.reschedule', 'events.package.update', 'events.cancel.request', 'events.contract.update', 'events.preparation.view', 'events.preparation.extras', 'customers.view', 'customers.manage', 'employees.view', 'packages.view', 'products.view', 'equipment.view', 'checklists.view']],
            'warehouse_manager' => ['label' => 'Encargado de almacén', 'permissions' => ['inventory.view', 'inventory.capture', 'inventory.capture.review', 'inventory.capture.receive', 'inventory.dispatch', 'inventory.return', 'inventory.departure.issue', 'inventory.departure.revoke', 'events.prepare', 'events.view', 'products.view', 'products.manage', 'equipment.view', 'purchases.view', 'purchases.receive', 'inventory.adjustments.request']],
            'technician' => ['label' => 'Técnico / Instalador', 'permissions' => $technician],
            'cashier' => ['label' => 'Vendedor / Cajero', 'permissions' => ['prices.view', 'sales.view_own', 'sales.record_own', 'sales.price.override', 'sales.catalog.capture', 'sales.cancel.request']],
            'finance_manager' => ['label' => 'Finanzas / Contabilidad', 'permissions' => ['commercial.view_all', 'commercial.report', 'commercial.finance', 'purchases.view', 'finance.dashboard.view', 'finance.reports.view', 'audit.view']],
            'commercial_partner' => ['label' => 'Distribuidor / Administrador de puesto', 'permissions' => []],
            'maintenance_manager' => ['label' => 'Mantenimiento', 'permissions' => ['equipment.view', 'equipment.maintenance.manage']],
            'compliance_manager' => ['label' => 'Seguridad y cumplimiento', 'permissions' => ['checklists.view', 'compliance.documents.view', 'compliance.incidents.review', 'audit.view']],
        ];
    }

    public static function defaults(string $role): array
    {
        if (in_array($role, ['root', 'admin'])) {
            return array_keys(self::all());
        }
        $permissions = self::profiles()[$role]['permissions'] ?? config('inventory.role_permissions.'.$role, []);
        if ($role === 'user') {
            $permissions[] = 'events.view_assigned';
        }

        return array_values(array_unique($permissions));
    }
}

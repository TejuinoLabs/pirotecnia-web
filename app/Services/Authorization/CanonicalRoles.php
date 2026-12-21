<?php

namespace App\Services\Authorization;

/** Logical roles reuse exact existing equivalents; legacy definitions remain unchanged. */
final class CanonicalRoles
{
    public const RESERVED = ['platform.admin', 'system.setup', 'mobile.protocol.manage'];

    public static function definitions(): array
    {
        $all = array_keys(PermissionCatalog::all());

        return [
            'root' => ['name' => 'root', 'label' => 'Root', 'permissions' => $all],
            // Legacy admin is broader than a general administrator, so it is not an equivalent.
            'general_admin' => ['name' => 'general_admin', 'label' => 'Administrador general', 'permissions' => array_values(array_diff($all, self::RESERVED))],
            'event_coordinator' => ['name' => 'operations_manager', 'label' => 'Coordinador de eventos', 'permissions' => [
                'events.view', 'events.create', 'events.assign_staff', 'events.reschedule', 'events.package.update',
                'events.cancel.request', 'events.contract.view', 'events.contract.update', 'events.advance.record',
                'events.preparation.view', 'events.preparation.extras', 'customers.view', 'customers.manage',
                'employees.view', 'packages.view', 'products.view', 'equipment.view', 'checklists.view',
            ]],
            'warehouse_manager' => ['name' => 'warehouse_manager', 'label' => 'Encargado de almacén', 'permissions' => [
                'inventory.view', 'inventory.capture', 'inventory.capture.review', 'inventory.capture.receive',
                'inventory.dispatch', 'inventory.return', 'inventory.departure.issue', 'inventory.departure.revoke',
                'events.prepare', 'events.view', 'products.view', 'equipment.view', 'purchases.view',
                'purchases.receive', 'inventory.adjustments.request',
                'inventory.entries.record', 'inventory.quantities.change', 'inventory.loss.record',
                'inventory.transfers.manage', 'inventory.kits.manage', 'inventory.identities.manage',
            ]],
            'technician' => ['name' => 'technician', 'label' => 'Técnico instalador', 'permissions' => [
                'events.view_assigned', 'equipment.view_assigned', 'inventory.capture', 'mobile.receive',
                'mobile.record', 'mobile.correct_own', 'mobile.incident', 'mobile.return', 'mobile.attach', 'mobile.close',
            ]],
            'operations_supervisor' => ['name' => 'operations_supervisor', 'label' => 'Supervisor operativo', 'permissions' => [
                'checklists.view', 'events.view_assigned', 'events.supervise', 'compliance.documents.view', 'compliance.incidents.review',
            ]],
            'cashier' => ['name' => 'cashier', 'label' => 'Vendedor / Cajero', 'permissions' => [
                'prices.view', 'sales.view_own', 'sales.record_own', 'sales.cancel.request', 'sales.shift.own', 'sales.discounts.request', 'sales.customers.create',
                'pos.accounts.create', 'pos.accounts.view_own', 'pos.accounts.edit_own', 'pos.accounts.checkout', 'pos.accounts.queue', 'pos.accounts.move', 'pos.accounts.merge', 'pos.accounts.split', 'pos.accounts.cancel',
                'consignments.view', 'consignments.create', 'consignments.deliver', 'consignments.restock', 'consignments.payment', 'consignments.return', 'consignments.price.pending', 'consignments.refund.execute',
            ]],
            'branch_manager' => ['name' => 'branch_manager', 'label' => 'Encargado de sucursal', 'permissions' => [
                'inventory.view', 'inventory.capture', 'inventory.capture.review', 'inventory.capture.receive',
                'sales.view', 'customers.view', 'employees.view', 'products.view', 'prices.view', 'finance.cash.view', 'sales.shift.own', 'sales.registers.manage', 'sales.shift.validate', 'sales.discounts.apply',
                'pos.accounts.create', 'pos.accounts.view_own', 'pos.accounts.view_branch', 'pos.accounts.edit_own', 'pos.accounts.edit_others', 'pos.accounts.checkout', 'pos.accounts.queue', 'pos.accounts.transfer', 'pos.accounts.move', 'pos.accounts.merge', 'pos.accounts.split', 'pos.accounts.cancel', 'pos.accounts.tokens', 'pos.accounts.audit',
                'consignments.view', 'consignments.reports', 'consignments.overpay', 'consignments.payment.approve', 'consignments.return.approve', 'consignments.return.credit', 'consignments.price', 'consignments.cut.partial', 'consignments.cut.final', 'consignments.refund.authorize', 'consignments.reopen', 'consignments.audit',
            ]],
            'finance_manager' => ['name' => 'finance_manager', 'label' => 'Finanzas', 'permissions' => [
                'commercial.view_all', 'commercial.report', 'commercial.finance', 'purchases.view', 'purchases.create', 'customers.view', 'products.view',
                'finance.dashboard.view', 'finance.reports.view', 'audit.view', 'sales.view',
                'events.contract.view', 'events.profit.view', 'events.advance.record',
                'technicians.view', 'technicians.configure', 'technicians.reconcile', 'technicians.pay', 'finance.cash.view', 'finance.costs.view', 'finance.profit.view', 'finance.export', 'finance.reconcile', 'finance.allowance.record', 'finance.amounts.edit', 'finance.payment.record', 'finance.payment.approve', 'sales.payment.approve', 'sales.shift.validate',
                'consignments.view', 'consignments.reports', 'consignments.audit', 'consignments.payment.approve', 'consignments.refund.authorize', 'consignments.cut.partial', 'consignments.cut.final', 'consignments.reverse',
            ]],
            // External access is granted by verified customer links and account/event memberships,
            // never by granting internal commercial.* or events.* permissions to these roles.
            'customer' => ['name' => 'website_customer', 'label' => 'Cliente', 'permissions' => []],
            'distributor' => ['name' => 'commercial_partner', 'label' => 'Distribuidor', 'permissions' => []],
            'event_organizer' => ['name' => 'event_organizer', 'label' => 'Organizador de eventos', 'permissions' => []],
        ];
    }
}

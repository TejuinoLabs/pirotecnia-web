<?php

return ['navigation' => [
    'event-operations' => ['id' => 'event-operations', 'title' => 'Preparación, salidas y mi equipo', 'icon' => 'local_shipping', 'web_path' => '/panel/events/operations', 'mobile_path' => '/event-operations', 'permissions' => ['events.prepare', 'events.preparation.view', 'mobile.receive', 'inventory.return', 'events.supervise'], 'order' => 12],
    'earnings' => ['id' => 'earnings', 'title' => 'Mis ganancias', 'icon' => 'payments', 'web_path' => '/workspace', 'mobile_path' => '/mis-ganancias', 'permissions' => ['events.view_assigned'], 'order' => 22],
    'technician-payments' => ['id' => 'technician-payments', 'title' => 'Pagos a técnicos', 'icon' => 'payments', 'web_path' => '/technician-payments', 'mobile_path' => null, 'permissions' => ['technicians.view'], 'order' => 23],
    'dashboard' => ['id' => 'dashboard', 'title' => 'Resumen general', 'icon' => 'dashboard', 'web_path' => '/home', 'mobile_path' => '/home', 'permissions' => ['dashboard.view'], 'order' => 1],
    'events' => ['id' => 'events', 'title' => 'Eventos', 'icon' => 'event', 'web_path' => '/panel/events', 'mobile_path' => '/events', 'permissions' => ['events.view'], 'order' => 10],
    'assigned' => ['id' => 'assigned', 'title' => 'Mis eventos y checklists', 'icon' => 'checklist', 'web_path' => '/workspace', 'mobile_path' => '/employee_dashboard', 'permissions' => ['events.view_assigned'], 'order' => 11],
    'users' => ['id' => 'users', 'title' => 'Usuarios y autorización', 'icon' => 'manage_accounts', 'web_path' => '/authorization', 'mobile_path' => null, 'permissions' => ['users.view', 'roles.view'], 'order' => 20],
    'employees' => ['id' => 'employees', 'title' => 'Personal', 'icon' => 'badge', 'web_path' => '/panel/employees', 'mobile_path' => '/employees', 'permissions' => ['employees.view'], 'order' => 21],
    'inventory' => ['id' => 'inventory', 'title' => 'Inventario y equipos', 'icon' => 'inventory_2', 'web_path' => '/inventory', 'mobile_path' => '/inventory', 'permissions' => ['inventory.view'], 'order' => 30],
    'capture' => ['id' => 'capture', 'title' => 'Inventario inteligente', 'icon' => 'auto_awesome', 'web_path' => '/inventory/intelligent', 'mobile_path' => '/intelligent-inventory', 'permissions' => ['inventory.capture'], 'order' => 31],
    'adjustments' => ['id' => 'adjustments', 'title' => 'Solicitudes de ajuste', 'icon' => 'fact_check', 'web_path' => '/inventory/adjustment-requests', 'mobile_path' => null, 'permissions' => ['inventory.adjustments.request', 'inventory.adjustments.approve'], 'order' => 32],
    'commercial' => ['id' => 'commercial', 'title' => 'Distribuidores y Puestos', 'icon' => 'store', 'web_path' => '/commercial', 'mobile_path' => '/commercial-accounts', 'permissions' => ['commercial.view_all'], 'order' => 40],
    'cashier' => ['id' => 'cashier', 'title' => 'Punto de venta', 'icon' => 'point_of_sale', 'web_path' => '/cashier', 'mobile_path' => '/pos', 'permissions' => ['sales.view_own', 'sales.cancel.approve', 'finance.cash.view'], 'order' => 41],
    'purchases' => ['id' => 'purchases', 'title' => 'Compras', 'icon' => 'shopping_cart', 'web_path' => '/panel/purchases', 'mobile_path' => '/purchases', 'permissions' => ['purchases.view'], 'order' => 50],
    'sales' => ['id' => 'sales', 'title' => 'Ventas', 'icon' => 'receipt', 'web_path' => '/panel/sales', 'mobile_path' => '/sales', 'permissions' => ['sales.view'], 'order' => 51],
    'packages' => ['id' => 'packages', 'title' => 'Paquetes', 'icon' => 'category', 'web_path' => '/settings/packages', 'mobile_path' => '/packages', 'permissions' => ['packages.view', 'packages.manage'], 'order' => 60],
    'products' => ['id' => 'products', 'title' => 'Productos', 'icon' => 'category', 'web_path' => '/settings/products', 'mobile_path' => '/products', 'permissions' => ['products.view', 'products.manage'], 'order' => 61],
    'equipment' => ['id' => 'equipment', 'title' => 'Equipos', 'icon' => 'construction', 'web_path' => '/settings/equipments', 'mobile_path' => '/equipments', 'permissions' => ['equipment.view'], 'order' => 62],
    'audit' => ['id' => 'audit', 'title' => 'Auditoría', 'icon' => 'history', 'web_path' => '/inventory/audit', 'mobile_path' => null, 'permissions' => ['audit.view'], 'order' => 70],
    'settings' => ['id' => 'settings', 'title' => 'Configuración', 'icon' => 'settings', 'web_path' => '/settings', 'mobile_path' => null, 'permissions' => ['settings.manage'], 'order' => 80],
]];

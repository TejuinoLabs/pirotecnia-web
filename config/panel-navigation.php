<?php

// Presentation only. AuthorizationService and existing route boundaries remain authoritative.
return [
    'groups' => [
        'artistic' => ['label' => 'Diseño artístico', 'icon' => 'auto_awesome', 'items' => [
            ['id' => 'effect-builder', 'label' => 'Constructor de efectos', 'icon' => 'auto_fix_high', 'route' => 'shows.builder', 'all' => ['shows.view']],
            ['id' => 'show-designer', 'label' => 'Diseñador de espectáculos', 'icon' => 'movie', 'route' => 'shows.index', 'all' => ['shows.view']],
        ]],
        'general' => ['label' => 'General', 'icon' => 'home', 'items' => [
            ['id' => 'dashboard', 'module' => 'dashboard'],
            ['id' => 'workspace', 'label' => 'Inicio', 'icon' => 'apps', 'path' => '/workspace'],
        ]],
        'direct' => ['label' => 'Acceso directo', 'icon' => 'point_of_sale', 'direct' => true, 'items' => [
            ['id' => 'cashier', 'module' => 'cashier'],
        ]],
        'commercial' => ['label' => 'Comercial', 'icon' => 'storefront', 'items' => [
            ['id' => 'promotions', 'label' => 'Promociones y recomendaciones', 'icon' => 'local_offer', 'route' => 'promotions.admin', 'all' => ['settings.manage']],
            ['id' => 'customers', 'label' => 'Clientes y mayoreo', 'icon' => 'groups', 'route' => 'customers.admin.index', 'all' => ['customers.manage', 'settings.manage']],
            ['id' => 'sales', 'module' => 'sales'],
            ['id' => 'sales-products', 'label' => 'Productos vendidos', 'icon' => 'leaderboard', 'route' => 'sales.products', 'all' => ['sales.view']],
            ['id' => 'commercial', 'module' => 'commercial', 'label' => 'Distribuidores y puestos', 'description' => 'Cuentas, consignaciones, abonos y estados de cuenta dentro del módulo existente.'],
        ]],
        'events' => ['label' => 'Eventos', 'icon' => 'event', 'items' => [
            ['id' => 'events', 'module' => 'events', 'label' => 'Listado de eventos'],
            ['id' => 'organizer', 'label' => 'Organizador comercial', 'icon' => 'auto_awesome', 'route' => 'organizer.admin.index', 'any' => ['website.requests.view', 'website.portfolio.manage', 'website.packages.manage', 'website.organizer.configure']],
            ['id' => 'website-requests', 'label' => 'Solicitudes del sitio', 'icon' => 'contact_mail', 'route' => 'website.platform', 'query' => ['tab' => 'requests'], 'all' => ['events.manage']],
            ['id' => 'packages', 'module' => 'packages', 'label' => 'Paquetes de eventos', 'all' => ['packages.view']],
            ['id' => 'event-operations', 'module' => 'event-operations', 'label' => 'Salidas y mi equipo'],
            ['id' => 'preparations', 'label' => 'Preparación de eventos', 'icon' => 'local_shipping', 'route' => 'inventory.preparations', 'all' => ['events.prepare']],
        ]],
        'inventory' => ['label' => 'Inventario', 'icon' => 'inventory_2', 'items' => [
            ['id' => 'inventory', 'module' => 'inventory', 'label' => 'Existencias', 'route' => 'inventories.index', 'aliases' => ['/inventory']],
            ['id' => 'movements', 'label' => 'Movimientos y Kardex', 'icon' => 'swap_vert', 'route' => 'inventory.kardex', 'all' => ['inventory.view']],
            ['id' => 'purchases', 'module' => 'purchases'],
            ['id' => 'needs', 'label' => 'Necesidades de inventario', 'icon' => 'pending_actions', 'route' => 'inventory.needs', 'all' => ['inventory.view']],
            ['id' => 'transfers', 'label' => 'Transferencias', 'icon' => 'compare_arrows', 'route' => 'inventory.transfers', 'all' => ['inventory.view']],
            ['id' => 'adjustments', 'module' => 'adjustments'],
            ['id' => 'capture', 'module' => 'capture', 'description' => 'Capturas, identificación y activos físicos existentes.'],
            ['id' => 'physical-equipment', 'label' => 'Kits y activos físicos', 'icon' => 'qr_code_scanner', 'route' => 'inventory.event-equipment', 'all' => ['inventory.view']],
            ['id' => 'equipment', 'module' => 'equipment', 'label' => 'Equipos de catálogo', 'description' => 'Catálogo técnico de eventos; conserva su identidad y relaciones.'],
        ]],
        'catalogue' => ['label' => 'Catálogo', 'icon' => 'category', 'items' => [
            ['id' => 'products', 'module' => 'products', 'all' => ['products.view']],
            // The current outer route boundary also requires platform.admin on this controller.
            ['id' => 'prices', 'label' => 'Presentaciones y precios', 'icon' => 'price_change', 'route' => 'settings.products.price-matrix', 'all' => ['products.manage', 'prices.view', 'platform.admin']],
            ['id' => 'families', 'label' => 'Familias', 'icon' => 'account_tree', 'route' => 'settings.products.index', 'query' => ['catalog_section' => 'families'], 'all' => ['products.view', 'products.manage', 'platform.admin']],
            ['id' => 'terms', 'label' => 'Términos de búsqueda', 'icon' => 'manage_search', 'route' => 'settings.products.index', 'query' => ['catalog_section' => 'terms'], 'all' => ['products.view', 'products.manage', 'platform.admin']],
            ['id' => 'labels', 'label' => 'Etiquetas y códigos de barras', 'icon' => 'barcode_scanner', 'route' => 'products.labels', 'all' => ['products.manage']],
            ['id' => 'transfer', 'label' => 'Importar y exportar', 'icon' => 'import_export', 'route' => 'settings.products.index', 'query' => ['catalog_section' => 'transfer'], 'aliases' => ['/settings/products/import'], 'all' => ['products.view', 'products.manage']],
        ]],
        'staff' => ['label' => 'Personal', 'icon' => 'groups', 'items' => [
            ['id' => 'technician-payments', 'module' => 'technician-payments'],
            // Existing outer boundary classifies indexEmployees as management.
            ['id' => 'employees', 'label' => 'Empleados', 'icon' => 'badge', 'route' => 'employees.index', 'all' => ['employees.manage']],
        ]],
        'administration' => ['label' => 'Administración', 'icon' => 'admin_panel_settings', 'items' => [
            ['id' => 'users', 'module' => 'users', 'label' => 'Usuarios y accesos', 'aliases' => ['/panel/users']],
            ['id' => 'audit', 'module' => 'audit'],
            ['id' => 'settings', 'module' => 'settings'],
        ]],
    ],
    'settings' => [
        'integrations' => ['label' => 'Integraciones', 'icon' => 'hub', 'items' => [['id' => 'mercadopago', 'label' => 'Mercado Pago', 'description' => 'Cuentas OAuth y terminales para pirotécnica.', 'icon' => 'payments', 'route' => 'integrations.mercadopago', 'all' => ['payments.transactions.view']]]],
        'general' => ['label' => 'General', 'icon' => 'settings', 'items' => [
            ['id' => 'user-access', 'label' => 'Usuarios y accesos', 'description' => 'Identidades, concesiones, invitaciones y sesiones.', 'icon' => 'manage_accounts', 'path' => '/authorization', 'all' => ['users.view']],
            ['id' => 'website', 'label' => 'Mi sitio web', 'description' => 'Contenido, medios autorizados y publicación del sitio institucional.', 'icon' => 'language', 'route' => 'settings.website.index', 'aliases' => ['/panel/website'], 'all' => ['settings.manage']],
            ['id' => 'setup', 'label' => 'Asistente de configuración inicial', 'description' => 'Asistente existente para preparar el sistema.', 'icon' => 'tune', 'route' => 'settings.setup', 'all' => ['settings.manage', 'system.setup']],
        ]],
        'commercial' => ['label' => 'Comercial', 'icon' => 'storefront', 'items' => [
            ['id' => 'client_types', 'label' => 'Tipos de cliente', 'icon' => 'groups', 'route' => 'settings.client-types.index', 'all' => ['settings.manage']],
        ]],
        'catalogue' => ['label' => 'Catálogo', 'icon' => 'category', 'items' => [
            ['id' => 'attributes', 'label' => 'Atributos', 'icon' => 'tune', 'route' => 'settings.inventory.attributes', 'all' => ['products.view', 'inventory.view']],
            ['id' => 'effects', 'label' => 'Efectos', 'icon' => 'auto_awesome', 'route' => 'settings.inventory.effects', 'all' => ['products.view', 'inventory.view']],
            ['id' => 'colors', 'label' => 'Colores', 'icon' => 'palette', 'route' => 'settings.inventory.colors', 'all' => ['products.view', 'inventory.view']],
            ['id' => 'profiles', 'label' => 'Perfiles de producto', 'icon' => 'checklist', 'route' => 'settings.inventory.profiles', 'all' => ['products.view', 'inventory.view']],
            ['id' => 'legacy_categories', 'label' => 'Categorías heredadas', 'description' => 'Compatibilidad histórica; Familias es la clasificación vigente del catálogo.', 'icon' => 'history', 'route' => 'settings.inventory.categories', 'all' => ['products.view', 'inventory.view'], 'advanced' => true],
        ]],
        'inventory' => ['label' => 'Inventario', 'icon' => 'inventory_2', 'items' => [
            ['id' => 'locations', 'label' => 'Ubicaciones', 'icon' => 'location_on', 'route' => 'settings.inventory.locations', 'all' => ['products.view', 'inventory.view']],
            ['id' => 'rules', 'label' => 'Reglas de inventario', 'icon' => 'shield', 'route' => 'inventory.rules', 'all' => ['products.view', 'inventory.view']],
        ]],
        'events' => ['label' => 'Eventos', 'icon' => 'event', 'items' => [
            ['id' => 'event_types', 'label' => 'Tipos de evento', 'icon' => 'festival', 'route' => 'settings.event_types.index', 'all' => ['settings.manage']],
            ['id' => 'requirements', 'label' => 'Requerimientos de paquetes', 'icon' => 'checklist', 'route' => 'settings.package-requirements', 'all' => ['products.view', 'events.view']],
        ]],
        'staff' => ['label' => 'Personal', 'icon' => 'groups', 'items' => [
            ['id' => 'experience', 'label' => 'Niveles de experiencia', 'icon' => 'badge', 'route' => 'settings.experience-levels.index', 'all' => ['settings.manage']],
        ]],
    ],
];

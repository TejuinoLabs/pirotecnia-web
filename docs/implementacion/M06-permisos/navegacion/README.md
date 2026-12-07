# Navegación agrupada y Configuración compacta

2026-12-07. Incremento transversal M06/M04. Implementado y verificado automáticamente; **EN_VALIDACION** hasta aceptación humana y comprobación con lector de pantalla y dispositivos físicos. No se modifica el alcance de los módulos pendientes del MVP.

## Uso

El Punto de venta aparece primero para quien tenga acceso. El menú agrupa General, Comercial, Eventos, Inventario, Catálogo, Personal y Administración; los grupos vacíos desaparecen. Un clic abre o cierra un grupo. La pantalla actual abre su grupo y muestra una única opción con `aria-current="page"`, incluida la sección del catálogo indicada en la URL.

El botón inferior de doble flecha alterna menú expandido (256 px) y compacto (72 px). El botón de menú del encabezado oculta o recupera la navegación y el espacio correspondiente. El modo compacto conserva iconos con nombre accesible y tooltip al recibir foco o puntero. El control de accesibilidad amplía los destinos de 44 a 52 px. La cuenta y salida permanecen abajo; solo las opciones se desplazan.

En teléfono/tablet de ancho inferior a 1024 px se usa un panel superpuesto, cerrado inicialmente. Abrirlo enfoca Cerrar; Tab y Shift+Tab circulan dentro, Escape/overlay lo cierran y devuelven el foco al botón de apertura. El contenido de fondo queda `inert`. Flechas arriba/abajo, Inicio/Fin recorren controles; derecha/izquierda abren/cierran grupos. No se interceptan atajos con modificadores ni Escape ya consumido por un diálogo.

Las preferencias de modo, grupos y tamaño se conservan en `localStorage`, clave `psr:navigation:v1:<id de usuario>`. El grupo de la ruta actual se abre al cargar aunque hubiera quedado cerrado. El panel móvil no se persiste abierto. Al cambiar orientación/ancho, el panel móvil se cierra sin alterar la preferencia de escritorio. Almacenamiento no disponible o corrupto usa valores predeterminados y no bloquea la navegación.

Configuración muestra seis grupos compactos de parámetros y catálogos auxiliares, según autorización. Productos, Paquetes y Equipos se abren desde sus grupos operativos. Categorías heredadas se mantiene en un desplegable de compatibilidad; no sustituye Familias ni modifica datos históricos. Mis módulos reutiliza el mismo directorio agrupado que el menú.

## Auditoría de funcionalidades y rutas

Las rutas conservan sus URL y nombres. No hay redirecciones nuevas, migraciones, concesiones, controladores de módulos ni cambios de datos. Los formularios y acciones contextuales siguen entrando por sus índices existentes.

| Ruta anterior / capacidad existente | Destino de navegación nuevo |
|---|---|
| `/home`, `/workspace` | General → Resumen general, Mis módulos |
| `/cashier` | Acceso directo → Punto de venta |
| `/panel/sales` | Comercial → Ventas |
| `/commercial` | Comercial → Distribuidores y puestos; integra cuentas, consignaciones, abonos y estados de cuenta |
| `/panel/events` | Eventos → Listado de eventos |
| `/settings/packages` | Eventos → Paquetes de eventos |
| `/panel/events/preparations` | Eventos → Entregas y recepciones |
| `/inventory` (redirige al índice actual), `/panel/inventories` | Inventario → Existencias; ambos reconocen grupo activo |
| `/inventory/kardex` | Inventario → Movimientos |
| `/panel/purchases` | Inventario → Compras |
| `/inventory/needs`, `/inventory/transfers` | Inventario → Necesidades de inventario, Traslados |
| `/inventory/adjustment-requests` | Inventario → Solicitudes de ajuste |
| `/inventory/intelligent` | Inventario → Inventario inteligente |
| `/settings/equipments` | Inventario → Equipos de catálogo |
| `/settings/products` y creación/edición de sus productos | Catálogo → Productos |
| `/settings/product-price-matrix` | Catálogo → Presentaciones y precios |
| `/settings/products?catalog_section=families` | Catálogo → Familias (sección real del catálogo) |
| `/settings/products?catalog_section=terms` | Catálogo → Términos de búsqueda |
| `/settings/products?catalog_section=transfer`, `/settings/products/import` | Catálogo → Importar y exportar |
| Etiquetas QR/barras: acción de selección de Productos | Sigue dentro de Productos; sin un enlace GET ficticio a un generador independiente |
| `/panel/employees` | Personal → Empleados, sujeto a la restricción efectiva actual detallada abajo |
| `/authorization`, `/panel/users/*` | Administración → Usuarios y permisos |
| `/inventory/audit`, `/settings` | Administración → Auditoría, Configuración |
| `/settings/setup` | Configuración → General |
| `/settings/client-types` | Configuración → Comercial |
| `/settings/inventory/{attributes,effects,colors,profiles,categories}` | Configuración → Catálogo; categorías bajo opciones heredadas |
| `/settings/inventory/{locations}`, `/settings/inventory-rules` | Configuración → Inventario |
| `/settings/event-types`, `/settings/package-requirements` | Configuración → Eventos |
| `/settings/experience-levels` | Configuración → Personal |

**Sin pantalla web independiente utilizable:** directorio de clientes, calendario, cotizaciones, reservas, asignaciones de personal, capacitaciones, informes generales y herramientas físicas. No se agregan entradas para completar la lista propuesta. Los datos/clientes, reservas y trabajo del técnico que ya existen se conservan dentro de sus flujos operativos/API/aplicación móvil. El servicio de módulos móvil no cambia.

**Rutas heredadas que no se promueven:** `/settings/product-roles` está registrada pero `ProductRoleController` no implementa su índice; `/settings/menu` administra registros antiguos y falla sin `Menu(1)`, además no controla el menú actual. No estaban en las tarjetas principales de Configuración. Se conservan rutas/controladores/datos, sin exponer accesos nuevos a pantallas defectuosas. Rehabilitarlas requiere una tarea independiente.

**Equipos y herramientas:** `Equipment`/`equipments` es un catálogo técnico con relaciones de paquetes, eventos y compras. `inventory_assets` identifica activos físicos asociados a productos en el flujo de inventario inteligente. No son la misma entidad: no se fusionan tablas, cantidades, identidades ni historiales. No existe un índice web independiente de herramientas/activos que justifique otro enlace.

## Matriz de permisos efectivos

La fuente de autoridad sigue siendo `AuthorizationService::effective()` (roles, permisos individuales y denegaciones), `modules()` (incluye membresías comerciales), middleware y servicios existentes. Se calculan por solicitud, sin caché de facultades. La matriz es presentación y no concede acceso.

| Opción | Condición efectiva de visibilidad |
|---|---|
| Resumen | Módulo `dashboard` (`dashboard.view`) |
| Mis módulos | Usuario autenticado activo; frontera global rechaza cuentas desactivadas |
| POS | Módulo `cashier` (`sales.view_own` o `sales.cancel.approve`) |
| Ventas / eventos / compras | Módulo correspondiente: `sales.view`, `events.view`, `purchases.view` |
| Distribuidores y puestos | `commercial.view_all` o membresía comercial activa existente |
| Existencias, movimientos, necesidades, traslados | `inventory.view` |
| Entregas y recepciones | `events.prepare` |
| Ajustes | `inventory.adjustments.request` o `inventory.adjustments.approve` |
| Inventario inteligente / equipos de catálogo | `inventory.capture` / `equipment.view` |
| Productos / paquetes | Módulo existente y `products.view` / `packages.view` respectivamente |
| Matriz de precios | `products.manage` + `prices.view` + `platform.admin` |
| Familias / términos | `products.view` + `products.manage` + `platform.admin` |
| Importar/exportar | `products.view` + `products.manage` |
| Empleados | `employees.manage` por frontera heredada actual; no se exige una facultad de lectura adicional que la ruta no comprueba |
| Usuarios y permisos / auditoría / configuración | `users.view` o `roles.view` / `audit.view` / `settings.manage` |
| Asistente inicial | Acceso a Configuración + `system.setup` |
| Tipos de cliente/evento y niveles de experiencia | `settings.manage` |
| Catálogos de inventario y reglas | Acceso a Configuración + `products.view` + `inventory.view` |
| Requerimientos de paquetes | Acceso a Configuración + `products.view` + `events.view` |

Dos restricciones previas se conservan deliberadamente: `AuthorizationBoundary` requiere `platform.admin` además de las comprobaciones internas en los controladores de búsqueda/matriz; y trata `UserController::indexEmployees` como gestión de empleados por su clasificación de métodos. No se relajan al rediseñar el menú. Un perfil de coordinación con solo `employees.view` no ve un enlace que actualmente respondería 403. Corregir esa clasificación requiere una revisión específica de autorización.

| Perfil de referencia existente | Navegación con sus permisos predeterminados |
|---|---|
| `admin` / `root` | Todas las opciones implementadas |
| `operations_manager` | General, Eventos/Paquetes, Productos, Equipos de catálogo; Empleados requiere facultad efectiva adicional indicada arriba |
| `warehouse_manager` | General, Eventos/Entregas, Inventario/Compras/Ajustes, Productos/Importar-exportar, Equipos |
| `technician` | Mis módulos e Inventario inteligente; eventos/checklists asignados permanecen en móvil |
| `cashier` | Mis módulos y POS |
| `finance_manager` | Mis módulos, Distribuidores y puestos, Compras, Auditoría; sin un informe web ficticio |
| `commercial_partner` | Mis módulos; Comercial cuando exista membresía activa |
| `maintenance_manager` | Mis módulos y Equipos de catálogo |
| `compliance_manager` | Mis módulos y Auditoría |

Las personalizaciones y denegaciones prevalecen sobre esta referencia de perfiles. Las pruebas recorren los enlaces de todos los roles sembrados; no se usan nombres de rol para filtrar la interfaz.

## Arquitectura técnica

`config/panel-navigation.php` declara agrupación, rutas existentes, etiquetas y requisitos adicionales de presentación. No reemplaza `config/authorization.php`: su contrato plano sigue sirviendo al API/móvil. `PanelNavigation` proyecta grupos permitidos usando los módulos autorizados, verifica existencia de rutas, omite grupos vacíos y elige el enlace más específico (ruta y consulta). Se reutiliza en la plantilla principal, Configuración y Mis módulos.

El componente Blade `panel.navigation-directory` presenta enlaces de apoyo sin contadores ni consultas por tarjeta. `SettingsController` entrega la proyección calculada a la plantilla para no repetirla. No quedan lecturas de esquema/conteos por catálogo en Configuración. La plantilla lateral usa una sola lista para ambos modos. `panel-navigation.js` registra el componente Alpine antes de `Livewire.start()`; contiene preferencias, foco, teclado, tooltip y actualización del estado activo cuando Catálogo cambia su URL sin recargar. El evento `panel:location-changed` únicamente sincroniza presentación; no recarga listas ni descarta selección/filtros.

Se conservan el observador de tablas adaptativas, recursos Vite y las rutas originales. Los estilos `shell-*` son compartidos por todo el panel y usan tokens institucionales. Los antiguos parciales sueltos `templates/adminlte/sidebar.blade.php` y `navbar.blade.php` no son el punto de montaje de la plantilla activa; no se crea otro registro operativo allí.

## Aceptación y pruebas

- [x] Ningún grupo vacío ni enlace duplicado a un mismo destino; todas las superficies de módulos web previos aparecen en su grupo autorizado (asignados conserva Mis módulos/móvil).
- [x] Todos los enlaces visibles del administrador, Configuración y perfiles predeterminados responden correctamente en HTTP con SQLite aislado.
- [x] Denegación explícita y concesión individual se reflejan en la siguiente proyección; membresía comercial mantiene acceso limitado y revocación lo retira.
- [x] Intentos directos a Configuración/Productos por cajero y a Configuración por miembro comercial continúan con 403.
- [x] Una sola opción activa, prioridades de subruta/consulta, importación heredada y consulta malformada tolerada.
- [x] Grupos expandibles, tres modos, tooltip con foco, persistencia tras recarga, desplazamiento independiente y cuenta fija.
- [x] Panel móvil, fondo inerte, foco inicial/restauración, Tab/Shift+Tab y Escape nativos, redimensionado sin desbordamiento.
- [x] Comprobaciones visuales Chrome 1280×800, 768×1024, 1024×768 y 390×844. Configuración antes/después y regresiones de Productos/Inventario.
- [ ] Aceptación humana, Safari/iPad físico y lector de pantalla: sin certificación por emulación.

Evidencia y reproducción en [capturas y resultados](../../evidencia/M06-navegacion/README.md). Diagramas: [navegación general](navegacion.md), [flujo](flujo.md), [clases](clases.md), [casos de uso](casos-de-uso.md).

> Actualización 2026-12-20: el propietario resolvió la decisión pendiente con el [modelo híbrido](../consignaciones/REQUERIMIENTOS_MODELO_HIBRIDO.md). Se conservan importes, sin modalidades por línea para consignación; implementación y nuevas pruebas en [bitácora](../consignaciones/avance.md). Lo que sigue es el registro histórico de la fase 5 anterior a esa decisión.

# Fase 5 — POS, sucursales, caja y finanzas

Estado: implementación local y verificaciones disponibles; cierre pendiente de resolver la contradicción de modalidades de venta del maestro. No iniciar fase 6 todavía.

## Descubrimiento y reutilización

Se leyeron el maestro completo y la bitácora. Se reutilizan AuthorizationService, AssignmentResolver y AccessContext, los borradores persistentes del POS y su UUID/dispositivo/revisión, CashierService, el checkout mixto, Commercial/OperationService, los recibos, InventoryAccess, auditoría y las rutas compartidas web/API. Flutter conserva PosModel, sincronización de borrador, navegación y transporte existentes. Sin dependencias ni autenticación nueva. Los cambios previos de fases 3/4, eventos y matriz de roles se conservan.

La implementación anterior reparte la venta mixta por importes (`allocation_version=1`); PosMixedCheckoutTest rechaza modalidades por producto. El maestro, fase 5, exige «Mantén las modalidades por línea». Se consultó expresamente si conservar importes o implementar modalidades por línea compatibles. Sin respuesta no se altera esta regla financiera ni se declara aceptada toda la fase. Las verificaciones mixtas aquí corresponden al reparto vigente por importes.

## Resultado implementado

- Adaptador PosAccess: sucursal real del documento, concesión completa con sus límites, sin combinar permiso de una sucursal con alcance de otra ni convertir descubrimiento de menú en permiso global. El contexto elegido sigue siendo filtro.
- Caja, turno y operador separados del almacén/sucursal. Apertura, cierre con conteo, corte esperado y diferencia; revisión y reapertura por otra identidad autorizada. Un turno activo por operador y por caja, con índices únicos y bloqueos. Recibos y abonos enlazados una vez; el corte no constituye un segundo libro financiero.
- Excepciones sobre el borrador guardado: precio temporal, faltante, tipo comercial, descuento, bonificación, crédito, consignación y existencia digital. Falta de autorización conserva el carrito. Una excepción no omite las demás validaciones. Precio temporal no concede edición de catálogo.
- Solicitud con motivo e identidad; aprobación independiente, alcance y límites revalidados. La huella cubre contenido comercial y líneas reales; cambiar cantidades/precios invalida. Suspender/reanudar o cerrar sesión conserva una aprobación del mismo contenido. No se puede reutilizar el UUID aprobado para autorizar una venta directa distinta. El recibo identifica al autorizador efectivo.
- Descuento directo requiere una concesión acotada; no se inventa un porcentaje para el negocio. Importes en centavos y límites relativos en puntos base, sin sumar concesiones. Promociones vigentes conservan su motor.
- Abono reportado queda pendiente y usa la operación comercial existente. Otra identidad con facultades valida y contabiliza una vez. Su comprobante pendiente no afirma liquidación. Cancelación/devolución y correcciones exigen facultades separadas.
- Alta rápida de cliente público separada de administrar clientes o asignar tarifa preferencial. Consulta de ventas propias y ventas de sucursal combina únicamente los conjuntos autorizados.
- Costos, rentabilidad, exportación y pagos financieros separados. Proyección POS sin costos/utilidad cuando falta permiso, sin salarios. Las APIs de catálogo también respetan denegación explícita de costos aun con administración de productos/compras.
- Panel web: diálogo de caja/autorizaciones y acceso bajo el encabezado. Flutter: opción en el menú existente, pantalla de operaciones, mismos endpoints y borrador. Se conservan los diseños originales a texto máximo y las referencias visuales.

## Contrato y activación posterior

Rutas en routes/cashier.php compartidas por `/api/cashier` y `/inventory/operations/cashier`: operations; registers; shifts (alta, consulta, cierre, revisión, CSV); authorizations (consulta/revisión); drafts/{uuid}/authorizations; payments/pending y payments/{operation}/approve. Se mantienen autenticación y CSRF web. Los DTO agregan capacidades y requisitos; no sustituyen el contrato plano ni el checkout anterior.

La migración `2026_12_19_235000_create_pos_shifts_and_authorizations.php` crea registros/turnos/enlaces/autorizaciones y agrega operation_id al reporte de abonos. Su reversión se impide para conservar historia. No se ejecutó sobre la base habitual. Para un despliegue posterior se necesitan revisión de esta migración y del bloqueo histórico MySQL, respaldo, migración controlada, actualización explícita de plantillas con RolePermissionsSeeder, asignaciones revisadas y configuración de cajas. Ninguna persona real fue migrada ni recibió permisos aquí.

Modo de autorización 1 conserva compatibilidad; modo 2 requiere facultades y turno propio para cobrar. RolePermissionsSeeder reconoce solo las plantillas históricas conocidas y conserva roles personalizados/inactivos. MissingRolesSeeder sigue creando únicamente faltantes. Para un máximo de descuento, agregar una concesión independiente `sales.discounts.apply` acotada por sucursal y límites `discount_bps` y/o `discount_cents`; no acotar todo un rol para una sola operación. El editor administrativo existente maneja estas concesiones.

## Verificación y límites

- PHPUnit dirigido: 59 pruebas, 726 aserciones, sin fallos. Incluye concesiones completas, Carlos en dos sucursales, límites por debajo/igual/encima, autorizador independiente, revocación, huella, préstamo de UUID rechazado, turno ajeno, mezcla vigente, abonos, proyección y plantillas.
- Regresión amplia final: 451 pruebas, 5043 aserciones; cuatro fallos previos en PosCameraScannerTest y ProductIdentificationTest sobre clasificación no pirotécnica. La expectativa contextual anterior se actualizó para comprobar descubrimiento permitido sin permiso global, y pasa. No se modificó la regla de clasificación.
- Node: 12 pruebas aprobadas, incluido guardado forzado del carrito y ausencia de cobro alternativo tras rechazo.
- Flutter: 165 pruebas aprobadas; incluye POS, acceso, outbox, recibos y referencias visuales originales. Prueba conectada adicional: una aprobada, usando PosModel, sesión/CSRF normales y la API web compartida contra SQLite desechable. No certifica transporte Passport ni dispositivos físicos.
- Chrome con login real: apertura, aprobación independiente/rechazo propio, cobro/cambio, repetición sin duplicado, corte y exportación denegada. Capturas sintéticas 1440/768/390, sin desbordamiento horizontal ni excepciones JavaScript.
- Análisis Flutter de siete archivos sin incidencias; formato Dart sin cambios; APK debug compilado. Sintaxis PHP: 41 archivos válidos. Pint aplicado a ocho archivos nuevos/principales de esta fase; la comprobación ampliada detecta estilo heredado en servicios existentes, que no se reformatean masivamente. git diff --check pasa en ambos repositorios.
- Vite compila; aviso existente por tamaño de chunk. DDL nuevo pasa en MySQL local desechable, con tablas mínimas referenciadas. La cadena histórica completa se bloquea en `2026_12_04_000005_consolidate_catalog_presentations.php`, error 1055/ONLY_FULL_GROUP_BY. Las bases temporales se eliminaron; no se tocó MySQL habitual. No se declara validada la aplicación completa ni concurrencia financiera sobre MySQL.

No se probaron iOS, dispositivos físicos ni producción. La brecha previa de creación de eventos del coordinador permanece fuera de alcance. La aceptación de modalidades por línea sigue pendiente de aclaración. Ver [matriz](matriz-fase-5.md), [ADR](../adr/0006-pos-sucursales-y-caja.md) y [bitácora](avance.md).

## Limpieza del entorno aislado

Las bases MySQL desechables se eliminaron. El cierre del servidor PHP de pruebas 127.0.0.1:8804 (PID observado 83720) fue rechazado por la revisión automática por falta de créditos del workspace, sin ejecutar el comando. No fue un juicio de inseguridad. El servidor queda local con datos sintéticos; su cierre manual sigue pendiente. No se eludió la revisión.

> Limpieza resuelta 2026-12-20: terminó el servidor de fixtures mencionado en el registro histórico. No quedan conexiones del ensayo escuchando en 127.0.0.1:8804. Ver bitácora de consignaciones para la ejecución que completó el cierre.

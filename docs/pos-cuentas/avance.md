# Cuentas abiertas — bitácora de implementación

Fecha: 20 de diciembre de 2026. Trabajo local. No hubo commits, push, despliegue, modificación de `.env`, siembra o migración de la base habitual. Se preservaron los cambios/documentos previos y no se modificó Flutter.

Documento maestro: [requerimiento completo](REQUERIMIENTOS.md). Arquitectura, contratos, instalación, permisos, compatibilidad y rollback: [README](README.md).

## Diagnóstico previo

El POS es Alpine (`cashierPOS`), no un carrito Livewire. `pos_drafts`/`pos_draft_items` ya representaban identidad, cliente, presentación, precios, descuentos, promoción, revisión y checkout/consignación. Se reutilizaron esos datos y los motores de precios, promociones, descuentos, caja, inventario y consignaciones. La restricción de un borrador activo por dispositivo se conserva para clientes legacy y se separa de las nuevas cuentas. No se creó otro motor financiero.

## Etapas ejecutadas

| Fase | Implementación | Verificación durante la etapa |
| --- | --- | --- |
| 1. Núcleo y recuperación | Metadatos de cuenta, numeración por sucursal, estados, adopción idempotente, permisos, carritos independientes, IndexedDB cifrado, cobro existente | 17 PHP / 162 aserciones; aislamiento y reintentos Node; cuatro cuentas, recarga y cinco resoluciones en Chrome |
| 2. Mover/dividir/unir | Cantidades parciales, destino existente/nuevo, políticas explícitas, vista previa reversible, huella de cotización, revisión y commit atómico/idempotente, cancelación y auditoría | Pruebas de vista previa sin escrituras, traslado parcial, descuento fijo repartido exactamente, fusión con historial y rechazo de huella incorrecta |
| 3. Colaboración | Cola por antigüedad, filtros, transferencia a vendedor autorizado, versiones, comparación local/servidor, aprobaciones por solicitante, lectura de nota por vendedor original | Cobro de cuenta lista por otro cajero autorizado; rechazo de otra sucursal; actualización atrasada rechazada; respuestas tardías de guardado, alias y escáner no contaminan otra cuenta |
| 4. Fichas | Rangos, estados, asignación única e historial, espacio QR independiente, reutilización, liberación en venta/cancelación/fusión/entrega, PDF y reimpresión | HTTP de asignación/reintento/conflicto/deshabilitación/permisos/PDF; Chrome con cinco fichas y carrito con productos, sin incrementos por escanear fichas |
| 5. Aceptación | Concurrencia nativa, carga 20/50, desconexión/reconexión, recuperación, teclado, responsive, regresión y documentación | Resultados consolidados debajo; dispositivos/impresión física pendientes explícitos |

Ampliación solicitada durante el trabajo: nota de venta pública, enlace firmado por 30 días, copiar/abrir WhatsApp y vista imprimible; sin autenticación para el receptor y con proyección pública limitada. Se probó enlace anónimo, alterado y vencido; la ruta pública tampoco depende del espacio de trabajo de una sesión existente.

## Aceptación funcional

- Cuatro cuentas con $200 / $600 / $250 / $500 y confirmación exclusiva de una: prueba HTTP; no se producen ventas al abrir/guardar.
- Recarga y lectura desde otro dispositivo; edición vieja rechazada sin sobrescribir la guardada.
- Tarifa público/mayoreo y precio manual aislados por cuenta; cambio de cliente/descuento/consignación no se propaga.
- Guardado y cambio de alias fuera de orden conservan UUID de origen. Un escaneo tardío con misma sucursal/tarifa se descarta si cambió la cuenta.
- Mover cantidades, dividir descuento fijo y unir conservando historial. La vista previa se revierte por completo. Reintento devuelve el mismo resultado y una huella diferente revierte la transacción.
- Dos procesos MySQL confirman una sola venta/nota; dos ediciones de una revisión tienen un ganador; dos asignaciones de una ficha tienen un ganador; aperturas concurrentes reciben números únicos consecutivos.
- Cambio de cantidad sin conexión, alternancia entre carritos y sincronización al volver; requerimientos congelados de guardado y reorganización conservan su clave al reintentar.
- QR de ficha disponible → asociar; QR asignado → seleccionar cuenta; liberar → reutilizar. No agrega artículos ni sustituye un QR de producto.
- Cuenta destinada a consignación entregada una sola vez y finalizada, ficha liberada y otra cuenta de contado intacta. No crea una venta ordinaria por la entrega.
- Alt/Option+1…9 y flechas con eventos reales de Chrome, pruebas de símbolos Option de Mac, desactivación y respeto al cursor en campos de texto. Ningún atajo confirma un cobro.
- Nota pública accesible sin cookies de sesión desde un cliente HTTP separado; PDF de fichas generado con bibliotecas existentes.

## Resultados consolidados

| Comprobación | Resultado |
| --- | --- |
| Aceptación de cuentas + acceso por sucursal | **29 pruebas, 279 aserciones: aprobadas** |
| MySQL estricto/InnoDB desechable, incluida concurrencia con procesos separados | **18 pruebas, 166 aserciones: aprobadas** |
| Node: cuentas, escáner, borradores, arranque, consignaciones y cámara | **62 pruebas: aprobadas** |
| Regresión Laravel ampliada: POS, tarifas, notas, roles, consignaciones, promociones e inventario | **198 de 202 aprobadas; 4 fallas previas reproducidas en HEAD sin cambios** |
| Compilación Vite | Aprobada; persiste advertencia de bundle principal >500 kB |
| PHP/Pint y sintaxis | Pint aprobado en 16 archivos nuevos/de la funcionalidad; sintaxis PHP sin errores en 36 archivos; git diff --check aprobado |
| Chrome | Cuatro cuentas; 20/50; teclado; recuperación; nota pública; fichas; cinco resoluciones; sin excepciones JavaScript |

Las cuatro fallas históricas son:

1. `PosCameraScannerTest::test_scanner_cart_lookup_requires_explicit_non_pyrotechnic_classification_and_no_document_review`: expectativa anterior de clasificación (`blocked` frente a `recognized`).
2. `DynamicPromotionsTest::test_products_unknown_regulated_or_requiring_documents_are_excluded`: expectativa anterior de elegibilidad de clasificación.
3. `DynamicPromotionsTest::test_promotion_workspace_renders_only_the_requested_task`: texto de la vista anterior.
4. `InventorySupplyTest::test_web_inventory_needs_transfers_and_event_supply_render_with_original_shell`: texto de la vista anterior.

Las mismas cuatro pruebas fallaron en una exportación aislada de HEAD `831b6519`, con su propio código y configuración de prueba. No se cambiaron reglas de clasificación/promociones ni vistas de inventario para hacerlas pasar.

## Mediciones y revisión visual

Medición de actualización visual hasta el siguiente frame de Chrome headless local, con el servidor y SQLite desechables. No representa latencia de confirmación del servidor ni un benchmark de producción.

| Acción | Cuentas | Muestras | Mediana | Máximo |
| --- | --- | --- | --- | --- |
| Crear: aparición visual | 20 | 16 | 15.30 ms | 27.80 ms |
| Cambiar cuenta cargada | 20 | 10 | 32.10 ms | 33.70 ms |
| Crear: aparición visual | 50 | 30 | 12.95 ms | 31.60 ms |
| Cambiar cuenta cargada | 50 | 10 | 31.30 ms | 33.40 ms |

Se conserva respuesta visual por debajo de los objetivos de 200 ms para crear y 150 ms para alternar en estas condiciones. No se impuso un límite de 50: la prueba posterior de fichas abrió cuentas adicionales.

La revisión final compactó opciones duplicadas en móvil y separó controles desplazables del botón Cobrar para mantenerlo visible. Carrito con productos, sin desbordamiento horizontal y Cobrar visible:

| Resolución | Alto útil medido de lista |
| --- | --- |
| 320×568 | 159 px |
| 390×844 | 412 px |
| 768×1024 | 522 px |
| 1024×768 | 165 px |
| 1366×768 | 165 px |

Evidencias: [móvil](evidencia/movil.png), [iPad emulado](evidencia/ipad.png), [escritorio](evidencia/escritorio.png), [mediciones](evidencia/rendimiento.json), [resumen](evidencia/verificacion.json). Se mantuvo el botón de nueva cuenta y selección identificable por texto, no solo color.

## Límites y comprobaciones pendientes reales

- Falta prueba física en iPad/Safari y cámara Android, teclado físico de iPad y escaneo de fichas impresas. Se probaron emulación, transporte de identificación, separación de espacios y generación PDF; no se afirma prueba de impresora/cámara física.
- El arranque tras cerrar completamente el navegador necesita autenticación y conexión para recuperar la clave de los respaldos. No se almacena esa clave en LocalStorage. La edición desconectada funciona dentro de la sesión ya cargada y se recupera al reautenticar/conectar; no se implementó autenticación offline.
- Se preservan reglas de seguimiento de pedidos públicos y entregas de consignación: sus carritos vinculados no se fragmentan con movimientos generales. Las distribuciones mixtas cuyo total cambie deben revisarse antes de cobrar.
- Un enlace público vence a los 30 días y no cuenta con revocación individual anticipada. El historial comercial permanece protegido; el enlace solo muestra la nota.
- Polling, no actualización instantánea por WebSocket; refresca cuando la pestaña es visible. El límite HTTP de cuentas se configuró a 600/min para admitir edición rápida, activaciones y aperturas; no equivale a un límite de cuentas.
- Respaldos cifrados del navegador retenidos hasta limpiar los datos del sitio. La clave está separada y requiere autenticación. No se alteró la retención de registros financieros del servidor.
- Activación pendiente en el entorno habitual: migración aditiva, revisión explícita de permisos y bandera, según README. Ninguna de esas operaciones se ejecutó contra datos habituales o producción.

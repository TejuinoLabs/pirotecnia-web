# Mejoras POS — implementación del 10 de diciembre de 2026

Estado: **EN_VALIDACION**. Código funcional en backend, web y Flutter; pruebas y evidencia se detallan al final. La activación empresarial del catálogo, productos y transporte es una decisión administrativa explícita. No se publicaron artículos ni se habilitó entrega en la base operativa como parte de las pruebas.

## Auditoría y ejecución por fases

Se revisaron Laravel12/Livewire4 instalados, los servicios `CashierService`, `PosDraftService`, `PosDraftPresenter`, `PosPriceService`, `PosCustomerService`, `OperationService`, `SeasonService`, `StatementService`, presentaciones, inventario y autorización. El POS web captura con Alpine/JavaScript; no es un formulario Livewire. Flutter utiliza `ChangeNotifier`, el contrato HTTP existente, SharedPreferences y el almacenamiento cifrado de confirmaciones pendientes. No se encontraron AGENTS.md aplicables en las rutas revisadas. Se utilizaron skills actuales de `~/.agents`.

Hallazgos: los borradores tenían revisión e idempotencia pero se recuperaban por usuario; había métodos de suspensión sin rutas/interfaz; la selección de tipo borraba precios manuales; el buscador de clientes solo consultaba nombre; las líneas comerciales exigían precios conocidos; los informes no representaban valoración pendiente. El sitio `/catalogo` redirigía a eventos y las notificaciones existentes utilizaban la tabla `notifications`, sin canal WebSocket configurado. La tabla real de clientes tiene un nombre completo, teléfono, correo, dirección y tipo; no se inventaron columnas de apellidos o razón social.

1. **Fase 1 implementada:** aislamiento de dispositivo, recuperación explícita, búsqueda/autocompletado, precio manual autorizado, cambio de presentación y consignación con precio pendiente.
2. **Fase 2 implementada:** suspensión/restauración/búsqueda/descarte, valoración individual o de varias partidas por envío, historial de precios, estados independientes e informes parciales.
3. **Fase 3 implementada con habilitación explícita:** catálogo de solicitudes, aprobación por artículo/imagen, bandeja de revisión, preparación idempotente de borrador suspendido, notificaciones persistentes y tarifas de entrega sujetas a autorización.

## Reglas verificables

- Un importe nulo permanece nulo en el borrador, línea comercial y comprobante. Cero explícito requiere `sales.price.override` o `products.manage`. No se sustituye un precio pendiente por el de otro tipo de cliente. El contrato antiguo de ofertas conserva `requires_price`; ese indicador distingue el importe técnico heredado de un precio comercial disponible.
- Si hay partidas sin precio, solo puede confirmarse consignación. Debe identificarse cliente o responsable y existir una cuenta/temporada autorizada. Los artículos con precio conservan su valoración. Los descuentos generales se revisan después de completar precios: no se reparte un descuento sobre un total desconocido.
- Se conservan las revisiones de documentación, permisos, mercancía activa, stock, protección/reservas y confirmación física. No se autoriza automáticamente mercancía regulada.
- `pending`, `partial`, `valued` describen valoración; `confirmed`, pagos y saldo describen otras dimensiones. Los importes agregados son conocidos, no estimaciones de lo pendiente. Estados de cuenta incorporan `amounts_are_partial` y `pending_valuation_count`; cierre de temporada/corte bloqueado con valoración pendiente.
- Los abonos continúan en la cuenta anual del responsable. Valorar una entrega cambia su valor conocido y la proyección de liquidación, sin inventar dinero cobrado, nuevas salidas ni cargos de consignación prematuros. La prueba con abono conserva500 centavos y actualiza liquidación de1500 a4000 al completar valoración.
- La valoración posterior usa cantidades de la entrega, permiso comercial `prices`, motivo, revisión e idempotencia. Solo asigna precios faltantes; corregir uno ya confirmado requiere el procedimiento comercial de revisión/ajuste existente. El recibo original permanece como evidencia de lo conocido al entregar; `valuation_summary` informa el estado actual por separado.
- Los precios manuales son exclusivos de la operación. Se registra referencia, aplicado, actor y cambios de precio del borrador; el catálogo solo cambia mediante su acción autorizada existente. Cambiar tipo recalcula partidas registradas y conserva negociaciones. Cambiar presentación permite elegir cantidad, consultar stock y confirmar cómo tratar un precio manual. No aplica precio de paquete por acumular unidades.
- Se conserva la restricción comercial existente de referencia física independiente para crédito/consignación: abrir empaques continúa requiriendo el procedimiento físico correspondiente; no se inventan equivalencias ni se eliminan controles para admitir una presentación incompatible.

## Dispositivos, recuperación y migración

Web: UUID en `localStorage['psr.pos.device']`. Flutter: UUID de instalación en SharedPreferences (`psr.pos.installation`), compartido por lecturas concurrentes, conservado entre cuentas. Solo se almacena el identificador; el carrito y datos personales administrativos permanecen en servidor. Flutter conserva además la solicitud de confirmación incierta en su almacén cifrado existente.

Todo transporte POS actualizado envía **`X-POS-Device: <UUID>`**. No es una credencial; cada acceso exige también usuario y permisos. El servidor aísla por propietario/dispositivo, valida punto de venta y protege la única venta activa con `active_device_key` único, bloqueo y revisión. La ubicación seleccionada pertenece al borrador; cambiarla sigue el flujo explícito de revisión del POS, no abre otro contexto comercial de forma implícita. No existe tenancy en este dominio actual; no se añadió una organización ficticia.

Los clientes antiguos sin cabecera permanecen en el espacio heredado (`device_id=NULL`). No se asignan borradores existentes al primer navegador que entra. La bandeja de ventas anteriores permite **reclamarlos explícitamente**, registra actor/dispositivo y los conserva suspendidos; un cobro ya enviado conserva su UUID y solicitud pendiente. No se permite reclamarlos desde otra cuenta. La migración no borra ni cancela información histórica. No se admite retirar el aislamiento por rollback si ya existen borradores vinculados a dispositivos.

Al entrar con un borrador no vacío se muestra “Tienes una venta pendiente”, fechas, cliente, partidas, cantidad, importe conocido, precios pendientes y modalidad. Continuar conserva todo; suspender abre otro borrador; descartar exige confirmación y conserva auditoría; cancelar regresa a módulos. La interfaz no vuelve a abrir ese modal al navegar normalmente dentro de la sesión activa.

El dispositivo/usuario puede tener varias ventas suspendidas y una activa. Se consultan nombre, fechas, vendedor y dispositivo. Restaurar no sobrescribe una venta activa: debe suspenderse o descartarse primero. Los UUID de partida y sus notas, cantidades, precios, descuentos, modalidades y presentación sobreviven al guardado y restauración. Ni suspensión ni recuperación producen inventario, ventas o deuda.

## Catálogo, solicitudes y notificaciones

`/catalogo` conserva su redirección histórica mientras esté deshabilitado. Al habilitarse ofrece búsqueda con `ProductSearch` (nombres/alias/familias), familias reales, presentaciones, descripciones y precios del tipo público resuelto desde la base. La familia vigente es la clasificación pública; no se resucita la categoría heredada. La proyección usa lista explícita de campos y consultas por lotes; excluye costes, listas privadas, clientes, stock exacto y datos de instalaciones. Las fotografías necesitan aprobación y coincidir con el recurso revisado; cambiar la imagen retira su exposición hasta nueva revisión. El medio se sirve por una ruta pública limitada al artículo aprobado; no se hace público el endpoint administrativo firmado.

El carrito público conserva solo referencias, cantidades y datos públicos en el navegador; no guarda información personal. Se envía nombre/teléfono/correo/dirección/referencias/notas con consentimiento, validación, CSRF y límite de solicitudes. El servidor resuelve de nuevo producto, presentación y precio permitido; ignora importes del navegador. Los datos de contacto se cifran con la clave de la aplicación y no se consultan clientes existentes desde el endpoint público. La confirmación entrega referencia, no comprobante de venta.

Cada solicitud permanece en `public_catalog_requests`, con estado, revisión, responsable y eventual borrador. Tomar una solicitud fija responsable y revisión; otra persona no puede procesarla simultáneamente. Un administrador puede reasignarla expresamente a un empleado activo con permiso, con motivo y auditoría. La revisión administrativa confirmada exige `settings.manage` y confirmación de revisión regulatoria. Preparar crea **un solo borrador suspendido**, nunca una venta, salida o deuda: el personal debe restaurarlo y revisar la operación normal. Los precios configurados se recuperan de la matriz vigente; el recibo de solicitud conserva los importes originalmente consultados.

Los estados soportados son recibida, en revisión, pendiente de información, revisión confirmada, preparando, lista para recoger, entrega autorizada, completada, cancelada y rechazada. Las transiciones del servidor son explícitas; no se puede saltar de recibida a completada. Confirmar solicitud no confirma recepción física ni venta.

Se reutiliza `notifications` para avisos durables sin datos personales en el texto. POS web y Flutter actualizan contador/bandeja cada5 segundos, con sonido configurable y sin avisar por primera lectura histórica. **Es actualización periódica, no WebSocket/push instantáneo**; no se presenta como una conexión en tiempo real que la instalación no tiene. La bandeja es paginada y los registros siguen disponibles después de reiniciar. El centro existente conserva las notificaciones para los usuarios autorizados.

## Tarifas y entrega

Deshabilitadas de forma predeterminada. Configuración administrativa: referencia de autorización, origen privado, rangos ordenados, cobertura máxima, tarifa mínima, disponibilidad, excepciones a revisar y método. Radio mediante Haversine por defecto; carretera requiere distancia verificada por personal autorizado. No se contrató un proveedor de geocodificación ni se inventan rutas de carretera.

El destino sin coordenadas o con método carretera pasa a revisión manual, con tarifa nula. El administrador puede registrar ubicación/distancia verificada, motivo/fuente y ajuste de tarifa. Se conserva la configuración originalmente cotizada y se auditan los cambios, sin recalcular solicitudes anteriores al modificar tarifas. Fuera de cobertura se rechaza. Las coordenadas del origen no se envían a endpoints públicos. La cotización siempre empieza sin autorización de transporte; pasar a entrega autorizada exige servicio vigente, cotización validada y confirmaciones independientes de mercancía, destino, transporte y revisión, además de `inventory.dispatch` y `settings.manage`.

La tarifa es una cotización de servicio. **No se cobra ni se añade automáticamente a una venta de mercancía:** no se ha inventado un producto o asiento financiero de transporte. Su tratamiento contable requiere el procedimiento autorizado aplicable.

## Cambios de base de datos

Tres migraciones aditivas, sin backfill inferido sobre ventas o precios históricos:

- `2026_12_24_000001_scope_pos_devices`: dispositivo, clave activa única y correo del borrador; clave telefónica normalizada única nullable para nuevos registros. Los teléfonos históricos no se reescriben ni fusionan. Los duplicados existentes se detectan antes de registrar otro cliente.
- `2026_12_24_000002_defer_consignment_valuation`: estado/revisión de valoración y nulabilidad real de precio/importe de línea; metadatos de presentación de entrega. No convierte ceros históricos en pendientes. Rollback protegido si hay valoraciones diferidas.
- `2026_12_24_000003_create_public_catalog_requests`: configuración de publicación/entrega, autorización por producto (referencia al mismo catálogo) y solicitudes. No crea otro inventario ni matriz de precios. Rollback protegido si existen solicitudes.

Pruebas de migraciones ejecutadas en SQLite aislado mediante RefreshDatabase y fixture de integración. El esquema MySQL local se encontró ya aplicado y se verificaron todas las columnas finales sin volver a ejecutar migraciones. La concurrencia MySQL entre procesos y el despliegue productivo requieren verificación independiente. No se ejecutó `migrate:fresh` ni se sembró la base operativa.

## Contratos HTTP y permisos

Todas las rutas privadas siguientes se registran tanto en `/api/cashier` (token) como en `/inventory/operations/cashier` (sesión/CSRF). Mantienen el envelope `data`, validación, límites y autorización de servicios.

| Ruta relativa | Método | Propósito / permiso |
| --- | --- | --- |
| `/drafts/current`, `/drafts/{uuid}` | GET | Borrador del usuario/dispositivo; `sales.record_own` y `prices.view` |
| `/drafts` | GET / POST | Lista propia o abrir por UUID, sin colisión con otro dispositivo |
| `/drafts/legacy` | GET | Borradores anteriores del propietario |
| `/drafts/{uuid}/claim`, `/suspend`, `/resume` | POST | Reclamar explícitamente, suspender, restaurar; propietario/dispositivo |
| `/drafts/{uuid}` | PUT / DELETE | Guardar con revisión/request_id o descartar autorizado |
| `/products/{id}/presentations` | GET | Presentaciones activas y disponibilidad del punto autorizado |
| `/customers?q=...`, `/customers/{id}` | GET | Buscar/autocompletar; `sales.record_own` |
| `/customers`, `/customers/{id}` | POST / PUT | Alta rápida/edición; `customers.manage`, duplicados normalizados e idempotencia |
| `/consignments/{operation}` | GET | Detalle con cuenta autorizada y precios pendientes |
| `/consignments/{operation}/prices` | POST | `request_id`, `revision`, `reason`, `items[{id,unit_price}]`; permiso comercial `prices` |
| `/public-requests`, `/{id}` | GET | Bandeja paginada/detalle privado; `sales.record_own` |
| `/public-requests/{id}/review` | POST | Revisión optimista y responsable; confirmar requiere `settings.manage` |
| `/public-requests/{id}/assign` | POST | Reasignar empleado activo con motivo; `settings.manage` |
| `/public-requests/{id}/prepare` | POST | Una preparación suspendida por solicitud, sin confirmación automática |
| `/public-requests/{id}/delivery` | POST | Revisión de ubicación/distancia/tarifa, auditada; `settings.manage` |
| `/public-requests/configuration` | GET / PUT | Configuración privada con revisión; `settings.manage` |
| `/public-products/{product}` | PUT | Autorizar/retirar producto y fotografía; `settings.manage` |

Valoración disponible también en `/commercial/accounts/{account}/operations/{operation}/prices`, con el servicio único. Endpoints públicos: GET `/catalogo`, GET `/catalogo/datos`, GET `/catalogo/productos/{id}/imagen`, POST `/catalogo/solicitudes`. No hay búsqueda pública de clientes ni lectura pública de datos de una solicitud por identificador.

No se añadieron concesiones de permisos a roles existentes. Se reutilizan `sales.record_own`, `sales.view_own`, `prices.view`, `customers.manage`, `sales.price.override`, `products.manage`, `settings.manage`, `inventory.dispatch` y las autorizaciones comerciales por cuenta.

## Instalación y uso

1. Antes de actualizar clientes: respaldar y ejecutar el diagnóstico de solo lectura `php85 artisan pos:audit-improvements`. Revisar duplicados y carritos heredados, sin borrarlos. El comando funciona antes o después de las nuevas columnas.
2. Ejecutar las migraciones revisadas con PHP8.5 (`php85 artisan migrate` o el PHP del sitio Herd) y construir assets con `npm run build`. Desplegar API antes de los clientes actualizados. Conservar APP_KEY y respaldo, pues protege las solicitudes y confirmaciones.
3. Entrar al POS: Más opciones → Ventas suspendidas para continuar heredados; registrar cliente/responsable cuando la modalidad lo exija. Confirmar precios desde la partida; cambiar presentación sin volver a buscar.
4. Para valorar: Comercial → cuenta → entrega confirmada → Asignar precios pendientes. Puede capturarse una o varias partidas y guardar una vez. Disponible también desde móvil al consultar el comprobante pendiente.
5. Administrador: POS → Más opciones → Configurar catálogo público y entrega. No habilitar sin referencias/condiciones autorizadas. Desde la información del artículo, autorizar cada producto/fotografía; la ausencia de autorización mantiene el artículo fuera del público.
6. Solicitudes: botón del encabezado web o acceso del POS móvil. Tomar para revisión, confirmar administrativamente y preparar como venta suspendida. Restaurar ese borrador para completar el flujo operativo habitual.

## Verificación y límites

Resultados finales, comandos y capturas: [PRUEBAS](PRUEBAS.md). Diagramas: [DIAGRAMAS](DIAGRAMAS.md). Inventario de archivos: [ARCHIVOS](ARCHIVOS.md).

Pendientes de aceptación: iPad/Safari y teléfonos físicos, lector de pantalla, carreras reales MySQL entre procesos, despliegue y revisión empresarial de productos/recursos/condiciones. No se usaron fotografías ajenas ni información real de clientes en evidencia. La compatibilidad de un cliente viejo con borradores heredados se conserva, pero debe actualizarse para aislar dispositivos.

Limitaciones explícitas: actualización de avisos cada5 segundos; cálculo de carretera y direcciones por revisión humana; contabilidad/cobro del transporte no automatizados; cliente de app sin conexión puede conservar preparación, pero nunca confirma operaciones offline. Los límites de permiso y equivalencia física existentes siguen vigentes. No se declara completada la aceptación productiva de estos puntos por haber pasado pruebas aisladas.


## Iteración de atención de solicitudes (2026-12-10)

La bandeja modal de solicitudes se sustituyó por una página dedicada, accesible desde la campana del POS, conservando los servicios, permisos y estados existentes. Ver [guía funcional/técnica, diagramas, calidad de texto y pruebas](../M01-solicitudes-ux/README.md). La selección de responsables usa nombres y roles; los datos técnicos y administrativos se despliegan según tarea y autorización.

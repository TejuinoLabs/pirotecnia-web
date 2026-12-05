> Estado actual (5 de diciembre de 2026): consultar [POS_REDESIGN.md](POS_REDESIGN.md). Las secciones siguientes registran fases anteriores y pueden describir comportamientos sustituidos.

# Punto de venta: accesibilidad P0

**Regla vigente del POS:** una presentación activa y vendible está disponible sin revisión documental manual. Esta regla sustituye las referencias históricas de este documento al bloqueo documental de caja. Se mantienen permisos, ubicación, control de activos, resolución de precios e inventario. La marca documental del catálogo permanece para las operaciones especiales que la utilizan, sin modificaciones masivas de datos.


Fecha de verificación: 3 de diciembre de 2026. La accesibilidad forma parte de la definición de terminado. La entrega implementa y verifica los aspectos automatizables; **la aceptación P0 permanece abierta** hasta las verificaciones físicas y de usabilidad descritas al final.

## Comportamiento implementado

- POS web `/cashier` y Flutter `/pos`, accesibles desde los módulos autorizados. El cajero consume `/api/cashier`, nunca el catálogo administrativo global. Conserva permisos, ubicaciones asignadas, precios del servidor, visualización de mercancía con revisión documental pendiente y bloqueo de su venta hasta clasificación autorizada y separación de actores al cancelar.
- Tarjetas con foto del catálogo cuando existe, proporción `contain`, nombre completo, variante/presentación, precio y selección con texto. Si falta o falla la imagen aparece «Fotografía no disponible». No se generan fotografías ni artículos de demostración para operación.
- Grande, Muy grande y Accesibilidad máxima. La accesibilidad visual inicia desactivada. Se activa desde Configuración; al activarla, Muy grande es la preferencia inicial de tarjetas. Columnas adaptadas a anchura y texto: máximos 4/3/2; máximo accesible amplía el catálogo y pasa el resumen debajo. En tablet horizontal suficientemente ancha hay catálogo y resumen lateral. Total y confirmación permanecen en una zona inferior desplazable para que también sean alcanzables con texto extremo.
- Nombres Flutter 22/26/28, precios 28/32/36, total 36 e iconos principales 32 píxeles lógicos. Botones principales de al menos 64 × 64, sin alturas rígidas de tarjeta ni elipsis de nombres. Fotos 160/220/260. Texto de usuario 100/125/150 % multiplicado por el escalador del sistema, conservando el escalado no lineal; no se limita la preferencia del dispositivo.
- Ajustes sin permiso administrativo: tarjetas, texto, contraste, sonido y vibración. Vista previa inmediata sobre la interfaz real. Preferencias por usuario: SharedPreferences en móvil y localStorage en navegador; no contienen datos de ventas. Errores al guardar se muestran en pantalla. El navegador sigue su zoom y aplica `prefers-contrast` al activar las ayudas visuales; Flutter sigue `MediaQuery.highContrast`.
- Flutter utiliza fondos blancos opacos y navy; el POS web conserva los fondos azules del panel, superficies `primary-800`, bordes `primary-200` y acciones rosas `secondary-600` de los tokens existentes. Selección con marca y cantidad, errores con símbolo y texto. Contraste calculado para texto navy `#142f46` sobre blanco: 13.77:1; error `#9c1724`: 8.20:1. El modo de alto contraste usa negro/blanco. Este cálculo no acredita por sí solo conformidad completa WCAG.
- Semántica de nombre, precio, presentación y cantidad en Agregar, incluida acción de activación del lector; orden natural de foco, regiones vivas de estado/error/total. Botones con icono y texto. El sonido/vibración son opcionales y acompañan la confirmación visual persistente.
- Borrador diferenciado del comprobante confirmado, aumento/disminución y eliminación con confirmación. Cobro y cancelación requieren confirmación. Los diálogos móviles completos son desplazables, incluidos sus botones, para texto extremo. Historial, comprobantes y revisión independiente usan controles grandes.
- Inicio de sesión web en español, etiquetas asociadas, controles grandes, mostrar/ocultar contraseña con estado, errores persistentes y prevención de doble envío. Inicio de sesión Flutter con etiquetas/textos grandes, botón de 64 mínimo y error anunciado.

## Integridad de la operación

El total mostrado antes de registrar es una cotización. Los nuevos clientes envían `expected_total_cents` como comprobación; el servidor calcula precios y total y rechaza un cambio antes de crear venta, recibo o movimiento. Este valor nunca fija un precio. El campo es opcional para compatibilidad con clientes anteriores.

Un POST ambiguo conserva UUID y cuerpo inmutables y bloquea modificaciones hasta recuperar su comprobante. Nunca se confirma una venta sin respuesta del servidor. Solo se limpia el borrador tras éxito; un rechazo de validación permite corregirlo; la pérdida de acceso conserva el pendiente porque no descarta un cobro previo. El rechazo de precio indica buscar de nuevo y quitar/agregar artículos para revisar la nueva cotización.

Flutter guarda **antes del POST** la operación pendiente y el resumen en el almacén Hive cifrado existente, bajo el ámbito `pos:pending`, separado por usuario. Si falla la escritura no envía el cobro. Al reiniciar restaura el pendiente sin reenviarlo automáticamente. La limpieza de sesión existente elimina ese almacén al cerrar sesión. La prueba de persistencia verifica el contrato con almacenamiento simulado; no sustituye una prueba del llavero/Keystore en equipo físico.

En web el borrador y la operación pendiente permanecen en memoria de la pestaña. Se advierte al salir o recargar. **No hay recuperación durable del borrador web tras cierre forzado**: hay que consultar el historial antes de volver a registrar una operación cuyo resultado se perdió. localStorage solo guarda ajustes visuales, no datos financieros o del cliente.

No existe todavía dominio de turnos, apertura, arqueo o corte de caja. Se informa esta limitación y no se publican botones que aparenten ejecutarlo. El efectivo de ventas no se presenta como saldo conciliado de caja.

## Evidencia automatizada ejecutada

| Verificación | Resultado |
| --- | --- |
| Suite Laravel completa, SQLite de pruebas | 235 pruebas, 2,597 aserciones, aprobadas |
| Suite Flutter completa | 153 pruebas aprobadas |
| Flutter POS | 57 pruebas: estado, idempotencia, almacenamiento pendiente, preferencias, widgets, semántica, adaptación, diálogo y golden |
| Matriz widgets | 1366×1024 y 1024×1366 (iPad), 390×844 (iPhone), 360×800 (teléfono Android), 800×1280 (tablet Android), tres tarjetas × escalas 1/1.5/3.2, contraste alto, nombres largos, precios grandes, foto ausente y error de conexión |
| Texto combinado extremo | Escala de sistema 3.2 × preferencia 1.5; ajustes, pulsación de controles visibles, confirmación, comprobante e historial sin excepción de desbordamiento |
| Semántica | Etiqueta de producto/cantidad/precio y acción `tap` verificadas; no es ejecución física de VoiceOver/TalkBack |
| Regresión visual Flutter | Tres referencias en `test/features/pos/goldens/`: tarjeta máxima, POS iPad horizontal y POS teléfono vertical, generadas y comparadas con fuentes del SDK y fecha ficticia fija |
| Chrome headless | `cashier-accessibility.html`, 36 aserciones por ejecución: 1366×1024, 1024×1366, 390×844 y 800×1280; modos/texto y texto del navegador al 200 %, áreas táctiles, foto fallida, preferencias, error, reintento inmutable y comprobante |
| Regresión web de cobros/ajustes | `authorization-workflows.html`: 9 aserciones aprobadas |
| Análisis Flutter de archivos afectados | Sin incidencias |
| Recursos web y Blade | Vite compilado; vistas compiladas |
| Compilaciones móviles | APK Android debug y iOS ARM64 para simulador, sin firma: aprobadas |

Los datos de verificación son ficticios. Los tamaños son superficies simuladas; no equivalen a ejecutar la aplicación en esos dispositivos. No se modificó producción, no se aplicaron migraciones al negocio y no se enviaron comunicaciones externas.

## Definición de terminado y pendientes

No cerrar P0 hasta registrar responsable, dispositivo, versión de SO y resultado de:

1. VoiceOver en iPad/iPhone y TalkBack en teléfono/tablet Android: recorrido desde sesión hasta comprobante; foco, lectura y activación, mensajes de error y cambio de cantidad/total. Probar teclado externo y regreso.
2. Dispositivos físicos: orientación, máximo texto disponible en ese SO, teclado abierto, alto contraste, legibilidad y comodidad real de los botones, sonido/vibración y recuperación del pendiente tras reiniciar la aplicación.
3. Fotografías reales autorizadas: distinguir productos similares, calidad/resolución, variante y contraste. Las pruebas de fotos ausentes no verifican esta condición.
4. Empleados con baja visión y adultos mayores cuando estén disponibles: selección, corrección, efectivo, comprobante, historial y configuración; ajustar tamaño inicial Muy grande según evidencia.
5. Despliegue de staging con datos y cuentas de prueba: precio cambiado, stock insuficiente, interrupción de red y permisos revocados con sesión abierta. La automatización cubre autorización y transacciones, no sustituye este recorrido integrado.
6. Resolver el dominio de caja para apertura/corte/arqueo y aplicar el mismo estándar accesible a ese futuro flujo. La recuperación durable web es una mejora adicional para el caso de cerrar/reabrir una pestaña durante un cobro pendiente.

Reproducción: `php artisan test`; `npm run build`; `node tests/Browser/run-inventory-constraints.mjs ./cashier-accessibility.html 1366x1024 /tmp/pos.png`; en Flutter `flutter test`, `flutter analyze lib/features/pos lib/features/auth/login/presentation/login_screen.dart lib/core/authorization/authorization.dart lib/core/router/app_router.dart test/features/pos`. Usar los SDK y PHP fijados por el proyecto.

## Ajuste solicitado: conservar el diseño web original

Se restauró la composición anterior del acceso (imagen lateral y formulario), la cabecera y barra lateral originales, así como sus estados de navegación. La navegación continúa mostrando únicamente los módulos permitidos. El POS se integra de nuevo dentro de `templates.adminlte` y consume los colores existentes; los estilos adaptativos se cargan solo en esa página. `resources/css/app.css` conserva la paleta anterior sin cambios. Alto contraste es una opción o una preferencia del dispositivo.

Se mantienen tamaños táctiles, texto ampliado y retroalimentación accesible. La revisión de vistas Blade reales encontró y corrigió el evento de fotografía `@error`, que Blade interpretaba como directiva: ahora usa `x-on:error`. La suite completa final pasó con 235 pruebas y 2,597 aserciones. Se renderizaron panel, acceso y POS con una base SQLite aislada de memoria y datos ficticios para inspección en Chrome; no se cambió el diseño de Flutter en este ajuste.

## Actualización del 4 de diciembre de 2026

Los productos activos con existencias físicas en la ubicación asignada se muestran aunque tengan configuración de venta pendiente. `can_sell` y `sale_blockers` explican por qué no se puede agregar una referencia (documentación, precio, disponibilidad, control de inventario, vendible o activos individuales); el servidor vuelve a validar al cobrar. Un producto totalmente reservado permanece visible; la venta puede registrarse dejando su cantidad pendiente de conciliación, sin descontar las reservas registradas. El POS web ofrece acceso al producto exacto para configurarlo; solo usuarios autorizados pueden resolver la revisión documental. El stock registrado en otro almacén requiere elegir la ubicación autorizada correspondiente o transferirlo al punto de venta.

`products.sales_group` permite clasificar como `toy` (Juguetería pirotécnica), `event` (Eventos) o `unclassified` (Sin clasificar), desde la edición de productos en web y Flutter. El POS filtra los tres grupos, inicialmente muestra Todos y ordena primero Juguetería. Ambos grupos son vendibles según la configuración individual; la clasificación no cambia las reservas, permisos, precios ni el uso del producto en eventos. Los artículos existentes e importados no se reclasifican automáticamente. El CSV conserva sus 21 columnas; reimportar no sobrescribe el grupo del producto existente.

El modo venta web oculta el panel lateral y la cabecera y ocupa la ventana completa sin borrar el borrador. Ofrece entrada opcional a pantalla completa del navegador y un control para salir. Flutter usa modo inmersivo del sistema y restaura los controles al salir.

Accesibilidad visual apagada por defecto, también al leer preferencias anteriores sin `enabled`. Se activa explícitamente en Configuración. Al desactivarla se conservan las preferencias elegidas sin aplicarlas; sonido y vibración tampoco se ejecutan. Las etiquetas, manejo de errores, teclado y escalado del sistema se conservan.

El inventario separa Inventario, Movimientos recientes, Eventos con riesgo y Productos críticos. En web usa pestañas con semántica ARIA y flechas de teclado; la paginación crítica vuelve a esa pestaña. En Flutter usa controles de selección adaptables.

Requiere la migración aditiva `2026_12_04_000002_add_product_sales_group.php`. No se ejecutó sobre la base del negocio ni se modificaron sus productos o existencias. Pruebas: Laravel 290 / 3078 aserciones; Flutter 186, análisis de los archivos modificados sin incidencias; navegador 43 aserciones POS y 28 de la plantilla real de inventario en móvil/escritorio. Los datos del navegador son ficticios; la plantilla se genera en SQLite en memoria con `tests/Browser/render-inventory-panel.php`.

Compilaciones finales: APK Android de depuración e iOS Simulator arm64 aprobadas. El POS web usa visibilidad sin transiciones para los estados de carga y vacío, evitando que una respuesta rápida deje mensajes anteriores visibles.

## Venta durante la actualización inicial de inventario

Administración (`root`/`admin`) puede seleccionar todas las ubicaciones activas de tipo almacén o puesto, sin crear una asignación individual. Los cajeros mantienen sus puntos asignados. La ubicación se selecciona al inicio del catálogo y se valida de nuevo al cobrar; no se elige silenciosamente cuando existen varias.

El catálogo muestra todos los productos activos para el grupo/búsqueda elegidos en la ubicación seleccionada, incluso sin fila de saldo o con existencia cero. La ausencia de stock registrado no impide la venta. Se conservan precio positivo, vendible, revisión documental autorizada y tratamiento independiente de activos individuales. Los productos que no controlan inventario también pueden venderse y no generan deudas de stock.

Para productos que controlan inventario, se descuenta únicamente la cantidad libre registrada. La diferencia queda en `sale_stock_reconciliations`, ligada a la partida original, producto, ubicación y cantidad. La venta y el efectivo se confirman normalmente y el comprobante muestra el pendiente. No se inventan entradas, no se generan saldos físicos negativos y no se gastan reservas/protecciones del sistema. El Kardex contiene las salidas que sí se pudieron aplicar; la parte pendiente queda identificada en la venta y la auditoría. El listado de inventario muestra **Ventas por conciliar**.

Al realizar un conteo físico, se debe capturar lo que existe **ahora, después de las ventas**, no el stock histórico anterior a vender. El conteo concilia los pendientes de ese producto/ubicación dentro de la misma transacción, incluso si el saldo contado es cero o no cambia. No vuelve a descontar esas ventas del nuevo saldo. Las recepciones y transferencias no concilian automáticamente los pendientes: se requiere verificar físicamente el saldo. Las reservas y alertas se recalculan con ese conteo. Una vista previa CSV queda desactualizada si cambian las ventas pendientes del producto.

La cancelación independiente revierte las salidas reales; los pendientes aún no conciliados se cancelan sin inventar stock. Si hubo conteo que concilió esas unidades, la cancelación registra su devolución al inventario. El UUID original evita duplicar venta, cobro y pendientes durante reintentos. No se puede desactivar el control de inventario mientras haya ventas pendientes de conciliar.

Migración adicional: `2026_12_04_000003_create_sale_stock_reconciliations.php`. No se aplicó sobre la base del negocio. Requiere las migraciones anteriores. El rollback se niega a eliminar registros de conciliación existentes.

Validación final de esta actualización: Laravel 295 pruebas / 3124 aserciones; Flutter 187 pruebas; análisis de archivos Flutter afectados sin incidencias; navegador POS 47 aserciones por ejecución móvil/escritorio; Vite y Blade compilados; APK Android e iOS Simulator arm64 compilados correctamente. Todas las verificaciones de persistencia se ejecutaron con datos de prueba, sin modificar las ubicaciones, saldos ni ventas reales.

El catálogo se puede consultar antes de seleccionar ubicación. En ese estado muestra productos y precios, deja las existencias sin determinar y deshabilita agregar a la venta con una indicación explícita. Seleccionar una ubicación autorizada vuelve a consultar el catálogo y habilita las referencias vendibles. Una cuenta sin puntos asignados recibe un aviso específico. Las ubicaciones de tipo comercial mantienen su flujo de custodia y no se mezclan con almacenes/puestos del POS.

Tarjetas compactas, cuatro precios y control de paquetes abiertos: [configuración y comportamiento](POS_PRESENTATIONS.md). Los avisos de cada referencia se muestran al intentar agregarla, sin llenar su tarjeta de información.

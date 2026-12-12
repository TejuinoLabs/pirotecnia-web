# Preparación física por producto

12 de diciembre de 2026. Este flujo sustituye en la pantalla web el preparado basado en reservas y revisión de existencias.

## Uso

1. El técnico ve el producto y la cantidad solicitada; pulsa **Listo** cuando lo prepara. Se guarda inmediatamente, sin seleccionar casillas ni confirmar un lote.
2. Si no lo tiene físicamente, pulsa **No hay**. La fila queda pendiente y ofrece **Cambiar producto**.
3. Selecciona el producto que realmente preparó y su cantidad. Se guarda como listo y se muestra **Cambié [solicitado] por [preparado]**. No se exige motivo, permiso de ajuste de inventario ni existencia disponible.
4. Al estar todos los productos listos, la preparación queda lista automáticamente. Puede corregirse un producto antes de la entrega; un pendiente vuelve a abrir el preparado.

El pedido original conserva producto, cantidad y restricciones. La sustitución física se registra separadamente, con usuario, fecha, versión e historial de auditoría. Un cambio posterior en lo solicitado exige una nueva confirmación de esa fila. Las filas mantienen un orden estable.

## Separación del inventario

Este flujo no consulta saldos, valida disponibilidad, reserva, crea picking, ajusta ni descuenta unidades. La lectura física usa `GET events/{event}/preparation?physical_only=1`; cada fila se guarda mediante `POST events/{event}/preparation/items/{requirement}`. El resumen del listado diferencia preparación física del abastecimiento.

La revisión contable de existencias y las salidas se mantienen en los servicios existentes para otro momento. No se fabrican existencias ni se omiten las validaciones de una salida de inventario. El registro físico no equivale a un despacho. Las API anteriores se conservan para sus consumidores; la pantalla web ya no las usa para marcar Listo.

Se requiere `events.prepare` y se conserva el alcance de almacén del evento. La búsqueda de sustituciones permite ese permiso y proyecta únicamente datos de identificación, sin costes ni precios. Las escrituras bloquean el evento, detectan cambios concurrentes y admiten reintentos idempotentes. Los eventos cerrados, cancelados, cotizados o entregados no admiten cambios físicos.

## Cambios

- `EventPhysicalPreparation`: lista, validación de versión, sustituciones, auditoría y avance físico.
- Migración `2026_12_31_000002_create_event_physical_preparation_items`: registro separado, único por requerimiento.
- Controlador operativo, rutas, límite de autorización y búsqueda de productos: acceso al registro físico y catálogo de sustitución.
- `event-preparation.js`, `inventory-panel.js`, vista de operaciones y CSS: lista por producto, acciones inmediatas, eliminación de formularios de reservas y colores del sistema en modo claro y oscuro.
- Autocompletado: no ofrece crear productos cuando la pantalla solo permite elegir existentes.
- Pruebas Feature y navegador: confirmación sin existencias, sustitución, permisos, alcance, concurrencia, persistencia y ausencia de cambios de inventario.

La migración se aplicó únicamente al entorno **local**. Al desplegar se debe ejecutar la migración nueva y publicar los recursos compilados. No se desplegó ni se migró producción.

## Verificación

- Suite completa: **689 pruebas, 7,723 aserciones**.
- Preparación y autorización: **70 pruebas, 487 aserciones**.
- `event-preparation.test.mjs`: Listo sin registro de stock, No hay, sustitución, persistencia después de recargar y finalización automática. Comparación de movimientos, reservas, picking y huella de saldos antes/después: sin cambios.
- `event-preparation-fast.test.mjs`: guardado individual por teclado, cancelación de sustitución y ausencia de efectos de inventario.
- Escritorio, iPad vertical/horizontal y teléfono en Chrome, modo claro/oscuro: sin desbordamiento, mismos colores, baja visión y controles de 52 px.
- Vite, Pint, comprobación de sintaxis JS y `git diff --check` correctos. Vite conserva el aviso previo de tamaño del paquete general.

Las capturas adjuntas utilizan datos sintéticos. No se verificó un iPad físico ni Safari real.

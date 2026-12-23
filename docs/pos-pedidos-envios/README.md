# Cuentas, imágenes, envío y pagos del catálogo

Implementación local del 20 de diciembre de 2026. Se aplicaron las cuatro solicitudes del usuario y sus precisiones: tarifas configurables desde el panel, envío sumado al cobro y Checkout automático de Mercado Pago. Sin commits, publicación ni cambios en producción.

## Uso

1. **Cerrar una cuenta:** `Alt+X` o «Cerrar cuenta» dentro de sus opciones. No se pide motivo. Si contiene productos, se confirma el cierre. Se conservan permisos, control de revisión, auditoría e idempotencia. Este cierre descarta una cuenta abierta; no cancela una venta registrada ni registra un cobro. Una operación vinculada a dinero pendiente de conciliar en Mercado Pago conserva sus protecciones financieras.
2. **Nota pendiente:** abrir las opciones de la cuenta, capturar «Costo de envío MXN» y descargar la nota. Se guarda la versión actual antes de descargar desde una cuenta editable. Una cuenta lista para cobrar permite descargar directamente; para cambiar el envío, primero debe volver a selección. El PDF usa el diseño existente y muestra **PENDIENTE DE PAGO**, productos, envío y total. Se puede enviar el archivo descargado al cliente, quien no necesita iniciar sesión para leerlo. Descargar no crea una venta, un pago ni un movimiento de inventario.
   Para imprimir directamente, usar **Alt+P** en la cuenta activa o «Imprimir nota» en sus opciones. Se abre una vista PDF y se solicita el diálogo de impresión después de guardar y cargar el documento. El navegador debe permitir ventanas emergentes; la descarga sigue disponible. Los atajos respetan su interruptor, las repeticiones de teclado y los diálogos abiertos.
3. **Tarifas públicas:** en la configuración del catálogo público del POS, abrir «Entrega a domicilio y tarifas». Se agregaron tarifas independientes para envío rápido y programado. Los valores de partida son $120 y $70; el administrador puede cambiarlos. Las solicitudes anteriores conservan su tarifa cotizada y los clientes API anteriores mantienen el booleano `delivery` y su cotizador por distancia.
4. **Pedido público:** el cliente elige recoger en sucursal, envío rápido o envío programado. El programado se explica como una ruta organizada por la empresa, con horario por confirmar. La dirección es obligatoria para envío y opcional para recoger. Puede elegir efectivo, transferencia o Mercado Pago cuando esté conectado. Efectivo y transferencia son preferencias: elegirlos no registra un pago.

## Diagnóstico de las imágenes

En la base **local** se encontraron cinco productos con referencias privadas de medios: las cinco URLs almacenadas habían vencido y ninguno de los cinco archivos correspondientes estaba presente en el disco local. No se comprobó el almacenamiento de producción ni se descargaron archivos privados desde producción.

El POS ahora utiliza `/cashier/products/{product}/image`, autorizado por sesión y permisos actuales, para las fotos privadas. Ya no depende de una firma con vigencia de treinta minutos. El endpoint solo sirve imágenes asociadas al producto permitido o a su grupo; valida tipo de medio y archivo presente. No publica el repositorio privado de medios ni modifica las autorizaciones del catálogo público.

También se agregó «Reintentar foto» cuando falla la carga, sin reservar un hueco para fotografías inexistentes. La prueba del navegador usa un PNG real **sintético** en el almacenamiento aislado, con una referencia original vencida, y comprueba que la nueva URL carga correctamente.

**Pendiente de datos:** recuperar de un respaldo o volver a cargar los cinco archivos ausentes en la copia local. Corregir una URL no reconstruye esos archivos. La imagen de aceptación no sustituye las fotografías originales.

## Tratamiento del envío

Se persiste por cuenta como `pos_drafts.shipping_cents` y por venta como `sales.shipping_cost`. El contrato de borradores acepta el importe decimal `shipping_cost` y devuelve el total en centavos. El campo admite coma decimal en la UI y normaliza el envío al contrato decimal con punto. Entradas incompletas o inválidas se señalan sin provocar errores de Alpine.

El envío se agrega después de descuentos y promociones sobre productos. No se representa mediante un producto ficticio y no genera movimientos físicos. Se incluye en PDF, nota pública, cobro, saldo de la cuenta y recibos guardados. La edición administrativa de una venta conserva el envío existente.

En las modalidades generales de crédito y consignación del POS, el envío se cobra al momento; la mercancía mantiene su modalidad. En modalidad dividida, el importe de contado debe cubrir el envío. Se ajustaron el libro, la conciliación y el cierre de temporada para reconocer ese importe sin duplicarlo. Las devoluciones de mercancía prorratean exclusivamente mercancía; no convierten automáticamente el servicio de envío en crédito por productos devueltos.

Al unir cuentas se acumulan sus envíos una sola vez. Al mover o dividir productos, el envío permanece en origen y la vista previa lo indica. Las entregas operativas vinculadas directamente al módulo híbrido de consignación conservan su circuito existente: se impide llevarles un envío de venta ordinaria que ese circuito no cobraría.

## Mercado Pago

Se implementó **Checkout Pro mediante Orders API**, con redirección al checkout de Mercado Pago y regreso al seguimiento del pedido. El sitio no captura números de tarjeta. La creación usa una clave de idempotencia y un cuerpo durable cifrado que se reutilizan después de una respuesta desconocida, conforme al [contrato oficial de creación de orders](https://www.mercadopago.com.mx/developers/es/docs/checkout-pro-orders/create-order).

El importe procede de productos y precios resueltos por el servidor, beneficios calculados por el sistema y envío cotizado. Los parámetros de retorno del navegador no confirman dinero; la integración usa las [URLs de retorno oficiales](https://www.mercadopago.com.mx/developers/es/docs/checkout-pro-orders/web-integration/configure-back-urls).

El webhook valida firma y ventana temporal, y despacha una consulta del recurso al proveedor. La confirmación contrasta la referencia de la operación, comercio receptor, moneda MXN e importes. Se conservan microsegundos en la fecha del proveedor para descartar lecturas antiguas. Se aceptan las variantes de tema `order`, `orders` y `orders_v2` documentadas en los flujos de Orders. Véanse [notificaciones](https://www.mercadopago.com.mx/developers/es/docs/checkout-pro-orders/notifications) y [estados oficiales](https://www.mercadopago.com.mx/developers/es/docs/checkout-pro-orders/payment-management/status/order-status).

Un pago aprobado se registra como medio externo (`other_cents`), separado del efectivo y la transferencia recibidos en caja. El POS finaliza el pedido sin cobrarlo otra vez. El pago no mueve inventario ni sustituye la revisión de disponibilidad, permisos o entrega.

Se congelan cambios de importes durante un flujo de pago activo. Una diferencia de precio, descuento o modalidad impide finalizar automáticamente hasta conciliarla. Las cancelaciones financieras exigen un reembolso previamente confirmado por el proveedor; este cambio no incorpora botones para emitir reembolsos desde el panel. Tras cancelar o reembolsar una order, un nuevo Checkout requiere una nueva solicitud; se conserva el historial del intento anterior.

### Conectar la cuenta

La integración queda deshabilitada sin configuración. No se escribieron credenciales reales ni se hicieron cargos reales.

Variables nuevas, incluidas sin valores secretos en `.env.example`:

```dotenv
MERCADOPAGO_ENABLED=false
MERCADOPAGO_ACCESS_TOKEN=
MERCADOPAGO_WEBHOOK_SECRET=
MERCADOPAGO_SELLER_ID=
```

Para probar con una cuenta del negocio:

1. Obtener credenciales de prueba, ID del vendedor y secreto de webhook de su aplicación de Mercado Pago. Configurarlos fuera del frontend y del repositorio; no enviarlos en el chat.
2. Configurar un endpoint HTTPS accesible: `https://<dominio>/payments/mercadopago/webhook`, para notificaciones de Orders de la aplicación.
3. Configurar y supervisar el worker de colas existente. El job tiene reintentos limitados y consulta el estado actual, sin repetir cargos.
4. Habilitar la configuración en un entorno de prueba y probar creación, rechazo, aprobación, devolución del navegador y procesamiento del webhook con las credenciales de esa cuenta.
5. Antes de cualquier activación en producción, verificar ese flujo externo y desplegar bajo el procedimiento autorizado del proyecto. No se realizó ese despliegue en esta tarea.

La implementación fue probada con respuestas HTTP simuladas; falta la validación externa con las credenciales del comercio. Esta tarea no modificó Flutter. Los clientes anteriores mantienen sus solicitudes existentes; los nuevos flujos de envío y pago se implementaron en el panel y catálogo web.

## Migración y compatibilidad

Migración nueva: `2026_12_31_000002_add_pos_shipping_and_public_payments.php`. Agrega los importes de envío y la tabla `public_request_payments`, con unicidad de pedido, referencia y order del proveedor. La solicitud al proveedor se conserva cifrada.

Se aplicó **solamente esta migración** en MySQL local, comprobando host y nombre de base y conservando el número de filas de ventas, borradores, partidas y solicitudes. No se ejecutaron otras migraciones pendientes. Durante el desarrollo se alineó la columna temporal de la tabla local todavía vacía con la definición final `DATETIME(6)` de esta migración inédita. [Resultado local](evidencia/migracion-local.json).

## Pruebas y evidencias

Resultado final: **168 pruebas PHP, 1,903 aserciones y 292 pruebas JavaScript aprobadas**. La verificación conectada en Chrome terminó sin excepciones de JavaScript.

- PHPUnit: cuentas, permisos y ámbitos, cierre sin motivo, PDF, fotos privadas, envío por cuenta, cobro y reintentos, modalidades comerciales, devolución con y sin envío, cierres y consignaciones; catálogo, colaboración, contratos de Mercado Pago, importe/comercio/moneda incorrectos, firma, respuesta desconocida, eventos duplicados y orden temporal. [Salida](evidencia/phpunit.txt).
- Node: regresión del POS y pruebas del atajo, permiso/confirmación, envío comercial, entrada decimal e impedimento de descargar una página HTML de inicio de sesión como PDF. [Salida](evidencia/javascript.txt).
- Chrome: sesión real de Laravel, foto privada con archivo real sintético, total de $76 por mercancía de $6 más envío de $70, total de pestaña, PDF pendiente, Alt+X, elección de entrega y registro de solicitud pública con transferencia. [Resultado](evidencia/resultado.json).
- MySQL: migración aditiva local y filas anteriores conservadas. Los contratos transaccionales funcionales se probaron sobre SQLite aislado; no se simulan como pruebas de concurrencia de MySQL ni como cargos reales al proveedor.
- Vite y Pint ejecutados; continúa la advertencia de tamaño del bundle principal. `git diff --check` sin errores.

Capturas y artefactos:

- [POS con fotografía cargada y envío](evidencia/pos-foto-y-envio.png).
- [Opciones de cuenta](evidencia/opciones-cuenta.png).
- [Selección pública en escritorio](evidencia/catalogo-entrega-pago-1024.png).
- [Selección pública en móvil](evidencia/catalogo-entrega-pago-390.png).
- [PDF pendiente con datos sintéticos](evidencia/nota-pendiente.pdf).
- [Archivos de esta iteración](archivos.json).

## Referencias de ingeniería

Se aplicaron `AGENTS.md`, los estándares centrales TejuinoLabs de principios, workflow, Laravel UI/pruebas, datos y seguridad, y la skill `laravel-expert` con su procedimiento de integraciones asíncronas. Se reutilizaron borradores, autorizaciones, idempotencia, cotizadores, notas y contabilidad existentes; no se agregaron dependencias. La decisión de integración está en [el ADR](../adr/2026-12-20-envios-y-checkout-publico.md).

## Corrección de impresión — 20 de diciembre de 2026

La captura coincidía con un error de datos del cliente al renderizar el PDF, corregido al reutilizar el cliente de la nota pendiente. Los logs locales también identificaron una lectura directa de `consignment_season_id` durante el guardado, aunque la migración híbrida no estaba instalada en esta base. Esa lectura ahora acepta la ausencia del módulo; no se ejecutaron migraciones ni se cambiaron datos de las cuentas. Se agregó una regresión que elimina esa columna en SQLite aislado y comprueba guardado y PDF. El error genérico dejó de atribuir cualquier fallo del servidor a precios faltantes.

Se agregó Alt+P y el botón de impresión; se guardan cambios antes de solicitar el PDF y se evita enviar notas desactualizadas si falla ese guardado. La vista se abre durante el gesto de teclado para conservar el permiso del navegador y solicita imprimir al cargar el PDF; no se imprime la página completa del POS. Una ventana bloqueada muestra cómo continuar descargando el archivo.

Verificación de esta corrección: **40 pruebas PHP / 456 aserciones**, **295 pruebas JavaScript**, Pint y build Vite aprobados (permanece la advertencia de tamaño del bundle). Chrome comprobó el atajo, la carga del PDF y la llamada de impresión con esa llamada interceptada para no usar una impresora física. No se comprobó hardware de impresión. La consulta de solo lectura en MySQL local generó un PDF pendiente de $580 de la cuenta abierta 17; la cuenta 16 de la captura ya no estaba abierta.

- [Pruebas PHP](evidencia/impresion-phpunit.txt).
- [Pruebas JavaScript](evidencia/impresion-javascript.txt).
- [Verificación Chrome](evidencia/impresion-chrome.json).
- [Comprobación MySQL de solo lectura](evidencia/impresion-local.json).

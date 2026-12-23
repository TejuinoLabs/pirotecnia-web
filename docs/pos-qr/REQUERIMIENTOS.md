# Implementación de cobros mediante QR dinámico con Mercado Pago
# Pirotecnia San Rafael — Punto de venta

## 1. Contexto del proyecto

El proyecto Pirotecnia San Rafael cuenta con un sistema de gestión
y punto de venta desarrollado mediante Laravel, Blade, Alpine.js,
Livewire y Tailwind CSS.

El sistema actualmente dispone de funcionalidades relacionadas con:

- Punto de venta.
- Múltiples cuentas abiertas simultáneamente.
- Carritos independientes.
- Persistencia de borradores.
- Sincronización de cuentas.
- Productos y presentaciones.
- Precios diferenciados por cliente.
- Precios personalizados.
- Inventario.
- Promociones y descuentos.
- Ventas de contado.
- Consignaciones.
- Créditos.
- Pagos en efectivo.
- Transferencias.
- Pagos mixtos.
- Catálogo público.
- Pedidos en línea.
- Integración con Mercado Pago Checkout Pro mediante Orders API.
- Webhooks de Mercado Pago.
- Jobs de sincronización de pagos.

El objetivo es permitir que los vendedores puedan aceptar pagos
con tarjeta desde el punto de venta sin necesitar una terminal
bancaria física.

La operación principal se realiza desde una iPad, aunque también
debe funcionar desde celulares y computadoras.

La solución principal consistirá en generar un código QR dinámico
que contenga la URL oficial de Checkout Pro correspondiente
a una orden individual de Mercado Pago.

El cliente escaneará el QR desde su celular y realizará el pago
directamente dentro del entorno seguro de Mercado Pago.

El POS deberá identificar automáticamente la acreditación del pago
y asociarla con la cuenta correcta.

---

## 2. Objetivo principal

Implementar un nuevo método de cobro denominado:

"Tarjeta / Pago con QR"

El vendedor debe poder:

1. Seleccionar una cuenta abierta.
2. Presionar Cobrar.
3. Seleccionar Tarjeta / Pago con QR.
4. Generar una orden de Mercado Pago.
5. Mostrar un código QR con el importe exacto.
6. Permitir que el cliente realice el pago desde su celular.
7. Continuar atendiendo otras cuentas.
8. Recibir automáticamente la confirmación del pago.
9. Finalizar la venta de manera segura.
10. Generar el comprobante correspondiente.

La implementación deberá evitar capturar directamente
información bancaria del cliente.

El sistema nunca debe solicitar, almacenar ni procesar:

- Número completo de tarjeta.
- CVV.
- NIP.
- Fecha de vencimiento de tarjeta.
- Credenciales de Mercado Pago del comprador.

Toda la captura y autorización bancaria corresponde
al checkout oficial de Mercado Pago.

---

# 3. Análisis obligatorio de la implementación existente

Antes de realizar modificaciones, inspeccionar:

- AGENTS.md.
- Estándares de ingeniería de TejuinoLabs.
- Arquitectura actual.
- Versiones instaladas.
- Servicios de Mercado Pago.
- Configuración de Mercado Pago.
- Procesamiento de pedidos del catálogo público.
- Procesamiento de cobros del POS.
- Modelo de cuentas simultáneas.
- Manejo de borradores.
- Persistencia de operaciones pendientes.
- Validación de importes.
- Idempotencia.
- Autorización de operaciones.
- Generación de comprobantes.
- Procesamiento de Webhooks.
- Configuración de colas.
- Pruebas automatizadas existentes.

Revisar especialmente los siguientes archivos o sus
equivalentes actuales:

- config/mercadopago.php
- app/Services/PublicCatalog/MercadoPagoCheckout.php
- app/Http/Controllers/Website/PublicPaymentController.php
- app/Jobs/SynchronizeMercadoPagoOrder.php
- app/Services/PublicCatalog/PublicCatalogService.php
- app/Services/Cashier/CashierService.php
- app/Services/Cashier/PosDraftService.php
- app/Services/Cashier/PosDraftPresenter.php
- app/Services/Cashier/PosAccountService.php
- app/Services/Cashier/PosCheckoutService.php
- app/Http/Controllers/API/CashierController.php
- resources/js/cashier-pos.js
- resources/js/pos-accounts.js
- resources/js/pos-draft.js
- resources/js/pos-operations.js
- resources/js/pos-mobile-ui.js
- resources/views/panel/cashier/index.blade.php
- routes/cashier.php
- routes/web.php
- bootstrap/app.php

Revisar la tabla:

public_request_payments

Identificar las dependencias que actualmente requieren
obligatoriamente un pedido del catálogo público.

Determinar cómo desacoplar la integración de Mercado Pago
para que pueda utilizarse también desde una cuenta directa
del POS.

No crear pedidos públicos ficticios para reutilizar
el flujo de pago existente.

Extraer y reutilizar las responsabilidades comunes.

No duplicar la integración del proveedor.

Consultar la documentación oficial vigente de Mercado Pago
México para Checkout Pro mediante Orders API antes de modificar
el contrato de comunicación.

Presentar un diagnóstico breve y proceder con la implementación.

No limitarse a entregar un análisis.

---

# 4. Compatibilidad con configuración actual

Reutilizar la configuración existente:

MERCADOPAGO_ENABLED
MERCADOPAGO_ACCESS_TOKEN
MERCADOPAGO_WEBHOOK_SECRET
MERCADOPAGO_SELLER_ID

Agregar una bandera de activación independiente para el POS:

MERCADOPAGO_POS_ENABLED=false

Evaluar configuraciones adicionales:

MERCADOPAGO_POS_EXPIRATION_MINUTES=15
MERCADOPAGO_POS_POLLING_INTERVAL=5

Centralizar la lectura de variables de entorno en los archivos
de configuración de Laravel.

Los valores de expiración deberán respetar las capacidades
y restricciones reales de Mercado Pago.

No asumir que ocultar un QR o alcanzar un contador local
invalida una orden del proveedor.

Si Mercado Pago está deshabilitado o la configuración
está incompleta:

- Mantener operativos los demás métodos de pago.
- Evitar errores generales en el POS.
- Mostrar el método como no disponible cuando corresponda.
- Permitir diagnosticar la configuración desde administración.
- No exponer credenciales en la interfaz.

Mantener disponibles los mecanismos de reconciliación para
pagos previamente iniciados aunque se deshabilite la creación
de nuevas órdenes.

No modificar las credenciales reales del servidor.

---

# 5. Arquitectura de pagos

Diseñar una arquitectura que permita utilizar Mercado Pago
desde diferentes orígenes comerciales.

Orígenes iniciales:

- Pedido del catálogo público.
- Cuenta abierta del POS.
- Venta directa del POS cuando corresponda.

Evaluar la extracción de responsabilidades hacia servicios
compartidos equivalentes a:

- MercadoPagoClient
- MercadoPagoOrderService
- MercadoPagoWebhookVerifier
- MercadoPagoPaymentSynchronizer
- MercadoPagoPaymentReconciler
- PaymentIntentService
- PosPaymentService

Utilizar nombres compatibles con las convenciones reales
del proyecto.

Separar responsabilidades:

- Comunicación con Mercado Pago.
- Creación de órdenes.
- Validación de respuestas.
- Generación del QR.
- Verificación de notificaciones.
- Consulta del estado del pago.
- Conciliación financiera.
- Aplicación del pago a una cuenta.
- Finalización de venta.
- Generación de comprobantes.

No concentrar toda la implementación en un controlador,
servicio monolítico o componente Alpine.js.

Aplicar Clean Code, SOLID y separación de responsabilidades.

No introducir abstracciones innecesarias.

---

# 6. Persistencia de intenciones de pago

Evaluar si la infraestructura actual permite representar
correctamente una intención de pago independiente de un pedido
del catálogo público.

En caso necesario, crear una entidad equivalente a:

PaymentIntent

Campos conceptuales:

- id
- uuid
- organization_id
- branch_id
- register_id
- shift_id
- seller_id
- created_by
- source_type
- source_id
- pos_account_id
- draft_id
- sale_id
- provider
- provider_order_id
- provider_payment_id
- external_reference
- idempotency_key
- amount_cents
- currency
- status
- provider_status
- provider_status_detail
- checkout_url
- snapshot_hash
- snapshot_version
- expires_at
- verified_at
- paid_at
- reconciled_at
- cancelled_at
- refunded_at
- last_synced_at
- created_at
- updated_at

Adaptar los campos a la estructura real del sistema.

Agregar índices y restricciones de integridad.

Registrar importes mediante enteros en centavos o el mecanismo
de precisión exacta existente.

No utilizar float para cálculos financieros.

Garantizar:

- Referencias externas únicas.
- Identificadores del proveedor únicos dentro del contexto
  correspondiente.
- Claves de idempotencia únicas.
- Una intención de cobro activa por importe pendiente
  y cuenta cuando corresponda.
- Una sola aplicación financiera de cada pago confirmado.
- Trazabilidad entre cuenta, pago, venta y comprobante.

Permitir múltiples intentos históricos cuando una orden
anterior haya terminado definitivamente sin cobro.

Conservar compatibilidad con los pagos del catálogo público.

---

# 7. Nuevo método de pago en el POS

Modificar el flujo actual del botón Cobrar.

Presentar los métodos disponibles mediante tarjetas grandes,
claras y fáciles de seleccionar.

Opciones:

1. Efectivo.
2. Transferencia.
3. Tarjeta / Pago con QR.
4. Pago mixto, cuando corresponda.
5. Otros métodos actualmente disponibles.

Ejemplo conceptual:

EFECTIVO
Recibir dinero y calcular cambio.

TRANSFERENCIA
Registrar una transferencia bancaria.

TARJETA / QR
El cliente paga desde su celular.

PAGO MIXTO
Combinar métodos de pago.

Utilizar iconos correspondientes.

El método Tarjeta / QR debe ser claramente identificable
sin requerir conocimientos técnicos de Mercado Pago.

Mostrar debajo:

"El cliente escanea un código QR y paga desde su celular."

Mantener las modalidades comerciales independientes
de los métodos de pago.

Una venta de contado puede pagarse mediante Mercado Pago.

No convertir automáticamente una consignación o crédito
en una venta de contado.

---

# 8. Creación de la orden de Mercado Pago

Al seleccionar Tarjeta / Pago con QR:

1. Identificar explícitamente la cuenta correspondiente.
2. Validar permisos del vendedor.
3. Verificar la sucursal y caja.
4. Verificar el estado de la cuenta.
5. Verificar que no exista otro cobro incompatible.
6. Verificar la sincronización del carrito.
7. Recalcular el importe desde el backend.
8. Validar descuentos y promociones.
9. Validar precios pendientes.
10. Validar el importe final.
11. Crear una fotografía inmutable del estado comercial.
12. Persistir la intención de pago.
13. Generar una clave de idempotencia.
14. Crear la orden de Mercado Pago.
15. Guardar la referencia del proveedor.
16. Obtener el checkout_url.
17. Generar la representación QR.
18. Mostrar la pantalla de espera.

El backend debe ser la autoridad definitiva del importe.

No confiar en el importe enviado desde JavaScript.

Utilizar la API de Orders correspondiente a Checkout Pro
que ya utiliza el proyecto.

Preservar la configuración válida del proveedor:

- type online.
- processing_mode manual.
- capture_mode automatic_async.
- Moneda MXN.
- Referencia externa única.
- URLs de retorno.
- Identificación de la cuenta receptora.

Validar estos parámetros contra la documentación oficial vigente.

Utilizar X-Idempotency-Key de acuerdo con las especificaciones
del proveedor.

No mantener transacciones de base de datos abiertas durante
peticiones HTTP externas prolongadas.

Implementar mecanismos seguros para recuperar una orden cuando
la solicitud haya sido enviada pero no se reciba respuesta.

Nunca generar automáticamente una segunda orden independiente
sin resolver el estado de la primera.

---

# 9. Generación del código QR

Generar un código QR utilizando exclusivamente el checkout_url
oficial recibido desde Mercado Pago.

Contenido del QR:

https://www.mercadopago.com.mx/checkout/...

Utilizar una librería mantenida y compatible con el proyecto.

Priorizar generación local del QR.

No enviar la URL de pago a servicios externos de generación
de códigos QR.

Características:

- Alto contraste.
- Fondo blanco.
- Código oscuro.
- Margen de seguridad suficiente.
- Sin deformaciones.
- Sin recortes.
- Escaneable desde diferentes dispositivos.
- Sin logotipos superpuestos sobre los módulos.
- Tamaño adaptable.
- Posibilidad de visualizar en pantalla completa.

Tamaño objetivo:

- Escritorio: 320 a 400 px.
- iPad: 300 a 380 px.
- Celular: adaptado al ancho disponible.

Validar que la URL recibida corresponda a los dominios HTTPS
oficiales permitidos del proveedor para el ambiente actual.

No permitir la generación de QR arbitrarios mediante datos
enviados por el cliente.

El QR debe estar asociado exclusivamente a una intención
de pago concreta.

---

# 10. Diseño de pantalla de cobro mediante QR

Crear una vista o modal especializado para presentar
al cliente el código QR.

## Encabezado

- Logotipo oficial de Pirotecnia San Rafael.
- Número de cuenta.
- Alias del cliente cuando exista.
- Referencia corta de operación.

## Importe

Mostrar el importe con tipografía grande.

Ejemplo:

TOTAL A PAGAR

$1,250.00 MXN

## Código QR

Presentar el QR centrado sobre una superficie blanca.

## Instrucciones

"Escanea el código con la cámara de tu celular."

"Selecciona tu método de pago y completa la operación
en Mercado Pago."

## Estado

Esperando pago del cliente.

Mostrar un indicador visual discreto.

## Acciones disponibles

- Mostrar en pantalla completa.
- Copiar enlace de pago.
- Compartir enlace.
- Consultar estado.
- Continuar atendiendo.
- Cancelar cobro.

Las acciones utilizadas exclusivamente por el vendedor
deben quedar visualmente separadas de las instrucciones
para el cliente.

En modo pantalla completa ocultar información administrativa,
datos privados y controles innecesarios.

No mostrar en esta pantalla:

- Costos internos.
- Márgenes de utilidad.
- Datos de otros clientes.
- Información de otras cuentas.
- Información bancaria interna.
- Credenciales.
- Datos administrativos sensibles.

---

# 11. Estados del pago

Implementar una máquina de estados explícita.

Estados internos sugeridos:

- CREATING
- CREATED
- WAITING_CUSTOMER
- PROCESSING
- APPROVED
- REJECTED
- CANCEL_REQUESTED
- CANCELLED
- EXPIRED
- UNKNOWN
- RECONCILIATION_REQUIRED
- REFUND_PENDING
- PARTIALLY_REFUNDED
- REFUNDED

Separar el estado del pago del estado de la venta.

Registrar también si un pago confirmado ya fue aplicado
a una venta.

Mapear los estados oficiales de Mercado Pago utilizando
su documentación vigente.

No asumir que el HTTP 201 representa un pago aprobado.

No interpretar la creación de una orden como un ingreso.

No considerar que un pago está acreditado únicamente
porque el cliente regresó a una URL de éxito.

La aprobación debe verificarse mediante la consulta
autenticada al proveedor.

Validar el estado y detalle correspondientes a la acreditación,
el vendedor, la orden, la moneda y los importes.

Mantener estados desconocidos como pendientes de conciliación.

---

# 12. Diseño visual según estado del pago

## Esperando pago

Color azul o ámbar.

Mensaje:

"Esperando el pago del cliente."

Mostrar QR y acciones disponibles.

## Procesando

Color azul.

Mensaje:

"Mercado Pago está procesando el pago."

Evitar generar otra orden.

## Aprobado

Color verde.

Mostrar:

- Icono grande de confirmación.
- Pago recibido.
- Importe acreditado.
- Cuenta.
- Hora.
- Referencia de operación.

Ejemplo:

✓ PAGO RECIBIDO

$1,250.00 MXN

Cuenta 07 · Sergio

## Rechazado

Color rojo.

Mensaje comprensible:

"El pago no fue aprobado."

Mostrar únicamente los motivos que puedan comunicarse
de forma apropiada al usuario.

Ofrecer acciones disponibles según el estado confirmado:

- Intentar nuevamente.
- Cambiar método de pago.
- Volver al carrito.

## Expirado

Mensaje:

"El enlace de pago ha expirado."

Permitir generar otro únicamente después de verificar
que el proveedor ya no permite acreditar la orden anterior.

## Confirmación desconocida

Mensaje:

"No hemos podido confirmar el resultado del pago."

Acciones:

- Consultar estado.
- Volver al listado de cuentas.
- Revisar operación.

No permitir un cobro adicional del mismo saldo mientras
exista incertidumbre sobre la operación anterior.

---

# 13. Integración con múltiples cuentas simultáneas

La funcionalidad debe integrarse completamente con el sistema
de cuentas abiertas existente.

Ejemplo:

Cuenta 01:
$850.00
Esperando pago QR.

Cuenta 02:
$1,250.00
Pago confirmado.

Cuenta 03:
$450.00
En selección.

Cuenta 04:
$580.00
Pago rechazado.

El vendedor debe poder:

- Generar un QR para Cuenta 01.
- Continuar atendiendo Cuenta 02.
- Generar otro QR para Cuenta 03.
- Modificar productos de Cuenta 04.
- Recibir la confirmación de Cuenta 01.
- Consultar el QR pendiente de Cuenta 03.
- Finalizar Cuenta 02.

Cada cuenta debe mantener independientemente:

- Su intención de pago.
- Su orden de Mercado Pago.
- Su importe.
- Su código QR.
- Su referencia.
- Su estado.
- Su comprobante.

Nunca utilizar exclusivamente la cuenta activa de la interfaz
para determinar a qué cuenta pertenece una respuesta asíncrona.

Utilizar los identificadores persistidos de cuenta
e intención de pago.

Cuando llegue una confirmación de otra cuenta:

- Actualizar visualmente su pestaña.
- Mostrar una notificación breve.
- No cambiar automáticamente la cuenta activa.
- No cerrar el carrito que se encuentra utilizando el vendedor.
- No interrumpir la captura de otros clientes.

---

# 14. Indicadores en la barra de cuentas

Agregar indicadores visuales compactos.

Ejemplos:

Cuenta 01 · Juan
$850.00 · Esperando pago QR

Cuenta 02 · María
$1,250.00 · Pagado

Cuenta 03
$450.00 · En selección

Cuenta 04
$580.00 · Pago rechazado

Utilizar colores e iconos accesibles:

- Azul: orden generada.
- Ámbar: esperando pago.
- Verde: pago acreditado.
- Rojo: pago rechazado.
- Naranja: revisión requerida.

No depender únicamente del color.

Cuando se seleccione una cuenta que tiene un QR pendiente,
permitir recuperar el mismo QR.

No generar otra orden automáticamente.

Mantener el estado del pago separado del indicador
de sincronización del carrito.

Una cuenta puede estar sincronizada correctamente
y simultáneamente estar esperando un pago.

---

# 15. Notificaciones visuales y sonoras

Cuando Mercado Pago confirme un pago, mostrar una notificación
visible desde cualquier cuenta del POS autorizada.

Ejemplo:

✓ Pago recibido

Cuenta 07 · Sergio
$1,250.00 MXN

[ Ver cuenta ]

Requisitos:

- No bloquear la interfaz.
- No robar el foco del buscador.
- No interrumpir otras ventas.
- Permitir consultar la cuenta correspondiente.
- Mantener un historial de notificaciones recientes.
- Evitar notificaciones duplicadas.

Agregar una notificación sonora opcional para pagos acreditados.

Permitir activar o desactivar el sonido desde preferencias.

Utilizar un sonido breve y reconocible.

Respetar las restricciones de reproducción automática
de Safari y iPadOS.

No reproducir el sonido por un simple evento Webhook recibido.

Reproducirlo únicamente después de una transición verificada
a pago acreditado.

Evitar repetir sonidos al recargar la página o recibir
notificaciones duplicadas.

---

# 16. Webhooks y confirmación del pago

Reutilizar el endpoint existente:

POST /payments/mercadopago/webhook

Mantener las validaciones de autenticidad existentes
y comprobar su compatibilidad con la documentación oficial.

El flujo debe:

1. Recibir la notificación.
2. Validar su autenticidad.
3. Identificar la orden.
4. Registrar el evento recibido de forma segura.
5. Enviar el procesamiento a una cola.
6. Consultar la orden directamente en Mercado Pago.
7. Localizar la intención de pago interna.
8. Validar la referencia externa.
9. Validar la cuenta receptora.
10. Validar la moneda.
11. Validar el importe.
12. Validar el estado y detalle.
13. Registrar el resultado.
14. Aplicar el pago una sola vez.
15. Notificar al POS correspondiente.

El Webhook puede llegar:

- Antes de que la respuesta de creación haya terminado.
- Varias veces.
- Fuera de orden.
- Después de cerrar el modal.
- Después de cerrar Safari.
- Después de cambiar de cuenta.
- Después de solicitar una cancelación.

Contemplar todos estos escenarios.

No confiar exclusivamente en los datos del cuerpo
de la notificación.

No confiar en parámetros recibidos desde el navegador
del comprador para acreditar una venta.

No permitir que una notificación antigua degrade
incorrectamente un pago acreditado.

Respetar cambios financieros posteriores legítimos,
como reembolsos y contracargos.

---

# 17. Actualización en tiempo real

Investigar la infraestructura actual de sincronización.

Priorizar, cuando esté disponible:

- Laravel Broadcasting.
- Laravel Reverb.
- Canales privados.
- Eventos existentes.

Si no existe infraestructura WebSocket, implementar
polling optimizado como alternativa funcional.

El frontend debe consultar principalmente el estado
persistido en Laravel.

Evitar consultar directamente Mercado Pago desde JavaScript.

Si existen cinco cuentas esperando pago, evitar cinco
peticiones independientes continuas cuando sea posible
consultarlas mediante una solicitud agrupada.

Recomendación inicial:

- Consultar cada 5 segundos mientras existan pagos pendientes.
- Detener las consultas cuando no existan pagos pendientes.
- Reducir la frecuencia cuando la pestaña esté en segundo plano.
- Actualizar inmediatamente al recuperar visibilidad.
- Aplicar esperas progresivas cuando existan fallos.
- Evitar solicitudes superpuestas.

Separar el polling visual de la reconciliación financiera
contra el proveedor.

Implementar reconciliación periódica en backend para
recuperar operaciones cuyo Webhook no haya llegado.

Respetar los límites de solicitudes existentes.

---

# 18. Protección contra modificaciones durante el pago

Una vez generada una orden, conservar una fotografía
inmutable del importe y las condiciones comerciales.

Mientras exista un cobro activo, proteger especialmente:

- Productos.
- Cantidades.
- Presentaciones.
- Precios personalizados.
- Descuentos.
- Promociones.
- Tipo de cliente.
- Costos adicionales.
- Importe total.

Si el cliente solicita agregar otro producto durante
el proceso de pago:

Mostrar:

"Esta cuenta tiene un pago en proceso."

Acciones posibles:

- Consultar pago.
- Solicitar cancelación del cobro.
- Continuar atendiendo otra cuenta.

Si la orden puede cancelarse, confirmar su cancelación
con Mercado Pago antes de modificar el importe comprometido
o generar un nuevo cobro incompatible.

Si el cliente ya pagó, conservar el pago acreditado
y permitir realizar una operación adicional mediante
los mecanismos comerciales existentes.

No cambiar silenciosamente el total asociado a una orden.

No permitir fusionar, dividir o transferir mercancía
de una cuenta con pagos activos cuando esto genere
inconsistencias financieras.

El bloqueo debe aplicarse desde el backend y afectar
únicamente las operaciones incompatibles.

---

# 19. Cancelación y expiración de cobros

Distinguir entre:

- Cerrar el modal.
- Ocultar el QR.
- Continuar atendiendo.
- Cancelar una intención de pago.
- Cancelar una orden en Mercado Pago.
- Cancelar una cuenta.
- Reembolsar una operación.

Cerrar el modal no debe cancelar automáticamente la orden.

Permitir recuperar el mismo QR mientras continúe vigente.

Cuando se solicite cancelar:

1. Consultar el estado actual.
2. Comprobar si ya fue pagada.
3. Solicitar la cancelación al proveedor cuando sea compatible.
4. Confirmar el resultado.
5. Actualizar el estado interno.
6. Liberar la cuenta únicamente cuando sea seguro.

Si la orden fue pagada mientras se cancelaba:

- Priorizar la información verificada del proveedor.
- Registrar el pago.
- Evitar generar otro cobro.
- Informar al vendedor.
- Enviar a conciliación cuando corresponda.

No utilizar únicamente un temporizador local para liberar
una cuenta que todavía puede recibir dinero.

---

# 20. Finalización automática e idempotencia

Cuando el pago se encuentre acreditado y verificado,
finalizar la operación utilizando los servicios actuales
del punto de venta.

La finalización deberá:

- Asociar el pago a la cuenta correcta.
- Verificar el importe acreditado.
- Verificar la versión comercial de la cuenta.
- Crear la venta definitiva.
- Registrar el método de pago correspondiente.
- Registrar el movimiento de inventario.
- Registrar los movimientos financieros.
- Actualizar el estado de la cuenta.
- Generar el comprobante.
- Publicar el evento de venta finalizada.

Utilizar transacciones y restricciones únicas.

Una misma orden de Mercado Pago nunca debe producir:

- Dos ventas.
- Dos registros de ingreso.
- Dos descuentos de inventario.
- Dos comprobantes comerciales independientes.
- Dos aplicaciones del mismo pago.

Si el dinero fue acreditado pero ocurre un error interno
al registrar la venta:

- Conservar el pago como acreditado.
- Registrar el error.
- Mantener la cuenta protegida contra otro cobro.
- Mostrar "Pago recibido, venta pendiente de finalizar".
- Permitir recuperar la operación.
- Implementar reintentos idempotentes de finalización.

Nunca perder el registro del dinero recibido por una falla
en la generación de la venta.

Si el turno o caja original ya cerró, conservar la trazabilidad
y aplicar las reglas existentes de conciliación.

No reasignar silenciosamente un ingreso a otra caja.

---

# 21. Recuperación ante errores y pérdida de conexión

Este requisito es prioritario debido a incidencias anteriores
de pérdida de carritos y fallos de comunicación.

Contemplar:

- Pérdida de internet.
- Cierre accidental de Safari.
- Recarga de página.
- Reinicio de iPad.
- Expiración de sesión.
- Error HTTP 419.
- Error HTTP 429.
- Error HTTP 500.
- Error HTTP 502.
- Error HTTP 503.
- Error HTTP 504.
- Respuesta incompleta.
- Timeout.
- Webhook retrasado.
- Webhook duplicado.
- Worker detenido.
- Error posterior a la acreditación.

Al recuperar la aplicación:

- Consultar las intenciones persistidas.
- Restaurar las cuentas con pagos pendientes.
- Recuperar QR vigentes.
- Mostrar pagos recibidos.
- Reconciliar operaciones desconocidas.
- Evitar repetir cobros.

No depender exclusivamente de localStorage.

No depender exclusivamente del estado de Alpine.js.

El backend debe ser la fuente de verdad financiera.

Nunca considerar pagada una orden únicamente por información
almacenada localmente.

Permitir continuar atendiendo las demás cuentas cuando
un pago específico se encuentra en revisión.

---

# 22. Compartir enlace de pago

Agregar una acción:

[ Compartir enlace de pago ]

Opciones:

- Copiar enlace.
- Compartir mediante WhatsApp.
- Compartir utilizando Web Share API.
- Mostrar QR en pantalla completa.

Ejemplo de mensaje:

Hola, te compartimos el enlace para completar tu pago
en Pirotecnia San Rafael.

Pedido: SOL-XXXXXXXX
Total: $1,250.00 MXN

Realiza tu pago de forma segura mediante Mercado Pago:

{checkout_url}

Gracias por tu preferencia.

Cuando exista un cliente con teléfono registrado, permitir
prellenar el destinatario de WhatsApp.

Requerir una acción explícita del vendedor para compartir.

No enviar mensajes automáticamente.

No incluir:

- Credenciales.
- Datos personales innecesarios.
- Información de otros clientes.
- Costos internos.
- Identificadores privados innecesarios.

No permitir compartir enlaces vencidos, cancelados
o correspondientes a otra cuenta.

---

# 23. Página de retorno del comprador

La integración actual del catálogo público utiliza URLs
de seguimiento de pedidos.

Para cuentas directas del POS, diseñar una página pública
específica de resultado del pago.

Ruta conceptual:

/pago/{token}

Utilizar un token opaco y seguro.

La página debe mostrar únicamente la información necesaria:

- Identidad de Pirotecnia San Rafael.
- Referencia comercial.
- Importe.
- Estado verificado del pago.
- Fecha.
- Mensaje correspondiente.
- Acceso al comprobante cuando esté autorizado.

Estados visuales:

Pago recibido.

Estamos verificando tu pago.

El pago no fue aprobado.

La orden ha expirado.

El pago fue cancelado.

El cliente no debe necesitar una cuenta administrativa
para consultar el resultado autorizado de su pago.

No exponer el panel del POS.

No permitir que parámetros manipulados en una URL
modifiquen el estado financiero.

Si el cliente regresa antes de que llegue el Webhook,
mostrar un estado de verificación pendiente.

Actualizar la página mediante consultas controladas
al backend.

---

# 24. Pagos mixtos

Preparar la arquitectura para permitir pagos parciales
con diferentes métodos.

Implementar esta fase después de garantizar el funcionamiento
del cobro completo mediante Mercado Pago.

Ejemplo:

Total de venta: $1,250.00

Efectivo: $500.00
Mercado Pago: $750.00

La orden de Mercado Pago debe generarse únicamente
por los $750.00 pendientes.

Otros escenarios:

Transferencia: $300.00
Mercado Pago: $950.00

Efectivo: $250.00
Transferencia: $500.00
Mercado Pago: $500.00

Reglas:

- La suma de importes aplicados debe coincidir con el total.
- No solicitar un importe superior al saldo pendiente.
- No confundir efectivo recibido con efectivo aplicado.
- Calcular el cambio únicamente sobre el componente en efectivo.
- Registrar cada método de pago de manera independiente.
- Conservar referencias financieras.
- Evitar contabilizar dos veces los componentes.
- No finalizar la venta mientras existan importes pendientes.
- Permitir recuperar pagos parciales acreditados.
- Mantener trazabilidad si un componente es rechazado.

Los componentes ya acreditados no deben eliminarse
por cancelar el intento de otro componente.

Cuando exista una cancelación con dinero recibido,
utilizar el flujo correspondiente de devolución y conciliación.

No inventar modificaciones a las reglas de crédito
o consignación.

---

# 25. Corte de caja y reportes

Integrar Mercado Pago en los reportes y cortes de caja.

Separar claramente:

- Ventas en efectivo.
- Ventas por transferencia.
- Ventas mediante Mercado Pago.
- Ventas mixtas.
- Pagos pendientes.
- Pagos rechazados.
- Pagos acreditados sin venta finalizada.
- Reembolsos.
- Operaciones por conciliar.

Ejemplo:

Ventas del día: $45,000.00

Efectivo: $20,000.00
Transferencias: $10,000.00
Mercado Pago: $15,000.00

Efectivo esperado en caja: $20,000.00

El dinero recibido mediante Mercado Pago no debe incrementar
el efectivo físico esperado en el cajón.

Registrar por separado cuando existan datos verificables:

- Importe bruto.
- Comisión de Mercado Pago.
- Impuestos sobre comisión.
- Importe neto.
- Fecha de acreditación.
- Disponibilidad de fondos.

No utilizar porcentajes de comisión inventados
o codificados de manera fija.

No confundir el importe de venta con el depósito neto
del proveedor.

No duplicar el total de una venta mixta al agrupar
por método de pago.

---

# 26. Módulo de conciliación de pagos

Agregar una vista administrativa integrada en la sección
actual de caja, pagos o finanzas.

Evitar saturar el menú principal.

Nombre sugerido:

Pagos electrónicos

Mostrar:

- Fecha y hora.
- Número de cuenta.
- Referencia de venta.
- Cliente cuando corresponda.
- Importe.
- Estado.
- Identificador de orden.
- Identificador de pago.
- Vendedor.
- Sucursal.
- Caja.
- Fecha de confirmación.
- Estado de conciliación.

Filtros:

- Hoy.
- Últimos 7 días.
- Rango personalizado.
- Sucursal.
- Vendedor.
- Estado.
- Método.
- Referencia.

Acciones según permisos:

- Consultar detalle.
- Consultar estado en Mercado Pago.
- Reconciliar operación.
- Recuperar venta pendiente.
- Consultar comprobante.
- Consultar historial de eventos.

No agregar una acción manual que permita marcar arbitrariamente
como pagada una orden de Mercado Pago.

Toda acreditación electrónica debe contar con evidencia
verificada del proveedor.

---

# 27. Comprobantes

Actualizar el comprobante actual cuando el método de pago
sea Mercado Pago.

Mostrar:

- Folio de venta.
- Fecha y hora.
- Productos.
- Cantidades.
- Total.
- Método de pago.
- Referencia de pago.
- Estado de pago.
- Desglose de métodos cuando sea mixto.

Ejemplo:

Método de pago: Mercado Pago
Estado: Acreditado
Referencia: MP-XXXXXXXX
Total pagado: $1,250.00

No imprimir URLs privadas de pago ni credenciales.

Mantener compatibilidad con:

- PDF.
- Impresión disponible.
- Compartir comprobante.
- Consulta histórica.

---

# 28. Pantalla secundaria para clientes

Implementar como funcionalidad opcional y posterior
al flujo principal.

Permitir que una segunda pantalla, tablet o teléfono
muestre únicamente la información comercial autorizada
de la cuenta seleccionada.

Ejemplo de uso:

El vendedor utiliza una iPad principal.

Una segunda tablet está orientada hacia el cliente.

La segunda tablet muestra:

- Logotipo de Pirotecnia San Rafael.
- Productos seleccionados.
- Cantidades.
- Precios.
- Descuentos visibles al comprador.
- Total.
- Código QR cuando inicia el cobro.
- Confirmación del pago.
- Mensaje de agradecimiento.

Implementar un mecanismo seguro de vinculación temporal
entre caja y pantalla secundaria.

La pantalla secundaria debe ser exclusivamente de lectura.

No debe permitir:

- Modificar productos.
- Cambiar cantidades.
- Aplicar descuentos.
- Cambiar cuentas.
- Cancelar ventas.
- Consultar otras cuentas.
- Acceder a información administrativa.

Limpiar automáticamente la pantalla cuando termine
la atención de ese cliente.

Cambiar de cuenta en la iPad principal no debe exponer
accidentalmente información de otro cliente en la segunda
pantalla.

Requerir una acción explícita de presentación cuando
sea necesario.

---

# 29. Compatibilidad con Tap to Pay

Investigar la disponibilidad oficial de integración
programática de Mercado Pago Tap to Pay en México.

El negocio dispone de un iPhone 14 que potencialmente
puede utilizarse para cobros sin contacto mediante
la aplicación oficial de Mercado Pago.

Consultar documentación vigente antes de implementar.

No asumir que Checkout Pro permite controlar directamente
el NFC del dispositivo.

No asumir que existe una API pública para iniciar cobros
Tap to Pay desde Laravel.

Si existe una integración oficial compatible con México,
documentar:

- Requisitos.
- SDK.
- Plataformas compatibles.
- Credenciales.
- Proceso de vinculación.
- Identificación de operaciones.
- Confirmación automática.
- Restricciones.

Si no existe una integración compatible, mantener esta
funcionalidad separada del flujo automático de QR.

No simular una integración inexistente.

Cualquier registro de cobro externo deberá conservar
una referencia verificable y distinguirse de un pago
confirmado automáticamente mediante la API.

No bloquear la entrega del cobro QR por esta investigación.

---

# 30. Seguridad y restricciones comerciales

Utilizar exclusivamente las credenciales del servidor.

No exponer el Access Token en:

- JavaScript.
- Blade renderizado.
- Consola del navegador.
- Respuestas públicas.
- Código QR.
- Logs.
- Repositorio.

Validar:

- Permisos.
- Sucursal.
- Caja.
- Usuario.
- Cuenta.
- Estado comercial.
- Referencia del proveedor.
- Importe.
- Moneda.
- Estado financiero.

Utilizar canales privados para notificaciones internas.

Sanitizar registros técnicos.

No almacenar información bancaria sensible.

Mantener trazabilidad de:

- Creación de intención.
- Creación de orden.
- Consulta de estado.
- Recepción de notificación.
- Acreditación.
- Cancelación.
- Reembolso.
- Conciliación.
- Finalización.

Respetar las condiciones comerciales del proveedor
y la autorización aplicable al giro del establecimiento.

No ocultar ni tergiversar la naturaleza de los productos
o servicios para obtener autorización del procesador.

Mantener la activación de producción separada del desarrollo
y las pruebas.

---

# 31. Pruebas automatizadas obligatorias

Utilizar las herramientas de pruebas existentes del proyecto.

Simular las respuestas de Mercado Pago mediante mecanismos
como Http::fake() cuando corresponda.

No generar cobros reales durante las pruebas automatizadas.

## Escenario 1. Cobro exitoso

Cuenta 01 con total de $1,250.

Crear orden.

Generar QR.

Recibir notificación.

Confirmar acreditación.

Verificar:

- Una venta.
- Un ingreso.
- Un movimiento de inventario por partida aplicable.
- Un comprobante.
- Cuenta finalizada.

## Escenario 2. Cuatro cuentas simultáneas

Cuenta 01: $850.
Cuenta 02: $1,250.
Cuenta 03: $450.
Cuenta 04: $580.

Generar cuatro órdenes independientes.

Confirmar los pagos en orden diferente al de creación.

Verificar que cada pago corresponde a su cuenta.

## Escenario 3. Webhook duplicado

Recibir diez veces la misma notificación.

Verificar que no se duplican:

- Ventas.
- Ingresos.
- Aplicaciones de pago.
- Movimientos de inventario.
- Comprobantes.
- Notificaciones de interfaz.

## Escenario 4. Doble toque

Pulsar cinco veces rápidamente Generar QR.

Verificar que existe una sola intención activa
y una sola orden efectiva.

## Escenario 5. Cambio de cuenta

Generar QR para Cuenta 01.

Cambiar a Cuenta 02.

Recibir acreditación de Cuenta 01.

Verificar que Cuenta 02 continúa intacta y activa.

## Escenario 6. Cierre de Safari

Generar QR.

Cerrar Safari.

Recibir pago.

Abrir nuevamente el POS.

Comprobar que el pago fue recuperado correctamente.

## Escenario 7. Error al crear orden

Simular timeout después de que Mercado Pago haya creado
la orden.

Verificar que el sistema recupera o reconcilia la operación
sin duplicarla.

## Escenario 8. Error después del pago

Confirmar el dinero.

Simular error interno al crear la venta.

Verificar que el pago permanece acreditado y recuperable.

## Escenario 9. Cancelación simultánea

Solicitar cancelación mientras el cliente paga.

Comprobar que prevalece el estado financiero verificado
y no se genera un segundo cobro.

## Escenario 10. Importe incorrecto

Intentar asociar un pago con importe distinto.

Verificar que no se acredita automáticamente.

## Escenario 11. Vendedor incorrecto

Recibir una operación perteneciente a otro vendedor.

Verificar que no se aplica a la cuenta.

## Escenario 12. Pago mixto

Total: $1,250.
Efectivo aplicado: $500.
Mercado Pago: $750.

Verificar:

- Orden por $750.
- Venta por $1,250.
- Efectivo esperado de $500.
- Ingreso electrónico de $750.
- Sin duplicidad contable.

## Escenario 13. Regresión

Ejecutar las pruebas existentes de:

- Catálogo público.
- Mercado Pago.
- Cuentas abiertas.
- POS.
- Inventario.
- Promociones.
- Precios.
- Transferencias.
- Consignaciones.
- Créditos.
- Cortes de caja.

---

# 32. Fases de implementación

## Fase 1. Núcleo de pagos electrónicos — Prioridad crítica

- Auditoría de integración existente.
- Reutilización del cliente de Mercado Pago.
- Intenciones de pago.
- Asociación con cuentas del POS.
- Creación idempotente de órdenes.
- Método Tarjeta / QR.
- Generación de QR.
- Modal de cobro.
- Verificación de Webhooks.
- Consulta del estado.
- Confirmación de pago.
- Finalización de venta.
- Protección contra duplicados.
- Recuperación ante errores.
- Pruebas automatizadas.

## Fase 2. Experiencia operativa

- Indicadores por cuenta.
- Notificaciones visuales.
- Notificación sonora configurable.
- Cobros simultáneos.
- Recuperación de QR.
- Compartir enlace por WhatsApp.
- Pantalla completa.
- Página de resultado para el cliente.

## Fase 3. Gestión financiera

- Pagos mixtos.
- Reportes.
- Cortes de caja.
- Conciliación de pagos.
- Comisiones verificadas.
- Recuperación de ventas pendientes.
- Seguimiento de reembolsos.

## Fase 4. Pantalla de cliente

- Vinculación de dispositivo.
- Visualización de carrito.
- Visualización de QR.
- Confirmación del pago.
- Limpieza de datos entre clientes.

## Fase 5. Extensiones

- Investigación de Tap to Pay.
- Evaluación de API QR presencial de Mercado Pago.
- Evaluación de futuras terminales.
- Compatibilidad con aplicación Flutter.

Completar primero la fase crítica.

Mantener una implementación incremental y compatible
con la operación existente.

No condicionar la entrega del flujo principal a las
funcionalidades opcionales.

---

# 33. Criterios de aceptación

- [ ] El POS permite seleccionar Tarjeta / QR.
- [ ] Se genera una orden con el importe correcto.
- [ ] Cada cuenta tiene su propio QR.
- [ ] El QR abre el checkout oficial de Mercado Pago.
- [ ] El usuario puede continuar atendiendo otras cuentas.
- [ ] El pago se verifica desde Laravel.
- [ ] Se preserva el carrito ante errores.
- [ ] No se duplican órdenes por pulsaciones repetidas.
- [ ] No se duplican ventas por Webhooks repetidos.
- [ ] No se duplican movimientos de inventario.
- [ ] No se acredita una venta mediante una URL de retorno.
- [ ] Se recuperan pagos después de cerrar Safari.
- [ ] Se detectan resultados desconocidos.
- [ ] Se puede consultar un QR pendiente.
- [ ] Se puede compartir el enlace de pago.
- [ ] Se puede solicitar la cancelación segura.
- [ ] El vendedor recibe una notificación de acreditación.
- [ ] La cuenta correspondiente se actualiza automáticamente.
- [ ] Se genera el comprobante.
- [ ] El corte de caja separa los ingresos electrónicos.
- [ ] El catálogo público continúa funcionando.
- [ ] No se exponen credenciales.
- [ ] La interfaz es compatible con iPad.
- [ ] La interfaz es compatible con teléfonos móviles.
- [ ] Se ejecutaron las pruebas automatizadas.

---

# 34. Entregables finales

Al terminar entregar:

1. Diagnóstico de la integración anterior.
2. Arquitectura implementada.
3. Diagrama del flujo de pago.
4. Estados de las intenciones de pago.
5. Archivos creados.
6. Archivos modificados.
7. Migraciones.
8. Variables de configuración adicionales.
9. Dependencias instaladas.
10. Configuración necesaria de Supervisor.
11. Configuración necesaria de tareas programadas.
12. Configuración necesaria en Mercado Pago.
13. Pruebas automatizadas ejecutadas.
14. Resultados de las pruebas.
15. Capturas de la interfaz implementada.
16. Procedimiento de prueba con credenciales de prueba.
17. Procedimiento de activación progresiva.
18. Procedimiento de rollback.
19. Limitaciones y pendientes reales.

Generar documentación técnica dentro del repositorio.

No declarar funcional una integración externa que solamente
haya sido validada con respuestas simuladas.

No ejecutar cobros reales.

No desplegar a producción.

No modificar infraestructura remota.

No realizar commits ni push.

Proceder directamente con la implementación local completa
de las funcionalidades autorizadas.
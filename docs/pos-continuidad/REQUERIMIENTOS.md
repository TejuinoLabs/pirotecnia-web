# P0 - Corrección crítica de bloqueos, errores de comunicación
# y pérdida de carritos en el punto de venta

## Contexto

Existe una incidencia recurrente en el POS de Pirotecnia San Rafael,
actualmente utilizado en producción desde una iPad mediante Safari.

Durante una venta aparece frecuentemente el siguiente mensaje:

"No se pudo comunicar con el punto de venta. No hay confirmación
del servidor; reintenta la misma operación. Puedes volver a pulsar
Guardar para recuperar la misma operación."

Después de presentarse este error, el vendedor no puede continuar
agregando productos normalmente y en ocasiones termina perdiendo
el acceso al carrito que estaba capturando.

No se ha identificado una secuencia exacta para reproducirlo.

Existe evidencia de que ocurre dentro del modal:

"Revisar precio e inventario"

Datos del incidente observado:

- Dispositivo: iPad.
- Navegador: Safari.
- Carrito: 7 partidas.
- Importe: $1,344.00.
- Producto: Ristra con 80 sobres 16t.
- SKU: 10175.
- Cantidad: 5.
- Precio original: pendiente.
- Precio capturado: $10.00.
- Inventario sin control de stock.
- Acción relacionada: agregar y guardar precio.
- Existe también una advertencia de guardado en el carrito.

Esta incidencia debe tratarse como prioridad P0.

## Objetivo principal

Investigar, reproducir, corregir y prevenir los errores que provocan
que el POS quede bloqueado o pierda el carrito.

El vendedor debe poder continuar capturando productos aunque exista
un error recuperable de comunicación, autoguardado o actualización
de precios.

Preservar la integridad comercial, financiera y de inventario.

No limitarse a modificar el mensaje de error.

---

# 1. Auditoría del código existente

Revisar especialmente los siguientes archivos:

- resources/js/cashier-pos.js
- resources/js/pos-draft.js
- resources/js/pos-accounts.js
- resources/js/pos-commercial.js
- resources/js/pos-catalog-capture.js
- resources/js/pos-scanner.js
- resources/js/access-context.js
- resources/views/panel/cashier/index.blade.php
- routes/cashier.php
- app/Http/Controllers/API/CashierController.php
- app/Services/Cashier/CashierService.php
- IdempotencyService
- Middleware relacionados con autorización y sesiones.
- Servicios relacionados con borradores y cuentas abiertas.

Revisar también cualquier otra dependencia involucrada.

Identificar todos los estados que pueden provocar que el POS
permanezca bloqueado después de una excepción.

Buscar especialmente:

- busy
- locked
- pending
- priceSaving
- priceDraft
- priceDraft.request
- draftRequest
- draftSaving
- draftSavePromise
- draftReady
- draftClosed
- recoveryRequired
- accountLoading
- accountEditable
- accountError
- catalogLoading
- customerRequest
- captureRequest
- promotionApplying

Determinar quién activa cada estado, quién lo libera y qué ocurre
cuando la petición falla, se cancela, expira o permanece pendiente.

Identificar estados inconsistentes y bloqueos permanentes.

Documentar la causa raíz cuando exista evidencia suficiente.

No asumir que el problema es exclusivamente la conexión a internet.

---

# 2. Hallazgos iniciales que deben investigarse

En cashier-pos.js, dentro de confirmPrice(), existe una solicitud
persistente mediante:

draft.request ??= { ... }

En caso de error, la solicitud puede permanecer almacenada.

En la vista Blade existen acciones deshabilitadas mediante:

:disabled="priceSaving || !!priceDraft?.request"

Esto puede impedir que el vendedor utilice las alternativas
de agregar el producto al carrito después de una solicitud fallida.

Investigar y corregir este comportamiento sin eliminar las
garantías de idempotencia existentes.

También revisar el método api().

Actualmente existen respuestas HTTP que terminan utilizando
un mensaje genérico de comunicación.

Investigar especialmente el tratamiento de:

- HTTP 419.
- Respuestas no JSON.
- Redirecciones al inicio de sesión.
- Respuestas vacías.
- Errores de infraestructura.
- Errores de red.
- Solicitudes sin respuesta.

Revisar el middleware throttle:90,1 de las rutas del POS.

Medir cuántas solicitudes realiza una operación habitual,
incluyendo búsquedas, autoguardados, sincronizaciones,
promociones y cuentas abiertas.

Verificar si el límite está siendo alcanzado.

No eliminar indiscriminadamente los límites de solicitudes.

---

# 3. Regla fundamental de continuidad operativa

Un error al guardar el precio de un producto no debe bloquear
todo el punto de venta.

Un error de autoguardado no debe impedir continuar capturando
productos cuando sea posible conservar los cambios de forma segura.

Un error al consultar inventario no debe borrar el carrito.

Un error al actualizar una promoción no debe eliminar productos.

Un error de sincronización de una cuenta no debe bloquear
las demás cuentas independientes.

Separar los estados de carga y error por operación y por cuenta.

Evitar utilizar un único estado global para bloquear todas
las funcionalidades del POS.

Bloquear exclusivamente las operaciones que realmente
dependan de una confirmación pendiente.

Mantener las restricciones necesarias para impedir cobros,
movimientos de inventario y operaciones comerciales duplicadas.

---

# 4. Corrección del modal de precios

Separar claramente las siguientes operaciones:

1. Agregar producto utilizando el precio existente.
2. Agregar producto con precio temporal para esta venta.
3. Agregar producto con precio pendiente.
4. Actualizar el precio del catálogo.
5. Agregar producto después de actualizar el catálogo.

El guardado del precio en catálogo debe tener un estado
de sincronización independiente del carrito.

Si falla el guardado del precio, conservar:

- Producto.
- Presentación.
- Cantidad.
- Precio capturado.
- Motivo del ajuste.
- Cuenta correspondiente.
- Identificador de la solicitud.
- Estado de confirmación.

Mostrar las opciones permitidas:

- Reintentar guardar precio.
- Utilizar precio solamente para esta venta.
- Agregar con precio pendiente.
- Continuar sin agregar este producto.
- Cerrar el modal.

Respetar los permisos y reglas comerciales existentes.

Cuando exista incertidumbre sobre si el servidor guardó
el precio, conservar la solicitud original para reconciliación.

No generar un nuevo request_id para reintentar exactamente
la misma operación.

Si el vendedor decide modificar los datos de la operación,
resolver primero la solicitud anterior cuando corresponda.

Separar la actualización del catálogo de la incorporación
de la línea al carrito.

Garantizar que una respuesta tardía del servidor no agregue
dos veces el mismo producto.

Una respuesta tardía tampoco debe agregar un producto
a una cuenta diferente.

Cerrar el modal no debe borrar el carrito ni perder
información pendiente de reconciliación.

---

# 5. Manejo robusto de errores HTTP

Refactorizar el cliente de comunicación para distinguir
correctamente los siguientes escenarios:

- NETWORK_ERROR
- TIMEOUT
- REQUEST_ABORTED
- INVALID_RESPONSE
- SESSION_EXPIRED
- CSRF_EXPIRED
- UNAUTHORIZED
- FORBIDDEN
- NOT_FOUND
- CONFLICT
- VALIDATION_ERROR
- RATE_LIMITED
- SERVER_ERROR
- SERVICE_UNAVAILABLE
- UNKNOWN_CONFIRMATION

Manejar explícitamente:

- 400
- 401
- 403
- 404
- 408
- 409
- 419
- 422
- 429
- 500
- 502
- 503
- 504

No ejecutar r.json() asumiendo que todas las respuestas
contienen JSON válido.

Conservar el código HTTP aunque falle la lectura del cuerpo.

Detectar:

- HTML de inicio de sesión.
- Respuestas vacías.
- HTML del servidor web.
- JSON inválido.
- Redirecciones inesperadas.
- Fallos de conectividad.
- Respuestas incompletas.

Distinguir entre:

- Operación rechazada definitivamente.
- Operación confirmada.
- Operación que posiblemente llegó al servidor.
- Operación cuyo resultado todavía es desconocido.

No tratar todas las excepciones como pérdida de internet.

---

# 6. Sesiones y CSRF

Investigar si el error aparece después de mantener Safari
abierto durante periodos prolongados.

Verificar:

- Tiempo de expiración de sesión.
- Renovación del token CSRF.
- Cookies de sesión.
- Regreso de Safari desde segundo plano.
- Suspensión de la iPad.
- Cambios de red WiFi.
- Reconexiones.
- Múltiples pestañas.
- Renovación del contexto de autorización.

Cuando exista un error 419:

1. Preservar el carrito.
2. Verificar si la sesión continúa siendo válida.
3. Renovar el contexto CSRF mediante mecanismos seguros
   compatibles con la aplicación.
4. Reintentar una sola vez cuando sea seguro.
5. Mantener el mismo identificador de operación.
6. Solicitar autenticación si la sesión expiró.
7. Restaurar la cuenta después de autenticarse.

No desactivar la protección CSRF.

No extender indefinidamente la sesión como solución.

No recargar automáticamente la página si existen cambios
que todavía no se han protegido.

---

# 7. Persistencia local de emergencia

Implementar una capa de recuperación local para proteger
el estado del carrito ante errores de comunicación.

Evaluar IndexedDB como mecanismo principal de persistencia local.

Cada cuenta debe tener un respaldo independiente asociado a:

- Usuario autenticado.
- Organización y sucursal cuando corresponda.
- Dispositivo.
- Identificador de cuenta.
- Identificador del borrador.
- Versión.
- Fecha de modificación.

Guardar localmente los cambios comerciales necesarios:

- Productos.
- Cantidades.
- Presentaciones.
- Precios.
- Precios personalizados.
- Descuentos.
- Promociones seleccionadas.
- Referencia al cliente.
- Modalidad de venta.
- Operaciones pendientes.
- Última versión confirmada por el servidor.

Minimizar los datos personales almacenados localmente.

No almacenar credenciales, tokens de autenticación,
datos sensibles de pago ni información innecesaria.

La persistencia local debe realizarse al modificar el carrito,
sin depender exclusivamente de eventos de cierre de página.

Considerar eventos:

- visibilitychange
- pagehide
- pageshow
- online
- offline

No depender exclusivamente de beforeunload.

Mantener el servidor como fuente de verdad para la
confirmación definitiva de operaciones comerciales.

Si IndexedDB falla, informar al usuario que no existe
un respaldo local confirmado.

No proporcionar garantías falsas de recuperación.

---

# 8. Cola de sincronización de operaciones

Implementar o adaptar un mecanismo de operaciones pendientes
para sincronizar cambios recuperables.

Cada operación debe incluir:

- Identificador único.
- Identificador de cuenta.
- Tipo de operación.
- Payload.
- Fecha.
- Número de intentos.
- Versión esperada.
- Estado de sincronización.
- Último error.
- Clave de idempotencia.

Estados sugeridos:

- LOCAL_PENDING
- SYNCING
- CONFIRMED
- RETRY_PENDING
- UNKNOWN_RESULT
- CONFLICT
- REJECTED

Implementar reintentos automáticos controlados para errores
transitorios cuando la operación sea segura e idempotente.

Utilizar esperas progresivas con variación aleatoria.

Respetar Retry-After cuando exista.

Evitar ciclos infinitos de solicitudes.

No reintentar automáticamente errores definitivos de validación
o autorización.

No ejecutar automáticamente nuevos cobros, ventas o movimientos
financieros sin reconciliar previamente su resultado.

Si existen varias modificaciones mientras falla un autoguardado,
garantizar que la recuperación no sobrescriba el estado más reciente.

Preservar el orden de operaciones por cuenta.

Evitar que una operación pendiente de una cuenta bloquee
la sincronización de otras cuentas.

---

# 9. Recuperación del carrito

Cuando exista un error, mostrar una acción accesible:

[ Recuperar carrito ]

Antes de recuperar una versión del servidor, comparar:

- Identificador de cuenta.
- Versión local.
- Versión del servidor.
- Cantidad de productos.
- Cantidad de artículos.
- Total.
- Operaciones pendientes.
- Última sincronización confirmada.

Si la versión local contiene cambios pendientes,
no reemplazarla automáticamente por una versión antigua.

Mostrar opciones seguras:

- Continuar con los cambios locales.
- Reintentar sincronización.
- Revisar diferencias.
- Recuperar versión del servidor conservando un respaldo local.

Nunca borrar silenciosamente los cambios más recientes.

Comprobar previamente si la cuenta fue cobrada,
cancelada o finalizada desde otro dispositivo.

No restaurar una venta finalizada como una cuenta abierta.

---

# 10. Experiencia de usuario durante errores

Sustituir los errores genéricos por mensajes específicos,
breves y accionables.

Agregar un indicador permanente de sincronización.

Estados visuales:

Verde:
Todos los cambios guardados.

Azul:
Guardando cambios.

Naranja:
Cambios guardados en este dispositivo.
Pendientes de sincronización.

Rojo:
No se pudieron proteger los últimos cambios.
Conserva abierta esta pantalla.

Amarillo:
Se requiere revisar un conflicto de actualización.

Mostrar la hora de la última sincronización confirmada
cuando sea relevante.

No utilizar modales bloqueantes para errores recuperables
que no requieran una decisión inmediata.

No mostrar repetidamente el mismo error.

No impedir que el vendedor consulte el carrito.

No perder el foco del buscador innecesariamente.

---

# 11. Diagnóstico y observabilidad

El problema actual es intermitente y no existe una secuencia
exacta para reproducirlo.

Implementar trazabilidad suficiente para identificar la causa
cuando vuelva a ocurrir en producción.

Registrar de forma estructurada:

- Identificador de incidente.
- Identificador de correlación.
- Fecha y hora.
- Usuario mediante identificador interno.
- Dispositivo mediante identificador seudónimo.
- Cuenta.
- Borrador.
- Pantalla.
- Acción ejecutada.
- Endpoint.
- Método HTTP.
- Código HTTP.
- Tiempo de respuesta.
- Tipo de error.
- Estado de conexión reportado por el navegador.
- Estado de visibilidad de la página.
- Tiempo desde la última sincronización.
- Cantidad de artículos.
- Cantidad de operaciones pendientes.
- Número de reintentos.
- Estado de los indicadores de bloqueo.
- Versión del frontend.
- Versión del backend cuando esté disponible.

Implementar un historial circular de las últimas 30 acciones
relevantes del POS para reconstruir la secuencia del incidente.

Ejemplo:

17:38:01 - Cuenta seleccionada.
17:38:04 - Producto agregado.
17:38:05 - Autoguardado iniciado.
17:38:06 - Autoguardado confirmado.
17:38:15 - Modal de precio abierto.
17:38:20 - Solicitud de actualización de precio.
17:38:21 - Respuesta HTTP 419.
17:38:21 - Operación pendiente de recuperación.

El ejemplo es ilustrativo, no asumir que esta es la causa real.

No registrar:

- Contraseñas.
- Tokens.
- Cookies.
- Datos bancarios.
- Datos personales completos.
- Payloads sensibles.
- Contenido completo del carrito en logs de diagnóstico.

Crear un canal de logs específico para incidencias del POS
si la arquitectura existente lo permite.

Agregar una referencia visible para soporte.

Ejemplo:

Referencia del incidente: POS-A72F91

Permitir copiar esa referencia fácilmente desde la iPad.

Los registros deben poder correlacionarse entre frontend
y backend.

Si no existe conexión, conservar temporalmente los eventos
de diagnóstico sanitizados y enviarlos al recuperar conexión.

Implementar límites de almacenamiento y retención.

---

# 12. Pruebas de reproducción obligatorias

Simular al menos los siguientes escenarios:

1. Guardar precio con respuesta HTTP 419.
2. Guardar precio con respuesta HTTP 500.
3. Guardar precio con respuesta HTTP 502 en HTML.
4. Guardar precio con respuesta HTTP 503.
5. Guardar precio con respuesta HTTP 504.
6. Guardar precio con respuesta HTTP 429.
7. Guardar precio con error de validación 422.
8. Guardar precio con conflicto 409.
9. Desconectar internet antes de enviar la petición.
10. Perder conexión después de que el servidor guardó el precio.
11. Recibir una respuesta 15 segundos después.
12. Recibir respuestas fuera de orden.
13. Cambiar de cuenta durante una solicitud pendiente.
14. Agregar varios productos durante el autoguardado.
15. Fallar el autoguardado y continuar agregando productos.
16. Cerrar el modal después de un error.
17. Suspender y reactivar Safari.
18. Recargar la página con cambios pendientes.
19. Expirar la sesión con el carrito abierto.
20. Abrir el POS en dos pestañas.
21. Cobrar desde otro dispositivo.
22. Intentar guardar el mismo precio dos veces.
23. Fallar la persistencia local.
24. Alcanzar el límite de solicitudes.
25. Cerrar y recuperar una cuenta con operaciones pendientes.

En cada escenario comprobar:

- El carrito original se conserva.
- No desaparecen productos.
- No se duplican productos.
- No se mezclan cuentas.
- No se duplican precios ni movimientos.
- No permanecen indicadores de carga indefinidamente.
- El vendedor puede salir del modal.
- El vendedor puede continuar con las acciones independientes.
- Los cambios pendientes pueden reconciliarse.
- No se permite un cobro duplicado.
- El mensaje mostrado corresponde al error real.

---

# 13. Pruebas de estrés operativo

Simular una jornada de trabajo con:

- 10 cuentas abiertas.
- 100 incorporaciones de productos.
- Cambios rápidos de cantidades.
- Productos sin precio configurado.
- Cambios de presentación.
- Actualizaciones de precio.
- Búsquedas consecutivas.
- Autoguardados simultáneos.
- Interrupciones aleatorias de red.
- Latencia variable.
- Respuestas fuera de orden.
- Cambios entre cuentas.

Medir:

- Solicitudes por minuto.
- Tiempo de guardado.
- Tiempo de recuperación.
- Operaciones duplicadas.
- Operaciones perdidas.
- Errores de sincronización.
- Estados bloqueados.
- Consumo de memoria.

Ejecutar las pruebas en un entorno controlado,
sin generar ventas reales en producción.

---

# 14. Orden de implementación

## Fase 1 - Hotfix crítico

- Reproducir el bloqueo identificado.
- Corregir los estados que quedan bloqueados.
- Corregir el manejo de errores HTTP.
- Corregir el modal de precios.
- Garantizar que se puede continuar capturando productos.
- Preservar la idempotencia.
- Agregar pruebas de regresión.
- Agregar trazabilidad básica de errores.

## Fase 2 - Protección del carrito

- Persistencia local.
- Recuperación de cambios.
- Sincronización controlada.
- Resolución de conflictos.
- Indicadores de guardado.

## Fase 3 - Observabilidad

- Registro de incidentes.
- Correlación frontend/backend.
- Historial de acciones.
- Diagnóstico desde el dispositivo.
- Métricas de rendimiento.

## Fase 4 - Validación

- Pruebas de estrés.
- Pruebas de desconexión.
- Pruebas de múltiples cuentas.
- Pruebas de regresión.
- Validación en navegadores disponibles.

No condicionar la entrega del hotfix crítico a terminar
una refactorización completa del sistema.

---

# 15. Restricciones

- No borrar carritos existentes.
- No ejecutar migraciones destructivas.
- No reiniciar almacenamiento local indiscriminadamente.
- No eliminar controles de idempotencia.
- No desactivar CSRF.
- No eliminar controles de autorización.
- No modificar las reglas comerciales.
- No ocultar errores sin resolverlos.
- No utilizar recargas automáticas como solución general.
- No mezclar solicitudes entre cuentas.
- No modificar producción.
- No realizar commits ni push sin autorización.
- Respetar los cambios locales existentes del repositorio.
- Respetar los estándares de ingeniería de TejuinoLabs.

---

# 16. Entregables

Al terminar, proporcionar:

1. Causa raíz confirmada de los bloqueos reproducidos.
2. Hipótesis pendientes de confirmar en producción.
3. Flujo de reproducción de cada error identificado.
4. Archivos modificados.
5. Explicación de las correcciones.
6. Pruebas automatizadas y resultados.
7. Evidencia de recuperación del carrito.
8. Evidencia de prevención de duplicados.
9. Instrucciones para consultar los incidentes registrados.
10. Procedimiento de rollback.
11. Limitaciones reales pendientes.

No declarar solucionado el problema intermitente completo
si únicamente se corrigió una de sus posibles causas.

Implementar las correcciones, no entregar solamente
un análisis o recomendaciones.
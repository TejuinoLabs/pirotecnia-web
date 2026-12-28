# Seguimiento colaborativo y entregas

Implementación local del 28 de diciembre de 2026. Alcance de entregas confirmado por el usuario: exclusivamente productos no pirotécnicos.

## Uso

El cliente abre su enlace privado y consulta **Solicitud**, **Conversación** y **Actividad**. La sección **Entrega** muestra cada envío por separado, sus cantidades, fechas reales, estimaciones identificadas como no garantizadas y avances manuales. «Consultar sobre mi entrega» abre la conversación con el identificador de ese envío. No agrega productos ni autoriza cambios.

El encargado abre **Comercial → Solicitudes → detalle**. Puede preparar cantidades parciales, actualizar información y registrar estados desde **Envíos y entregas**. La conversación está en el mismo detalle. Se conservan las propuestas y su aceptación específica; no se permite preparar una propuesta aún no enviada o pendiente de aceptación.

La modalidad procede de la solicitud, no de un campo libre del envío. Para entregas propias, transportista y guía son opcionales. Para recogida se ocultan y rechazan los datos de transporte.

## Estados

| Estado actual | Avances manuales normales |
| --- | --- |
| Pendiente | En preparación, incidencia |
| En preparación | Listo, incidencia |
| Listo para enviar | En preparación, enviado, incidencia |
| Listo para recoger | En preparación, recogido, incidencia |
| Enviado | En tránsito, en reparto, entregado, incidencia, devuelto |
| En tránsito | En reparto, entregado, incidencia, devuelto |
| En reparto | Entregado, incidencia, devuelto |
| Entregado / recogido | Incidencia, devuelto |
| Incidencia | Estado previo; devuelto si ya salió |
| Devuelto | Sin avances normales; corrección administrativa con motivo |

La incidencia exige explicación visible; las notas internas y el motivo administrativo permanecen separados. No hay avances por tiempo transcurrido. El responsable real y la fecha de cada registro se conservan. La salida y entrega requieren su fecha real, que no puede ser futura ni anterior a la salida; el historial diferencia fecha del suceso y del registro.

## Permisos e integridad

- Consulta interna: `sales.record_own`, conforme al módulo existente.
- Actualización: encargado asignado o `settings.manage`, además del permiso de solicitudes.
- Salida o recogida: también `inventory.dispatch`.
- Corrección: también `settings.manage` y motivo obligatorio.
- Cliente: token cifrado de propósito específico vinculado a ID y UUID de su solicitud. No puede actualizar estados de entrega ni acceder a envíos de otro enlace.
- Las cantidades activas asignadas nunca pueden exceder las confirmadas. Una entrega parcial no marca todo como entregado. Se conservan los contenidos históricos aun cuando se preparen otros envíos tras una devolución.
- Las salidas bloquean correcciones de contenido y cancelación de la venta mientras no estén devueltas; la edición de contacto ya permitida por el POS conserva su contrato.
- Los reintentos mantienen UUID y payload; reutilizar la misma clave con datos distintos falla con 409. Otra revisión exige comparar la captura antes de volver a guardar.
- Se reutilizan los avisos internos y el correo de actualizaciones ya existente para salida, reparto, incidencia y entrega/recogida. No se añaden WhatsApp, SMS ni nuevas credenciales. Los reintentos no repiten avisos.

## Contratos aditivos

- `GET|POST /inventory/operations/cashier/public-requests/{id}/shipments` y alias API del módulo.
- `POST .../shipments/{uuid}` para `status`, `details`, `reprepare`, `correction`.
- `GET /pedido/{token}/shipments` solo consulta pública privada.
- Escrituras: `operation_id` UUID; `revision` vigente en entregas existentes; `items` con presentación y cantidad entera para creación/preparación. Fecha real `occurred_at`, notas y datos de transporte opcionales según operación.
- Las fechas sin zona del formulario se interpretan en Ciudad de México. Respuestas ISO 8601 con zona; presentación `es-MX`.
- Historias: 100 eventos recientes por respuesta; `history_before` permite consultar `?before_event_id=...`. Los snapshots cifrados de auditoría no se envían al cliente ni se cargan en el listado.
- La proyección de colaboración añade `actions`, `presentation`, `delivery_tracking`, fechas y recuento de mensajes sin alterar los campos previos. El cursor SSE conserva su formato anterior cuando no hay eventos de entrega; después añade una versión independiente.

## Texto y privacidad

El nombre original no se modifica. Solo se elimina de `display_name` un sufijo exactamente igual a la presentación separada, conservando cantidades y equivalencias. Se prueban acentos y eñes. U+FFFD se marca para revisión y se conserva: no se adivina el carácter perdido.

MySQL/MariaDB están configurados para `utf8mb4`; el importador CSV ya rechaza texto inválido. No se inspeccionaron ni repararon registros de producción. Para repararlos: exportar los registros afectados en lectura, compararlos con su fuente original, preparar una tabla de correspondencias revisable con respaldo del valor anterior y aplicar solo las correspondencias autorizadas, con auditoría y posibilidad de reversión. Verificar también charset de conexión y archivo de origen antes de reimportar.

El cliente ve **Equipo San Rafael**; el personal autorizado conserva autoría real. Las notas internas, IDs de empleados, motivo administrativo y snapshots no se devuelven públicamente. Se mantienen `private, no-store`, `no-referrer` y `noindex,nofollow` y se usan enlaces externos HTTPS sin credenciales. El enlace privado conserva su alcance; los mensajes posteriores al cierre no reabren solicitudes ni habilitan edición.

## Verificación y límites

Las pruebas se ejecutan con `APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory:` o fixtures SQLite desechables bajo `/private/tmp`, nunca contra la base operativa. Incluyen transiciones, parciales, permisos, idempotencia, privacidad, incidencias, correcciones, propuestas, inventario y compatibilidad del POS. Pruebas Node cubren desconexiones, respuestas obsoletas y conservación de capturas. Chrome local prueba Blade/Alpine, escritorio, tablet, iPhone y Android emulados, texto ampliado, contenido extenso y conversación contextual.

Pendientes previos a cualquier despliegue: ensayo de DDL y concurrencia real en MySQL/MariaDB de staging, validación en dispositivos físicos, configuración efectiva de correo/worker ya existente y respaldo. No se ejecutó ningún despliegue ni migración sobre datos operativos.

### Resultado de esta ejecución

- PHPUnit: **111 pruebas, 1380 aserciones**, correctas en SQLite aislado. Tras añadir la acción visual de solicitar ajustes se repitieron las 28 pruebas de colaboración y entregas: 255 aserciones correctas.
- Node: **28 pruebas**, correctas (colaboración, captura administrativa y entregas).
- Vite: compilación correcta. Persiste la advertencia existente de tamaño del bundle general del panel; no se añadieron dependencias.
- Pint: correcto en los archivos PHP afectados. `git diff --check` e índice sin errores de espacios.
- Chrome: recorrido real Blade/Alpine correcto en escritorio, tablet y teléfonos emulados; sin excepciones JavaScript. No se realizaron pruebas en hardware físico.
- [Comparación y evidencias visuales](../ui-ux/evidence/seguimiento-entregas-2026-12-28/README.md).

Estándares aplicados: TejuinoLabs `NEW_FEATURE`, `DATA_AND_CONCURRENCY`, `SECURITY`, `ACCESSIBILITY`, `ERROR_HANDLING` y estándares Laravel de datos, seguridad, UI y pruebas; procedimiento especializado `laravel-expert`.

# Contrato de operaciones de eventos

Rutas en `routes/inventory_api.php`, compartidas por API `/api/` (Passport Bearer) y panel `/inventory/operations/` (sesión + CSRF). No confundir IDs de requerimiento, partida de salida, entrega y despacho. Todas las lecturas son privadas. Las URLs previas de preparación/recepción permanecen compatibles.

## Convenciones comunes

Escrituras JSON: `Content-Type: application/json`, `Accept: application/json`. Toda escritura reintentable incluye `request_id` UUID persistido por el cliente; `expected_version` es entero del recurso, salvo custodia/preparación/documentos que usan la huella indicada por su lectura. Ejemplos de abajo omiten esos campos comunes para no repetirlos. Crear recursos sin versión previa requiere UUID pero no inventar versión.

Respuesta de detalle/escritura: `{"data":{...},"operation_id":"UUID"}` (el acuse solo en escrituras). Paginadas: `MobileContract::page` devuelve `data` y `meta:{current_page,last_page,per_page,total}`; listas Laravel existentes conservan esos campos en la raíz y sus enlaces. Filtro `page` inicia en 1; orden estable. Detalles incluyen `allowed_actions`, pendientes, advertencias y fecha de actualización cuando corresponde. Fechas efectivas ISO8601 con offset/UTC; parámetros de día en zona configurada; cantidades exactas como `"1.250"`, costos en centavos enteros. Campos omitidos no son confirmación ni cero implícito.

Errores comunes para todas las operaciones: 401 sin sesión/token; 403 sin capacidad/propiedad/ámbito; 404 recurso desconocido; 422 validación con `errors` por campo; 409 versión/disponibilidad/transición o `IDEMPOTENCY_KEY_CONFLICT` al reutilizar UUID con distinto contenido; 410 etiqueta revocada. 503 `EVENT_OPERATION_UNAVAILABLE` con correlación y un aviso recuperable, sin traza interna. Conflicto conserva captura; leer versión actual, comparar y corregir explícitamente con otro UUID. Timeout reintenta exactamente el mismo payload/UUID. Los permisos actuales se validan antes de devolver un resultado ya guardado.

Ejemplo abreviado de acuse:

```json
{"operation_id":"3f05100f-67b1-4e2f-83c7-9ed679b717ad","data":{"departure":{"id":12,"folio":"SAL-LOCAL","version":4,"status":"pending_confirmation"},"allowed_actions":{"receive":true,"release":false},"warnings":[]}}
```

Los ejemplos usan IDs ficticios; obtener IDs/versiones de la lectura real. Las reglas completas están en los controladores y servicios, no en la interfaz.

## Preparación

Permiso `events.prepare` y ámbito del evento/almacén en cada ruta. Asignar responsable requiere además `events.assign_staff`.

| Método y ruta | Parámetros/payload de ejemplo | Respuesta/efecto |
|---|---|---|
| GET `event-preparations` | `?period=today&unassigned=1`; period yesterday/today/tomorrow/week/custom, from/to, state, technician_id, q, page, per_page 15/25/50 (rango ≤31 días) | Eventos paginados y resumen autorizado; consultar nombres de filtro en `EventPreparationBoard` |
| GET `event-preparations/consolidated` | Mismos filtros de fecha/búsqueda | Demanda por producto/unidad y eventos origen, disponibilidad actual sin contar retorno previsto como libre |
| GET `events/{event}/preparation` | `?physical_only=1` opcional | Requerimientos, cantidades y huellas actuales |
| POST `events/{event}/preparation/operations/capture` | `{"items":[{"requirement_id":7,"status":"ready","quantity":"1.000","expected_fingerprint":"SHA256 de partida"}]}` | Mismo checklist existente con acuse UUID; no movimiento físico |
| POST `events/{event}/preparation/operations/assign` | `{"technician_id":2,"planned_departure_at":"2026-12-18T16:00:00-06:00","expected_return_at":"2026-12-19T02:00:00-06:00"}` | Responsable elegible del evento, fechas explícitas y auditoría |
| POST `events/{event}/preparation/operations/extra` | `{"product_id":114,"quantity":"1.000","scope":"departure","reason":"complement","notes":"Segundo montaje"}`; motivos technician_request/particular/replacement/authorized_change/complement/other | Requerimiento adicional existente; no cambia paquete/precio comercial |
| POST `events/{event}/preparation/operations/finalize` | Huella vigente de preparación | Confirma únicamente preparación completa no confirmada; no salida física |

`OperationalInventoryController::preparationOperation` valida la forma exacta y delega a `EventPreparationOperations`; para guardar una partida se conserva también POST `events/{event}/preparation/items/{item}` y su contrato previo. Los formularios no envían cantidades deducidas de observaciones.

## Salidas

Creación/edición preparatoria: `events.prepare`. Recepción: responsable con `mobile.receive`, distinto del entregador. Pase/salida: `inventory.dispatch`. Consultas: propietario autorizado o almacén con ámbito.

| Método y ruta | Payload adicional / ejemplo | Respuesta/efecto |
|---|---|---|
| GET `event-departures` | `?q=SAL&mine=1&history=0&page=1` | Lista propia/ámbito; históricos explícitos |
| GET `event-departures/{id}` | — | Orden, eventos, líneas, kit/copias, entregas, pendientes, acciones y bloqueos |
| POST `event-departures` | `{"technician_id":2,"event_ids":[21,22],"expected_versions":{"21":3,"22":2},"compatibility_reviewed":true}` | Orden del mismo responsable; no duplicar evento activo |
| POST `event-departures/{id}/refresh` | — | Revisa cambios de preparación y retira solo cantidades no liberadas |
| POST `event-departures/{id}/add_events` | Igual selección/versiones/técnico/compatibilidad que crear | Agrega eventos compatibles sin duplicar asignación |
| POST `event-departures/{id}/assign_kit` | `{"kit_id":1,"kit_version":2}` | Un préstamo físico y componentes compartidos |
| POST `event-departures/{id}/deliver` | `{"items":[{"line_id":3,"quantity":"3.000","asset_codes":["RAD-1","RAD-2","RAD-3"]}]}` | Entrega real; no custodia/stock de salida aún. Identidades solo si corresponden |
| POST `event-departures/{id}/receive` | `{"handoff_id":4,"items":[{"item_id":8,"quantity":"2.000","condition":"good","notes":"Recibí dos"}]}` | Declaración independiente, conserva diferencia; omitidos sin verificar |
| POST `event-departures/{id}/correct_delivery` | `handoff_id`, `items:[{item_id,quantity,notes}]` | Corrige antes de liberación, exige nueva verificación |
| POST `event-departures/{id}/cancel_handoff` | `{"handoff_id":4,"notes":"Revisar físicamente"}` | Cancela solo remanente y libera retenciones correspondientes |
| POST `event-departures/{id}/issue_pass` | `{"handoff_id":4,"item_ids":[8],"partial_confirmed":true}` para parcial | Pase oficial solo de partidas conciliadas; parcial exige decisión explícita |
| GET `event-departures/{id}/pass` | — | `valid_for_departure`, `status`, pase histórico/vigente y motivo |
| POST `event-departures/{id}/release` | `{"handoff_id":4}` | Salida física canónica, recepción y custodia una vez |
| POST `event-departures/{id}/release_pending` | `{"line_ids":[3],"notes":"Ya no se llevará"}` | Retira reserva pendiente; no borra lo liberado |
| POST `event-departures/{id}/extend` | `{"return_due_at":"2026-12-20T02:00:00-06:00","notes":"Autorizado"}` | Prórroga futura explícita y avisos actualizados |
| POST `event-departures/{id}/cancel` | `{"notes":"Evento cancelado"}` | Recupera solo pendientes previos a salida; no desaparece custodia |
| POST `event-departures/{id}/close` | `{"notes":"Conciliado"}` | Rechaza custodia/tránsito/kit/diferencias abiertos; comercial independiente |

`occurred_at` opcional no admite futuro superior a cinco minutos; no reemplaza la fecha de registro del servidor.

## Custodia, retorno, recolección e ingreso

Lecturas propias `mobile.receive`, de terceros `inventory.return` con ámbito. Reportar propio no devuelve stock. Recolectar/ingresar/consumo revisado requieren `inventory.return`; formalizar pérdida requiere `inventory.adjust`.

| Método y ruta | Payload/filtro adicional | Respuesta/efecto |
|---|---|---|
| GET `event-custody` o `event-custody/{owner}` | — | `version` SHA256, líneas por origen/custodio, retenciones, disponible para operación, campo/tránsito |
| POST `event-custody/return-report` | `{"items":[{"dispatch_item_id":9,"quantity_consumed":"0.000","quantity_returned":"2.000","quantity_damaged":"0.000","quantity_lost":"0.000"}]}` | Reporte, no movimiento; sustituye reportes anteriores sin borrarlos |
| GET `event-custody/return-reports/{report}` | — | Reporte autorizado y evidencia |
| POST `event-custody/adjust` | `{"custodian_id":2,"kind":"consumption","stage":"field","notes":"Uso verificado","items":[{"dispatch_item_id":9,"quantity":"1.000"}]}` | Ajuste canónico con comprobante; `loss` autorizado, reutilizable no consumible |
| GET `event-collections` | `?history=0&collector_id=1&page=1` | Pendientes/históricos por ámbito |
| GET `event-collections/{id}` | — | Recibo, custodio anterior/recolector, líneas, ingresos y pendiente |
| POST `event-collections` | `{"custodian_id":2,"location_note":"Regreso en oficina","items":[{"dispatch_item_id":9,"quantity":"3.000","condition":"good"}]}` | Versión SHA de custodia. Técnico −3, recolector +3, disponible sin cambio |
| POST `event-collections` conjunta | Payload anterior + `"intake":{"warehouse_location_id":2,"damaged_location_id":3,"notes":"En mostrador"}` | Dos recibos enlazados atómicos; daño a ubicación autorizada |
| POST `event-collections/{id}/intake` | `{"warehouse_location_id":2,"damaged_location_id":3,"items":[{"collection_item_id":6,"quantity_good":"2.000","quantity_damaged":"1.000"}]}` | Versión entera de recolección; aumenta útil/cuarentena una vez, admite parcial |
| POST `event-collections/{id}/extend` | `{"intake_due_at":"2026-12-20T02:00:00-06:00","notes":"Autorización de traslado"}` | Plazo/motivo y alertas actualizados |

## Transferencias

Propio/destinatario `mobile.receive`; revisión de almacén `inventory.return`; aprobar alto valor `inventory.adjust`. No mueve stock de almacén.

| Método y ruta | Ejemplo | Resultado |
|---|---|---|
| GET `event-custody-transfers` | `?mine=1&history=0&page=1` | Lista entrantes/salientes autorizada |
| GET `event-custody-transfers/{id}` | — | Copia del kit si aplica, cantidades, aprobación y acciones |
| POST `event-custody-transfers` | `{"recipient_id":3,"notes":"Siguiente montaje","items":[{"dispatch_item_id":9,"quantity":"1.000"}]}` | Versión SHA custodia; propuesta retiene cantidad sin cambiar custodio |
| POST misma ruta con kit completo | `kit_loan_id:1` más todas sus líneas/cantidades actuales | Copia de composición/condición; rechaza falta o retención incompatible |
| POST `event-custody-transfers/{id}/approve` | `notes` | Autoriza alto valor, todavía no cambia custodio |
| POST `event-custody-transfers/{id}/accept` | `{"items":[{"item_id":5,"quantity":"1.000"}],"notes":"Recibido"}` | Aceptación explícita; parcial conserva remanente justificado; kit completo requiere todos |
| POST `event-custody-transfers/{id}/reject` | `notes` | Rechazo sin cambio de custodia, libera retenciones |
| POST `event-custody-transfers/{id}/cancel` | `notes` | Emisor cancela propuesta abierta |

Vencimiento lo aplica el mantenimiento programado con reloj del servidor; idempotente y con incidencia/avisos deduplicados.

## Equipo, kits e identificadores

Permisos/ámbitos según `EventEquipmentController`, `EventKitService` y `EventAssetIdentityService`; individualización `inventory.adjust`, mantenimiento `equipment.maintenance.manage`. Custodio actual puede identificar/consultar lo propio, sin adquirir finanzas o acceso a eventos ajenos.

| Método/ruta | Ejemplo de campos adicionales | Respuesta |
|---|---|---|
| GET `event-operation-options` | `?kind=people&q=Ana&event_id=21`; `products` o `staff` según permiso | Personas/paginación y ubicaciones permitidas; productos paginados |
| GET `event-kit-templates` | `?page=1` | Plantillas versionadas |
| POST `event-kit-templates` | `{"name":"Kit base","components":[{"product_id":114,"quantity":"2.000"}]}` | Nueva plantilla |
| POST `event-kit-templates/{id}` | Mismos campos + versión | Nueva composición versionada, préstamos anteriores inmutables |
| GET `event-kits` | `?history=0&page=1` | Instancias y acciones |
| POST `event-kits` | `{"template_id":1,"warehouse_location_id":2,"components":[{"product_id":114,"quantity":"2.000"}]}` | Instancia física; no inventa stock |
| GET `event-kits/{id}` | — | Composición esperada/real, condición, préstamo/histórico autorizados |
| POST `event-kits/{id}/review` | `{"condition":"good","notes":"Revisado","components":[{"product_id":114,"quantity":"2.000"}]}` | Revisión; bloquea reutilizar mientras haya custodia o preparación pendiente |
| GET `event-assets` | `?q=RAD&page=1` | Activos permitidos y permiso de individualizar |
| GET `event-assets/{id}` | — | Identidad, condición, custodia/ubicación registrada, etiquetas e historial |
| POST `event-assets/individualize` | `{"product_id":114,"location_id":2,"expected_quantity":"15.000","notes":"Etiquetado inicial","units":[{"code":"RAD-001","serial_number":"SR-001"}]}` | Identifica stock genérico libre existente; total físico idéntico |
| POST `event-assets/{id}/maintenance` | `{"location_id":3,"condition":"maintenance","notes":"Revisión"}` | Movimiento canónico de unidad a ubicación compatible |
| POST `event-assets/{id}/photo` | multipart `file`, UUID, versión | Foto privada y versión nueva |
| GET `event-assets/{id}/photo` | — | Bytes privados, no URL de almacenamiento |
| POST `event-identities/tags` | `{"asset_id":7,"kind":"qr"}`; NFC `kind:nfc,value:texto NDEF` | Etiqueta opaca; usar `kit_id` en vez de `asset_id` para kit |
| POST misma ruta reemplazo | `replace_tag_id`, `notes` y versión vigentes | Revoca anterior sin cambiar stock |
| POST `event-identities/tags/{id}/revoke` | `notes` y versión | Etiqueta revocada; posteriores lecturas 410 |
| GET `event-identities/resolve` | `?value=RAD-001` o texto QR/NDEF codificado | Identidad/recurso autorizado, nunca suma cantidad; desconocido 404, ambiguo 409 |

## Control, evidencia y documentos

| Método/ruta | Campos o ejemplo | Permiso/resultado |
|---|---|---|
| GET `event-operation-control/notices` | `?page=1` | Avisos del actor con enlace y vigencia |
| GET `event-operation-control/incidents` | `history,mine,subject_user_id,from,to,responsibility,page` | Lista autorizada propia/almacén |
| POST `event-operation-control/incidents` | `{"departure_id":12,"dispatch_item_id":9,"category":"damaged_item","description":"Daño observado"}` | Reporte vinculado; categorías missing_item/damaged_item/quantity_mismatch/other |
| GET `event-operation-control/incidents/{id}` | — | Etapas, evidencia, resolución y acciones autorizadas |
| POST `event-operation-control/incidents/{id}/review` | `{"stage":"investigation","notes":"Verificar recibo","assigned_to":1,"subject_user_id":2}` | Revisión autorizada; decisiones `responsibility:confirmed/none/record_error`, costo centavos y acción correctiva explícitos |
| GET `event-operation-control/files/{person}` | `?from=2026-12-01&to=2026-12-31` | Propio u otro con inventory.adjust; métricas y detalle conciliable |
| GET `event-operation-control/cut` | `?day=2026-12-18&warehouse_location_id=2` | Corte del ámbito autorizado |
| POST `event-operation-control/cut` | `{"day":"2026-12-18","warehouse_location_id":2}` + UUID | Congela copia histórica; no cambia con ingreso posterior |
| GET `event-operation-control/settings` | — | settings.manage, valores/versiones actuales |
| POST `event-operation-control/settings` | Seis valores leídos, UUID y versión | settings.manage; plazos enteros válidos y escalamiento mayor al aviso |
| GET `event-operation-documents/preview` | `?kind=technician&resource_id=21` | Permiso del recurso; huella, revisión, nivel financiero y acciones |
| POST `event-operation-documents` | `{"kind":"technician","resource_id":21,"expected_version":"huella"}` | UUID; revisión/PDF autorizado. Kinds preparation/technician/consolidated/collection/intake |
| GET `/documentos/operacion/revisiones/{document}` | Sesión web | Destino QR autenticado, ACL vigente, X-Document-Outdated y revisión |
| GET `/documentos/operacion/{token}.pdf` | Enlace devuelto por generar; no construirlo | Descarga externa compatible, actor activo y ACL actual revalidados |

Adjuntos privados reutilizan el mismo contrato en estos orígenes:

- `event-operation-control/incidents/{incident}/attachments`
- `event-custody/return-reports/{report}/attachments`
- `event-collections/{collection}/attachments`
- `event-collections/{collection}/intakes/{intake}/attachments`

POST multipart `file`, `request_id`, `expected_version`: valida formato/tamaño, huella del archivo y permiso del origen antes de guardar; devuelve acuse y versión. GET de la ruta más `/{attachment}` descarga solo con permiso vigente. Ingresos usan `evidence_version` propia: adjuntar no cambia cantidades ni repite movimientos. No subir una URL pública ni guardar el archivo móvil pendiente en texto plano.

## Ejemplo de recolección parcial

```json
{
  "request_id":"3f05100f-67b1-4e2f-83c7-9ed679b717ad",
  "expected_version":"SHA256 obtenido de GET event-custody/2",
  "custodian_id":2,
  "occurred_at":"2026-12-19T09:00:00-06:00",
  "notes":"Recogí tres, quedan dos con el técnico",
  "items":[{"dispatch_item_id":9,"quantity":"3.000","condition":"good"}]
}
```

Una respuesta confirmada reduce la custodia del técnico en tres y crea tránsito del recolector; stock disponible no aumenta. Ingreso posterior toma IDs de `collection.items` y versión de la recolección, no IDs del ejemplo anterior.

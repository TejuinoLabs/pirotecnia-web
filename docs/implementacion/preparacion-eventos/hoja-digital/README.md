# Preparación móvil y hoja digital con dos revisiones

Implementación local del 18 de diciembre de 2026. Amplía la [operación integrada](../operacion-integrada/IMPLEMENTACION.md) y la [corrección del checklist](../correccion-checklist/README.md). No se ejecutaron migraciones sobre la base de negocio, despliegues, commits ni publicaciones.

## Análisis y reutilización

| Componente existente | Reutilización |
|---|---|
| Rol `warehouse_manager`, catálogo de permisos, denegaciones y ámbitos de almacén | Se conserva el rol y se agregan capacidades granulares; no se crea otra infraestructura de identidad |
| Requerimientos y preparación física del evento | Único primer llenado; misma partida, cantidades, notas, identificadores, revisión y autor para web y Flutter |
| Salida multievento, entregas e inventario | Segunda declaración sobre los mismos ítems de entrega; preparación, recepción, salida física y devolución siguen siendo procesos distintos |
| Kits y préstamos físicos | Una asignación compartida por salida; sus componentes se verifican una vez |
| `inventory_audits` | Historial de ambas declaraciones y correcciones, con datos anteriores; no se crea una segunda bitácora |
| `MaterialControlRepository`, Hive, outbox, UUID, evidencias y aislamiento de cuenta | Captura móvil nativa, borradores por partida, recuperación, sincronización y conflictos explícitos |
| Documentos y revisiones de PDF existentes | Mismo generador y QR autenticado, ahora con proyección de ambas revisiones |
| Notificaciones y navegación existentes | Destinos directos a la hoja o al recurso operativo; identidad real preservada |

No se incorporaron dependencias para esta ampliación. El checklist antiguo con dos acciones insuficientes para equipo manual se sustituye por controles de cantidad sobre la persistencia existente. Se conservan los flujos anteriores de eventos, seguimiento, finanzas, custodia, devoluciones y ganancias.

## Comportamiento implementado

Flutter permite consultar ayer, hoy, mañana, semana, rango personalizado y pendientes anteriores; agrupar por evento, fecha o técnico; filtrar estados y continuar preparaciones. El detalle tiene categorías, búsqueda, pendientes, progreso, cantidades parciales, Listo, faltantes, observaciones y asignación manual/QR/NFC según el tipo de equipo. Las operaciones de kits, extras, entregas, recolecciones, ingreso e incidencias usan las pantallas operativas nativas existentes.

El autoguardado del checklist se separa por partida estable, con debounce de 650 ms, borrador y outbox durables. No remonta los controles con cada respuesta ni pierde el scroll al refrescar. Un equipo individualizado sin identidad completa conserva el borrador y exige completar la selección. El refresco de detalle se limita al ciclo de vida de la pantalla; en web se evita mientras hay edición o diálogo abierto.

Al finalizar se guarda sello, usuario, fecha y revisión del primer llenado, y se notifica al responsable. Esto no confirma recepción ni descuenta existencias. El técnico abre la hoja desde su evento y declara cantidades y condiciones propias: los campos empiezan vacíos. Una partida sin revisar sigue pendiente. Almacén no puede firmar por él, incluido el caso de quien selló el primer llenado teniendo varios roles.

Las notas y evidencias de ambas partes permanecen separadas. La corrección guarda el valor anterior y el motivo; invalida la confirmación de esa partida y solicita otra revisión. Las confirmaciones de las demás partidas permanecen. Cambiar requerimientos o preparación también impide presentar como vigente una confirmación de una fuente anterior. Una salida física ya confirmada se corrige mediante los procedimientos existentes, sin reescribir movimientos.

La sección web Hoja del técnico es interactiva: estado, progreso de cada responsable, diferencias, primera revisión, versión, partidas, evidencias, corrección autorizada, PDF e historial. El estado de hoja se deriva de preparación y entregas, sin reemplazar estados comerciales. No existe un formulario alterno del primer llenado.

El PDF conserva información general, saldo autorizado y materiales, e incluye ambas declaraciones y responsables. Indica PRELIMINAR mientras falten revisiones; solo indica conciliación cuando están vigentes y sin diferencias. Cada documento conserva su revisión y QR autenticado. Un QR no concede permisos ni acceso público.

## Migración y compatibilidad

Nueva migración: `database/migrations/2027_01_10_000001_extend_digital_technician_sheet.php`, posterior a las migraciones de operación integrada y preparación física incluidas en este conjunto local.

- Registra 19 capacidades en `permissions` sin reasignar roles configurados.
- `event_preparations`: `sealed_revision`, `sealed_by`, `sealed_at`.
- `event_physical_preparation_items`: `evidence_version`.
- `event_departure_handoff_items`: notas independientes, condición entregada, revisiones entregada/verificada/de preparación, autor y fecha de recepción, versión de evidencias.
- Conserva `notes` para compatibilidad. Copia notas previas a almacén si no hubo recepción, o a técnico si la hubo. Reconoce cantidades previamente recibidas como declaraciones históricas explícitas, sin inventar autores, fechas ni un sello nuevo.
- No crea movimientos ni cambia saldos. El ensayo sobre SQLite temporal conservó la huella física antes/después/repetición, 20 unidades y cero movimientos inventados; reportó una salida ambigua.
- `down()` rechaza eliminar las revisiones. Recuperación mediante código compatible y conservación del esquema/historial; no mediante borrado de columnas auditables.

## Decisiones y estándares

Se aplicaron las instrucciones AGENTS del proyecto y los índices core, Laravel y Flutter de `~/.codex/engineering-standards/`: cambios incrementales, contratos compatibles, autorización en servidor, separación de declaraciones, transacciones/idempotencia, datos auditables, pruebas por riesgo y accesibilidad. Se utilizaron las guías instaladas Laravel, Flutter, persistencia, PDF y pruebas Flutter. No se impuso otra arquitectura ni otro sistema de estados persistidos.

Las lecturas agrupan restricciones y metadatos de evidencias para evitar consultas por partida. Las escrituras verifican permisos y ámbitos actuales antes de aceptar un replay idempotente. El servidor decide la validez oficial: guardado local no significa entrega, recepción o movimiento físico confirmados.

## Activación futura, no ejecutada

1. Respaldar y ensayar todas las migraciones pendientes en copia MySQL/MariaDB equivalente a producción; revisar casos históricos ambiguos.
2. Publicar primero backend compatible y aplicar migraciones en una ventana autorizada; revisar permisos y ámbitos de almacén sin resetear roles existentes.
3. Verificar colas, scheduler y notificaciones; activar push solo en entorno controlado y comprobar destinatarios/deep links.
4. Distribuir el cliente después del backend; validar sesión real, dispositivos iOS/Android, QR, NFC, cámara, reinicio y red intermitente.
5. Para retirada, conservar backend/esquema compatibles y documentos existentes. No ejecutar rollback destructivo de historia de custodia o revisiones.

Resultados, límites y matriz de los 24 casos: [ACEPTACION.md](ACEPTACION.md). Contratos y archivos: [CONTRATOS.md](CONTRATOS.md).

La [refactorización posterior del checklist compacto](../checklist-compacto/README.md) documenta la UI operativa, causas raíz y capturas actualizadas.

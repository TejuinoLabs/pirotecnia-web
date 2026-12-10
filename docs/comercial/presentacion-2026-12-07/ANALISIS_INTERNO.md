# Presentación comercial del software: análisis interno

Fecha de revisión: 2026-12-07. Documento de trabajo comercial; no distribuir como folleto a prospectos. Repositorios web Laravel y Flutter contrastados con código, interfaces, contratos y pruebas. No se modificaron reglas, aplicación, datos operativos ni despliegues.

## Encargo, marca y audiencia

El objetivo es obtener solicitudes de demostración entre empresarios pirotécnicos de México, principalmente mediante WhatsApp. El adjunto se interrumpe al comenzar la diapositiva 5; se completa una secuencia de nueve diapositivas respetando sus primeras cinco secciones. El propietario autorizó expresamente usar provisionalmente **Pirotecnia San Rafael** y el contacto **3121769109**. El enlace utiliza el prefijo de México: `https://wa.me/523121769109`. Esto no acredita una marca tecnológica independiente, un testimonio comercial ni resultados económicos.

No se investigó mercado externo: los problemas, potenciales de compra y facilidad de adopción son hipótesis cualitativas derivadas del brief y de las funciones verificadas. No se inventan clientes, estadísticas, porcentajes de ahorro, precios de licencia, SLA, certificaciones ni condiciones de contratación. La experiencia del propietario en eventos/app/POS procede de su declaración, no de una medición independiente.

## Método y fuentes

Se leyó el plan maestro completo y README, se localizaron documentación funcional/técnica, diagramas, evidencias e historial de los módulos. No se encontró AGENTS.md aplicable en los repositorios consultados. Se revisaron rutas web/API, modelos, controladores, servicios, Blade/Livewire/Alpine, roles y pruebas; en Flutter, pantallas, repositorios, sincronización, contratos y tests. No se trató un punto del backlog como prueba de disponibilidad.

Fuentes generales:

- `docs/PLAN_MAESTRO_PIROTECNIA_SAN_RAFAEL.md`: estados y decisiones vigentes.
- `README.md`: contratos e integración; contiene descripciones históricas que requieren contraste.
- `docs/implementacion/00-auditoria.md`, `AUD-02-dominio-y-datos.md`, `AUD-03-funcionalidades.md`: línea base histórica. Varias carencias del AUD-03 quedaron resueltas por incrementos posteriores; no se repiten como estado vigente sin comprobar código.
- `docs/implementacion/M01-pos/`, `M02-catalogo/`, `M03-inventario/`, `M05-comercial/`, `M06-permisos/` y sus tareas/diagramas; `docs/EVENT_CANCELLATION.md`, `MOBILE_EVENT_PDF.md`, `PUBLIC_CONTRACTS.md`, `COMMERCIAL_ACCOUNTS.md`, `INTELLIGENT_INVENTORY.md`, `PRODUCT_CSV.md`.
- `docs/implementacion/M06-permisos/navegacion/navegacion.md`, `config/panel-navigation.php`: superficies existentes, no módulos nuevos inferidos del menú.
- Sistema visual efectivo: `resources/css/app.css` (azul `#25387F`, magenta `#E40D81`, cian `#24A3DD`), CSS de POS, componentes compartidos y tema Flutter. No se localizó un Design System editorial separado que sustituya esos tokens.
- Flutter: README y documentación operativa, administrativa, inventario, POS, comercial y autorización bajo `../pirotecnia_san_rafael_app/docs/`, junto a implementación y tests. `API_GAPS.md`, `README_MOBILE_FEATURES.md` y `BACKEND_EVENT_PROGRESS.md` contienen pendientes históricos superados parcialmente.

Los localizadores siguientes corresponden a la revisión actual; las líneas pueden desplazarse en futuros commits.

## Criterios de clasificación

- **Implementada y validada (IV):** código conectado a persistencia/permisos y pruebas pertinentes aprobadas en el alcance indicado. No implica validación física ni despliegue certificado.
- **Implementada con validación parcial (VP):** código existente, pero falta integración/campo/proveedor/dispositivo o parte del flujo.
- **En desarrollo (ED):** trabajo activo incompleto demostrado. No se asigna este estado solo porque exista una idea o endpoint. No se identificó una función que deba promocionarse con esta etiqueta en la pieza.
- **Planificada (PL):** requisito documentado sin flujo implementado completo.
- **Diferida (DF):** expresamente pospuesta en el MVP.
- **Fuera del alcance (FA):** excluida por decisión o no sustentada como parte del producto ofrecido.

Los once módulos globales permanecen parciales o pendientes en el plan. Para la presentación se seleccionan capacidades concretas demostrables, no se declara terminado el ERP completo.

## Inventario de capacidades y afirmaciones permitidas

| Capacidad | Clasificación | Evidencia de implementación y validación | Afirmación comercial y límite |
| --- | --- | --- | --- |
| Listado de eventos por fechas | IV, alcance administrativo | `app/Http/Controllers/Panel/EventController.php:23`; `resources/views/panel/events/index.blade.php:75`; `EventPageRenderingTest` y captura nueva con SQLite | Consultar eventos por fecha y cliente. No prometer planificación integral de capacidad. |
| Calendario mensual | VP | `app/Livewire/Panel/Events/EventCalendar.php:16`; vista `event-calendar.blade.php:8` | Existe calendario. No se verificó visualmente esa vista en este encargo. |
| Datos del cliente y lugar del evento | IV | `EventForm.php:585`; `EventPageRenderingTest.php:27`; `CreateEventSnapshotTest.php:599` | Reunir datos comerciales del evento. No CRM integral. |
| Paquetes registrados/personalizados y snapshots | IV | `EventForm.php:639,686`; `CreateEventSnapshotTest.php:41,181,257,416`; `PackageProfileBuilderTest.php:102` | Configurar paquetes y conservar lo contratado. No selección técnica autónoma. |
| Asignación de personal | IV, alcance acotado | `EventForm.php:628`; `EventEmployeeSalaryTest.php:36`; `AdminEventService.php:91`; `AdminIntegrationTest.php:278` | Asignar personal al evento. No optimizador general de turnos/traslados. |
| Anticipos, saldo y documentos del evento | IV, alcance acotado | `resources/views/panel/events/show.blade.php:175,215,234`; `PdfQuoteFiller.php:9`; `MobileEventPdfTest.php:72,95,128,140` | Consultar anticipo/saldo y generar documentos. No CFDI ni firma electrónica. |
| Cotización con versiones y aprobación comercial integral | VP | PDF/captura comercial existentes; no flujo completo comprobado de versiones/aprobaciones | No anunciar un sistema completo de aprobación de cotizaciones. |
| Estados/cancelación del evento | IV | `AdminEventService.php:120,134`; `EventCancellationTest.php:53,78,109,117,133` | Cancelación administrativa con motivo conserva historia. No reembolso bancario automático. |
| Historial web de cuatro tarjetas | VP | `show.blade.php:603–655` reconstruye tarjetas de datos actuales | No llamarlo auditoría completa de revisiones. La bitácora persistida es otro flujo. |
| Eventos asignados y detalle móvil | VP operativa; implementación existente | Flutter `employee_dashboard_view_model.dart:59,85,151`; `employe_event_details_screen.dart:63` | El técnico consulta lo asignado. Validar sesión/despliegue real en piloto. |
| Avances con hora y comentarios | IV automática, campo pendiente | Flutter `event_progress_card.dart:82,142,175`; tests `event_progress_test.dart:148,169,257`; web `config/mobile.php:15` | Registrar actividades realizadas. No accionar equipos ni detonar desde la app. |
| Checklist/protocolo versionado | IV automática | `event_progress_repository.dart:114,178`; tests `event_progress_test.dart:219,228`; `MobileOperationService.php:41,81,162` | Conservar orden, dependencias y conflictos para revisión. |
| Recepción de materiales y series | IV automática | Flutter `material_control_test.dart:201,383`, `receipt_test.dart`; `TechnicianReceiptService` | Revisar cantidad, condición y serie. No certificar recepción física por captura en pantalla. |
| Incidencias, faltantes y diferencias | IV automática / integración parcial | `material_consultation_screen.dart:289,354`; `material_control_test.dart:350` | Reportar diferencias para revisión. No resolución automática de seguridad. |
| Consumos/devolución y conciliación | IV automática / campo pendiente | `material_control_test.dart:152,181,254,407`; `EventReturnService`; documentación operativa | El técnico declara y almacén verifica. Declarar no modifica stock ni confirma recepción física. |
| Pase de salida consultable | IV automática / depende del servidor | `material_consultation_screen.dart:101,153`; test `:365`; rutas de pases | Consultar pase emitido y su estado. No permiso regulatorio independiente ni emisión unilateral del técnico. |
| Cola de registros móviles pendientes | IV automática, límites de conectividad | `event_progress_test.dart:193`; `material_control_test.dart:254,287,303` | Conserva pendientes con información previamente descargada. No operación totalmente offline. |
| Fotografías operativas en incidencias/checklist móvil | PL para ese flujo | `material_control_repository.dart:223` envía `attachment_ids: []`; docs operativas | Excluir la promesa de adjuntar fotos desde este flujo, aunque exista endpoint backend de adjuntos. |
| POS: presentación/tipo de cliente/precio | IV automática / operación física pendiente | `PosPriceService.php:15`; `PosTypePricesTest.php:89,111`; rutas `cashier.php:26` | Precio de la combinación seleccionada. No inventar precio ni tomar otro tipo al faltar. |
| Carrito recuperable/reintentos | IV automática | `PosDraftService.php:214`; `PosDraftTest.php:71,85,97` | Recuperar una captura o confirmación incierta sin duplicar. No venta confirmada sin servidor. |
| Efectivo y transferencia combinados | IV automática | `CashierService.php:176,240,274`; `PosMixedCheckoutTest.php:79` | Registrar cobros y cambio. No integración/conciliación bancaria automática. |
| Crédito/consignación/mixta general | IV automática, políticas y puesta en marcha por revisar | `PosCheckoutService.php:31,46,67,77`; `PosMixedCheckoutTest.php:59,131,202,220` | Distinguir modalidades e importes generales. No modalidad por producto ni reventa del distribuidor. |
| Abono por responsable/temporada anual | IV automática | `PosSeasonPaymentService.php:29–58`; `PosMixedCheckoutTest.php:93`; `CommercialTest.php:530,541,556` | Abono a la cuenta anual, no aplicación automática por venta. |
| Descuento autorizado | IV automática | `PosDraftService.php:219–220`; `PosMixedCheckoutTest.php:157,234` | Descuento general administrativo. No motor integral de promociones. |
| Nota PDF/reimpresión/historial | IV automática | `CashierService.php:105,140`; `CashierReceiptPdfTest.php:44,64,75,88` | Folio e instantánea de venta conservados. No CFDI ni impresora física certificada. |
| Accesibilidad adaptativa | IV automática / VP humana y dispositivos | preferencias, cuatro densidades, teclado y pruebas POS Node/Flutter | Ajustes de tamaño y texto. No certificación WCAG completa ni validación de todos los lectores. |
| Catálogo/familias/alias/precios | IV automática / datos heredados por revisar | `ProductSearchCatalog.php:27–75,108,121,145`; `ProductAuthoringService`; `ProductAuthoringTest`; `ProductSearchTest.php:52,99,231,243` | Centralizar referencias y buscar por alias/familia. No inferir equivalencias físicas. |
| Inventario/Kardex/conteos/traslados | IV automática / VP física | `InventoryMovementService`, `InventoryCountTest`, `OperationalInventoryTest`; rutas `inventory_api.php:72` | Existencias, movimientos y pendientes. Desconocido no equivale a cero. |
| Compras/recepciones | IV automática / campo pendiente | `PurchaseReceiptService`; `PurchaseDocumentImportTest.php:58,75,90`; documento INV-12 | Documento y recepción física independientes. PDF solo formato soportado con texto seleccionable, no OCR universal. |
| Cuentas de distribuidores y puestos | IV automática / VP operativa | `CommercialTest.php:153,189,199,215,232,243,277,288,366`; `CommercialAccess` | Custodia, abonos y estados por cuenta. No suite completa de sucursales ni reventa. |
| Herramientas/equipos/activos | VP | `AdminEquipmentService.php:28–67`; custodia y series en inventario/capturas | Control de referencias retornables. No mantenimiento preventivo integral. |
| Códigos/etiquetas | IV acotada / hardware parcial | `ProductSearch.php:103–104`; `ProductBarcode.php`; `ProductAdminCatalogTest.php:137,201` | Resolver códigos y generar Code39 existente. No confundir QR almacenado con cámara integrada o PDF QR completo. |
| Personal | IV administrativa / resto no acreditado | `AdminEmployeeService.php:24–79,85,105–106`; tests administrativos | Empleado/usuario/asignación. No nómina, asistencia o capacitación integral. |
| Permisos y auditoría | IV automática / alcance sujeto a configuración | `AuthorizationService`, scopes; `CashierService.php:25–36,324`; `AuditService.php:9–16` | Acciones y consulta por permisos, registro de cambios. No certificación legal. |
| Reportes | IV acotada | historial ventas, recibido, Kardex CSV, necesidades y estados de cuenta; `CashierService.php:105–137` | Consultas administrativas existentes. No BI/contabilidad integral. |
| IA para inventario/captura | VP | Adaptador HTTP real `StructuredCaptureClient.php:14–24,42–49`; proveedor simulado en pruebas | Propuestas revisables existentes, no uso real/costo/latencia validados. Excluida como argumento principal. |
| IA para eventos/cotización conceptual | PL | M11 / IAE-01–06, sin API/UI/dominio completos | No se anuncia disponible. |
| NFC y lote integral | PL | M09 NFC-02 y M08 ENT-05 | No se anuncian como capacidades actuales. |
| Apertura/corte/arqueo de caja | DF | RN-017 y POS-21 | Fuera del MVP actual. |
| POS de reventa de distribuidores | FA | RN-016 y POS-22 | No prometerlo como parte del producto. |
| Activación de equipos/decisiones técnicas autónomas | FA | límites M08/M11 y seguimiento móvil | El software registra administración, no ejecuta maniobras técnicas. |
| Ahorro económico/cumplimiento certificado/cero accidentes | FA acreditado | No hay estudio, certificación ni medición que lo sustente | No utilizar estas promesas. |

La versión actual define cinco pasos móviles en `config/mobile.php`, mientras un bloque antiguo del README menciona tres. Las tarjetas web “Historial” no sustituyen la cronología persistida. Estas diferencias se resuelven a favor del código/prueba actual, sin corregir silenciosamente documentos ajenos al encargo.

## Matriz interna de oportunidades

Los potenciales y beneficios son hipótesis comerciales, no mediciones de resultados.

| Problema | Segmento de cliente | Funcionalidad | Beneficio | Evidencia de implementación | Potencial comercial |
| --- | --- | --- | --- | --- | --- |
| Agenda, paquetes y responsables repartidos | Espectáculos y eventos | Evento, paquetes/snapshots, personal, documentos | Reunir la coordinación comercial del servicio | EventForm; CreateEventSnapshotTest; EventEmployeeSalaryTest; capturas nuevas | Alto si coordinan varios servicios; validar en demostración |
| Precios/presentaciones y cobros difíciles de reconstruir | Establecimientos comerciales | POS con tipo/presentación, cobro y nota PDF | Explicar lo vendido y el dinero recibido | PosPriceService; PosDraftTest; CashierReceiptPdfTest | Alto con catálogo cambiante, sujeto a piloto |
| Abastecimiento y responsables fragmentados | Empresas con varios puestos | Ubicaciones, traslados y recepción, cuenta anual | Consultar pendientes por ubicación/responsable | InventorySupplyTest; CommercialTest; PosMixedCheckoutTest | Alto con abastecimiento central; no afirmar suite de sucursales |
| Entrega y devolución de equipo acordadas verbalmente | Empresas con técnicos/instaladores | Recepción, incidencias, avances y devolución | Registrar responsabilidades y diferencias | material_control_test; event_progress_test; EventReturnService | Medio-alto con equipo compartido y captura disciplinada |
| Mercancía consignada y abonos mezclados | Empresas con distribuidores | Custodia, crédito/consignación, abonos y cuenta | Consultar la relación entre entregas, devolución y dinero | CommercialTest; PosSeasonPaymentService | Alto donde ya manejan consignación; sin POS de reventa |
| Conocimiento concentrado en una persona | Empresas familiares que usan papel | Catálogo, alias, precios y controles de tamaño | Facilitar consulta y transferencia del conocimiento | ProductSearchTest; ProductAuthoringTest; preferencias POS | Medio-alto si existe responsable de catálogo |
| Listas y acuerdos en versiones diferentes | Empresas que usan Excel/WhatsApp | CSV revisado, catálogo y documentos compartidos | Tener un registro administrativo central | ProductCsvTest; ProductSearchCatalog; PDFs | Alto si aceptan una fuente central; no integración WhatsApp |
| No se sabe quién cambió una operación | Empresas que priorizan trazabilidad | Auditoría, snapshots, versiones y Kardex | Reconstruir cambios y localizar pendientes | AuditService; AuthorizationTest; tests de idempotencia | Alto cuando existe una necesidad explícita de control |

### Objeciones, demostración y adopción

| Segmento | Objeción probable | Demostración sugerida | Adopción inicial propuesta |
| --- | --- | --- | --- |
| Eventos | “Ya uso una agenda y contrato” | Evento ficticio con paquete, anticipo, personal y documento | Empezar por agenda y paquete; revisar logística después |
| Comercio | “Mis precios se negocian y el catálogo está incompleto” | Precio faltante autorizado, recuperación de carrito y reimpresión | Catálogo reducido y atención acompañada; validar medios/impresora |
| Varios puestos | “En cada puesto hay mala conexión” | Traslado pendiente/recibido y permisos de dos ubicaciones | Revisar conectividad real antes de ofrecer operación confirmada |
| Técnicos | “La app añade trabajo a la cuadrilla” | Registrar un hito y revisar una partida real ficticia | Capacitación con un evento de prueba, sin maniobras técnicas |
| Distribuidores | “Cada responsable liquida diferente” | Entrega, devolución y abono a una temporada identificada | Confirmar política antes de migrar saldos |
| Negocio familiar | “No todos usan computadoras con facilidad” | Alias y POS con texto ampliado | Un operador responsable y acompañamiento; probar accesibilidad humana |
| Excel/WhatsApp | “Migrar todo sería complicado” | Importación con revisión de errores y duplicados | Migración revisada de muestra, sin importar conversaciones automáticamente |
| Trazabilidad | “¿Quién puede ver o cambiar mis datos?” | Usuario restringido y denegación del servidor | Matriz de permisos y prueba de roles con datos ficticios |

No se prometen plazos ni esfuerzo de adopción cuantificado. “Facilidad” depende de calidad de datos, conectividad, capacitación, políticas y configuración. No se inventa un servicio de implementación ya contratado.

## Posicionamiento recomendado

| Denominación | Evaluación |
| --- | --- |
| Software especializado para empresas pirotécnicas | Recomendado como descriptor principal: directo y comprensible para propietarios sin formación técnica. |
| Plataforma de administración para empresas pirotécnicas | Recomendado para explicar conexión web/app y distintas áreas. |
| ERP especializado | Útil en conversación técnica, pero puede implicar contabilidad, fiscalidad o nómina integral no acreditadas. No lidera el folleto. |
| Ecosistema tecnológico | Abstracto para una primera lectura por WhatsApp; no añade claridad sobre el problema resuelto. |

Propuesta elegida: **“Tu empresa pirotécnica, conectada”**, apoyada por “Eventos, trabajo de campo y ventas en una misma plataforma”. Es una síntesis del modelo conectado verificado, no promesa de que cada requisito del backlog esté terminado.

Diferenciación defendible: evento con paquetes y personal, continuidad administrativa con técnicos, revisión de materiales/retornables y POS con presentaciones y cuenta anual. Frente a hojas dispersas, reúne registros y responsables. No afirmar superioridad cuantificada sobre competidores ni “ningún otro sistema lo hace” sin investigación externa.

No se acredita todavía una oferta SaaS autogestionada con suscripción, aprovisionamiento multiempresa, facturación recurrente y SLA. Para comercializar a otra empresa se debe definir licencia/alojamiento, aislamiento de datos, respaldo, soporte, alcance, precios, capacitación y puesta en marcha. Son decisiones comerciales pendientes, no capacidades prometidas en el folleto.

## Guion y selección de argumentos

Nueve diapositivas, incluida portada. Las 3 a 7 concentran cinco de nueve páginas (aproximadamente 56%) en eventos, técnicos y POS; la portada también muestra el sistema. Es coherente con el “aproximadamente 60%” solicitado.

1. Propuesta de valor y pantalla real.
2. Problemas con los que el empresario puede identificarse, sin estadísticas.
3. Eventos: datos del servicio, paquetes, personal y documentación.
4. App: avances, recepción y diferencias.
5. POS: presentaciones/precios, cobros y PDF.
6. Conexión administrativa desde evento hasta devolución.
7. POS comercial: contado/crédito/consignación/mixta y abonos anuales.
8. Complementarios implementados: catálogo, inventario, compras y permisos.
9. Solicitud de demostración con WhatsApp confirmado.

No se incluye hoja de ruta en la pieza pública: IA conceptual, NFC, lotes integrales, fiscalidad y caja futura no son argumentos de venta actuales. Las limitaciones se conservan en esta matriz y en notas del presentador; el cierre invita a demostrar y acordar alcance, no a contratar condiciones inexistentes.

## Evidencia visual y privacidad

- Agenda/detalle web: `/private/tmp/render-event-demo.php`, SQLite en memoria y vistas Blade reales. Empresa/recinto/usuario de demostración. Sin ventas ni eventos reales.
- App: `EventProgressCard` real con AppTheme y fixture de pruebas; `/private/tmp/commercial_progress_capture_test.dart`. Confirmación de ejemplo procedente de servidor simulado, no de un evento real.
- Materiales: capturas Flutter existentes bajo `docs/operacion/vistas`, con “Cable de prueba” y serie ficticia.
- POS: evidencia `docs/implementacion/evidencia/POS-distribucion/despues-escritorio.png`, interfaz real con API simulada y datos ficticios.
- Inventario: evidencia `M03-interfaz-compacta/despues-1280x800.png`, render aislado y datos ficticios.
- Logo: `resources/images/receipts/psr-logo.png`, usado con autorización explícita del nombre/identidad en este encargo. No se incluyen teléfonos privados de terceros, tokens, dominios internos ni clientes reales.

Recortar una pantalla no transforma una interfaz inventada en prueba: todas las imágenes de producto proceden de widgets o vistas reales. Las leyendas visibles indican datos de demostración. No se envía automáticamente ningún mensaje de WhatsApp.

## Comprobaciones actuales y entrega

- Events + Packages con PHP 8.5: **47 pruebas / 470 aserciones aprobadas**.
- POS/comercial/catálogo/compras seleccionados: **113 pruebas / 1296 aserciones aprobadas**.
- Seis archivos Node POS: **27 pruebas aprobadas**.
- Flutter completo, SDK fijado: **224 pruebas aprobadas**. Harness adicional de captura de seguimiento: aprobado.
- Las primeras invocaciones con PHP 8.6 o `artisan test` fallaron por deprecaciones/memoria del entorno. Se repitieron con PHP 8.5 y PHPUnit directo/512 MB, sin cambiar dependencias. No confundirlas con fallos resueltos en código ni ocultar el límite de entorno.
- Estas verificaciones usan SQLite, mocks y widgets; no son certificación de MySQL concurrente, hardware, despliegue autenticado, aceptación humana ni uso real del proveedor IA.

Se entrega PDF de nueve páginas para WhatsApp y PowerPoint editable. El conector de presentaciones y el runtime de Artifact Tool no estaban disponibles en esta sesión; se utiliza la aplicación Keynote instalada para autoría nativa y exportación local. No se cambian dependencias de la aplicación ni se publica el material. Las notas de cada diapositiva contienen fuentes y límites; el PDF conserva un enlace al WhatsApp confirmado.


### Archivos finales y comprobación editorial

- `output/comercial/pirotecnia-san-rafael/Presentacion-comercial-Pirotecnia-San-Rafael.pdf`: nueve páginas, aproximadamente 2 MB, enlace de WhatsApp activo en el cierre. Pieza destinada a prospectos.
- `output/comercial/pirotecnia-san-rafael/Presentacion-comercial-Pirotecnia-San-Rafael.pptx`: nueve diapositivas, aproximadamente 1.6 MB, 76 cuadros de texto editables y notas con evidencia y límites en cada diapositiva. Las capturas son imágenes.
- Este análisis y `verificacion-entrega.json` son material interno.

Se inspeccionaron visualmente las nueve páginas exportadas desde Keynote. Se corrigieron dos leyendas que tocaban las capturas. La revisión final verificó conservación de todo el texto, límites geométricos de los objetos, integridad ZIP del PowerPoint, nueve notas con fuentes y enlace de WhatsApp tanto en PDF como en PPTX. Las siete páginas no modificadas se compararon píxel a píxel con las ya revisadas. No se abrió el archivo en Microsoft PowerPoint ni se validó su representación en esa aplicación; para el primer envío por WhatsApp se recomienda el PDF, que conserva la composición revisada.

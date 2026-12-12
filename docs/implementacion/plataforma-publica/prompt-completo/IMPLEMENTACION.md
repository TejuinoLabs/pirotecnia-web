# Sitio público y portal — especificación completa

Fecha: 2026-12-11, America/Mexico_City. Fuente: `# Pirotecnia San Rafael — Public Website.md`, 764 líneas, 22 apartados. Esta revisión sustituye los alcances parciales de ARQUITECTURA.md y USO_Y_PRUEBAS.md del directorio superior; sus evidencias anteriores se conservan como antecedentes.

## Alcance e integración

Se reutilizan Laravel 12/PHP 8.5, Livewire 4, Alpine 3, Tailwind 4; sesiones, autorización central, auditoría, CMS y revisiones, medios privados, clientes, tipos de cliente, productos, presentaciones, precios públicos, eventos, paquetes, contratos, anticipos, ventas, cuentas comerciales, ledger, notificaciones y Firebase. No se crean réplicas de estas entidades ni permisos de captura financiera para clientes.

Se incorporan proyecciones de lectura del portal, registro general verificado, códigos temporales, recepción/asignación/vencimiento de solicitudes, publicación revisada de propuestas existentes, aceptación y cambios sujetos a autorización, reconocimientos individuales, programación editorial, calendario agregado, publicación informativa del catálogo, consentimiento analítico y configuración desactivada por defecto de GA4.

Cambios a funcionalidades existentes: portada/navegación/contacto destacado/logotipo oficial, filtros laterales y paginación compacta, proyección del contrato reutilizada por las propuestas y estado de cuenta compartido por el panel y el portal. Los productos regulados ahora requieren publicación revisada y no admiten adquisición desde el sitio; esta regla del prompt completo sustituye la política temporal de publicar todo el POS. Las solicitudes anteriores siguen disponibles para atención autorizada y no se eliminan.

## Fases y criterios

| Fase | Implementación y criterio verificable | Estado |
| --- | --- | --- |
| 0 | Auditoría, versiones, fuentes canónicas y diferencias del archivo completo | Implementado; ver ANALISIS_PROMPT_COMPLETO.md |
| 1 | 28 borradores corporativos idempotentes, 13 servicios, redes completas, logotipo oficial, colaboradores sujetos a evidencia, CMS versionado y vigencias | Implementado; publicación real pendiente de revisión |
| 2 | Calendario por eventos confirmados, umbrales, excepciones, fechas pasadas y rojas solicitables; formulario completo y fotografías privadas | Implementado y probado localmente |
| 3 | Responsable autorizado, historial, expiración/reactivación, propuestas del Event existente; aceptación sin confirmación ni dinero | Implementado y probado localmente |
| 4 | Referencia/correo, OTP 6 dígitos/10 minutos/5 intentos, enfriamiento y sesión limitada de 30 minutos; documentos con concesión explícita | Implementado y probado localmente; correo real pendiente de configuración |
| 5 | Registro general sin privilegios, verificación, recuperación, cierre de sesiones, perfil y solicitud de clasificación; historial solo con vínculo administrativo | Implementado y probado localmente |
| 6 | Once secciones del portal; pedidos, eventos y estado de cuenta propios; información financiera canónica de lectura, revocación inmediata | Implementado y probado localmente |
| 7 | Bandeja persistente, avisos genéricos y push reutilizado, recordatorios idempotentes, reconocimientos de servicios y preferencias | Implementado; entrega con proveedores reales pendiente de prueba operativa |
| 8 | Publicación informativa, vigencia, descripción/foto revisadas, visibilidad de tipos; bloqueos de regulados en servidor y recuperación de carrito | Implementado y probado localmente |
| 9 | SEO público, noindex privado, GA4 sin PII y condicionado a configuración/privacidad/consentimiento; cuatro tamaños responsive | Implementado; medición real, lector de pantalla y dispositivos físicos pendientes |
| 10 | Pruebas PHP, regresión, Chrome, capturas, matriz de permisos, diagramas y despliegue | Resultados en VERIFICACION.json; aceptación productiva pendiente |

No se considera realizado un despliegue ni una aprobación editorial por haber terminado las pruebas locales.

## Uso público

La portada presenta servicios, acceso a catálogo, solicitud de eventos, consulta de fechas y cuenta. Contacto de eventos: 3121034666; mayoreos: 3123094127; juguetería: 3121769109. La información corporativa suministrada se prepara como borradores; correo, días de atención, fotografías, videos y evidencias regulatorias no se inventan. El archivo oficial del logotipo se reutilizó desde `resources/images/receipts/psr-logo.png`.

El calendario muestra únicamente fecha, color y etiqueta. Los conteos de eventos confirmados se calculan internamente; no se publican eventos, nombres, ubicaciones, personal ni capacidad. Umbrales iniciales: limitada desde 1 y consultar desde 3; ambos son configurables. Una excepción manual tiene prioridad; «Retirar publicación» devuelve la fecha al cálculo automático. Las fechas pasadas se deshabilitan y las futuras rojas permiten consultar. No hay límite de meses futuros ni reservas automáticas.

La solicitud profesional requiere nombre, teléfono, correo, fecha, estado, municipio, tipo de evento y consentimiento. Fecha alternativa, hora, lugar, invitados, presupuesto, comentarios y hasta cinco fotografías del lugar son opcionales. Las imágenes permanecen privadas. La misma referencia UUID y contenido recuperan el registro original; un contenido diferente no lo sobrescribe. Un envío no crea cliente, evento, contrato, reserva, anticipo ni venta.

El enlace de seguimiento anterior conserva únicamente la información mínima de estado. Para consultar información privada se usa `/consultar-evento`: referencia y correo registrado, código de un uso, enfriamiento de 60 segundos, cinco intentos y acceso temporal limitado a una solicitud. Datos desconocidos producen la misma respuesta pública, sin indicar si existe una cuenta/evento. Los documentos vuelven a comprobar el acceso específico.

## Cuenta y portal

`/mi-cuenta/registro` crea únicamente una cuenta general sin permisos del ERP. Verificar un correo no concede titularidad sobre clientes históricos. Si se detecta coincidencia de correo/teléfono, queda pendiente el vínculo administrativo; no se crea un cliente duplicado ni se apropia su historial. Si no existe coincidencia y está configurado el tipo público real, se crea el cliente general canónico. Las cuentas de otras clasificaciones se provisionan administrativamente.

Secciones: Inicio, Mi perfil, Mis pedidos, Mis eventos, Mis solicitudes, Mis cotizaciones, Mis contratos, Estado de cuenta, Beneficios, Comunidad San Rafael y Notificaciones. Se consultan operaciones vinculadas de cualquier establecimiento, incluyendo historia, pero se excluyen operaciones comerciales canceladas. No hay descarga de tickets/recibos, aclaraciones comerciales ni galerías privadas de eventos. Los registros históricos sin un cliente canónico vinculado requieren conciliación administrativa; no se adjudican por semejanza de datos.

Las propuestas se publican desde un Event existente en estado de propuesta/pendiente, con revisión financiera expresa, descripción y vigencia. La publicación guarda una proyección cifrada; la huella vincula términos, vigencia y versión. Cambiar el evento o republicar condiciones invalida una aceptación pendiente anterior. Aceptar registra la decisión y notifica al equipo; no confirma el Event ni registra pagos. El anticipo estándar inicial es 30%. Exigirlo al confirmar permanece pendiente de aprobación (`null`); si se habilita expresamente, se valida en la transición canónica, utilizando los importes existentes y sin duplicar anticipos.

Los cambios de fecha/lugar quedan como solicitudes cifradas. Al aprobar, se utiliza `AdminEventService`, con sus controles operativos y de inventario. La clasificación requiere además `customers.manage` y el servicio canónico de clientes. Solo pueden evaluarse eventos finalizados; autorizar un testimonio no lo publica automáticamente.

Comunidad utiliza niveles configurables (inicialmente Miembro, Distinguido y Embajador), criterios/evidencia, vigencia y aprobación individual. Sus beneficios se limitan a servicios elegibles, son independientes de la clasificación comercial y no incentivan productos pirotécnicos regulados. Se conserva el historial al retirarlos.

## Administración y permisos

| Acción | Autorización efectiva y alcance |
| --- | --- |
| Recibir solicitud, fechas y catálogo publicado | Público; validación, CSRF y límites en servidor |
| Revisar/asignar solicitudes y propuestas; imágenes privadas; cambios/evaluaciones | `events.manage`; revisión por versión y recurso |
| Publicar contenido, configurar calendario/GA4/catálogo/Comunidad | `settings.manage`; aprobación/evidencia donde corresponde |
| Vincular una cuenta a cliente histórico | `settings.manage` + `users.update`; comprobación administrativa de identidad |
| Conceder acceso a evento/contrato | `settings.manage` + `events.manage`; concesión explícita cliente/evento |
| Aprobar cambio de clasificación | `events.manage` + `customers.manage`; servicio canónico |
| Portal y saldos | Sesión activa + vínculo de cliente vigente; concesión específica para eventos |
| Consulta como invitado | Código válido + sesión temporal limitada + concesión para contrato |
| Registrar pagos/anticipos, confirmar/cerrar eventos | Permisos y flujos operativos existentes; la web no los reemplaza |

Grupos del panel: Solicitudes, Cambios y evaluaciones, Disponibilidad, Accesos, Estadísticas, Configuración, Comunidad y Catálogo público. El editor CMS conserva borrador, revisión, aprobación, publicación, programación, retiro, versiones y previsualización. La promoción programada comprueba nuevamente la aprobación de esa versión y los permisos del actor; cambios de borrador posteriores no sustituyen el contenido aprobado.

Catálogo público permite seleccionar publicaciones, vigencias y tipos ocultos sin cambiar familias, productos, precios o existencias del POS. Una publicación nueva empieza en borrador. La descripción publicada procede del texto revisado, nunca de una sustitución silenciosa de la descripción histórica. Una oferta no regulada requiere confirmación expresa y referencia de autorización para habilitar el flujo existente de solicitudes. El servidor vuelve a comprobar elegibilidad al recibirla; los carritos guardados retiran artículos que ya no la cumplen. Las solicitudes anteriores conservan sus operaciones y revisiones.

## Contratos HTTP

Las rutas son de la aplicación existente; usan sesiones/CSRF. No se agrega una segunda autenticación.

| Ruta | Operación y respuesta |
| --- | --- |
| GET/POST `/eventos/solicitar` | Formulario multipart; UUID. HTML redirige; JSON 201 devuelve solo URL de seguimiento. 422 datos inválidos, 409 UUID con otro contenido |
| GET `/disponibilidad?month=AAAA-MM` | Vista con proyección agregada; sin información operativa |
| POST `/consultar-evento/codigo` | Referencia/correo; respuesta genérica y desafío en sesión |
| POST `/consultar-evento/verificar` | Código; crea sesión restringida o error genérico |
| GET `/consultar-evento/mi-solicitud`, `/contrato` | Solo solicitud verificada; documento exige concesión |
| POST `/mi-cuenta/registro`, `/verificar-correo` | Registro limitado y verificación; campos de privilegios prohibidos |
| POST `/mi-cuenta/recuperar`, `/nueva-contrasena` | Broker Laravel existente; token de un uso y cierre de sesiones |
| GET `/mi-cuenta?section=…` | Once secciones autorizadas; privado, no-store/noindex |
| POST `/mi-cuenta/solicitudes/{id}/aceptar` | UUID, huella, consentimiento; recurso propio; no registra dinero |
| POST `/mi-cuenta/acciones/{type}` | Cambio, clasificación o evaluación propios, sujetos a revisión |
| GET `/mi-cuenta/cuentas/{id}` | Lectura del estado de cuenta canónico; 404 para cuenta ajena |
| POST `/mi-cuenta/perfil`, `/sesiones`, `/notificaciones/{uuid}/leida` | Campos permitidos, verificación de contraseña y notificaciones propias |
| POST `/panel/website/…` | Acciones administrativas con permisos específicos; conflictos de revisión 409 |
| GET `/catalogo/datos` | Solo proyección pública y precio del tipo público configurado |
| POST `/catalogo/solicitudes` | Flujo previo limitado a ofertas no reguladas expresamente autorizadas |
| POST `/preferencias-analitica` | `accepted` o `declined`, cookie cifrada HttpOnly/SameSite; sin datos personales |

Los códigos 403/404 no revelan recursos ajenos. Los detalles y mensajes privados no se envían en notificaciones push ni en analítica.

## Persistencia y seguridad

La migración 28 creó solicitudes, vínculos, disponibilidad manual y métricas. La 29 agrega configuración, asignación/actividad/vencimiento, historial, fotos privadas, verificaciones temporales cifradas y sus límites, perfiles, acciones del cliente, publicaciones de propuestas, reconocimientos, programación CMS y metadatos públicos de catálogo. La 30 agrega exclusivamente un estado técnico de notificación por Event para detectar transiciones heredadas realizadas con Query Builder. No duplica el estado operativo ni gobierna transiciones.

Las dos últimas migraciones se aplicaron únicamente a MySQL local comprobado, después de auditar columnas y pendientes. No se sembraron clientes/eventos ni se publicaron datos reales durante esta implementación. Las pruebas usan SQLite aislado y archivos sintéticos. La reversión de la migración 29 se bloquea si perdería información de clientes, consentimientos, historial o autorizaciones; requiere plan de archivo explícito.

Contacto/detalles/acciones/propuestas/envelopes se cifran con APP_KEY. El secreto OTP se compara con HMAC, no se guarda en claro. Los trabajos de correo solo persisten identificador de desafío o envelope cifrado; se eliminan secretos al consumir/vencer/entregar. Los transportes log/array y los failover que los incluyan se bloquean fuera de pruebas. Los errores de entrega no incluyen códigos, destinatarios ni enlaces. HTTPS, sesiones seguras, permisos de almacenamiento, gestión de APP_KEY y respaldos siguen siendo requisitos de operación.

La consulta de saldos reutiliza `StatementService`: una proyección explícita elimina ubicación de inventario, conciliación, costos y datos internos. No se crean miembros comerciales ni permisos de captura. Revocar el vínculo bloquea la siguiente consulta. Los eventos conservan su concesión explícita por cliente. La cuenta comercial multiusuario permanece diferida; se serializan los vínculos nuevos por cliente para evitar concesiones concurrentes contradictorias.

## Correo, colas, scheduler y despliegue

1. Revisar el diff, respaldo y entorno. Usar PHP 8.5; el ejecutable PHP 8.6 previamente reportado no es el runtime validado del proyecto.
2. Aplicar migraciones aditivas pendientes con el procedimiento habitual. No usar `migrate:fresh` ni seeders de pruebas en el entorno operativo.
3. Compilar `npm run build`; regenerar configuración/vistas según el despliegue existente.
4. Configurar un transporte de correo real y probar entrega a cuentas de control. El panel advierte si el transporte no es apto. Configurar el worker de la cola existente y supervisar fallos sin registrar secretos.
5. Mantener `schedule:run` cada minuto. `website:maintain` promueve publicaciones aprobadas, genera avisos/recordatorios y limpia secretos temporales; `website:expire-requests` vence solicitudes cada hora. Ninguno confirma eventos ni registra dinero.
6. Configurar Firebase mediante el mecanismo existente; sin credenciales/token no se fabrica entrega push. La bandeja persistente funciona de forma independiente. Verificar la entrega en dispositivos reales antes de declarar operativo el canal móvil.
7. Preparar los borradores con el botón autorizado o `website:seed-corporate --actor=ID_REAL_AUTORIZADO`; revisar evidencias y publicar cada contenido. No se elige arbitrariamente una cuenta ni se publica por seeder.
8. Revisar los productos informativos y sus autorizaciones. No habilitar solicitudes para productos regulados. Comprobar los enlaces y los vínculos de clientes/eventos con cuentas de control propias.
9. Aprobar los valores comerciales pendientes y realizar pruebas de correo, accesibilidad, rendimiento y entrega operativa antes de habilitar el sitio completo.

## GA4 y métricas

No existe propiedad real configurada. GA4 permanece desactivado sin ID válido, aprobación de privacidad, aviso publicado, confirmación de que la medición mejorada está desactivada en la propiedad y consentimiento del visitante. DNT y GPC impiden cargarlo. Las rutas privadas nunca lo incluyen. Sin autorización no se solicita el script de Google.

Las ubicaciones, referencias y títulos se construyen con una lista fija de páginas públicas, sin consulta ni fragmentos; el referrer enviado es vacío. Señales de Google y personalización publicitaria se desactivan. Eventos permitidos: vista pública, contacto WhatsApp, apertura del catálogo, inicio de solicitud y solicitud profesional recibida. No se envían productos regulados adquiridos, contactos, referencias, importes, contratos ni pagos. La aceptación o confirmación privada solo alimenta métricas internas agregadas.

`send_page_view:false` por sí solo no impide todos los pageviews de medición mejorada al cambiar el historial del navegador. Por eso se exige la configuración de la propiedad y se limita la inyección a páginas públicas. Referencias: [privacidad de Google Tag](https://developers.google.com/tag-platform/security/guides/privacy), [vistas GA4](https://developers.google.com/analytics/devguides/collection/ga4/views). La opción de rechazo se conserva sin perder los datos del formulario o carrito.

El panel diferencia totales históricos del embudo profesional de métricas diarias de los últimos 30 días. Los conteos no se presentan como visitantes únicos. Las publicaciones revisadas de una misma propuesta no inflan el número de primeras propuestas publicadas.

## Pruebas y pendientes

Los resultados exactos, comandos y capturas se registran en VERIFICACION.json. Las pruebas cubren publicación/vigencias/seguridad editorial, disponibilidad, fotografías privadas, duplicación, vencimiento, OTP, registro y privilegios, recuperación, propiedad de recursos, propuestas y cambios, anticipos opcionales, notificaciones, reconocimientos, GA4 y saldos canónicos.

La regresión general detectó dos expectativas anteriores desactualizadas, verificadas contra los controladores ya presentes en HEAD: el editor de ventas administrativo usa `panel.sales.editor` y el listado de eventos ya excluye cancelados. Se actualizaron esas pruebas conservando comprobaciones de permisos, inventario, cancelación, trazabilidad y exclusión de operaciones; no se cambió su comportamiento de negocio para hacerlas pasar.

Existe una discrepancia heredada entre el descuento del detalle de evento (fracción cuando ≤1) y el cálculo monetario del contrato. Se documenta sin recalcular historia. La propuesta utiliza exactamente el cálculo del contrato y exige revisión financiera del administrador. Una normalización futura requiere una decisión de negocio y una auditoría independiente.

Pendientes reales: fotografías/videos propios y derechos, evidencia de permisos/certificados/colaboradores, correo institucional, días de atención, decisiones sobre anticipo obligatorio y criterios del programa, propiedad GA4/aviso/consentimiento aprobado, entrega SMTP/Firebase real, dispositivos físicos, lector de pantalla y medición de rendimiento en el entorno de despliegue. No se afirma certificación WCAG ni rendimiento de producción basándose solo en Chrome emulado. Los tickets/recibos, galerías privadas, aclaraciones comerciales y cuentas comerciales multiusuario siguen fuera del alcance definido.

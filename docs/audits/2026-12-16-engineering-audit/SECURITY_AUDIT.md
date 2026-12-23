# Seguridad y privacidad

No se realizaron ataques, llamadas a proveedores con datos de negocio, exploración de infraestructura, lectura de BD real ni modificación de configuración de producción. Las conclusiones CONFIRMED describen mecanismos observados en código; no implican explotación observada.

## Riesgos priorizados

| Hallazgo | Prioridad y frontera |
|---|---|
| EA-018 · HIGH | Recuperación de identidad: se conservan access/refresh tokens Passport tras reset. |
| EA-003 · HIGH | Transporte WhatsApp: certificado TLS no verificado. |
| EA-008 · MEDIUM | Login interno web/API sin limiter en la aplicación; infraestructura externa no evaluada. |
| EA-007 · MEDIUM | Mensajería con contrato de respuesta ambiguo y estado enviado tras fallo; sin correlación segura suficiente. |

EA-001/EA-006/EA-015 afectan políticas de clasificación y datos comerciales; no se convierten en conclusiones legales ni se afirma que eliminen todos los controles posteriores de entrega. La revisión de cumplimiento normativo real queda fuera de esta auditoría de código.

## Controles favorables inspeccionados

- AuthorizationBoundary revalida usuario activo y deriva permisos/alcances en el servidor.
- EventResourceAccess y descargas móviles verifican actor/evento asignado; archivos privados con respuestas no-store/nosniff.
- MobileEventPdfLink conserva propósito, actor y expiración y revalida facultades al leer; no se considera IDOR la mera existencia de un token cifrado.
- AdminMedia exige firma y fingerprint de permisos vigente.
- UserController cambia contraseña en transacción y revoca otras credenciales; contrasta con el reset web de EA-018.
- WebsiteCustomerRead filtra propiedad/vínculo y lecturas comerciales usan accesos de cuenta; vínculo administrativo requiere permisos independientes.
- RequestCollaboration valida cifrado, purpose, ID y UUID. El enlace privado como capacidad de acceso es una decisión del producto; no exigir OTP adicional sin requisito.
- WebsiteVerification limita intentos y caducidad y elimina delivery tras consumo. Jobs modernos evitan enviar secretos por el transporte de logs.
- Métricas de consultas registran huellas sin bindings y acotan cinco consultas lentas; canal de performance con retención observada de siete días.

Estos puntos no certifican todas las políticas, relaciones ni rutas. Se revisó una muestra explícita; la lectura de un where no demuestra aislamiento de todas las relaciones.

## Matriz de verificación

| Área | Estado |
|---|---|
| Auth y revocación | Lectura confirmada, tests generales aislados; falta reproducción dinámica de EA-018 y todos los flujos Passport. |
| Autorización por objeto | Boundary/alcances y varias descargas inspeccionados; faltan todos los endpoints y usuarios cruzados. |
| SQL/XSS/CSRF | No SQL injection/XSS confirmado en la muestra; no fuzzing ni auditoría de todas las salidas raw. Revisar excepción CSRF de impresión y todas las superficies restantes con su contexto. |
| Uploads/archivos | Mobile/media/captura revisados por muestra; faltan uploads públicos e importadores completos. |
| Secretos/PII | No se transcribieron secretos en reportes; sin escaneo completo de historia Git ni garantía de ausencia. El debug de viáticos legacy requiere limpieza localizada al revisar EA-005. |
| Retención | Algunas políticas documentadas; inventario completo de datos personales, backups y eliminación pendiente. |
| Dependencias | **No verificadas**: DNS restringido y escalación Composer rechazada por revisión automática debido a envío de metadatos. No declarar “sin vulnerabilidades”. |
| Infraestructura | WAF/CDN, TLS del servidor, headers, permisos de storage, sesiones y secretos de despliegue no inspeccionados. |

Las consultas Composer/npm audit solicitan nombres y versiones de paquetes a servicios públicos. Se pidió autorización explícita tras el bloqueo automático; no se utilizó un workaround ni se envió contenido de lockfiles por otra herramienta. La tarea no se detuvo por ese check: se completó el análisis local restante. Este estado debe actualizarse solo después de una autorización y ejecución reales.

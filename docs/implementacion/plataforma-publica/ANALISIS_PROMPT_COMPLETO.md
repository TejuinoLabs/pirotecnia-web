# Reconciliación del prompt completo — 2026-12-11

Fuente autoritativa: `# Pirotecnia San Rafael — Public Website.md` (764 líneas, 22 apartados). El adjunto inicial terminaba al inicio de Redes sociales; sus alcances anteriores no equivalen al cumplimiento de este documento completo.

## Auditoría y diferencias

| Apartados | Reutilizable | Diferencia que se debe implementar |
| --- | --- | --- |
| 1–3 | Laravel 12/PHP8.5, Livewire4, Alpine3, Tailwind4; CMS versionado; información corporativa en borradores | Redes completas, logotipo oficial, colaboradores y servicios; no inventar correo/días/medios |
| 4–5 | Landing responsive, fotos/videos administrados, contacto departamental | Navegación completa, servicios, indicaciones de acceso con medios autorizados, anticipo informativo y previsión de 3–4 días |
| 6 | Calendario manual sin datos operativos | Proyección automática agregada de eventos confirmados; umbrales; prioridad manual; fechas pasadas; alternativa; navegación futura |
| 7 | Solicitud cifrada, UUID/idempotencia, revisión por versión | Campos completos, fotografías privadas, asignación, notificaciones, historial y expiración/reactivación |
| 8 | Eventos, paquetes, contratos y anticipos existentes | Publicación de cotización existente y aceptación sin confirmar/cobrar; solicitudes de cambios y evaluación |
| 9 | Tokens de propósito limitado que solo mostraban estado sin PII | Verificación correo/referencia con OTP temporal, límites, sesión limitada y documentos autorizados |
| 10 | Login y vínculos administrativos explícitos | Registro general, verificación, recuperación, perfil y solicitud de clasificación; no enlazar historial por coincidencias no verificadas |
| 11 | Portal básico y acceso revocable a eventos existentes | Navegación completa y proyecciones de pedidos/cotizaciones/contratos/finanzas propias, sin recibos descargables |
| 12 | Productos, familias y precios canónicos; carrito y solicitudes anteriores | Publicación informativa revisada/estacional y bloqueo de adquisición de regulados, conservando historial |
| 13–14 | Notificaciones persistentes y Firebase existentes | Comunidad independiente de clasificación, reconocimiento individual aprobado y beneficios de servicios; notificaciones del portal y preferencias |
| 15 | CMS con aprobación y versiones inmutables | Servicios, colaboradores autorizados, horarios, orden y programación/vigencia; atribución de acciones |
| 16 | Métricas internas agregadas | GA4 configurable y desactivado sin ID/privacidad; eventos sin PII y conversiones del ciclo profesional |
| 17–19 | Diseño, controles por recurso, CSRF, límites, SEO y almacenamiento privado | Ampliar SEO y accesibilidad a pantallas nuevas; revisar IDOR, archivos, OTP, finanzas, usuarios y consentimientos |
| 20–22 | Suites y fixtures locales | Pruebas y diagramas por fase; informar cumplimiento real y decisiones pendientes |

## Decisiones de integración

El documento completo sustituye los alcances parciales incompatibles: cálculo automático más excepciones manuales y catálogo regulado informativo. Se conservan carritos, solicitudes y operaciones ya registradas para trazabilidad; no se convierten ni eliminan datos históricos. El precio público puede ser informativo; nunca se sustituyen tipos de cliente ni se generan precios nuevos.

No existe un modelo independiente de cotizaciones profesionales: los estados `draft`, `quote` y `quotation` ya aparecen en el dominio Event, mientras la transición operativa existente admite pending/confirmed/closed/cancelled. Una publicación/aceptación del portal referencia un evento/propuesta existente; no crea otro evento, anticipo, pago o contrato ni modifica las transiciones operativas. El depósito estándar es 30% como información; exigir depósito antes de confirmar permanece configurable y pendiente de aprobación.

Los movimientos comerciales canónicos y el ledger no se replican. El portal utilizará vínculos administrativos, proyecciones de lectura y servicios existentes, sin otorgar permisos de captura comercial al cliente. No se habilitan descargas de tickets, aclaraciones comerciales ni galerías privadas.

Los valores pendientes se dejan configurables o explícitamente sin publicar, como permite el apartado 22. No se crean clientes históricos por coincidencias de correo/teléfono. El transporte de verificación no puede usar mailer `log` en operación, porque registraría secretos; las pruebas utilizarán Mail::fake.

## Orden de trabajo

Fase 0: auditoría y conciliación (este documento).
Fases 1–2: configuración, contenido corporativo, calendario, recepción y vencimiento.
Fases 3–5: revisión/asignación, propuestas, OTP e identidad verificable.
Fases 6–8: portal de lectura, notificaciones, Comunidad y catálogo editorial.
Fases 9–10: GA4/SEO, accesibilidad, seguridad, regresión y documentación final.

Ningún apartado nuevo se considera completo únicamente porque haya una pantalla o una entrada de menú. Los resultados y pendientes se registrarán por criterio verificable.

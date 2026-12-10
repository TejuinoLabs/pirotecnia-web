# Pendientes y decisiones — sitio público

> Actualización del administrador, 2026-12-08: [CMS, segunda iteración](CMS_ITERACION_2.md). El sitio ahora lee una revisión publicada independiente del borrador; aprobación y publicación son acciones distintas. Los resultados fechados el 2026-12-07 corresponden a la primera iteración.

Fecha: 2026-12-07. El rediseño no está desplegado ni implica aprobación automática de contenido histórico.

## Decisiones recibidas

- Contacto institucional confirmado por el propietario: **3121034666**. No usar por arrastre el contacto de la presentación comercial del software.
- Las imágenes/videos se subirán desde el panel. Los medios actuales de origen/derechos desconocidos no se consideran autorizados por esa decisión.
- Dirección, correo y horarios no confirmados se ocultan; el panel permite prepararlos para revisión.
- Se conserva `/catalogo` con redirección institucional; no se crean mecanismos públicos de adquisición de mercancía regulada.

## Aprobación editorial del propietario

| Pendiente | Qué se necesita | Comportamiento seguro mientras tanto |
| --- | --- | --- |
| Dirección oficial/ubicación | Texto preciso autorizado para mostrar públicamente | No mapa, coordenadas ni dirección provisional. |
| Correo institucional | Cuenta y autorización de publicación | No mailto ficticio. |
| Horarios | Días/horas y excepciones aplicables | No afirmar atención en horario no confirmado. |
| Redes sociales | URLs oficiales exactas | No iconos con # ni cuentas inferidas. |
| Historia y años de experiencia | Relato/fuentes comprobables | No cifras/fechas/certificaciones inventadas. |
| Fotografías/videos | Derechos, permisos de imagen/personas/recinto y descripciones | Fallback abstracto; no portafolio ajeno. |
| Publicaciones de eventos | Texto/media aptos para público, autorización sin datos de cliente | No lectura automática de agenda operativa. |
| Testimonios | Texto real, atribución y consentimiento | No sección de testimonios de demostración. |
| Aviso de privacidad/términos | Documentos revisados por responsable autorizado | Estado pendiente noindex, sin plantilla que simule vigencia. |
| Afirmaciones comerciales/regulatorias | Evidencia y revisión del responsable | No “100%”, permisos incluidos ni seguridad absoluta. |

## Validación técnica y operación

- Aplicar la migración editorial en un despliegue productivo autorizado con respaldo. En el entorno local verificado (MySQL en 127.0.0.1, APP_ENV=local) ya se aplicó únicamente la migración aditiva del CMS; la tabla permanece vacía. Producción no se modificó.
- Cargar contenido real y revisar su publicación desde el panel; las fixtures locales no son contenido oficial.
- Verificar almacenamiento persistente, permisos de disco y política de caché de medios en el entorno final.
- Revisar restricciones o rotación de la clave Google Maps heredada con el responsable de la cuenta; no se reproduce en documentación ni se utiliza en la nueva página pública.
- Comprobar representación real en Safari/iPhone/iPad, Android y lectores de pantalla; la emulación Chrome no certifica esos canales.
- Preparar videos con audio accesible: la interfaz no administra pistas WebVTT/subtítulos separados. Incluir subtítulos incrustados y/o transcripción editorial cuando corresponda antes de publicar, y validarlo con el responsable. El alt/aria-label no sustituye los subtítulos del contenido hablado.
- Medir rendimiento con los recursos y condiciones de despliegue reales. No se prometen puntuaciones Lighthouse/Core Web Vitals.
- Revisar indexación, errores reales/404, dominio/canonical/HTTPS y acceso a sitemap después del despliegue. No enviar documentos privados a buscadores.
- Contenido legal o marketing en CMS requiere revisión humana; el formulario valida formato y evidencia declarada, no certifica titularidad ni cumplimiento.

## Estado de implementación

Auditoría concluida; diseño, CMS e integración implementados y en validación. El alcance automatizado local está COMPLETADO: 47 pruebas PHP/585 aserciones, build/formato y Chrome con contenido vacío/multimedia/CMS. El incremento global permanece EN_VALIDACION y PUB-07 PENDIENTE; [PRUEBAS](PRUEBAS.md) identifica lo comprobado y los límites físicos/editoriales. Mantener `EN_VALIDACION` cuando resten aceptación humana, publicación editorial o canales solicitados no comprobados. Los once módulos ERP conservan su estado previo: el sitio público es un incremento transversal independiente y no una declaración de ERP terminado.


## Puesta en marcha posterior, autorizada

No se cambió producción ni se ejecutó la migración editorial sobre la base operativa en este encargo. El responsable de un despliegue posterior debe:

1. Respaldar base/archivos y verificar el entorno, PHP 8.5 y soporte GD/WebP; revisar límites de subida de servidor/proxy.
2. Aplicar la migración aditiva `2026_12_22_000001_create_website_contents.php` mediante el procedimiento de migraciones del proyecto, antes de abrir el editor. Compilar/publicar assets con el entorno de build acordado; existe la discrepancia documentada Vite instalado5.4.21/manifest7.3.1. No actualizar dependencias silenciosamente.
3. Abrir **Configuración → Sitio web público**, preparar contenido real, revisar evidencia/derechos y publicar explícitamente. Dirección, correo y horarios siguen ocultos hasta esa validación; no cargar fixtures de tests como contenido oficial.
4. Comprobar origen canónico/HTTPS, disco editorial privado y acceso solo por rutas controladas, cache/revocación de medios, sitemap/robots y documentos legales revisados.
5. Validar con propietario, dispositivos, lectores y medición real; guardar evidencia de aceptación. El rollback protege registros editoriales ya existentes y requiere respaldo/revisión, no borrado automático.

La preparación y estas instrucciones no constituyen aprobación ni ejecución de despliegue.


## Segunda iteración del administrador (2026-12-08)

El esquema local fue verificado como MySQL en 127.0.0.1 y APP_ENV=local. Al comprobarlo, la migración de versionado ya estaba aplicada y coincidía con el esquema esperado: un contenido y sus dos revisiones históricas de auditoría, sin registros públicamente activos. Se generó un respaldo privado de CMS/auditoría en /private/tmp (permisos 0600). No se volvió a ejecutar ni se publicó/alteró contenido editorial real para probar el flujo. Las pruebas de modificación/aprobación usan SQLite y archivos sintéticos.

En un despliegue productivo autorizado, respaldar el CMS y medios y ejecutar la migración `2026_12_23_000001_version_website_publication.php` junto con la base `2026_12_22_000001_create_website_contents.php` si no existe. Verificar reconstrucción del historial, punteros públicos y que no se infiera un aprobador histórico. Los originales de auditoría se conservan, incluso si una entrada no permite reconstruir un snapshot. No ejecutar rollback destructivo sobre revisiones existentes. La aprobación editorial de contenido real, pruebas físicas/Safari/lector de pantalla y validación productiva continúan pendientes; no bloquean la funcionalidad local implementada.

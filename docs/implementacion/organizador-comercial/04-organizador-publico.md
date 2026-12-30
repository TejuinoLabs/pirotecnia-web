# Fase 4. Organizador público y estimaciones

`/organiza-tu-evento` y el acceso anterior `/eventos/solicitar` muestran siete pasos: tipo de celebración, fecha/lugar, preferencias, paquete, presupuesto/complementos, contacto y resumen. Retroceder conserva los campos en memoria. El formulario no guarda información personal en localStorage. Sin JavaScript se muestran todos los campos y permanece disponible el envío tradicional.

No se exige una cuenta ni correo. Se solicitan nombre, teléfono y consentimiento. Si se elige contacto por correo, el backend exige una dirección válida. Los tipos se reutilizan desde `event_types`; el seeder agrega únicamente los nombres faltantes del catálogo inicial. Su administración existente sigue vigente.

`POST /organiza-tu-evento/estimacion` utiliza `CommercialEstimate`. El servidor consulta precios comerciales publicados y visibles, servicios autorizados y cargos de traslado configurados por estado/municipio. Los componentes desconocidos se muestran sujetos a revisión, nunca como un total definitivo. Las recomendaciones por presupuesto solo consideran precios publicados y tipos compatibles. JavaScript presenta resultados, sin implementar reglas de precios.

El envío reutiliza `WebsitePlatformService`, UUID, huella de contenido y notificaciones existentes. Guarda contacto y preferencias cifrados, la estimación original y las referencias al paquete/portafolio. El UUID repetido devuelve la misma solicitud; contenido diferente con la misma clave devuelve 409. Ante una respuesta desconocida, el navegador permite recuperar el mismo envío antes de editarlo. Los errores de validación permiten corregir los campos.

El servidor valida fechas actuales/futuras, teléfono, consentimiento, URLs, campos comerciales, servicios y publicaciones. Rechaza parámetros técnicos, secuencias y cantidades operativas. El honeypot, CSRF y límites de frecuencia se conservan.

El organizador representa preferencias comerciales. Su envío no crea clientes, eventos, ventas, reservas ni preparaciones.

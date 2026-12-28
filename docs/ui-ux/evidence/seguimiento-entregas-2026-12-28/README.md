# Evidencia local de seguimiento y entregas

Fecha: 28 de diciembre de 2026. Datos sintéticos en SQLite desechable; no se utilizaron pedidos ni inventario reales.

## Antes y después

La vista anterior se reprodujo a partir de las plantillas de `HEAD`, en un directorio temporal y con el CSS previo. No se sustituyeron archivos del proyecto ni se revirtió el trabajo existente. Ambas capturas usan la misma solicitud sintética. La reproducción usa los servicios actuales compatibles; no es una captura histórica de producción.

| Vista | Antes | Después |
| --- | --- | --- |
| Escritorio | [Anterior](antes-escritorio.png) | [Rediseño](escritorio-resumen.png) |
| Teléfono | [Anterior](antes-iphone.png) | [Rediseño](iphone-resumen.png) |

![Resumen móvil actual](iphone-resumen.png)

## Entrega y conversación

- [Avance de entrega móvil](iphone-entrega.png).
- [Pregunta con contexto de entrega](consulta-con-contexto.png).
- [Panel de escritorio](panel-escritorio.png).
- [Panel móvil](panel-movil.png).
- [Resultados estructurados de Chrome](resultados.json).

## Comprobaciones ejecutadas

- Chrome con viewport 1440×1000, tablet 820×1180, teléfono 390×844, Android 412×915 y texto ampliado.
- Sin desplazamiento horizontal ni contenido oculto por el encabezado.
- Consulta con contexto persistido, notas internas excluidas y respuesta en el mismo detalle administrativo.
- Sin variaciones de ventas, movimientos, asignaciones ni saldos por consultar o conversar.
- Guardado operativo confirmado y visible después de la respuesta del servidor.
- Propuesta y edición ocultas en el estado cerrado; lista extensa de 35 productos sin desbordamiento.
- Sin excepciones de JavaScript ni errores de Alpine durante el recorrido.

## Reproducción

1. Elegir una ruta SQLite nueva bajo `/private/tmp/psr-collaboration-...sqlite`.
2. Ejecutar `PSR_FIXTURE_DB=... php tests/Browser/seed-request-delivery.php`.
3. Ejecutar el router existente `tests/Browser/serve-request-collaboration.php` en localhost:8798 con la misma variable.
4. Compilar con `npm run build` y ejecutar `node tests/Browser/request-delivery-ui.mjs`.

El router y los seeders son exclusivamente de prueba y no deben publicarse. El recorrido deja su evidencia en `/private/tmp/psr-delivery-evidence` y actualiza solo sus registros sintéticos. No sustituye una prueba con teclado virtual y navegador de un dispositivo físico.

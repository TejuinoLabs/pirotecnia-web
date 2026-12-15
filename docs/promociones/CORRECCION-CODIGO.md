# Configuración de descuentos solo mediante código

15 de diciembre de 2026.

La consulta de solo lectura a la copia local encontró `Welcome` en versión 3, activa, con `automatic: true` y sin código. Sus tres versiones guardadas tenían el mismo modo automático. Por tanto, la configuración local persistida todavía permitía aplicar el descuento sin código; el selector editado no equivalía a un cambio guardado.

Se comprobó que el backend existente sí rechaza la aplicación de una promoción guardada con `automatic: false` cuando falta el código o es incorrecto. No se cambió la evaluación, la caché, las validaciones del servidor ni la promoción real.

## Ajustes

- El modo de activación y el código pasan al área principal de **Beneficio**, fuera de las opciones avanzadas.
- El modo se expresa como **Automáticamente, sin código** o **Solo mediante código**.
- El código es obligatorio en el segundo modo; se muestra el formato permitido y la validación nativa dirige al campo correspondiente.
- Se identifica explícitamente el modo realmente guardado y su versión, separado de un cambio aún pendiente.
- El resumen anterior al guardado incluye el modo y el código requerido.
- La captura rechazada por el servidor conserva la selección, pero no se presenta como si ya hubiera cambiado la configuración guardada.

Archivos de esta corrección: `resources/views/panel/promotions/partials/editor.blade.php`, `resources/js/promotion-workspace.js`, `tests/Feature/DynamicPromotionsTest.php` y `tests/Browser/promotion-code-only.test.mjs`.

## Pruebas

- PHPUnit, casos nuevos: **2 pruebas, 22 aserciones correctas**. Comprueban edición de una promoción automática con caché previamente utilizada, persistencia de `false`, invalidación de la configuración anterior, ausencia de descuento sin código/con código incorrecto, descuento con el código correcto y rechazo del guardado sin código.
- Regresión de promociones y solicitudes públicas: **58 pruebas, 656 aserciones; 57 correctas y el fallo previo de elegibilidad ya documentado en UI-REDISENO.md**.
- Chrome aislado: cambio de selector, obligatoriedad del campo, aviso de cambio pendiente, envío real del formulario y recarga, simulación sin código, con código incorrecto y correcto. Para aislar este requisito, la campaña sintética se guarda sin condiciones personales ni límite por identidad.
- Resultado sobre un artículo sintético de $10: sin código **$0**, incorrecto **$0**, correcto **$1**. Ventas, solicitudes e inventario idénticos antes y después.
- Vite build, caché de Blade, Pint, comprobación de sintaxis JS y `git diff --check`: correctos.

[Campo y cambio pendiente](codigo-evidencia/codigo-obligatorio.png) · [Modo guardado](codigo-evidencia/solo-codigo-guardado.png) · [Resultados automatizados](codigo-evidencia/codigo-resultados.json).

Para cambiar la promoción real: **Editar → Beneficio → Solo mediante código → capturar el código → Guardar promoción**. Después del guardado, el aviso debe mostrar **Configuración guardada: Solo mediante código**. No se asignó un código inventado ni se modificaron datos reales.

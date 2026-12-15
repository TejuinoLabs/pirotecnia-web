# Aplicación de códigos y desglose en el POS

15 de diciembre de 2026.

El código del POS dependía del guardado del borrador. Con «Guardar este carrito» desactivado, escribirlo no enviaba la configuración al servidor para obtener el descuento antes del cobro.

## Resultado

- Enter en el campo y el botón **Aplicar promoción** ejecutan la misma operación.
- Se recalcula el borrador mediante los endpoints existentes, conservando `preserve_cart: false` cuando el operador no activa el guardado.
- La aplicación explícita vuelve a consultar el cálculo aunque el carrito no haya cambiado; así no reutiliza una cotización anterior.
- Se muestra estado de carga, código aplicado, código rechazado o error de conexión. Se impiden aplicaciones duplicadas y el cobro mientras se valida.
- Los mensajes corresponden al código solicitado, sin confundirlo con otros descuentos automáticos de la venta.
- Al cambiar productos o código, el mensaje identifica la necesidad de volver a aplicar. Las cotizaciones que no corresponden a la captura actual no se usan en el total.
- El pie muestra **Subtotal, Descuento y Total**, incluyendo descuentos manuales y promocionales. El botón de cobro utiliza el mismo total neto.
- Se conserva el tratamiento de precios pendientes, modalidades de venta y autorización existentes. No se cambian las reglas de elegibilidad.

## Archivos

- `resources/views/panel/cashier/index.blade.php`: Enter, botón, mensajes accesibles y desglose.
- `resources/js/pos-draft.js`: aplicación explícita, recálculo y estados de respuesta.
- `resources/js/cashier-pos.js`: subtotal, descuento y bloqueo durante la aplicación.
- `resources/css/cashier-pos.css`: controles adaptables y espacio del desglose móvil.
- `app/Services/Cashier/PosDraftPresenter.php`: resultado de validación del código en la respuesta del borrador.
- `app/Services/Promotions/PromotionEligibilityService.php`: mensaje del código según los resultados existentes de evaluación.
- `tests/Browser/pos-draft.test.mjs`, `tests/Feature/DynamicPromotionsTest.php`: regresiones.
- `tests/Browser/seed-pos-promotion-code.php`, `tests/Browser/pos-promotion-code.test.mjs`: escenario y navegador aislados.

## Verificación

- Node: `pos-draft.test.mjs` y `pos-discounts.test.mjs`: **14 pruebas correctas**. Incluyen carrito no conservado, recálculo de captura idéntica, cambio posterior del carrito, aplicación duplicada y desconexión sin importes promocionales obsoletos.
- PHPUnit: `PublicCatalogRequestTest`, `PosDraftTest`, `PosMixedCheckoutTest` y `PosTypePricesTest`: **71 pruebas, 952 aserciones correctas**.
- PHPUnit, prueba nueva de feedback del código: **1 prueba, 5 aserciones correctas**. Un descuento automático independiente no hace que un código incorrecto se reporte como válido.
- La ejecución conjunta con `DynamicPromotionsTest` produjo **95 pruebas, 1080 aserciones, un error y tres fallos**. Las mismas cuatro incidencias se reprodujeron ejecutando la prueba original de `HEAD`: ausencia de `product_ids` en rutas previas de publicación/administración, expectativa de selección de productos en el formulario y exclusión por clasificación. No se modifican como parte de este trabajo del POS.
- Navegador real Chrome aislado: Enter con código válido; botón con código inválido; estado de guardado desactivado; desglose en escritorio 1440×1000, iPad 768×1024 y móvil 390×844. Se comprobó que el total móvil no quedara detrás de la navegación inferior.
- Producto sintético de $10: código válido → subtotal $10, descuento $1, total $9. Código inválido → descuento $0 y total $10, con leyenda. Ventas, solicitudes e inventario idénticos antes y después.
- Build Vite, compilación de Blade, sintaxis JS, Pint y `git diff --check`: correctos.

[Escritorio](pos-codigo-evidencia/escritorio-codigo-aplicado.png) · [iPad](pos-codigo-evidencia/ipad-codigo-aplicado.png) · [Móvil](pos-codigo-evidencia/movil-codigo-aplicado.png) · [Código rechazado](pos-codigo-evidencia/movil-codigo-rechazado.png) · [Resultados e integridad](pos-codigo-evidencia/pos-codigo-resultados.json).

Sin cambios en datos operativos ni cobros de prueba. La interacción con teclado virtual en iPad/Safari físico queda por validar; las capturas son de emulación adaptable en Chrome.

## Nombre y porcentaje de la promoción aplicada

El POS muestra cada promoción vigente del cálculo como **«Nombre · 10% de descuento»** en verde, encima del desglose. La respuesta del borrador incluye el nombre y porcentaje configurados; no se deduce un porcentaje sobre el total del carrito. Las promociones de importe fijo muestran su monto aplicado. La leyenda desaparece si la captura cambia o si la promoción deja de aplicarse. Se conserva contraste con un verde más oscuro en el tema claro.

Verificación de esta mejora: **48 pruebas PHP y 15 pruebas JavaScript correctas**; navegador en escritorio, iPad y móvil comprobando nombre, porcentaje, color verde y desaparición al rechazar el código. [Captura móvil](pos-nombre-evidencia/movil-codigo-aplicado.png).

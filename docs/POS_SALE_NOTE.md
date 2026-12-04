# Nota de venta PDF del punto de venta

El cierre confirmado en el POS web descarga una nota PDF con el formato de la hoja **PSR** de `Formato nota de venta PSR.xlsx`: logotipo, marca de agua, folio, fecha, datos del cliente, tabla amarilla de piezas/producto/kg/peso total/precio y datos de contacto. La segunda hoja del archivo corresponde a otro emisor y no se utiliza. El archivo original no se modifica; las imágenes se extrajeron sin alteraciones a `resources/images/receipts/`.

## Uso

1. Elegir productos, presentaciones y cantidades.
2. Opcionalmente abrir **Datos para la nota de venta** para capturar dirección, teléfono, permiso general y kilos por presentación de cada partida.
3. Confirmar venta y recepción de efectivo. Después de obtener el comprobante confirmado se solicita y descarga el PDF.
4. **Descargar nota PDF** permite recuperarlo desde el comprobante o desde el historial. Un fallo de descarga muestra un aviso independiente; no borra el comprobante ni vuelve a registrar/cobrar la venta.

El folio es el del comprobante existente (`CAJ-…`), sin un consecutivo paralelo. Precio corresponde al importe de la partida y se muestra además el precio unitario debajo de su presentación. El total procede del importe confirmado del comprobante, nunca de precios actuales del catálogo.

Los kilos capturados son opcionales, por la presentación que se está vendiendo, con hasta tres decimales. No se deducen de c/25, millares ni bolsas y no modifican las cantidades de inventario. Peso de la partida = cantidad por peso capturado, calculado con enteros y redondeo a gramos. Solo se muestra peso total de la nota cuando todas las partidas tienen peso conocido; los datos omitidos permanecen en blanco. Dirección/teléfono también se conservan en los campos existentes de la venta; permiso y pesos quedan en la instantánea JSON del comprobante, sin nueva migración.

## Integración y permisos

- Sesión web: `GET /inventory/operations/cashier/sales/{sale}/receipt.pdf`.
- API autenticada: `GET /api/cashier/sales/{sale}/receipt.pdf`.
- Se reutiliza `CashierService::show`: permiso `sales.view_own`, propietario de la venta y ubicación de venta autorizada. Conocer el ID no permite descargar comprobantes ajenos.
- Respuesta `application/pdf` como adjunto, sin caché compartida ni recursos remotos. Las vistas escapan el contenido del cliente y las partidas.
- El comprobante conserva instantáneas de nombres, precios, cantidades, datos del cliente, emisor y pesos. Las reimpresiones usan esos datos; las ventas anteriores siguen siendo compatibles. Las notas de ventas canceladas llevan la marca **CANCELADA**.
- Dompdf ya estaba instalado. No se añadieron dependencias ni migraciones. El PDF se genera al solicitarlo y puede volverse a descargar sin crear otra venta.

Los datos del emisor y el texto del pie se configuran en `config/cashier_receipt.php` y provienen del formato proporcionado. El texto se reproduce como contenido de la plantilla.

## Validación

- Pruebas de PDF: formato y cabeceras, precios históricos, propietario/ubicación, compatibilidad de notas anteriores, cancelación, 50 partidas con paginación, pesos válidos y rechazo de pesos inválidos sin crear ventas.
- Navegador móvil y escritorio: descarga posterior a confirmación, fallo temporal del PDF, reintento de descarga sin repetir el cobro y envío inmutable de datos opcionales.
- Renderizado e inspección visual de una nota de una página y de todas las páginas de una nota de 50 partidas, generadas en SQLite aislado con datos ficticios. No se registraron ventas de prueba en la base real.
- Vite, Blade y JavaScript verificados. Resultados finales de PHPUnit en `/tmp/receipt-laravel-final.log` y capturas de navegador en `/tmp/receipt-pos-mobile.png` y `/tmp/receipt-pos-desktop.png`.

Resultado final: **333 pruebas Laravel / 3411 aserciones aprobadas**; **82 aserciones de navegador** en móvil y escritorio para el flujo con PDF y datos opcionales. La última comprobación móvil también cubrió la limpieza de los datos opcionales tras confirmar. Nota de tres partidas inspeccionada en una página y nota de 50 partidas inspeccionada en sus cinco páginas; todas conservan encabezado/pie y el total final coincide.

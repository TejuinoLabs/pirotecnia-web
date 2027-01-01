# Ticket promedio en ventas

El panel `/panel/sales` muestra **Ticket promedio** junto al total vendido. Se calcula dividiendo el importe total de las ventas con estado `completed` entre la cantidad de esas ventas, usando todas las páginas del conjunto filtrado por fecha, cliente, estado y [método de pago](filtro-metodo-pago-ventas.md).

Se excluyen borradores, cancelaciones y registros antiguos (`legacy`), igual que en el total vendido existente. Una venta finalizada con saldo pendiente sí participa: el indicador mide el importe por venta y no la recaudación de caja.

El cálculo del servidor utiliza centavos enteros, con redondeo al centavo más cercano y mitades hacia arriba. Sin ventas finalizadas se muestra «Sin ventas finalizadas»; una venta finalizada de importe cero produce $0.00 MXN.

El endpoint existente `GET /inventory/operations/sales` añade `metrics.average_ticket_cents`, un entero en centavos o `null` cuando no hay ventas finalizadas. Conserva permisos y campos anteriores; no modifica ventas ni pagos.

Validación: `php artisan test tests/Feature/Sales/SalesListingTest.php`, Pint sobre los archivos PHP modificados y compilación Vite. Se siguen las normas Laravel de autorización, consultas agregadas y pruebas aisladas de TejuinoLabs.

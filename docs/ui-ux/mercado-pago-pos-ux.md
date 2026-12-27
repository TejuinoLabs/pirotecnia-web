# UX de Mercado Pago y cobro POS

## Alcance

Cambio de presentación local del 27 de diciembre de 2026. Se conserva el backend: validaciones, permisos, configuración, endpoints, contratos, importes enviados, idempotencia, conciliación y registros financieros. No se ejecutan pagos ni cambios en terminales productivas para verificar la UI.

## Diagnóstico

La administración mostraba identificadores largos, acciones de igual jerarquía, confirmaciones permanentes y acciones redundantes para cuentas activas y terminales PDV. El POS exponía campos de pago combinado aun al cobrar el importe completo. Los mensajes independientes de disponibilidad podían resultar confusos y las consultas concurrentes podían reemplazar el estado mostrado con una respuesta anterior.

## Presentación

- Resumen de conexión, ambiente, cuenta activa y número de terminales registradas; el recuento no implica conectividad real.
- Cuentas compactas con identificadores abreviados, sincronización relativa, menú de acciones y detalles técnicos plegados. La cuenta activa omite su acción de activación.
- Configuración manual e historial conservados en secciones desplegables.
- Terminales filtrables por cuenta, caja visible, estado de configuración registrado y detalles avanzados. Una terminal PDV omite la acción de volver a configurarla en PDV. No se infiere compatibilidad de un modelo ni estado «en línea».
- Confirmaciones nativas mediante `dialog` al cambiar cuenta, desvincular o solicitar modo PDV. Se mantienen los campos `confirm` y `expected_active_id` esperados por el servidor. Los botones sensibles permanecen deshabilitados si Alpine no se inicializa.
- Los alias se guardan **solo en este navegador, por usuario y ambiente**. No se añaden columnas, endpoints ni sincronización entre dispositivos. Son etiquetas de administración; no cambian el nombre del dispositivo en Mercado Pago.
- Métodos de pago mediante radios nativos con etiquetas e iconos, conservando los mismos canales y restricciones.
- Pago electrónico completo por defecto al abrir el cobro. «Combinar métodos» muestra los importes existentes y una vista previa de la parte electrónica. Desactivarlo limpia ese plan de captura, sin modificar una operación ya enviada.
- Un único estado de presentación de terminal, con prioridad para procesamiento, consulta y error. No cambia las condiciones que deshabilitan el botón. Las consultas de la misma cuenta/ubicación en curso se comparten; una consulta posterior descarta resultados anteriores.
- El diálogo de seguimiento conserva los estados y acciones existentes; las referencias técnicas de Point quedan en detalles. Enviar una orden no se presenta como un pago aprobado.

## Verificación

- `IntegrationUxViewTest`: render de Blade con cuenta activa/inactiva y terminal PDV.
- Pruebas Node de alias locales, confirmación/cancelación, estado único, recuperación de consulta, concurrencia y vista previa del pago combinado.
- `point-payment-status-ui.test.mjs`: Chrome con datos sintéticos y viewport real de 1440×1000, 820×1180 y 390×844. Verifica ambos módulos, opciones existentes, estado único, confirmación cancelable y ausencia de desbordamiento horizontal dentro del modal.
- Capturas sintéticas en `/private/tmp/psr-mp-{admin,fixture}-{desktop,ipad,mobile}.png`.

La prueba visual necesita ejecutar primero `IntegrationUxViewTest`, que genera el HTML de administración con datos ficticios. Las pruebas PHP se ejecutan con `APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory:`. No se ha validado en un iPad físico ni con un lector de pantalla real.

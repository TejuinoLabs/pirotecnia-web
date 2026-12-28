# Operación y habilitación gradual

## Proveedor y cuenta de prueba

1. Mantener creación POS deshabilitada en cualquier entorno que no se esté validando. Revisar expresamente el `.env` local existente, que ya tenía la opción activa al realizar esta implementación.
2. Confirmar con Mercado Pago que el comercio y los productos ofrecidos están autorizados. Usar una aplicación y cuentas de prueba oficiales, sin modificar la identidad de los productos.
3. Configurar token, vendedor y secreto en el servidor de pruebas; no introducirlos en Blade, JavaScript, documentación ni registros. No mezclar vendedor/comprador de prueba con credenciales de producción.
4. Publicar, mediante un procedimiento posterior autorizado, un entorno de pruebas HTTPS y registrar `/payments/mercadopago/webhook` como URL de notificaciones de la aplicación, con el tópico correspondiente a órdenes. Laravel acepta `order`, `orders` y `orders_v2`; valida firma y consulta la orden autenticada. El webhook tiene exclusión CSRF específica, no general.
5. Verificar creación, lectura, duración `PT15M`, retorno, firma y cancelación con respuestas reales **de prueba**. Comparar identidad receptora, MXN, importe, referencia y fecha. Nunca tomar la página de retorno como evidencia de cobro.
6. Generar una cuenta sintética sin datos personales; escanear su QR desde otro dispositivo, comprobar dominio oficial, pagar con medios de prueba publicados por Mercado Pago y revisar cola, intención, venta, inventario y comprobante.
7. Ejecutar los escenarios de respuesta perdida, doble notificación, cuatro cuentas, rechazo, cierre del navegador, cancelación concurrente y pago mixto. Validar también iPad/Safari físico: las capturas automatizadas actuales son Chrome con tamaños de viewport equivalentes.

Referencias oficiales consultadas el 21-12-2026: [crear orden](https://www.mercadopago.com.mx/developers/es/docs/checkout-pro-orders/create-order), [consultar orden](https://www.mercadopago.com.mx/developers/es/reference/online-payments/checkout-pro/get-order/get), [cancelar orden](https://www.mercadopago.com.mx/developers/en/reference/online-payments/checkout-pro/cancel-order/post), [vigencia](https://www.mercadopago.com.mx/developers/es/docs/checkout-pro-orders/additional-settings/define-order-validity), [estados](https://www.mercadopago.com.mx/developers/es/docs/checkout-pro-orders/payment-management/status/order-status), [notificaciones](https://www.mercadopago.com.mx/developers/es/docs/checkout-pro-orders/notifications). La integración comparte transporte con el catálogo y exige cancelación confirmada; una expiración visual no autoriza otro cobro.

## Cola y scheduler

Los siguientes son ejemplos para revisión por operaciones. **No fueron instalados ni ejecutados en infraestructura remota.** Adaptar usuario, rutas y binario PHP; conservar los workers existentes si ya consumen la cola `default`.

```ini
[program:psr-queue]
command=/usr/bin/php /var/www/psr/artisan queue:work database --queue=default --sleep=2 --timeout=70 --tries=5 --max-time=3600
user=www-data
numprocs=2
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
stopwaitsecs=120
redirect_stderr=true
stdout_logfile=/var/log/psr-queue.log
```

Usar `QUEUE_CONNECTION=database` (o el controlador durable ya operado). En database, `DB_QUEUE_RETRY_AFTER=90` mantiene la reserva por encima de los timeouts de consulta/finalización de 60/45 segundos; si se cambia el timeout, ajustar también reserva y Supervisor. Redis requiere la configuración equivalente y un almacenamiento persistente. `sync` es solo para pruebas: no es el modo recomendado para atender webhooks con rapidez.

```cron
* * * * * cd /var/www/psr && /usr/bin/php artisan schedule:run >> /var/log/psr-scheduler.log 2>&1
```

`payments:reconcile-pos` se programa cada minuto con exclusión de solapamiento. Reenvía hasta 100 intenciones pendientes por pasada y eventos de inbox sin procesar; vuelve a consultar operaciones aplicadas recientes para detectar reversiones. La base de datos permanece como fuente de verdad. El polling del navegador lee estados locales agrupados; no provoca una consulta al proveedor por cada tarjeta o cuenta.

Supervisar `queue:failed`, profundidad/antigüedad de cola, intención `unknown`, `cancel_requested`, motivos de conciliación, pagos acreditados sin venta y eventos sin procesar. No volcar cuerpos del proveedor ni tokens para diagnosticarlos. Al desplegar una versión aprobada, reiniciar workers con el procedimiento existente; no ejecutar ahora una cola local con credenciales reales.

## Activación posterior

1. Revisar cambios, credenciales, permisos por sucursal, backups, procesos de cola y migraciones pendientes ajenas al QR.
2. Instalar únicamente la migración aditiva en el entorno autorizado. Compilar assets con el procedimiento del proyecto. La nueva bandera tiene valor predeterminado `false` en código y `.env.example`.
3. Validar proveedor de prueba y aceptación financiera; la evidencia simulada no sustituye esta comprobación.
4. Habilitar `MERCADOPAGO_POS_ENABLED` en un entorno/punto de prueba controlado con usuarios autorizados. La bandera actual es global; para limitar un punto piloto usar el contexto/permiso operativo y el entorno dedicado, no asumir que existe una bandera por sucursal.
5. Verificar diariamente caja física contra componentes, venta contra intención y conciliaciones. Ampliar gradualmente mediante el proceso de publicación autorizado por el responsable.

## Detener creación y rollback

Para detener nuevos QR, poner `MERCADOPAGO_POS_ENABLED=false` y actualizar caché de configuración mediante el procedimiento habitual. Mantener token, secreto, vendedor, endpoints de webhook, workers y scheduler mientras existan pagos pendientes: la deshabilitación no debe impedir verificarlos.

No eliminar tablas, borrar eventos o ejecutar `migrate:rollback` con historial financiero. No volver a una versión que desconozca estas intenciones mientras puedan recibirse acreditaciones. El rollback seguro de primera respuesta es deshabilitar creación, conservar la versión capaz de conciliar y atender operaciones abiertas. Un rollback completo de código requiere antes reconciliar/cerrar todas las órdenes y un plan de conservación auditado de los datos. La migración tiene `down()` para entornos vacíos de desarrollo; no es una instrucción de borrado operativo.

Un pago acreditado sin venta se recupera desde **Caja → Pagos electrónicos → detalle → Finalizar venta**, con permisos y contexto válidos. Si el turno original cerró o el vendedor perdió facultades, resolver mediante el proceso autorizado de caja/revisión existente; no reasignar al turno nuevo ni volver a cobrar al cliente. Las reversiones remotas se siguen en este registro, sin una acción local que finja un reembolso efectuado.

## Cancelación pendiente tras recuperar la creación

Si la creación queda sin respuesta y el operador solicita cancelar, la conciliación debe recuperar la misma operación y retomar la cancelación pendiente. `PosPaymentSynchronizer::refresh` consulta primero el estado del proveedor; si no hay acreditación y la orden sigue creada, en acción requerida o procesando, reenvía la cancelación con el `cancel_key` persistido y vuelve a consultar su estado. La solicitud del operador y el job de recuperación usan el mismo recorrido.

La cuenta solo se libera tras verificar un estado terminal seguro del proveedor. Una respuesta incierta conserva el bloqueo y permite reintentar; no se fuerza la cancelación por tiempo transcurrido ni por ausencia de QR. Un pago acreditado conserva su estado y sigue el flujo de finalización de venta. Este ajuste no modifica por sí solo datos de producción: requiere desplegarlo y ejecutar la conciliación mediante la cola y el scheduler existentes.

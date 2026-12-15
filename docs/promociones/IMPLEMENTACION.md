# Promociones y segmentación dinámica

Implementación del 14 de diciembre de 2026. Acceso administrativo: `/panel/promociones`, desde **Comercial → Promociones y recomendaciones** o desde **Sitio y clientes**. Página pública: `/promociones`.

## Punto de partida y decisiones

En esta rama no había tablas, reglas ni un módulo operativo de campañas. Existían descuentos manuales en `PosDiscountService`, precios por presentación/tipo de cliente, clientes comerciales, publicación pública, verificación de correo y solicitudes colaborativas. Se agregó la capa de campañas sobre esas piezas: no se creó otro carrito, otro registro de ventas ni otra autorización de cobro.

- `CustomerIdentityResolver` separa identidad comercial promocional de cuenta de acceso. El correo normalizado se representa mediante HMAC con la clave de la aplicación; no se ofrece una búsqueda pública de clientes.
- El invitado verifica su correo con el servicio existente `WebsiteVerification`, propósito independiente, código de un uso, diez minutos, cinco intentos y enfriamiento. El registro de cuenta es opcional. La sesión promocional dura ocho horas y no altera el acceso privado de seguimiento.
- Un contacto normalizado resuelve a una identidad única. Si corresponde a varios clientes, la elegibilidad personal queda bloqueada para revisión; no se fusionan registros. Una cuenta posterior con el mismo contacto conserva la identidad y sus compras. Las vinculaciones promocionales no conceden acceso al historial privado del portal.
- `CustomerSegmentEvaluator` interpreta un esquema cerrado y tipado. Admite grupos Y/O anidados, comparaciones, listas, fechas, grupos, clientes, tipo de cuenta y conteos con períodos. No ejecuta expresiones ni SQL recibido del administrador. Se aplican límites técnicos de profundidad y tamaño, sin una cantidad prefijada de condiciones en el editor.
- `PromotionEligibilityService` comparte evaluación, cálculo y proyecciones. Utiliza centavos, cantidades escaladas y el reparto entero existente de descuentos. Los precios y costos se recuperan en el servidor; el catálogo no acepta importes enviados por el navegador.
- `PromotionRedemptionService` registra usos y hechos de compras completadas. La clave única promoción/venta evita duplicados; la confirmación reevalúa con bloqueo de campañas dentro de la transacción existente.

## Configuración y operación

1. Revisar los artículos en **Clasificar mercancía o servicios**. Todos empiezan excluidos. Solo se aceptan mercancía o servicios explícitamente no regulados, activos y vendibles, sin requisito de revisión documental. La revisión deja motivo, persona y fecha en auditoría. No se deduce elegibilidad a partir del nombre ni de la publicación anterior del catálogo.
2. Tras clasificar, se encola la actualización del historial. Durante la actualización, los beneficios personales fallan de forma cerrada. Un contador de generación impide declarar listo un índice que cambió mientras se reconstruía. El trabajo único reintenta si cambia la clasificación.
3. Crear una promoción: nombre interno, título/descripcion públicos, artículos, canales, descuentos, margen y condiciones. El editor utiliza MXN y porcentajes; la persistencia utiliza enteros. Se pueden guardar segmentos reutilizables y grupos de clientes comerciales sin exigirles una cuenta de autenticación.
4. Usar el simulador con un cliente autorizado o sin identidad. Muestra qué condiciones cumplen y cuáles fallan, ahorro y margen estimado; toma el precio de la presentación y el canal. No genera ventas, solicitudes ni inventario.
5. Guardar como borrador, publicar por fechas o pausar. Programada y vencida se derivan del reloj; la configuración permanece independiente del estado. La duplicación abre una copia sin persistir, en borrador. La versión evita sobreescrituras de otra sesión.
6. La prioridad resuelve el orden. Una promoción exclusiva impide acumulación; las acumulables calculan sobre el importe restante. La combinación con descuentos manuales requiere habilitación explícita. Los códigos se validan en backend y el canje manual requiere un código correcto.
7. Los límites globales y por identidad se verifican nuevamente al confirmar la venta. Un carrito, un borrador y una solicitud solo contienen estimaciones; no consumen usos ni cuentan como compras.

Las ventanas se capturan en hora de México y se almacenan en la zona de la aplicación. Se admiten días de la semana y horarios del mismo día; un horario nocturno que cruza medianoche se configura mediante campañas separadas.

## Exposición pública

La landing, catálogo y portal reutilizan la misma proyección de ofertas. La ubicación se configura como sección, banner, catálogo, cuenta o carrito. Los beneficios personales se anuncian como sujetos a verificación, sin confirmar una primera compra por ausencia de sesión. La sección del carrito consulta un estimado con debounce y descarta respuestas antiguas; el código es opcional. Los formularios y la pantalla pública están en español.

Las respuestas públicas contienen título, descripción y descuento estimado, nunca condiciones internas, costos, márgenes, contactos, historial ni explicaciones privadas. La publicación se elimina al pausar y la expiración se comprueba también sobre configuración cacheada. Los productos dejan de participar si pierden su elegibilidad; una oferta que incluya artículos excluidos deja de publicarse.

## Carritos, solicitudes y POS

- No se cambia la propiedad de carritos públicos, la separación por dispositivo del POS ni las ventas suspendidas.
- La solicitud conserva referencia e historial. Se guarda la identidad verificada del momento y una proyección promocional; se recalcula al cambiar productos o reenviar una revisión. El descuento definitivo se obtiene nuevamente al confirmar.
- El POS usa la proyección del servidor solo mientras coincide con la captura actual. Una edición invalida el importe promocional mostrado hasta el siguiente guardado; respuestas de una captura antigua no descuentan un carrito nuevo.
- La confirmación toma precios vigentes, clasificación, costos, reglas y usos dentro de la operación existente. Si el importe cambió, exige revisar antes de cobrar. Los usos se insertan en la misma transacción que la venta.
- Las campañas se aplican monetariamente a ventas **al contado**. Crédito, consignación y operaciones comerciales mixtas mantienen sus reglas existentes y muestran esta limitación. No se presentan esos movimientos como compras elegibles completadas por inferencia.
- Una promoción no autoriza pago, disponibilidad física, despacho, transporte ni entrega. Esas comprobaciones siguen en sus servicios actuales.

## Historia, cancelación y reembolsos

El índice se construye desde ventas operativas con estado `completed` y partidas explícitamente elegibles. Cuenta una compra si contiene importe elegible; las partidas reguladas no aportan al subtotal ni a los umbrales. Se distingue el origen en línea por la solicitud vinculada al borrador, y no por una afirmación del navegador. Las ventas históricas sin evidencia suficiente de cierre no se convierten en compras completadas.

Las versiones y los snapshots de cálculo son históricos. La cancelación total de una venta marca su uso como cancelado y la elimina del conteo de compras completadas. **No devuelve el uso** a una campaña limitada: un reembolso no reemite automáticamente un beneficio de un solo uso. Los ajustes y reembolsos parciales siguen el flujo financiero existente; no crean nuevos canjes ni recalculan retroactivamente el snapshot original. No hay reservas de canje: las consultas son estimaciones y el control definitivo ocurre al confirmar.

## Informes y auditoría

El panel muestra usos confirmados, descuentos/ahorro, margen estimado con costo registrado, participación de registrados e invitados verificados, primera compra/recurrencia, historial de canjes y versiones de configuración. Las evaluaciones públicas y simuladas registran únicamente campaña, canal, resultado y motivo genérico: sin contacto, identidad, código escrito ni historial personal. El diagnóstico de los últimos treinta días distingue condiciones fallidas y límites agotados de un canje confirmado; **no representa clientes únicos ni un embudo completo de adquisición**. Los conteos de participación describen usos, no tamaño total de segmentos.

## Persistencia y despliegue

Migraciones aditivas:

- `2027_01_05_000001_create_dynamic_promotions.php`: identidades, contactos normalizados, clasificación explícita, segmentos/grupos, campañas/versiones, compras elegibles, usos y control de actualización. Agrega metadatos promocionales a solicitudes y código al borrador POS.
- `2027_01_05_000002_create_promotion_evaluation_metrics.php`: diagnósticos agregables de elegibilidad. Está separada para respetar el estado de la migración base ya registrada localmente.

Se verificaron ambas estructuras en MySQL **local**, sin activar campañas reales ni reclasificar productos operativos. No se desplegó a producción. Antes de habilitar campañas en otro entorno: aplicar ambas migraciones, compilar Vite, mantener el worker de colas en funcionamiento y revisar las clasificaciones. El comando `php artisan promotions:reindex` permite reconstruir contactos e historial por lotes; no cambia importes ni estados de las ventas. Conservar respaldo y realizar las comprobaciones normales del despliegue. No se requiere modificar código para campañas nuevas.

La caché de campañas dura hasta treinta segundos y se invalida al guardar, también después del commit. Las fechas se vuelven a comprobar al leerla. Segmentos y límites se cargan en lotes; las estadísticas se consultan mediante índices por cliente/identidad, estado y fecha. La búsqueda del POS no llama al motor. No se cachean beneficios privados entre clientes.

## Pruebas y evidencias

Ver [VERIFICACION.md](VERIFICACION.md), [diagramas](DIAGRAMAS.md) y [archivos modificados](ARCHIVOS.md). Las pruebas usan SQLite aislado, perfiles sintéticos y Chrome; no son una certificación de contención de MySQL ni de Safari físico.

Pendiente de validación en infraestructura real: carga y contención con múltiples cajas, correo/worker y Safari de iPad/iPhone. Los descuentos de crédito/consignación, la atribución contable de reembolsos parciales y una estimación poblacional de todos los segmentos requieren integración adicional; no se declaran implementados por los indicadores actuales. Los costos desconocidos o en cero no acreditan margen y excluyen la línea del beneficio.

La mejora visual posterior del constructor y de los formularios se describe en [UI de segmentos y grupos](UI-SEGMENTOS.md).

## Cálculo sobre precio de venta — ajuste del 15 de diciembre

El descuento usa el precio de venta, no el costo de adquisición. Un margen mínimo de 0% desactiva la validación de rentabilidad y permite calcular beneficios sobre líneas elegibles aunque no tengan costo registrado. No se copia el precio de venta como costo ni se modifica el catálogo. Con un margen mínimo mayor a cero, el costo sigue siendo obligatorio.

La rentabilidad de un uso sin costo se marca como desconocida mediante `margin_known=false`, y queda fuera de la suma de márgenes del informe. Los descuentos y límites de uso se registran normalmente. La migración aditiva `2027_01_05_000003_track_unknown_promotion_margins.php` distingue estos casos de los usos históricos con costo conocido; se aplicó en local.

Permanecen las exclusiones de productos regulados, con revisión documental o sin clasificación explícita. El precio conocido no acredita elegibilidad. El simulador distingue falta de artículos elegibles, mínimo de compra no alcanzado y costo requerido por margen positivo.

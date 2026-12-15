# Refactor de evaluate con Eloquent

15 de diciembre de 2026.

`PromotionEligibilityService::evaluate()` conserva los argumentos públicos, incluyendo los argumentos nombrados `lock`, `manualDiscount` y `only`, y el formato de sus resultados. Se mantienen las reglas, los mensajes y su precedencia, la aritmética en centavos, el reparto del residuo, la prioridad, la acumulación/exclusividad, la evaluación del simulador y el tratamiento de costos desconocidos.

Se sustituyeron nombres como `c`, `p`, `i`, `shares`, `rest` y `remaining` por `configuration`, `product`, `lineIndex`, `promotionDiscountByLine`, `unallocatedCents` y `remainingAmountByLine`. La configuración se decodifica una vez por promoción.

Responsabilidades extraídas:

- `loadUsageCounts`: conteos globales y por cliente en consultas agrupadas.
- `initialRejectionReason`: canal, descuento manual, días, horario, código y tipo de cuenta.
- `evaluateAudience`: condiciones y segmentos, conservando el árbol de explicación.
- `allocateDiscount`: reparto por línea y residuo en centavos.
- `meetsMinimumMargin`: validación del importe neto contra costo y margen configurado.

## Persistencia

Nuevos modelos `Promotion`, `PromotionSegment` y `PromotionRedemption`, con relaciones promoción-usos. `active()` usa Eloquent y conserva la clave y duración de caché y `lockForUpdate()`. Los segmentos y usos también se consultan con Eloquent; no hay consultas nuevas dentro del bucle de promociones. Los agregados utilizan `COUNT(*)` sobre el constructor Eloquent.

Los campos JSON y las fechas de programación conservan su representación original para no romper los consumidores existentes ni la compatibilidad con objetos ya almacenados en caché. No hay migraciones ni cambios a datos operativos. Los otros métodos del servicio que quedan fuera de este refactor conservan sus consultas existentes.

## Verificación

- Pruebas nuevas persistentes en `DynamicPromotionsTest`: reparto de centavos con dos promociones acumulables; carga de segmentos con Eloquent y conservación de la estructura de explicación.
- Comparación temporal contra la implementación anterior: **120 escenarios con respuestas completas idénticas**. Combinaciones de descuentos fijos/porcentaje, topes, acumulación/exclusividad, identidad, códigos, margen, costo desconocido, condiciones, horarios y límites. La copia anterior se mantuvo fuera del repositorio, sin duplicar la implementación en los tests permanentes.
- Regresión: `DynamicPromotionsTest`, `PublicCatalogRequestTest`, `PosDraftTest`, `PosMixedCheckoutTest`, `PosTypePricesTest` y `CashierResolutionTest`: **113 pruebas, 1208 aserciones; 112 correctas y un fallo previo**.
- El fallo previo es `test_products_unknown_regulated_or_requiring_documents_are_excluded`: la implementación existente de `eligibleProducts()` no filtra por clasificación. Ese comportamiento no se modificó como parte del refactor.
- La prueba de consultas acotadas sigue pasando; no se introdujo N+1.
- Sintaxis PHP, Pint y `git diff --check`: correctos.

Las pruebas usan SQLite aislado. No certifican bloqueos o concurrencia física en MySQL; se conservaron los bloqueos y las transacciones existentes.

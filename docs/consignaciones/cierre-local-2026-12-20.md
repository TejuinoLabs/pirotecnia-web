# Cierre local del modelo híbrido

Continuación solicitada el 20-12-2026. Se leyó completo el requerimiento original, el maestro, la bitácora, la aceptación y los flujos web/API/Flutter existentes. H0–H6 ya tenían implementación; se completaron los pendientes automáticos de H7 y se corrigieron flujos incompletos detectados al verificarlos. Las pruebas físicas siguen separadas de la implementación.

## Correcciones

1. **Migraciones MySQL.** Se reprodujo el error 1055 en `2026_12_04_000005_consolidate_catalog_presentations.php`: el preflight agrupaba por SKU seleccionando todas las columnas. Ahora selecciona solo SKU. Se conserva `ONLY_FULL_GROUP_BY`, la detección de referencias duplicadas y el bloqueo antes de cambiar esquema/datos. No se agregó otra migración ni se reescribieron registros; las bases donde ya fue aplicada no la vuelven a ejecutar.
2. **Reapertura web.** El motivo exigido por el servidor estaba dentro de un formulario oculto cuando la cuenta estaba liquidada. El mismo campo se muestra fuera de esa condición para revisar, rechazar, revertir o reabrir con motivo. Se conservan autorización, identidad independiente y auditoría del servicio existente.
3. **Respuestas obsoletas.** El POS descarta detalles y errores tardíos al cambiar cliente o cuenta, y proyecciones anteriores al cambiar importe/acción. Los identificadores de generación invalidan respuestas sin cancelar ni repetir movimientos. Una operación pendiente conserva su cuenta y payload para reintentar.
4. **Indicadores administrativos.** Después de una operación confirmada se vuelve a consultar el listado/resumen. Una reapertura ya actualiza cuentas activas y estado; una respuesta perdida no anuncia cifras nuevas ni pierde su UUID.
5. **Flutter.** La pantalla ya permitía capturar el motivo en cuentas liquidadas. Se añadió una prueba de interacción que abre esa captura, envía motivo/UUID, recibe la cuenta abierta y conserva el flujo actual. No se duplicaron reglas financieras ni se cambió el contrato.

## Ensayo nativo de MySQL

Se agregaron suites optativas en `tests/Integration` que reutilizan las pruebas existentes. `DisposableMysqlDatabase` exige entorno testing, `PSR_RUN_MYSQL_TESTS=1`, conexión local y ausencia de URL remota; crea un esquema aleatorio, activa modo estricto y verifica InnoDB. Ejecuta `migrate` sobre un esquema vacío, nunca `migrate:fresh`. Solo elimina el esquema que creó. La limpieza de procesos hijos se restringe por PID del propietario.

La suite de dominio migra toda la cadena y revierte los datos de cada caso con transacciones. Las cuatro carreras utilizan procesos/conexiones distintos, sin heredar sockets abiertos; prueban reservas de devoluciones, sobrepagos de persona, idempotencia de entrega y liquidación frente a resurtido. Un fallo técnico SQL no se acepta como rechazo de negocio.

Comando reproducible desde el repositorio web, con el PHP del proyecto y MySQL local configurado:

```sh
PSR_RUN_MYSQL_TESTS=1 APP_ENV=testing APP_DEBUG=false php vendor/bin/phpunit tests/Integration
```

Estas suites están fuera de los directorios por defecto de PHPUnit y requieren autorización local explícita mediante la variable. No apuntan a la base habitual. No imprimir configuraciones/credenciales ni reutilizar esquemas del negocio. Deben disponer de permisos para crear y eliminar exclusivamente sus esquemas de prueba.

## Resultados ejecutados

| Verificación | Resultado |
|---|---|
| Regresión SQLite: Comercial, catálogo, POS scoped, mixto y borradores | **129 pruebas / 1357 aserciones**, aprobadas |
| MySQL 9.2.0, cadena completa, dominio y Passport | **20 / 198**, aprobadas |
| MySQL/InnoDB, carreras de procesos | **4 / 39**, aprobadas |
| MySQL estricto, guardia de referencias duplicadas | **1 / 4**, aprobada |
| JavaScript: estado, respuestas tardías, administración y regresión POS | **70**, aprobadas |
| Flutter: suite del POS, incluida reapertura y referencias visuales | **106**, aprobadas |
| Análisis Dart de pantalla/prueba | **2 archivos, sin incidencias** |
| Chrome con sesiones/CSRF reales | Entrega, cliente conservado, abono, validación por otra identidad, liquidación y reapertura con motivo; indicadores actualizados, cero excepciones JS |
| Vite y Pint | Aprobados; continúa aviso previo de bundle grande |
| Limpieza MySQL | **0 esquemas de prueba restantes** |

Los conteos MySQL repiten criterios funcionales de SQLite en otro motor; no representan funciones adicionales ni se suman como cobertura de negocio distinta. El caso obligatorio se ejecutó con servicios reales de caja e inventario: **15,000 entregados − 3,000 devueltos − 18,000 abonados = −6,000**; reembolso de 6,000 deja saldo cero y la conciliación explícita permite liquidar, sin duplicar stock, ventas ni caja.

Passport se comprobó con tokens reales emitidos por la librería instalada y claves de fixture privadas temporales: identidad autorizada 200, cuenta ajena 404 y token revocado 401. La lectura protegida no usa `actingAs` ni una verificación de firma omitida. Se conserva el esquema OAuth existente con clientes numéricos; no se migró autenticación ni se modificaron claves habituales. Las claves temporales se eliminan al terminar. Esta prueba no equivale a instalar una app en un teléfono.

El navegador usa una fixture nueva de `seed-hybrid-consignments.php`, un build temporal y `serve-user-access.php` en loopback 8804. Ejecutar `node tests/Browser/hybrid-consignments-completion.test.mjs <manifiesto-privado>` con ese servidor exclusivo. El manifiesto nunca se copia a la evidencia. Tamaños del POS: 1440×1000, 768×1024 y 390×1000; administración: 390×844, 768×1024 y 1366×768. La bitácora del rediseño móvil conserva además su matriz independiente de diez resoluciones.

## Archivos y evidencia

- Migración histórica indicada: consulta de preflight compatible.
- `resources/js/pos-consignments.js`: protección contra respuestas fuera de contexto y preservación de reintentos.
- `resources/js/consignment-admin.js`: recarga de indicadores tras éxito.
- `resources/views/panel/commercial/consignment-detail.blade.php`: motivo accesible en cuentas cerradas.
- Pruebas de Comercial, guardia de migración, suites MySQL, fixture MySQL, pruebas Node y runner conectado en `tests/`.
- Flutter: `test/features/pos/consignments_test.dart` y actualización del documento de consignaciones.

[Verificación estructurada](evidencia/cierre-local-2026-12-20/verificacion.json), [recorrido conectado](evidencia/cierre-local-2026-12-20/resultado.json), [móvil](evidencia/cierre-local-2026-12-20/reapertura-390.png), [tablet](evidencia/cierre-local-2026-12-20/reapertura-768.png), [escritorio](evidencia/cierre-local-2026-12-20/reapertura-1366.png).

## Conservación y límites

Se aplicaron AGENTS, CORE-DATA-001/002/003, LAR-DB-001, LAR-MIG-001 y las normas de estado asíncrono, pruebas y accesibilidad de TejuinoLabs; skills `laravel-expert` y `flutter-expert`. Se reutilizan los mismos servicios, libro, mercancía, autorización, componentes y API. No se agregaron dependencias ni modelos paralelos.

**Estado:** implementación funcional y verificación automática local completadas. Quedan la aceptación física de cámara/lector/impresora/lector de pantalla y rendimiento en dispositivos representativos. Antes de publicar procede ensayar una copia de datos representativa del destino; una cadena vacía y fixtures históricas sintéticas no acreditan toda la información de producción.

No se ejecutaron migraciones/semillas en la base habitual ni se publicaron cambios. Los cambios locales previos, incluido el rediseño móvil, se conservaron. La fase 6 de accesos/clientes permanece fuera de esta continuación. No se crearon commits ni se hizo merge.

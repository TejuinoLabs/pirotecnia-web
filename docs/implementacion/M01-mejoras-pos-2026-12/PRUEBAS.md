# Verificación — mejoras POS, 2026-12-10

La evidencia usa usuarios, productos y movimientos **sintéticos exclusivamente en bases de pruebas**; la aplicación no incorpora datos de muestra en producción. No se utilizaron clientes operativos ni recursos visuales ajenos. Los resultados se solapan: no deben sumarse los subconjuntos a la suite global.

## Resultados automatizados

| Comprobación | Resultado real |
| --- | --- |
| PHP: autorización, POS, comercial y sitio público | **188 pruebas / 2068 aserciones aprobadas** |
| PHP: suite completa del repositorio, pasada anterior al último caso añadido | **543 pruebas / 5603 aserciones; un fallo de eventos**, no se declara aprobada |
| Flutter: todo `test/features/pos` | **94 pruebas aprobadas**, incluidas cuatro nuevas y regresiones visuales existentes |
| Dart: `dart analyze lib/features/pos` | Sin incidencias |
| JavaScript: seis suites POS | **29 pruebas aprobadas** |
| Chrome contra Laravel real/SQLite aislado | Recorrido POS y solicitud pública aprobados; escritorio, iPad vertical/horizontal y teléfono sin desbordamiento horizontal |
| Build | Aprobado con dependencias instaladas, Vite5.4.21 |
| Pint |32 archivos comprobados/formateados; comprobación final de las dos últimas ediciones aprobada |
| Sintaxis JS y `git diff --check` | Aprobados |
| MySQL local | Tres migraciones encontradas **ya aplicadas**; columnas, nulabilidad y diagnóstico de solo lectura verificados |

### Comandos reproducibles

```sh
php85 -d memory_limit=768M vendor/bin/phpunit tests/Feature/Authorization tests/Feature/Commercial tests/Feature/Website
php85 -d memory_limit=768M vendor/bin/phpunit
node --test tests/Browser/pos-{layout,catalog-capture,viewport,discounts,draft,startup}.test.mjs
npm run build
```

En el repositorio Flutter:

```sh
dart analyze lib/features/pos
flutter test test/features/pos --reporter expanded
```

[Salida PHP aprobada](evidencia/phpunit-seleccionada.txt), [salida Flutter](evidencia/flutter.txt), [salida Node](evidencia/node.txt), [build](evidencia/build.txt), [consolidado](evidencia/verificacion-final.json). Se corrigieron fallos detectados durante la implementación; estos archivos contienen las pasadas finales exitosas correspondientes, no se confunden con los intentos previos.

## Cobertura funcional

- Consignación completamente pendiente y parcialmente valorada: precio/subtotal nulos reales, importe conocido, identificación obligatoria y rechazo de contado/crédito/mixto.
- Valoración posterior: cantidades originales, permiso comercial, motivo, revisión, reintento idempotente, precio global intacto y sin nuevas salidas o pagos.
- Abono de temporada previo a completar precios: conserva dinero registrado, actualiza liquidación conocida y señala provisionalidad; cierre no permitido con valoración pendiente.
- Comprobante original inmutable y `valuation_summary` actual diferenciado.
- Dos dispositivos de una misma cuenta y otras cuentas en un mismo dispositivo: acceso aislado, descarte/suspensión y ausencia de ventas por preparar un borrador.
- Legado: no se recupera automáticamente en el nuevo dispositivo; reclamación explícita reintentable. Una confirmación pendiente anterior conserva su cuerpo, UUID y una sola venta al reintentar.
- Clientes: nombre, teléfono normalizado, correo e identificador; autocompletado del esquema real y rechazo de un nuevo teléfono equivalente. Negociación conservada al cambiar tipo.
- Cero autorizado y desconocido distinguidos, precios manuales por operación y regresiones de presentaciones/equivalencias/stock preexistentes.
- API pública: opt-in, proyección explícita, precios públicos, privacidad, consentimiento, duplicados por UUID, notificaciones durables y ausencia de nuevas ventas/deuda/inventario/clientes al recibir solicitud.
- Revisión: toma y reasignación, conflicto entre empleados, confirmación con permiso independiente y preparación única de borrador suspendido.
- Entrega: radio, mínimo/rangos/cobertura, carretera sin distancia inventada, revisión manual, snapshot de tarifa anterior, origen ausente en respuesta pública y confirmaciones independientes de transporte/mercancía/destino.
- Autorización en HTTP y dominio; regresiones amplias de catálogo, comercial, recibos, validación y sitio público.

## Recorrido de navegador de extremo a extremo

Preparación: `php85 tests/Browser/seed-pos-improvements.php`; si ya existe, retirar únicamente `/private/tmp/psr-pos-improvements.sqlite`, que es desechable. Router: `php85 -S 127.0.0.1:8797 -t public tests/Browser/serve-pos-improvements.php`. Runner: `node tests/Browser/pos-improvements-e2e.mjs`.

El router solo escucha/acepta loopback y fuerza SQLite de pruebas; autentica un administrador sintético **únicamente en ese fixture**. Usa sesiones y tokens CSRF reales para los POST. Nunca debe desplegarse como router de producción. El runner no intercepta guardados ni simula respuestas comerciales: realiza peticiones reales a Laravel. No certifica login o Passport con credenciales empresariales; esos permisos se verifican en PHPUnit.

Secuencia aprobada: agregar un producto con precio y otro pendiente; guardar; recargar; mostrar modal y recuperar; cambiar el precio a8.00; suspender; abrir otra venta y restaurar; confirmar consignación; asignar12.50 al pendiente; comprobar que la valoración cambia a20.50 sin otro movimiento; iniciar una venta nueva; consultar catálogo público; enviar solicitud y comprobar referencia y ausencia de movimientos adicionales.

El resultado final conserva **cuatro movimientos sintéticos** (dos saldos iniciales y dos transferencias), **un checkout**, **cero ventas de caja** y **una solicitud pública**. Son contadores de esa base desechable, no cifras de negocio.

[Resultados medidos](evidencia/resultados.json), [recuperación](evidencia/escritorio-recuperacion.png), [solicitud recibida](evidencia/telefono-solicitud-recibida.png).

| Dispositivo emulado | POS accesible | Catálogo público |
| --- | --- | --- |
| Escritorio1280×800 | [Captura](evidencia/escritorio-pos-accesible.png) | [Captura](evidencia/escritorio-catalogo.png) |
| iPad vertical768×1024 | [Captura](evidencia/ipad-vertical-pos-accesible.png) | [Captura](evidencia/ipad-vertical-catalogo.png) |
| iPad horizontal1024×768 | [Captura](evidencia/ipad-horizontal-pos-accesible.png) | [Captura](evidencia/ipad-horizontal-catalogo.png) |
| Teléfono390×844 | [Captura](evidencia/telefono-pos-accesible.png) | [Captura](evidencia/telefono-catalogo.png) |

Se inspeccionaron las capturas: controles alineados, contraste alto, acciones táctiles, ausencia de desbordamiento y confirmación visible. Se corrigieron el salto de altura por imágenes no autorizadas y la etiqueta del contador de solicitudes que se partía en teléfono. No se declara accesibilidad integral solo por capturas: Safari/iPad físico, VoiceOver/TalkBack y pruebas humanas quedan pendientes.

## Fallo de la suite global fuera del POS

La suite completa termina con un fallo en `Tests\Feature\Events\EventCancellationTest::test_cancel_preserves_contract_releases_reservations_and_records_reason`, [línea73](../../../tests/Feature/Events/EventCancellationTest.php): el HTML de `events.index` no contiene el texto esperado `Cancelado`. Se reprodujo también ejecutando solo ese método (**1 prueba /21 aserciones; fallo**). Los controladores/vistas de eventos no se modificaron en este incremento. Se registra el resultado sin ocultarlo ni cambiar reglas de eventos para hacer pasar la suite.

La validación de cancelación y sus registros anteriores a esa aserción no se presenta como validación de toda la pantalla. El fallo requiere investigación independiente del listado de eventos. Las188 pruebas aprobadas son una selección concreta, no una afirmación de que las543 globales pasaron.

## Esquema local y límites

La comprobación confirmó MySQL en entorno local/loopback y las tres migraciones ya registradas; **no se aplicaron de nuevo**. Se verificaron `device_id`, clave activa, correo de borrador, clave telefónica, revisión/estado de valoración, metadatos de presentación y precios/importe nullable. Se obtuvo un respaldo privado de las tablas consultadas después de encontrar ese esquema aplicado; no se publica su contenido. El diagnóstico detectó un borrador editable heredado sin dispositivo, que se dejó intacto, sin duplicados telefónicos ni entregas pendientes de valorar.

No hubo migraciones productivas ni carga de fixtures en la base operativa. SQLite no acredita bloqueos MySQL entre procesos; el examen del esquema local no sustituye una prueba de concurrencia real. Las nuevas restricciones y fuentes de verdad se verifican con los límites expresados en [IMPLEMENTACION](IMPLEMENTACION.md).

Avisos: consulta cada5 segundos sobre `notifications` y bandeja persistida; no WebSocket ni entrega instantánea certificada. Carretera requiere revisión manual. No se inventó cobro/contabilidad de fletes. Esos límites y la aceptación empresarial/productiva permanecen explícitos en el maestro; POS-32 está PARCIAL.

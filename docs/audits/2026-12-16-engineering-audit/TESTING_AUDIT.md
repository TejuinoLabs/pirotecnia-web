# Testing

## Evidencia ejecutada

| Check | Resultado |
|---|---|
| PHP lint | 727 archivos, 0 errores de sintaxis |
| Node --check | 64 módulos de resources/js, 0 errores |
| PHPUnit global con BD/storage aislados | 821 pruebas, 9,911 aserciones, 0 errores, 8 fallos; 98.856 s JUnit, memoria reportada 247.50 MB |
| Reejecución del contrato PDF con plantilla estática | 1 prueba, 4 aserciones, correcta |
| Node tests puros | 16 pruebas, 16 correctas |
| Pint --test | exit 1; diferencias en 107 archivos; no aplicadas |
| Vite | correcto; aviso de chunk >500 kB |

La suite no quedó verde. Tras explicar y reejecutar el caso de plantilla, **siete fallos siguen abiertos**. No se suman asserts de reejecuciones para inflar una cifra global de éxito.

## Fallos identificados

| Caso | Ubicación actual | Diagnóstico |
|---|---|---|
| PosCameraScannerTest::test_scanner_cart_lookup_requires_explicit_non_pyrotechnic_classification_and_no_document_review | tests/Feature/Authorization/PosCameraScannerTest.php:47 | EA-006 y fixture contradictorio EA-016. |
| ProductIdentificationTest::test_read_only_identity_is_independent_of_sales_prices_and_stock | tests/Feature/Authorization/ProductIdentificationTest.php:45 | Flag requires_review fijo; EA-006. |
| ProductIdentificationTest::test_unknown_ambiguous_and_inactive_identifiers_do_not_create_or_modify_records | mismo archivo:58 | Flag cart_eligible no aplica política; EA-006. |
| ProductIdentificationTest::test_non_pyrotechnic_classification_is_explicit_permission_protected_and_never_changes_identifiers | mismo archivo:79 | Política declarada frente a return true; revisar además transición del fixture. |
| DynamicPromotionsTest::test_products_unknown_regulated_or_requiring_documents_are_excluded | tests/Feature/DynamicPromotionsTest.php:145 | Espera descuento 0, obtiene 100; EA-001. |
| DynamicPromotionsTest::test_promotion_workspace_renders_only_the_requested_task | mismo archivo:467 | Espera selector de productos ausente; EA-002. No prueba por sí sola todo el motor. |
| ProductAdminCatalogTest::test_bulk_publication_is_independent_from_product_activation_and_is_idempotent | tests/Feature/Products/ProductAdminCatalogTest.php:289 | non_regulated_offering pasa a true; EA-015. |
| WebsitePlatformTest::test_contract_reuses_existing_pdf_and_explicit_event_revocation_blocks_it | tests/Feature/Website/WebsitePlatformTest.php:213 | Primera ejecución falla porque el storage temporal carece de plantilla. Pasó con copia de la plantilla estática. No se clasifica como defecto de producción. |

## Calidad y cobertura observada

Hay tests de autorización/revocación, idempotencia y conflictos de revisión, privacidad, dinero/snapshots, reservas y retornos. Algunas pruebas concurrentes usan procesos reales con SQLite desechable; son más útiles que mocks para ese motor, pero no demuestran semántica de bloqueo MySQL. Los tests del login sustituyen emisión Passport en ciertas rutas; no acreditan claves/servicio remoto.

Las pruebas JS ejecutadas (`public-request-workspace-unit.test.mjs`, `pos-scanner-cart.test.mjs`) simulan red y consumidores y comprueban errores, respuestas obsoletas y control de carrito; no son E2E visuales. No se ejecutaron scripts Browser que requieren servidor/fixtures completos ni se abrieron sesiones sobre la base de trabajo.

No se calculó cobertura por líneas; no se usa un porcentaje para declarar calidad. Faltan pruebas específicas de EA-002, EA-004, EA-007, EA-018 y EA-019 y compatibilidad de campos monetarios v2. Los tests propuestos están en cada hallazgo; no se añadieron ni editaron pruebas durante esta auditoría.

## Reproducibilidad y límites

PHP 8.5 explícito, DB_CONNECTION=sqlite y DB_DATABASE=:memory:, correo/cache/sesión en memoria y storage bajo /private/tmp. Los tests que crean archivos de SQLite usan directorios temporales propios. Se generaron claves Passport de prueba en el storage temporal para evitar leer/copiar claves de trabajo. Solo se copió la plantilla PDF estática requerida por un test.

La primera ejecución global agotó 128 MB; con 768 MB llegó al final. El primer intento aislado con más memoria tampoco tenía claves Passport y produjo 566 errores de entorno; se repitió con claves sintéticas. Estos intentos quedan documentados, no se suman como 566 defectos de aplicación ni se ocultan como si hubieran pasado.

Próximo control de release: suite íntegra verde con fixtures autosuficientes, checks de formato del alcance, pruebas en MySQL/MariaDB desechable, backend de colas desechable y recorrido accesible de los flujos críticos. No se desactivaron casos ni se ocultaron advertencias.

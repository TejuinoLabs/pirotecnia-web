# Importar catálogo PDF de paquetes

## Acceso y uso

**Configuración → Paquetes → Importar catálogo PDF** (`/settings/packages/import-catalog`).

1. Seleccionar el PDF y pulsar **Leer catálogo**. Se extraen automáticamente servicios, precios, variantes, descripciones, duraciones, condiciones y enlaces.
2. Los nombres nuevos quedan listos para agregarse. Un nombre repetido pide **Actualizar un paquete existente** o **Agregar con otro nombre**. También puede omitirse una fila. Si hay varias coincidencias, seleccionar cuál actualizar.
3. Pulsar **Importar**. Se aplica el lote completo o se conserva todo pendiente si alguna decisión resulta inválida. Los reintentos recuperan el mismo resultado.
4. Al terminar aparece **¿Deseas agregarlos a la landing page?**. Elegir **Sí** y confirmar los derechos publica las fichas; elegir **No** conserva los paquetes internos y la presentación pública anterior.
5. Los vínculos **Abrir paquete** llevan al editor existente para cambiar fotografía, textos, referencias o configuración interna.

La prueba con el documento aportado identificó 14 servicios y ocho modalidades distribuidas entre dos paquetes configurables. Se preservan los precios originales del archivo, sin calcular IVA ni registrar anticipos. Las condiciones se conservan como texto comercial.

## Coincidencias e historia

Los nombres se comparan sin diferencias por acentos, mayúsculas, espacios, puntuación ni prefijo «Paquete». Se revisan nombres internos, públicos y borradores.

**Actualizar** crea una versión y conserva los requerimientos internos existentes, referencias, contratos e importes pactados. Las opciones con el mismo nombre mantienen sus claves; se actualizan sus datos comerciales y se agregan las nuevas. No se borran opciones internas que no aparecen en el documento.

**Agregar con otro nombre** crea otro paquete. El nuevo nombre tampoco puede coincidir con otro registro ni con otro renglón del lote.

Un borrador abierto no se sobrescribe. Los paquetes inactivos o archivados requieren resolución en el editor o un nombre nuevo. Si hay contratos antiguos sin versión, se exige aceptar conservar la información disponible como observación previa al versionado; no se presenta como documento histórico original.

Si el paquete ya estaba publicado, importar no cambia inmediatamente su landing. `package_projection` conserva la versión pública de duración, tipo y opciones; nombres, precios y textos públicos permanecen en su ficha. El organizador estima con esa misma versión pública. La nueva presentación se adopta únicamente al confirmar publicación.

## Multimedia y alcance de lectura

- El archivo se guarda en almacenamiento privado por UUID; su portada y recuperación requieren el mismo usuario y permiso de importación.
- Se reutiliza la imagen embebida del documento como identidad compartida cuando falta una imagen pública. No se presenta como fotografía individual del servicio ni se genera una imagen ficticia.
- Los medios nuevos quedan privados hasta aceptar la publicación. Se reutilizan perfiles y almacenamiento multimedia existentes.
- Google Photos y páginas de Facebook se conservan como enlaces externos. No se visitan ni descargan esos proveedores durante la lectura; sus páginas no se incrustan como reproductores. YouTube, Vimeo y archivos de proveedores ya autorizados mantienen su funcionamiento.
- Un enlace de Facebook dividido en líneas se recompone con los caracteres del PDF y aparece una advertencia para revisión.
- Los videos importados con nombre se conservan al editar la ficha con el formulario anterior. En Multimedia, «Mostrar al publicar esta ficha» permite decidir la visibilidad posterior de cada recurso; los enlaces con nombre se retiran expresamente. Los servicios con varios videos muestran sus enlaces adicionales en el detalle público.
- Si el nombre del archivo identifica bodas o XV años, se proponen los tipos equivalentes que ya existan. Se muestran en revisión y se asocian al aceptar publicación; no se crean tipos globales ni se cambian filtros públicos antes de esa decisión.

El lector es determinista, sin servicios de IA, OCR o red. Admite el formato de encabezados «PAQUETE …» / «MÁQUINA LANZA …» y precios «Costo … $…», hasta 5 MB, 30 páginas y 50 servicios. Un PDF escaneado, cifrado, incompleto o de formato no reconocido produce un error y no crea paquetes parciales. Su contenido se trata como datos, no como instrucciones.

## Implementación

- `PackageCatalogPdf` y `CatalogPdfImage`: extracción acotada de texto y arte embebido, sin ejecutar ni renderizar instrucciones PDF.
- `PackageCatalogReader` y `bin/read-package-catalog.php`: proceso PHP CLI aislado, máximo 256 MB y 18 segundos. Usa `PhpExecutableFinder`, compatible con la separación FPM/CLI de Herd.
- `PackageCatalogImport`: propiedad del recurso, decisiones, coincidencias, transacciones, versiones, medios privados y publicación posterior.
- `PackageCatalogImportController`, Blade y `package-catalog-import.js`: carga, revisión, recuperación y pregunta posterior.
- `PackageEditions` reutiliza su publicación de versiones para el catálogo interno con sincronización pública diferida. Su API habitual conserva el comportamiento anterior.
- `PackagePublicContent` y `CommercialEstimate` resuelven la presentación pública conservada hasta aprobar su sustitución.

No se agregaron dependencias ni otro sistema de inventario. Los requerimientos importados son genéricos: no se inventan SKU, equivalencias, reservas o movimientos. Las operaciones se auditan con usuario, importación y resultado; no se registran archivos completos ni secretos en logs.

## Rutas

Disponibles con autenticación bajo `/api` y `/inventory/operations`:

| Método y ruta relativa | Operación |
|---|---|
| `POST packages/catalog-imports` | Cargar `document` y `request_id` UUID. Repetir el mismo ID/archivo recupera la carga; un ID nuevo inicia una importación intencional nueva. |
| `GET packages/catalog-imports/{id}` | Recuperar extracción, coincidencias y estado. |
| `GET packages/catalog-imports/{id}/cover` | Arte extraído, privado y sin caché pública. |
| `POST packages/catalog-imports/{id}/confirm` | Aplicar `revision` y decisiones por `index`: `create`, `rename`, `update` o `skip`. Actualizar exige ID y huella de la coincidencia revisada. |
| `POST packages/catalog-imports/{id}/landing` | Decisión posterior: `revision`, `publish` y derechos al aceptar. |

La carga/importación exige `packages.manage`. Publicar exige además `website.packages.manage` y `website.publish`. La autorización se comprueba en servidor y cada recurso pertenece a su creador.

El lote se serializa con las transacciones existentes, verifica de nuevo las coincidencias y se confirma de forma atómica. El mismo recurso y payload recuperan el resultado; otro payload tras confirmar responde conflicto. Una publicación obsoleta no reemplaza cambios posteriores del editor.

## Esquema y entorno

`2027_01_24_000001_create_package_catalog_imports.php` crea `package_catalog_imports` y agrega `website_commercial_profiles.package_projection` nullable. No realiza backfill ni modifica registros existentes.

Se ensayó en SQLite y MySQL desechable y se aplicó exclusivamente en Herd local. Se guardó un respaldo privado y se compararon las columnas originales de 20 tablas: registros idénticos antes y después. La evidencia privada queda en `/private/tmp/psr-catalog-import-local-migration-evidence.json`; referencia el respaldo protegido y no se incorpora al repositorio.

El catálogo aportado se importó para pruebas únicamente en bases temporales. No se importaron ni publicaron sus servicios en la base real: el usuario realiza la carga y decide las coincidencias y publicación desde la pantalla.

En servidores donde FPM no encuentre PHP CLI, puede configurarse `PACKAGE_CATALOG_PHP_BINARY` con el ejecutable PHP compatible con el proyecto. No usar el binario `php-fpm`. No se requiere un worker ni un proveedor externo.

Una futura entrega requiere respaldo, evaluación de locks/volumen y autorización independiente. No ejecutar `migrate:fresh` ni revertir la migración después de utilizar importaciones o proyecciones públicas sin preservar esos datos; preferir corrección hacia delante. No se desplegó a producción.

## Verificación

- 344 pruebas Laravel / 3,406 aserciones aprobadas: paquetes, inventario, eventos, organizador y contenido de productos.
- 13 pruebas dirigidas / 90 aserciones, incluyendo el documento aportado completo en SQLite temporal.
- MySQL desechable: una prueba / nueve aserciones; dos importaciones simultáneas producen un solo paquete y un conflicto controlado.
- Cinco pruebas JavaScript del editor multimedia aprobadas.
- Vite compilado. Persiste la advertencia de tamaño del chunk principal.
- Chrome con el PDF aportado: 14 detectados, 13 agregados, un actualizado y otro renombrado sin sobrescribir su registro anterior. Landing anterior conservada hasta aceptar; publicación de 14 servicios después de confirmar; inventario idéntico.
- Revisión en 390×844, 820×1180 y 1440×1000 sin desbordamiento horizontal; recargar recupera el resultado.

Estas suites se solapan y no se suman. Evidencias: `evidencia/web.json`, `revision-{telefono,ipad,escritorio}.png` y `pregunta-landing.png`.

Comandos:

```sh
php -d memory_limit=1G vendor/bin/phpunit --no-progress tests/Feature/Packages tests/Feature/Inventory tests/Feature/Events tests/Feature/Website/CommercialOrganizerTest.php tests/Feature/Website/OrganizerFlowTest.php tests/Feature/Website/PackageShowcaseTest.php tests/Feature/Products/ProductContentTest.php
PSR_CATALOG_SAMPLE_PDF='/ruta/al/catalogo.pdf' php vendor/bin/phpunit tests/Feature/Packages/PackageCatalogImportTest.php
PSR_RUN_MYSQL_TESTS=1 php vendor/bin/phpunit tests/Integration/PackageCatalogImportMysqlTest.php
node --test tests/Browser/product-content-editor.test.mjs
npm run build
```

Para la prueba visual: compilar/copiar assets a un directorio temporal y ejecutar `PSR_EVENT_BUILD_PATH=/private/tmp/<build> php tests/Browser/create-package-catalog-fixture.php`; iniciar el servidor loopback con el manifiesto devuelto y `tests/Browser/serve-event-operations.php`; ejecutar `node tests/Browser/package-catalog-import-e2e.mjs '/ruta/al/catalogo.pdf'`. El script exige que la base sea temporal antes de cargar el documento. Detener el servidor después.

Se aplicaron estándares TejuinoLabs de datos/concurrencia, seguridad, Laravel, UI/pruebas y migraciones, y las guías Laravel/PDF. El diagnóstico previo está en [DIAGNOSTICO.md](DIAGNOSTICO.md).

## Corrección del botón sin respuesta visible (2026-12-31)

Los bloqueos de revisión retornaban antes del POST y los errores HTTP se escribían únicamente en `data-catalog-status`, situado al principio de una lista larga. Al pulsar «Importar 14 servicios» desde el final, el aviso quedaba fuera de la vista. Durante el envío el texto del botón tampoco indicaba que estaba importando. Esto reproducía la ausencia de respuesta visible; no se pudo identificar un código HTTP concreto de la sesión de la captura, porque su navegador no estuvo accesible y la consulta de solo lectura de Herd no encontró importaciones locales.

El aviso ahora aparece junto al botón. Una decisión incompleta, nombre inválido, coincidencia obsoleta o falta de confirmación de contratos señala el renglón y coloca el foco en su control. Los errores HTTP quedan visibles sin borrar decisiones; durante el POST el botón cambia a «Importando servicios…» y se deshabilita. Una respuesta incierta conserva exactamente el envío para «Recuperar misma importación», sin iniciar otro lote. El avance de otro UUID no se reutiliza accidentalmente al abrir una importación distinta. Seleccionar de nuevo el marcador vacío de un paquete ya no genera una excepción JavaScript.

Regresión automática: 14 servicios existentes, cada uno con dos contratos sintéticos. Se prueban una decisión pendiente al principio de la lista, un acuse faltante, un 409 controlado y una interrupción de red; después se recupera el mismo envío, se actualizan los 14 servicios y aparece la pregunta de landing sin publicar. Se mantienen inventario y 28 precios acordados; los 28 contratos conservan observación histórica. Evidencia en `evidencia/feedback/`.

Se aplicaron WF-04-001/002/003 y las reglas de interacción accesible. No se cambiaron las reglas de importación, permisos, contratos ni publicación. No se ejecutó la confirmación sobre registros de negocio ni se desplegó a producción.

Verificación de esta corrección: 13 pruebas PHP / 90 aserciones (incluido el PDF aportado), 11 pruebas JavaScript (6 nuevas de decisiones), regresión Chrome y comprobación de 28 observaciones/precios históricos aprobadas. Vite compilado y `git diff --check` correcto. La captura de error móvil verifica que el aviso queda junto al botón.

## Actualización de nombres históricamente duplicados (2026-12-31)

La revisión local de solo lectura identificó dos registros «Paquete Extravagante» con la misma clave normalizada. Al elegir explícitamente uno para actualizar, la validación volvía a recorrer todas las coincidencias y lo rechazaba con «El nuevo nombre coincide con otro paquete», aunque el nombre no estuviera cambiando. El aviso visible del botón permitió identificar este bloqueo de servidor; no era un fallo de extracción del PDF.

Ahora una actualización con el mismo nombre normalizado del destino permite conservar los duplicados históricos. Solo se actualiza el ID seleccionado, con las mismas comprobaciones de huella, borradores pendientes, acuse de contratos, versión y transacción. No fusiona ni elimina paquetes. Si la actualización cambia el nombre normalizado, sigue rechazando nombres que pertenecen a otro paquete. Crear o agregar con otro nombre tampoco permite colisiones nuevas.

Se añaden regresiones para dos paquetes con el mismo nombre y contratos independientes: el elegido recibe la nueva versión, el otro conserva su precio y estado, los contratos conservan nombres e importes y el reintento no duplica el lote. Otro caso comprueba que renombrar hacia un paquete distinto falla sin escrituras. El fixture de navegador incluye un segundo «Paquete Extravagante» y exige elegir un destino antes de importar los 14 servicios del PDF aportado. Las verificaciones usan bases desechables; no se confirma automáticamente la importación de negocio ni se publica en la landing.

Verificación: 15 pruebas PHP / 107 aserciones, incluido el catálogo PDF proporcionado, y recorrido Chrome con 14 actualizaciones, destino duplicado explícito, recuperación del mismo envío y pregunta de publicación sin ejecutarla. Pint y `git diff --check` correctos. El cambio de ejecución es únicamente de servidor; no requiere recompilar JavaScript ni migrar datos.

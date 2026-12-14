# Integración del escáner con el carrito para decoración y accesorios

El identificador mantiene su independencia: `CameraManager`, ROI, decodificador, validador y sesión no importan servicios de venta ni modifican el carrito. El POS consume el resultado mediante `PosScannerCart`, fuera del módulo. La entrada de Inventario continúa como identificación y revisión física sin incorporaciones comerciales.

## Activación por producto

En **Productos → Editar → Configuración avanzada**, un administrador con `inventory.capture.regulated` puede marcar **Decoración o accesorio sin composición pirotécnica** (`products.is_non_pyrotechnic`). La clasificación se aplica al catálogo raíz y sus presentaciones. No se infiere de nombres, SKU, grupo `toy`, familias ni de la ausencia de revisión documental.

La clasificación comienza desactivada para todos los registros existentes. No se ejecutó ninguna reclasificación masiva. Las modificaciones utilizan el servicio de catálogo y su auditoría existente. Cambiar esta clasificación requiere permiso en servidor, aunque se manipule la petición.

La incorporación desde el escáner requiere:

1. Clasificación explícita del producto raíz sin composición pirotécnica.
2. Ni la referencia física ni el producto raíz requieren revisión documental.
3. Producto y presentación activos, identificador único y configuración comercial válida.
4. Permisos de venta/precios y punto autorizado conforme al POS existente.

Los productos no elegibles mantienen la identificación/revisión. La interfaz explica dónde revisar su configuración. Este flujo no altera los requisitos documentales para facilitar una venta.

## Flujo y archivos

```mermaid
sequenceDiagram
    participant Camera as Módulo de identificación
    participant Adapter as pos-scanner.js
    participant Consumer as PosScannerCart
    participant API as Resolvedor autorizado del POS
    participant Cart as POS existente
    Camera->>Adapter: Identificación estable e identidad exacta
    alt Inventario o artículo no elegible
        Adapter->>Camera: Mantener revisión física
    else POS y decoración/accesorio habilitado
        Adapter->>Consumer: Procesar ID de lectura una vez
        Consumer->>API: Consulta con identification_cart=1
        API->>API: Comprobar clasificación, permisos y presentación
        API-->>Consumer: Oferta exacta y precios actuales o bloqueo
        Consumer->>Consumer: Verificar sesión, punto y tipo de cliente
        Consumer->>Cart: add(product, 1)
        opt Precio o existencias requieren intervención
            Cart-->>Adapter: Diálogo existente
            Adapter-->>Consumer: Resultado confirmado o cancelado
        end
        Consumer->>Consumer: Registrar incremento exitoso antes de guardar
        opt Guardar carrito habilitado
            Consumer->>Cart: flushDraft()
        end
        Consumer-->>Adapter: Resultado
        Adapter->>Camera: Liberar identificación, sin afirmar revisión física
    end
```

- `resources/js/pos-scanner-cart.js`: serialización, identidad exacta, contexto estable, cancelación y registro local de incrementos ya aplicados.
- `resources/js/pos-scanner.js`: adaptador Alpine, consulta restaurada de `resolveScannerCode`, consumidor opcional, integración con `add`, precio pendiente y guardado existente.
- `resources/js/cashier-pos.js`: activa el consumidor únicamente para la pantalla POS.
- `resources/js/product-identification/ScanSession.js`: conserva el formato detectado y permite reconocer el resultado como `identified`, sin declarar falsamente una revisión física. No realiza transacciones.
- `ScannerCartEligibility.php`: clasificación autorizada del catálogo raíz y controles de revisión de la referencia física.
- `ProductIdentificationController.php`: expone `cart_eligible` como información; la respuesta no incluye precios ni modifica datos.
- `PosBarcodeResolver.php`: vuelve a comprobar elegibilidad en servidor cuando el consumidor solicita `identification_cart=1`. No confía en la marca recibida desde JavaScript.
- `ProductCatalogService.php`, `ProductAuthoringService.php`, formulario avanzado y valores iniciales de autoría: edición autorizada de la clasificación.
- Migración `2027_01_01_000001_add_non_pyrotechnic_classification_to_products.php`: columna booleana con valor inicial `false`.

El consumidor se almacena en un `WeakMap`, fuera de la reactividad de Alpine. Esto evita que los proxies cambien la identidad de sus tokens de exclusión y cancelen operaciones válidas. El mismo ID de lectura no incrementa dos veces. Una consulta tardía tras cerrar/cambiar contexto no incorpora productos. Si falla guardar un carrito ya incrementado, se muestra una advertencia y no se repite la incorporación. Una presentación de 25 piezas agrega **un paquete**, sin convertirlo a 25 unidades individuales.

El sonido de incorporación del POS se emite únicamente después de un resultado `added`; una identificación o consulta fallida no lo reproduce. Los artículos que requieren precio o revisión de existencias siguen el diálogo existente: no se inventan precios ni se ajustan existencias desde este módulo.

## Verificación y despliegue

- **41 pruebas Laravel, 355 aserciones**, incluyendo clasificación autorizada, bloqueo de no clasificados/documentales, resolvedor existente y autoría de productos.
- **26 pruebas JavaScript** de identificación y consumidor: duplicados, consulta lenta, cierre/cambio de contexto, identidad distinta, revisión de precio, cancelación y fallo del guardado opcional.
- **Chrome con cámara sintética:** pruebas anteriores en cinco tamaños, decodificación real con WASM y consumidor POS para decoración sintética; incremento exacto, carrito previo conservado, código sostenido sin duplicados y rearme intencional.
- `npm run build` aprobado. Se mantiene el aviso conocido del bundle principal mayor de 500 kB. Sin dependencias nuevas.
- Nueva migración aplicada **solo en la copia local**, con guardas `APP_ENV=local` y conexión localhost. No se habilitaron productos ni se modificó producción.

Para otro entorno, desplegar código y compilación y ejecutar la migración antes de habilitar productos. Se mantienen pendientes las pruebas físicas descritas en [Identificación](IDENTIFICACION.md).

Resultados reproducibles: `php85 artisan test --compact --filter='ProductAuthoringTest|ProductIdentificationTest|PosCameraScannerTest'`, `node --test tests/Browser/pos-camera-scanner.test.mjs tests/Browser/pos-scanner-cart.test.mjs` y `node tests/Browser/pos-camera-e2e.mjs /private/tmp/psr-identification-cart-browser`.

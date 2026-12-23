# Datos de transferencia del catálogo público

Implementación local del 21 de diciembre de 2026. Desde el POS: Opciones → Configurar catálogo, entregas y pagos → Transferencias bancarias. Se requiere el permiso existente `settings.manage`.

El administrador captura banco, beneficiario, CLABE de 18 dígitos o cuenta de 6 a 20 dígitos, e instrucciones de hasta 1,000 caracteres. Los identificadores se conservan como texto para no perder ceros iniciales. Para publicarlos debe marcar «Mostrar datos bancarios a los clientes». Se valida formato, no la existencia ni titularidad de la cuenta bancaria. La interfaz no contiene datos reales precargados.

El cliente ve las instrucciones cuando elige transferencia, en la confirmación del envío de la solicitud y en su seguimiento. Antes de enviar se indica que recibirá un folio; después se muestra ese folio como referencia. El componente escapa todo el contenido configurado. Sin instrucciones habilitadas se informa que el equipo compartirá los datos; no se bloquean los pedidos anteriores por transferencia.

El seguimiento muestra los datos vigentes de la configuración para solicitudes por transferencia. Deja de solicitar transferencia al terminar, cancelar o rechazar la solicitud. El contenido explica que seleccionar transferencia no confirma dinero y que no se debe pagar dos veces si ya se transfirió. No se agregó una confirmación automática, un cobro, un movimiento de inventario ni un cambio en la conciliación existente. No se implementó carga de comprobantes ni validación bancaria externa.

Se reutiliza el JSON de `public_catalog_settings` mediante la clave `bank_transfer`; no se requieren migraciones. Su lectura agrega valores predeterminados a configuraciones anteriores. Guardar desde un cliente que omite esta clave conserva los datos existentes. Se mantienen autorización, revisión contra cambios simultáneos y auditoría de configuración. La proyección pública incluye únicamente los campos de recepción que se autorizan, sin publicar coordenadas u otros valores privados de la configuración.

## Verificación

- 63 pruebas PHP / 753 aserciones aprobadas, incluyendo el catálogo y colaboración existentes. Se verificaron permisos, validación, conservación de ceros, salida HTML escapada, publicación deshabilitada, seguimiento según método/estado, conservación ante clientes anteriores y rechazo de revisiones obsoletas. No se crean pagos ni ventas al solicitar transferencia. [Salida](evidencia/phpunit.txt).
- 295 pruebas JavaScript aprobadas. [Salida](evidencia/javascript.txt).
- Chrome con sesión real sobre SQLite aislado: captura y guardado desde el panel, selección/ocultamiento al cambiar método, folio en la confirmación y datos presentes en seguimiento. También se verificaron los flujos existentes de PDF, Alt+P, Alt+X y envío. Sin excepciones JavaScript. [Resultado](evidencia/resultado.json).
- Pint, build Vite y `git diff --check` aprobados. Continúa la advertencia de tamaño del bundle principal.

Capturas con datos bancarios ficticios: [panel](evidencia/transferencia-configuracion.png), [selección móvil](evidencia/catalogo-entrega-pago-390.png), [confirmación móvil](evidencia/transferencia-confirmacion.png).

Se aplicaron AGENTS.md, los estándares de TejuinoLabs de Laravel para datos, seguridad y pruebas/UI, y la skill laravel-expert. Se reutilizaron servicios, permisos, configuración y pruebas existentes, sin nuevas dependencias. No se modificaron producción ni sus credenciales. Falta capturar los datos reales del negocio desde el panel cuando se despliegue bajo autorización.

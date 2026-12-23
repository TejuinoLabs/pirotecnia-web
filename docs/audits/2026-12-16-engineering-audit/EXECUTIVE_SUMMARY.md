# Resumen ejecutivo

El backend es un monolito Laravel con módulos operativos modernos, contratos móviles legacy y dos estilos históricos de organización. Existen controles valiosos: transacciones de inventario serializadas, idempotencia, snapshots, autorización por recurso, dinero entero en flujos modernos y una suite amplia. La existencia de carpetas Core/Domain no demuestra independencia completa del framework.

La revisión confirma cuatro problemas HIGH:

- [EA-018](FINDINGS.md#ea-018): la recuperación de contraseña borra sesiones web, pero conserva credenciales Passport previas.
- [EA-003](FINDINGS.md#ea-003): los envíos WhatsApp desactivan verificación de certificados TLS.
- [EA-001](FINDINGS.md#ea-001): las promociones admiten artículos que incumplen la clasificación/revisión documental prometida.
- [EA-002](FINDINGS.md#ea-002): el cálculo no respeta los productos específicos de una campaña persistida.

También hay riesgos de historial promocional tras correcciones de venta, importes móviles divergentes, clasificación editorial implícita, recordatorios marcados enviados ante fallos y composición CSV que valida un grafo distinto del persistido. Las recomendaciones son incrementales; no se propone cambiar framework, reescribir el ERP ni añadir interfaces a cada servicio.

La ejecución aislada llegó a **821 pruebas y 9,911 aserciones: 8 fallos, 0 errores**. Una prueba pasó al aportar la plantilla estática ausente en el almacenamiento temporal; los otros siete fallos permanecen documentados. Sintaxis PHP/JS, compilación y 16 pruebas de JS pasaron; Pint informa 107 archivos con diferencias. El benchmark acotado confirma crecimiento cuadrático en una agregación legacy, sin extrapolarlo a producción.

**No se emite una puntuación definitiva ni aprobación general.** Faltan lectura manual de archivos y métodos inventariados, validación MySQL/MariaDB, UI real/accesibilidad, contratos del cliente móvil, infraestructura y consulta de vulnerabilidades. La auditoría de dependencias quedó bloqueada por DNS y luego por revisión automática de divulgación de metadatos; no se considera un resultado limpio.

Prioridad: abordar los cuatro HIGH con sus pruebas, después integridad de proyecciones/catálogo y entrega, y finalmente rendimiento, contratos legacy y mantenimiento. El detalle de costo, riesgo y aceptación está en el [plan](REMEDIATION_PLAN.md).

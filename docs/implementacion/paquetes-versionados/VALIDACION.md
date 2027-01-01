# Validación y aceptación local

2026-12-31. Evidencia exclusivamente sintética salvo la comprobación de preservación de registros de la migración local. No se publicó ningún paquete real ni se modificaron registros de producción.

## Resultados ejecutados

| Verificación | Resultado |
|---|---|
| Regresión Laravel: paquetes, inventario, eventos y tres suites comerciales | 313 pruebas / 3,097 aserciones aprobadas. |
| Revisión posterior de contratos y formulario completo de eventos | 73 pruebas / 677 aserciones aprobadas; incluye mostrar el precio pactado histórico. Estas pruebas se solapan con la regresión, no se suman. |
| Comprobación final de paquetes y catálogo público | 36 pruebas / 334 aserciones aprobadas; incluye carga y conteo de requerimientos por versión. |
| Stock concurrente, MySQL desechable | 1 prueba / 8 aserciones: dos usuarios compiten por la última unidad, una sola reserva. |
| Publicación concurrente, MySQL desechable | 1 prueba / 8 aserciones: dos editores, una sola versión publicada y conflicto 409 para el segundo. |
| Flutter: administración, captura, formatos, outbox y genéricos | 29 pruebas aprobadas. |
| Análisis Flutter de preparación y administración modificada | Sin incidencias. |
| Recorrido conectado Flutter–Laravel con HTTP real | Aprobado en SQLite temporal: asignación, picking parcial, cambio autorizado, validación, entrega, acuse independiente, retorno, consumo explícito y conciliación. Después, una nueva versión conserva el evento anterior y actualiza el siguiente. |
| Chrome, editor web | Borrador creado desde UI con genérico sin SKU y cantidad comercial decimal. Vista previa excluye el requerimiento interno. |
| Responsive web | Sin desbordamiento horizontal del documento a 390×844, 820×1180 y 1440×1000. |
| Assets Vite | Compilación correcta. Advertencia de tamaño del chunk principal; no impide compilar. |
| Formato/diff | Pint dirigido; `git diff --check` en ambos proyectos sin errores. |
| Migración Herd local | Aplicada; respaldo privado previo y hashes de columnas originales idénticos en 16 tablas. No generó reservas, asignaciones o contratos. |

La evidencia visual está en `evidencia/editor-{telefono,ipad,escritorio}.png` y `evidencia/web.json`. `evidencia/conectado.json` registra únicamente el resultado sintético del recorrido. Los logs originales y la evidencia privada de migración permanecen fuera del repositorio; no se copian claves ni respaldos de negocio a la documentación.

## Casos que protegen el cambio

- Versiones futuras conservan nombre, precio pactado y requerimientos históricos; no se reemplazan por el catálogo actual.
- Variantes obligatorias y complementos controlan importe y requerimientos seleccionados; un reintento no duplica vínculos.
- Paquete personalizado sin SKU permite contratación con precio pactado.
- Publicación de un paquete antiguo exige aceptación explícita de la observación disponible y mantiene su procedencia.
- Usuarios sin facultad no leen ni modifican configuraciones internas.
- Proyección pública, vista previa privada y PDF excluyen requerimientos y notas internas.
- La API antigua no sobrescribe datos publicados; el pivot histórico no admite reprecificación, cambios de cantidad ni retiro desde `sync`.
- Crear desde el formulario web con opciones fija el precio configurado y conserva preparación manual sin movimientos.
- Referencias no reservan. Selección genérica inicial es asignación, sin motivo de sustitución obligatorio.
- Un genérico no queda cubierto por suma física; cambia a preparado solo tras validación explícita y picking correspondiente.
- Cambiar productos/cantidades invalida conformidad; preparar parcialmente conserva la composición total aceptada.
- Validación sin productos exige supervisión, confirmación y justificación; no inventa un despacho.
- Los reportes no suman cantidades comerciales como faltantes físicos.
- Escáner, búsqueda, cambio de evento, UUID persistente, conflicto y respuesta perdida conservan los controles anteriores.

## Checklist de aceptación

| Criterio | Evidencia / alcance |
|---|---|
| Auditoría previa y reglas verificadas | `DIAGNOSTICO.md`; AGENTS web/móvil y estándares TejuinoLabs. |
| Tipos, requerimientos opcionales y referencias | `PackageConfiguration`, editor y pruebas de versiones/genéricos. |
| Variantes/complementos y múltiples servicios | `PackageContracts`, formulario existente y contratación contextual. |
| Versiones y precios históricos | `PackageVersion`, `EventPackage`, regresiones y recorrido conectado. |
| Información interna protegida | Proyecciones por campos permitidos, pruebas 403 y preview/PDF. |
| Preparación web y móvil consistente | Servicios y API compartidos, widgets y prueba conectada. |
| Reserva, salida y retorno únicos | Ledger existente, pruebas de inventario y concurrencia MySQL. |
| Equipos y kits | Referencias y productos retornables del circuito central; no se crea un segundo sistema. |
| Técnicos y recepción independiente | Prueba conectada usa otro usuario para confirmar recepción y registra devolución física. |
| Cancelación e historia operativa | Regresiones existentes de eventos e inventario; no se borran movimientos para cancelar. |
| Reportes y conciliación | Consolidado autorizado, validación separada, movimientos reales y cierre explícito. |
| Recuperación y estados de error | Revisión optimista, idempotencia, captura local y outbox. |
| Diseño responsive y accesibilidad básica | Tres tamaños web, widgets móviles, textos de estado, foco y controles nativos. |
| Preservación de datos locales | Evidencia privada de hashes y respaldo, sin backfill automático. |
| Cámara física | Pendiente de aceptación óptica con un dispositivo real de almacén. |
| Costo histórico y rentabilidad | No calculables con el ledger actual; campos nulos y aviso explícito. No se inventaron costos. |
| Producción y publicación remota | Fuera de esta ejecución; requieren autorización independiente. |

## Estándares y decisiones

Se aplicaron los estándares centrales de principios, Laravel (arquitectura, datos/seguridad y UI/pruebas), Flutter (arquitectura, datos y UI), el workflow de migraciones y el checklist de feature. Se reutilizaron permisos, controles de almacén, ledger, publicación multimedia y componentes de diseño. La configuración de opciones se guarda dentro de la versión inmutable para evitar tablas y módulos paralelos innecesarios.

El paso de esquema es aditivo. No hay contracción ni backfill automático. La publicación/adopción de paquetes reales queda como operación explícita del administrador; la prueba de concurrencia y las publicaciones de aceptación se hicieron únicamente en bases desechables.

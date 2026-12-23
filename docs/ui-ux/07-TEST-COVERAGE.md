# Cobertura y resultados

## Web

| Ejecución | Resultado real | Límite |
|---|---|---|
| Suite PHPUnit completa, PHP85 memoria1024M | 1,139 tests, 13,491 assertions; 8 fallos | No afirmar suite verde |
| Mismos ocho casos en copia de HEAD previa aislada | 8/8 reproducen los fallos, 50 assertions | Baseline sin cambios UI; no corregir negocio para pasar tests |
| UI/UX + PanelNavigation + NavigationContext + UnifiedPanelNavigation + HybridConsignment | 43 tests, 685 assertions, todos pasan; diez combinaciones multirrol adicionales:10 tests/126 assertions | HTTP/widget no prueba tarea física por rol |
| Node panel-navigation, pos-layout, pos-ui-presentation | 11 pasan | Pruebas de lógica/render fuente |
| Chrome ui-ux-access | 10 tamaños, sin overflow; encabezado/salida presentes; texto200% a390; toggle contraseña | Página login real, no autenticación por todos roles |
| Chrome solicitud pública real (mismo script) | 422, foco, sección opcional, captura/request_id conservados y recuperación de demora pasan | fetch simulado; no se enviaron solicitudes |
| Chrome ui-ux-public-form | 9 comprobaciones pasan | Módulo en fixture DOM aislada |
| Chrome ui-ux-modal | Foco inicial, Tab, ShiftTab, foco externo, Escape/restauración y paginación real a320 con texto200% pasan | Modal usa fixture del controlador, no todos usos Livewire |
| Chrome shell autenticado | Ver resultados y capturas en evidence/after/shell | 6 rutas×3 tamaños; sin overflow ni errores Runtime; foco Tab al atajo y click DOM al contenido; Enter físico pendiente. No cobros ni operación completa |
| Vite npm run build | Correcto; advertencia chunk>500kB | No despliegue |
| Pint tests UI/UX y PanelNavigation | Correcto | Solo PHP modificado |

Tamaños login:320×568,375×812,390×844,430×932,768×1024,820×1180,1024×768,1366×768,1440×900,1920×1080. Chrome se ejecutó headless; capturas inspeccionadas para acceso móvil. No confundir ausencia de overflow con accesibilidad completa.

Intentos que no pasaron: PHP86 falla antes de pruebas por deprecación SessionHandler; primera suite con128MB agota memoria en PDF; reemplazada por corrida1024MB. `pos-ui-states.test.mjs` lanzado sin manifest de fixture no pudo iniciar (aserción de precondición); no se cuenta como aprobado ni como fallo del producto. Queda pendiente ese escenario conectado específico.

## Fallos reproducidos en baseline
PosCameraScannerTest (1), ProductIdentificationTest (3), DynamicPromotionsTest (2), InventorySupplyTest (1), ProductAdminCatalogTest (1). Incluyen clasificación de producto, exclusión de promociones, contenido de tareas/promoción/preparación y flags de publicación. No se cambian reglas ni expectativas durante auditoría visual. Logs completos temporales /tmp/psr-ui-phpunit.log, /tmp/psr-ui-baseline.log y /tmp/psr-ui-focused.log; no se agregan HTML de sesiones al repositorio.

## Móvil
284 pasadas,5 omitidas,0 fallidas en ejecución final. Flutter analyze:0 errores,34 avisos/info existentes. Formato y diff check correctos. Tests navegación con/sin historial, iconos, operación a320 y cuentas320/390/900; POS goldens existentes. No se abrió app contra API productiva.

## Pendiente
VoiceOver/TalkBack/NVDA, teclado virtual/dispositivo físico, todos los estados y formularios, diez combinaciones multirrol completas, accesos directos y preservación de borradores por cada pantalla. 01 inventaría; no acredita estos recorridos. La compilación física anterior a esta tarea no verifica estos cambios nuevos.

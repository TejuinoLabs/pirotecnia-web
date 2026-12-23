# Plan y continuidad — auditoría UI/UX

## Alcance autorizado
Web Laravel 12 / Livewire 4 / Alpine 3 / Tailwind 4 / Vite 7 y app Flutter 3.44.7. Presentación e interacción; conservar reglas, contratos, permisos y datos. Sin producción, commits ni despliegues. Estándares CORE-GOV, CORE-AI, CORE-A11Y y LAR-UI/LAR-TEST; skills laravel-ui-auditor y flutter-ui-auditor.

## Trabajo
1. Inventariar todas las rutas y vistas web y rutas/pantallas móviles (inventarios generados antes de cambios).
2. Inspeccionar navegación/roles, componentes/modales, autenticación pública y app en frentes separados.
3. Corregir causas compartidas y añadir regresiones relevantes.
4. Renderizar en Chrome local con SQLite sintético; capturar antes/después; probar tamaños y teclado.
5. Ejecutar pruebas de autorización y UI, compilación Vite y análisis móvil; segunda revisión.
6. Consolidar hallazgos y cobertura real. No equiparar inventario a verificación.

## Entorno
PHP CLI predeterminado 8.6 falla por deprecación en sesiones; usar Herd php85. Servidor local 127.0.0.1:8798 usa /private/tmp/psr-website-platform.sqlite, fixture tests/Browser/seed-website-platform.php. No se consultan datos de producción. Cambios locales previos registrados con git status y preservados.

## Estado
En ejecución. Inventario web: 1,288 rutas totales; 356 GET candidatas no API; 235 vistas Blade (incluye parciales y documentos). No son 356 pantallas renderizadas. Frentes: navegación web, componentes web, móvil, acceso público/integración QA. Pendiente consolidar resultados, recorridos por rol y limitaciones.

## Punto de continuidad
Correcciones y segunda pasada documentadas en03/06/08. Web completa1139 casos con8 fallos reproducidos en baseline HEAD; focalizados53 correctos. Móvil284pass/5skip. Auditoría integral abierta: continuar recorridos por estado/pantalla y tareas multirrol completas, accesibilidad asistida y captura inicial. Ver08 para cobertura y límites; no marcar checklist global completado.

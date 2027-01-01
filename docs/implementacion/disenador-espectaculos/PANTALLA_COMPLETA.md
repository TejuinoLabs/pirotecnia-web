# Espacio de edición en pantalla completa

## Análisis de la implementación anterior

El editor usa `panel/shows/editor.blade.php` y una instancia Alpine `showDesigner`. Livewire inicia Alpine desde el bundle compartido; no existe otro componente Livewire que administre la composición.

`ShowState` mantiene composición, selección e historial. `ShowClock` conserva el reloj único; `ShowRenderer` transforma y dibuja en Canvas. `EffectCache` comparte los atlas entre instancias. `DraftSession` conserva borrador, revisión y solicitud pendiente. `effectLibrary` administra la carga de GIF y llama a los servicios Laravel existentes. Las policies y el alcance de eventos/paquetes permanecen en el servidor.

La función anterior pedía pantalla completa sobre `stageShell`, dejando fuera biblioteca, inspector, timeline, notificaciones y diálogo de recursos. Además, zoom, desplazamiento y visibilidad de cuadrícula modificaban el documento y generaban guardados de preferencias visuales. El inspector mostraba la precisión binaria de posiciones calculadas y el primer valor de una selección múltiple.

## Tres modos sobre el mismo editor

| Modo | Comportamiento |
|---|---|
| Editor normal | Conserva la navegación del panel y las herramientas del diseñador |
| Edición en pantalla completa | El contenedor completo ocupa la pantalla con barra, biblioteca, escenario, inspector y timeline |
| Presentación | Escenario y reproducción, sin biblioteca, inspector, guías ni timeline editable |

`WorkspaceFullscreen` solo administra el estado visual del navegador. Solicita pantalla completa para `main.sd-editor`, observa `fullscreenchange` y consulta `document.fullscreenElement`. Ante API ausente o solicitud rechazada, activa expansión CSS con aviso explícito. En esa alternativa bloquea el desplazamiento externo y deshabilita el foco de elementos externos con `inert`, restaurando sus valores anteriores al salir. Escape y el botón de salida conservan composición, selección, tiempo e historial. Sus listeners se retiran al destruir el componente.

La API nativa depende de activación de usuario y condiciones del navegador; su respuesta es asíncrona. Referencias consultadas: [requestFullscreen](https://developer.mozilla.org/en-US/docs/Web/API/Element/requestFullscreen) y [fullscreenchange](https://developer.mozilla.org/en-US/docs/Web/API/Document/fullscreenchange_event). No se infiere que fullscreen esté activo solo porque se pulsó un botón.

Formularios, menús y avisos son descendientes del contenedor fullscreen. El diálogo existente de GIF se reutiliza sin portales externos. Tras una carga se actualiza la biblioteca y se destaca el recurso devuelto por el servidor, con acceso directo para agregarlo al cabezal. Los errores conservan formulario y composición.

La barra superior reutiliza los comandos existentes y agrupa operaciones secundarias en «Más herramientas». Biblioteca, inspector y timeline se muestran independientemente. Minimizar el timeline conserva su DOM y restaura su desplazamiento; el reproductor permanece visible. Los laterales parten de 300 px y se adaptan a pantallas estrechas. Se conserva `ResizeObserver` para recalcular Canvas sin crear otro motor.

**Presentación** cambia de modo sobre la misma instancia y mantiene la reproducción. **Volver a editar** restaura las capacidades autorizadas. La URL independiente de presentación continúa disponible y no ofrece edición.

## Preferencias y precisión

`psr:show-workspace:{usuario}` contiene únicamente preferencias locales de paneles, dimensiones, zoom, cuadrícula, ajuste y zoom temporal. No contiene composición, claves de sesión, revisión ni estado fullscreen. Los valores se acotan al recuperar. No se encontró un servicio genérico de preferencias del espacio de trabajo; se siguió el patrón de almacenamiento local por usuario de otros módulos.

Para compatibilidad, los campos visuales antiguos de `settings` siguen aceptados y sirven de valores iniciales cuando no existe preferencia local. Los controles de vista ya no modifican esos campos. El renderizador recibe una proyección de configuración que comparte las mismas pistas e instancias: no hay otra composición editable. Desplazar o ampliar el escenario, abrir paneles o cambiar el bucle del reproductor no genera una revisión artística.

El inspector redondea solo la representación a seis decimales y conserva el número interno. En selección múltiple, «Varios» identifica diferencias; los campos comunes permiten edición conjunta de instancias desbloqueadas. **Abrir al seleccionar** controla la apertura automática del inspector.

Campo, deslizador y manipulador actualizan la misma rotación. El deslizador registra un solo gesto de historial y sincroniza los demás controles. **Restablecer rotación** pone el giro en cero. **Restablecer transformación**, para una instancia, vuelve al centro/horizonte, anclaje y escala predeterminados del recurso, opacidad completa y sin reflejo; conserva pista y tiempos.

## Alcance y verificación

Se conservaron endpoints, validaciones, almacenamiento, procesamiento de GIF, permisos y contratos móviles. No hay nuevas migraciones ni dependencias, ni cambios de inventario, ventas o preparación. Se aplicaron `WF-05-001/002/003`, `CORE-A11Y-001/002/003` y los estándares Laravel de estado UI y pruebas aisladas.

Pruebas: `tests/Browser/show-workspace.test.mjs` y `show-workspace-e2e.mjs`, complementadas por las regresiones existentes del diseñador. El runner usa base sintética y perfil Chrome temporal; habilita emulación de foco para probar la API nativa, además de simular su ausencia para verificar la alternativa CSS. Resultados observados y capturas: [evidencia/pantalla-completa](evidencia/pantalla-completa/).

No se declaran realizadas lectura manual con tecnología de asistencia ni comprobación manual en Safari/Firefox. No se desplegó a producción.

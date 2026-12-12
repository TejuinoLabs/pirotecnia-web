# Logo transparente y calendario público — PUB-31

Implementado y verificado localmente el 2026-12-11.

## Uso

El encabezado público compartido utiliza un PNG con transparencia real. El mismo logo se utiliza como favicon PNG mediante el componente compartido `public-favicon.blade.php` en portada, catálogo, portal, legales y seguimiento. Se conserva el original utilizado en otros documentos. La nueva ruta evita reutilizar el archivo anterior en caché.

Disponibilidad presenta un mes completo de lunes a domingo, con celdas vacías fuera del mes. Las flechas cambian de mes y el selector permite saltar directamente a otro. Hoy tiene un indicador propio. Una leyenda explica los estados mediante texto, color y forma; cada fecha tiene una etiqueta accesible completa. En teléfono se conservan las siete columnas y se oculta únicamente el texto repetitivo de cada estado.

Seleccionar una fecha futura abre la solicitud con la fecha precargada, incluso si requiere consultar disponibilidad. Las fechas pasadas no son enlaces. Consultar el calendario no reserva ni confirma eventos.

## Integración técnica

- `public-logo.blade.php`: nueva imagen `public/images/psr-logo-transparent.png`, editada a partir del logo existente para retirar el fondo negro.
- `availability.blade.php`: tabla semántica, encabezados de columna, desfase ISO del primer día, semanas completas y mes localizado.
- `public-site.css`: estilos adaptativos, modo oscuro, foco existente y estados con formas distintas. Se retiran los estilos de la cuadrícula anterior que cambiaba a cuatro y dos columnas.
- Se reutilizan el controlador, la zona horaria comercial, `PublicAvailability` y las rutas existentes. No hay migraciones ni modificaciones de estados, datos históricos, inventario o reservas.

```mermaid
flowchart LR
    A[Consultar disponibilidad] --> B[Elegir mes]
    B --> C[Disponibilidad pública existente]
    C --> D[Calendario de siete columnas]
    D --> E{Fecha futura}
    E -->|Sí| F[Solicitud con fecha precargada]
    E -->|No| G[Fecha pasada sin enlace]
```

```mermaid
classDiagram
    WebsitePlatformController --> PublicAvailability : consulta
    WebsitePlatformController --> AvailabilityView : renderiza
    AvailabilityView --> PublicHeader : incluye
    PublicHeader --> PublicLogo : incluye
```

```mermaid
flowchart LR
    Visitante --> ConsultarMes[Consultar mes y estados]
    Visitante --> CambiarMes[Cambiar mes]
    Visitante --> SolicitarFecha[Solicitar información de una fecha futura]
```

## Validación y aceptación

- 36 pruebas PHP / 333 aserciones: calendario, portal, privacidad y flujos de eventos existentes.
- Prueba añadida: agosto 2027 comienza en domingo; febrero 2028 tiene 29 días; encabezados y semanas mantienen siete columnas; fechas pasadas sin enlace; hoy identificado; cero reservas creadas.
- `node tests/Browser/public-calendar.test.mjs`: ocho escenarios Chrome, escritorio 1280×800, iPad vertical 768×1024, horizontal 1024×768 y teléfono 390×844, en claro y oscuro. Comprueba alineación, días, columnas, nombres accesibles, carga del logo y ausencia de desbordamiento horizontal. Las capturas se inspeccionaron visualmente.
- `npm run build` y compilación de vistas.
- Alpha comprobado en el nuevo PNG: fondo totalmente transparente (127 en GD).

[Evidencias visuales y resultados](evidencia/). Validación con base SQLite sintética; no se alteraron registros reales.

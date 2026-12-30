# Auditoría del organizador visual

El flujo vigente utiliza `/organiza-tu-evento`, `OrganizerController`, `OrganizerInput`, `CommercialEstimate` y el registro idempotente/cifrado de `WebsitePlatformService`. Existen siete fieldsets, selectores de tipo/paquete, fecha obligatoria, estado/municipio libres y un resumen con campos vacíos. El frontend conserva temporalmente los valores, pero no cancela cálculos anteriores y presenta cero cuando no hay importe conocido.

Se conservan los servicios, la identificación UUID, la validación del servidor, el cifrado, la auditoría, las cotizaciones y la separación de la operación. No se crea un organizador paralelo ni una reserva automática.

El nuevo flujo mantiene cinco etapas visibles y permite omitir preguntas opcionales según modalidad. La fecha pendiente requiere una ampliación nullable y revisión de los consumidores; nunca se sustituye por una fecha ficticia. La conversión operativa debe seguir exigiendo una fecha real.

No se encontró un catálogo geográfico reutilizable. Se incorpora una copia mínima de claves/nombres del catálogo oficial INEGI, documentada y consultada localmente. Las preferencias, presupuestos, iconos y visibilidad se configuran dentro de la configuración existente del Organizador. Las referencias visuales reutilizan exclusivamente publicaciones del portafolio, sin copiar sus eventos operativos.

Se aplican laravel-expert, laravel-ui-auditor y laravel-test-expert, los estándares TejuinoLabs de Laravel/seguridad/datos/accesibilidad y el flujo de refactor incremental. Después de la especificación se recibieron seis capturas de referencia: tarjetas de tipos, fecha/ubicación, modalidades, referencias visuales, presupuesto y resumen. Se aplica su jerarquía, superficies claras, borde magenta e iconografía; sus importes y fotografías ilustrativos no se incorporan al catálogo. Se conservará evidencia del estado anterior con fixtures aislados.

# Sitio web público — auditoría inicial

> Actualización del administrador, 2026-12-08: [CMS, segunda iteración](CMS_ITERACION_2.md). El sitio ahora lee una revisión publicada independiente del borrador; aprobación y publicación son acciones distintas. Los resultados fechados el 2026-12-07 corresponden a la primera iteración.

- Fecha: 2026-12-07.
- Alcance: sitio institucional Laravel; no rediseño del ERP ni de Flutter.
- Estado de auditoría: COMPLETADO. Implementación realizada, alcance automatizado completado y estado global EN_VALIDACION; consultar [Pruebas](PRUEBAS.md).
- Fuentes: `docs/PLAN_MAESTRO_PIROTECNIA_SAN_RAFAEL.md`, `README.md`, `composer.json`, `package.json`, `routes/web.php`, `AuthorizationBoundary`, landing completa, componentes, vistas legales y catálogo. No se encontró un AGENTS.md aplicable en este repositorio/ancestros consultados; el único hallazgo en el árbol vecino correspondía a un checkout generado de Firebase para iOS.
- Publicado contrastado: [pirotecniasanrafael.com](https://pirotecniasanrafael.com/), consultado el 2026-12-07. Las capturas comparativas se documentan en PRUEBAS; consultar el sitio remoto no implica haberlo modificado.

## 1. Arquitectura encontrada

Laravel 12 (`^12.53`), PHP `^8.5`, Livewire 4 (`^4.2`), Alpine 3 y Tailwind 4. La raíz era `Route::view('/', 'landing-page')`, una plantilla de 712 líneas con arreglos estáticos. La portada no utilizaba persistencia editorial. `app.js` inicia Livewire y carga módulos de inventario, compras, autorización, productos y POS, innecesarios para una página institucional.

Los servicios de inventario, eventos, personal, ventas y catálogo son fuentes operativas privadas; su disponibilidad en el panel no es consentimiento para publicarlos. La autorización central existente es `AuthorizationService`; el historial reutilizable es `AuditService`. Se conserva esta arquitectura en lugar de crear roles o una plataforma CMS independiente.

## 2. Hallazgos y decisiones

| Hallazgo comprobado | Fuente | Riesgo | Decisión del incremento |
| --- | --- | --- | --- |
| Dirección CDMX “Calzada de la Luz #450”, teléfono `55 5000-0000`, correo `contacto@sanrafael.com`, horarios y estacionamiento sin evidencia | Landing/producción | Información empresarial aparentemente provisional | No migrar ni publicar. Mostrar campos pendientes únicamente en administración. |
| Teléfono y dirección diferentes en páginas legales | Vistas `legal/privacy_policy`, `legal/terms_of_service` | Inconsistencia y posible información desactualizada | El propietario confirma **3121034666** como contacto institucional en este encargo. Dirección/correo/horarios siguen sin confirmar. |
| “20+”, “100%”, “Décadas” y “Seguridad Real” | Landing | Años/afirmaciones absolutas sin respaldo | Eliminar de los textos predeterminados. No convertirlos en metadatos estructurados. |
| Dos tarjetas “Intermedio” idénticas | Dos `<x-package-card />` consecutivos | Demostración repetida sin fuente comercial real | Sustituir por contenido editorial explícitamente aprobado; no leer paquetes operativos. |
| Testimonios de María V., Ricardo L. y Juan P. estáticos | Arreglo `$testimonials` | Atribución no verificada | No migrar. Exigir consentimiento/evidencia antes de publicar contenido nuevo. |
| Colaboradores representados solo por iconos | Arreglo `$collaborators` | Alianzas aparentes sin identificación | Retirar, sin inventar logotipos o nombres. |
| Fotos bajo `lh3.googleusercontent.com/aida-public` sin procedencia/derechos verificables | Landing | Atribución de trabajos de terceros | No conservar como portafolio. Fallback gráfico abstracto, no presentado como trabajo real. |
| Una foto de fuegos artificiales reutilizada como “Mapa” | Landing | Ubicación engañosa | Eliminar mapa y dirección hasta confirmación. |
| Calendario publicado en abril de 2026, semáforo de disponibilidad y botones | Producción/landing | Disponibilidad ficticia o desactualizada | No ofrecer disponibilidad pública; consulta humana de fecha. |
| `<livewire:calendar />` sin clase/vista correspondiente en el checkout actual | Landing/árbol `app/Livewire` | Dependencia rota o discrepancia de despliegue | Retirar esa integración pública; no conectar `EventCalendar` privado como reemplazo. |
| Redes y cuatro enlaces legales con `href="#"` | Footer | Acciones sin destino real | Solo mostrar URLs validadas/publicadas o rutas legales compatibles. |
| Páginas legales en inglés de documento, título “Document”, `[Fecha]` y descripciones placeholder | Vistas legales | Texto no revisado que aparenta vigencia | Rutas compatibles con documento CMS aprobado; si falta, estado pendiente sin texto ficticio, no indexable. |
| `/catalogo` muestra PDF externo 2025 y Google Maps con `DEMO_MAP_ID`/marcador genérico | `ProductController::catalogo`, vista catálogo | Contenido desactualizado, integración externa no revisada | Redirección 301 hacia `/#eventos`; no adquisición directa de mercancía. |
| Clave de Google Maps incrustada en vista heredada | Vista catálogo | Configuración externa que requiere restricciones/revisión | No reproducir la clave en documentación; revisar restricciones/rotación con responsable y retirar dependencia pública. |
| Head sin descripción/canonical/OG y año fijo | Landing | Presentación social/SEO incompletos | Metadatos por página y fecha dinámica, sin afirmaciones falsas. |

## 3. Recursos y reutilización

Se preservan azul `#25387F`, magenta `#E40D81`, oro `#F4A203`, azul nocturno y blanco. La tipografía y componentes de panel no deben imponerse a una experiencia editorial pública. Se reutilizan Vite, Blade, validadores, almacenamiento Laravel, autenticación, autorización y auditoría. Los nuevos assets del sitio se aíslan del panel.

El usuario indicó que las fotografías y videos se cargarán desde el panel. No aprobó automáticamente los recursos actuales como propios ni autorizó convertir adjuntos privados de eventos en públicos. No se importa contenido operativo al CMS.

## 4. Límites

No se cambian precios, stock, paquetes contratados, clientes, contratos históricos ni asignaciones. No se automatizan permisos regulatorios ni se afirma cumplimiento/certificación legal. No se incorpora carrito público, pago ni reserva automática. El diseño y el CMS pueden verificarse con datos sintéticos; la aprobación editorial y los derechos de publicación siguen siendo responsabilidad del administrador autorizado.


## Auditoría P0 del editor (2026-12-08)

Se reprodujo la aprobación de una portada sin texto de apoyo. La clave de error era correcta (`payload.hero_subtitle`), pero el mensaje no identificaba el campo y el resumen no enfocaba su control. No se encontró una propiedad Livewire implicada ni desajuste en los nombres de los inputs de esta pantalla Blade/Alpine. Se hallaron además: una sola fila mutable para borrador/publicación, selector de estado ambiguo, autorización anterior preseleccionada y ausencia de aprobador/fecha ligados a una revisión. El diagnóstico y las correcciones verificables están en CMS_ITERACION_2. Las validaciones obligatorias se conservan.

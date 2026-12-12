# PUB-30 — navegación pública unificada

Fecha: 2026-12-11. El propietario detectó tres encabezados distintos en portada, páginas de eventos/cuenta y catálogo.

Se sustituyeron por `x-public-header`, reutilizado también en documentos legales y seguimiento de pedidos. Comparte logotipo oficial, enlaces, acción principal, estado activo y navegación móvil. El catálogo solo se enlaza cuando está habilitado. El carrito aparece únicamente en el catálogo cuando existen ofertas elegibles; no se agrega una fuente de estado global ni se habilita adquisición de productos regulados.

Una sola lista de enlaces sirve para escritorio y móvil: Inicio, Nosotros, Servicios, Catálogo, Disponibilidad, Galería, Contacto, Mi evento, Mi cuenta y Solicitar evento. Los enlaces a secciones apuntan a la portada desde cualquier ruta. En el catálogo, el enlace a productos usa su navegación interna para conservar la selección y los datos capturados.

`public-navigation.js` se comparte entre los bundles públicos. El botón móvil expone `aria-controls` y `aria-expanded`; admite Tab, Enter y Escape, cierre al navegar o pulsar fuera, retorno de foco y cambios de orientación. Sin JavaScript, los enlaces siguen presentes. El carrito cierra también el menú móvil al abrirse. El CSS permanece limitado a la superficie pública y conserva los colores institucionales.

Se corrigió además el manejo de `popstate` del catálogo: cambiar solo el fragmento entre productos y carrito no vuelve a solicitar el listado ni roba el foco. Retroceder entre consultas distintas conserva la carga del listado desde el servidor.

## Componentes

- `resources/views/components/public-header.blade.php`: única fuente de navegación y marca.
- Landing, `platform-layout`, catálogo, legales y seguimiento: consumen el componente.
- `resources/js/public-navigation.js`: comportamiento responsive común.
- `resources/js/public-catalog.js`: integración con carrito y navegación de historial.
- `resources/css/public-site.css`: presentación compartida, menú adaptativo y estados activos.

No se agregaron rutas, dependencias o migraciones; tampoco se modificaron permisos, productos, precios, pagos o publicaciones reales.

```mermaid
flowchart TD
    Header[Encabezado público compartido] --> Portada[Inicio y secciones institucionales]
    Header --> Catalogo[Catálogo habilitado]
    Header --> Fechas[Disponibilidad]
    Header --> Solicitar[Solicitar evento]
    Header --> Seguimiento[Mi evento]
    Header --> Cuenta[Mi cuenta]
    Catalogo --> Carrito[Carrito de ofertas elegibles]
    Carrito --> Catalogo
```

## Validación

97 pruebas PHP / 942 aserciones: sitio, portal, catálogo público y arranque sin tablas operativas. La prueba HTTP compara el encabezado real y sus enlaces en seis rutas; verifica un único árbol de navegación, enlaces entre páginas y estado activo.

Chrome con servidores locales y datos sintéticos: seis páginas en cuatro tamaños (1280×800, 768×1024, 1024×768 y 390×844), sin desbordamiento. Se comprueban menú, teclado nativo, foco y conservación del carrito al volver a productos desde el encabezado. Regresión adicional del flujo completo del carrito y filtros en los cuatro tamaños. Capturas y resultados en `evidencia/` y `carrito/`. Los datos de los fixtures no son operaciones reales; no se utilizaron los contactos ni registros de la base de negocio.

Compilación Vite, sintaxis JS y `git diff --check` correctos. No se afirma validación en dispositivos físicos ni certificación de accesibilidad.

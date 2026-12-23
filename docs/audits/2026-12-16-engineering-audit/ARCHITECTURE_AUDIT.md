# Arquitectura y dependencias

La arquitectura real es un **monolito Laravel con servicios por dominio**, Eloquent como persistencia y dos estilos históricos adicionales: `Core/{Data,Domains,UseCases}` y `Domain/Application/Presentation/Infraestructure`. Las carpetas no cumplen automáticamente Clean Architecture: existen proyecciones llamadas entidades que importan ORM y hacen lazy/eager loading. No se propone imponer independencia total a CRUDs sencillos.

## 1. Arquitectura actual

```mermaid
flowchart TD
  Web[Blade y Alpine / panel] --> Http[Controllers y Livewire]
  Mobile[Clientes API v1 y v2] --> Http
  Http --> Auth[AuthorizationBoundary y accesos por recurso]
  Auth --> Svc[Servicios por dominio]
  Http --> Legacy[Core y Application legacy]
  Legacy --> Repo[Repositories / adaptadores / mappers]
  Repo --> ORM[Eloquent y DB]
  Svc --> ORM
  Svc --> IO[Cache / archivos / correo / IA / mensajería]
  Jobs[Jobs y scheduler] --> Svc
  ORM --> SQL[(MySQL/MariaDB previsto; SQLite en pruebas)]
```

## 2. Dependencias entre módulos observadas

```mermaid
flowchart LR
  POS[Caja] --> Sales[Ventas / inventario]
  POS --> Promo[Promociones]
  Public[Catálogo público / solicitudes] --> POS
  Public --> Promo
  Promo --> Products[Productos / precios]
  Promo --> History[Historial de ventas]
  Events[Eventos / paquetes] --> Supply[Reservas / picking / despacho / devolución]
  Supply --> Tx[InventoryTransaction]
  Sales --> Tx
  Purchases[Compras / recepciones] --> Tx
  Commercial[Consignación / cuentas] --> Tx
  Earnings[Remuneraciones] --> Events
  AI[Captura inteligente] --> Search[Búsqueda de productos]
  AI --> Tx
  All[Dominios operativos] --> Access[Autorización y alcances]
```

Es un grafo de relaciones inspeccionadas, no un mapa exhaustivo de imports. No se certificó ausencia de ciclos globales mediante una herramienta de grafos.

## 3. Dependencias problemáticas detectadas

```mermaid
flowchart LR
  DTO[Core Event: proyección] -->|fromEvent carga relaciones| Eloquent[Eloquent Event]
  DTO -->|usa RELATIONS| ES[Core EventService]
  ES -->|construye| DTO
  Old[Entidad/DTO monetario v2] -->|cálculo paralelo| PriceA[Precios legacy]
  Detail[Detalle API v2] --> Old
  Detail --> PriceB[EventCollectionSummary / Fixed]
  Editor[Editor promociones] -->|consulta aunque no muestra| Analytics[Agregados e historial]
```

El ciclo DTO↔servicio y la etiqueta entidad son una deuda de frontera, no prueba de un bug por sí solos. La duplicación monetaria sí tiene consecuencia en EA-005; el acoplamiento de datos del editor en EA-014; los fallos de contrato en EA-013. No se concluye dependencia dominio→controller donde no fue observada.

## 4. Arquitectura propuesta incremental

```mermaid
flowchart TD
  HTTP[HTTP / Livewire / jobs] --> Cases[Casos de uso existentes por dominio]
  HTTP --> Read[Proyecciones por pantalla y contratos versionados]
  Cases --> Rules[Reglas compartidas: elegibilidad / dinero / composición]
  Read --> Rules
  Cases --> Tx[Transacción e idempotencia existentes]
  Tx --> ORM[Eloquent / DB]
  Read --> ORM
  Cases --> Ports[Fronteras I/O ya justificadas]
  Ports --> Adapters[Proveedor IA / mensajería / archivos]
  Mapper[Mapper ORM a DTO] --> ORM
  HTTP --> Mapper
```

Reglas de mejora: una proyección monetaria autorizada; la misma política para elegibilidad/cálculo/publicación; un grafo final de recetas compartido por validación/persistencia; transporte con errores explícitos; construcción de consultas por pantalla. Mantener el monolito y sus IDs, snapshots y APIs. No introducir repositories de una línea, event bus, microservicios ni migración de state management sin requisito real.

Ownership observado: inventario posee movimientos/reservas; caja coordina venta/cobro y promociones; promoción posee configuración y proyección de compras; sitio posee publicación y acceso de clientes. EA-004 muestra una frontera que conoce partidas de venta sin su versión; reutilizar la consulta autorizada de revisión actual es el cambio mínimo.

Si se aprueba unificar contratos monetarios móviles o redefinir campañas globales, redactar un ADR con consumidores, alternativas, costos, compatibilidad y rollback. No se creó un ADR de decisión adoptada: esta auditoría solo propone alternativas. La validación de todo el grafo, ownership por equipo y límites aún pendientes está en AUDIT_SCOPE.

# ADR 0003 — Contextos compatibles de navegación y sesión

Estado: implementado localmente, 2026-12-18. Alcance: fase 3 del programa de accesos.

El contrato plano ya lo consumen versiones móviles instaladas. Las concesiones de fase 1 tienen ámbitos/límites y no deben convertirse en permisos planos para hacer aparecer un menú. Los dispositivos compartidos también requieren impedir que una cola o respuesta anterior use la identidad siguiente.

Se agrega una proyección de contextos y espacios al recurso actual, conservando sus campos. La selección se valida contra recursos propios y únicamente acota políticas existentes. No se copia la lógica RBAC en otra librería. Los permisos contextuales no habilitan automáticamente superficies que aún requieran permisos globales. Se preservan los límites completos por concesión.

Web usa sesión por usuario y metadatos inmutables por página. Flutter mantiene la selección en AppDataManager y repositorios ligados a identidad/contexto, con claves de persistencia separadas. La capa de transporte comprueba propietario, contexto y revisión; el servidor revalida la acción. Se utiliza el almacenamiento protegido ya instalado para migrar el TokenProvider, sin nuevas dependencias.

Consecuencias: los clientes antiguos conservan su contrato; las nuevas peticiones pueden ser rechazadas y necesitar actualización antes de sincronizar. Se conservan UUID y borradores originales y no se reasignan autores. Los módulos de dominio pendientes no se habilitan mediante una alternativa permisiva. No se retira acceso legado ni se fusionan identidades reales en esta fase. Una app anterior puede necesitar iniciar sesión de nuevo porque no se recrea un token en preferencias.

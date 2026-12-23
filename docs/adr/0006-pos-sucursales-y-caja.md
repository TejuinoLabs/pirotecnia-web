# ADR 0006 — Autoridad por sucursal y caja enlazada al POS existente

Estado: aplicado localmente; aceptación financiera por línea pendiente. Fecha: 2026-12-19.

## Contexto

Las concesiones contextuales existen, pero el POS utilizaba permisos planos. El checkout y sus borradores ya garantizan identidad, revisión e idempotencia. Las operaciones comerciales y recibos son la fuente financiera existente.

## Decisión

Introducir un adaptador exclusivo del POS que obtiene la sucursal real del recurso y consulta concesiones completas. Conservar las rutas compartidas y el modo legado. Añadir cajas/turnos y enlaces únicos a documentos existentes, sin crear otro ledger. Bloquear filas de caja/turno y usar índices únicos de operador/caja activos.

Las autorizaciones pertenecen al borrador y a su contenido comercial; revalidar también la autoridad actual del revisor. Excluir metadatos de suspensión/sesión de la huella. No admitir autoaprobación ni reutilización en ventas directas. Descuentos operan con enteros y concesiones explícitamente acotadas. Abonos reportados reutilizan el ciclo de revisión de OperationService.

## Consecuencias

Web y Flutter comparten reglas; los menús solo descubren capacidades, no conceden autoridad. Se requiere configurar caja y turno para activar modo 2. La migración es aditiva y conserva la historia ante rollback. Los límites de descuento son decisión administrativa, no constantes de código.

La contradicción entre modalidades por línea del maestro y reparto por importes del checkout existente se elevó al usuario; no se cambia silenciosamente una regla financiera. El bloqueo 1055 de una migración histórica impide afirmar validación completa sobre MySQL; el DDL nuevo sí se comprobó en esquema desechable.

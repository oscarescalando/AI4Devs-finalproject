---
id: TQ-042
titulo: "Check-in de atletas con contadores reales (ISSUE-165/052)"
tipo: feature
prioridad: P1
estimacion: M
estado: hecho
refiere_a: ISSUE-165
parte_de: —
rama: feature/entrega-2-ol-gt
creado: 2026-11-28
actualizado: 2026-11-28
---

# TQ-042 — Check-in de atletas con contadores reales

## Objetivo

Columna `checked_in_at` (nullable) en entries + confirmar/desmarcar por inscripción desde el
tablero de salidas con contadores **Confirmados sobre el TOTAL de la oleada** (RF-16) y
Finalizados (llegadas efectivas), bloqueado al cerrar el evento (ISSUE-052 heredada).

## Contexto

- TQ-013 dejó el check-in diferido por falta de columna; el tablero ya tiene la estructura de
  widgets y el patrón de toasts de negocio.
- Prueba de esquema del estilo SchemaConstraintsTest para la columna nueva.

## Tareas

- [x] Migración reversible add checked_in_at a entries + prueba de esquema.
- [x] Actions CheckInEntry/UncheckInEntry (start.manage, evento no cerrado, timestamp del
      servidor) + ampliación de ListWaveBoard: confirmados/total y finalizados por oleada
      (contadores sobre TODOS los entries, RF-16).
- [x] UI en start-board: por oleada, lista paginada de inscritos con toggle confirmar/desmarcar
      (búsqueda por dorsal/nombre), KPIs Confirmados/Finalizados/Llegadas, wire:poll.
- [x] Pruebas: migración ida/vuelta, toggle reversible, contadores con >100 inscritos
      paginados (nunza la página), 403 sin start.manage, bloqueado en cerrado.
- [x] Verificar: ./vendor/bin/pint && ./vendor/bin/phpstan analyse && ./vendor/bin/pest
- [ ] DETENERSE: presentar los cambios para revisión y sugerir mensaje de commit;
      no continuar con otra actividad sin aprobación

## Criterios de aceptación

- [x] ISSUE-165 completa.

## Bitácora

| Fecha | Estado | Nota |
|-------|--------|------|
| 2026-11-28 | abierto | Creado por indicación del usuario tras distancias/paridad |
| 2026-11-28 | en-curso | Delegado a subagent (orquestador) |
| 2026-11-28 | hecho | Verificado por el orquestador: Pint ✓ · Larastan 8 con 0 errores · Pest 530/530 (9 nuevas) · migración reversible probada (rollback → migrate → fresh) · ciclo REAL vía Livewire con hora del servidor (14:17:38.568) y datos demo limpios. Contadores siempre sobre el total (RF-16); finalizados por derivación del motor (duplicadas/anuladas no suman). Diferidos: auditoría del quién (activity log, F2) y broadcast dedicado (poll 15 s interino) |

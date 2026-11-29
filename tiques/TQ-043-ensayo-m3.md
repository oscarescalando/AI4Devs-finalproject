---
id: TQ-043
titulo: "Ensayo M3 automatizado: 300 inscritos, 4 estaciones, corte de red"
tipo: plan
prioridad: P1
estimacion: L
estado: hecho
refiere_a: ISSUE-152, ISSUE-146
parte_de: —
rama: feature/entrega-2-ol-gt
creado: 2026-11-28
actualizado: 2026-11-28
---

# TQ-043 — Ensayo M3 automatizado

## Objetivo

Harness reproducible del ensayo M3 contra el sistema real: 300 inscritos, 4 estaciones
simultáneas (tokens reales), corte de red de 10 min en una estación (buffer local + sync
tardío), reenvíos duplicados, dobles capturas entre estaciones; verificación de 0 perdidas /
0 duplicadas y latencia de clasificación < 2 s; acta generada automáticamente.

## Fases

- [x] [TQ-044](TQ-044-harness-m3.md) — Comando de ensayo + métricas + acta

## Contexto

- El acta «con cronometrador real» del M3 formal queda para el ensayo físico (defer).
- Métricas de latencia: POST→results actualizado (con cola real: horizon) y, si Reverb vive,
  push recibido (ya medido 758 ms en E2E manual).

## Siguiente paso

Ensayo M3 automatizado COMPLETO y VERDE. El físico con cronometrador queda citado cuando el product owner lo convoque.

## Criterios de aceptación

- [x] Corrida reproducible con acta y verdes: 300/300 llegadas, 0 perdidas, 0 duplicadas, p95 1797 ms.

## Bitácora

| Fecha | Estado | Nota |
|-------|--------|------|
| 2026-11-28 | abierto | Creado por indicación del usuario tras el check-in |

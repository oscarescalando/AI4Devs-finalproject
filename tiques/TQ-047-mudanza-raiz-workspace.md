---
id: TQ-047
titulo: Mudanza del registro de tiques a la raíz del workspace
tipo: chore
prioridad: P3
estimacion: S
estado: hecho
refiere_a: —
parte_de: —
rama: feature/entrega-2-ol-gt
creado: 2026-11-29
actualizado: 2026-11-29
---

# TQ-047 — Mudanza del registro de tiques a la raíz del workspace

## Objetivo

Separar control de código: la carpeta `tiques/` deja el repo de código
(`AI4Devs-finalproject/`) y pasa a la raíz del workspace, que es documentación
y control. Las herramientas del repo que gestionan tiques la referencian como
`../tiques/`.

## Contexto

- Carpeta movida: `AI4Devs-finalproject/tiques/` → `../tiques/` (48 archivos:
  TQ-001…046, README.md, INDEX.md), trackeada hasta ahora en el repo de código.
- Archivos implicados: `CLAUDE.md`, `.claude/agents/orquestador.md`,
  `.claude/skills/tiques-gestionar/SKILL.md` y su plantilla,
  `docs/procesos/runbook-operacion.md`, `tiques/README.md`.
- Decisión del usuario (2026-11-29): la base del workspace es documentación y
  control; `AI4Devs-finalproject/` queda exclusivamente de código (espeja el
  patrón vnet base/código).

## Contratos públicos

Sin cambios de código. Se eliminan del repo los 48 archivos de `tiques/` y se
actualizan las rutas de referencia a `../tiques/` en los cinco archivos de
documentación/tooling listados arriba. `tiques/README.md` pasa a apuntar a
plantilla, skill y spec vía `../AI4Devs-finalproject/`.

## Tareas

- [x] Mover `tiques/` a la raíz del workspace.
- [x] Actualizar referencias (CLAUDE.md, orquestador, skill, plantilla, runbook,
      README de tiques).
- [x] Verificar: grep sin rutas vivas apuntando a la ubicación vieja; git status
      coherente en ambos repos.
- [x] Sin cambios de código: pint/phpstan/pest no aplican (solo documentación y
      movimiento de carpeta).

## Criterios de aceptación

- [x] Ninguna referencia viva del repo de código apunta a `tiques/` local (solo
      quedan las históricas del CHANGELOG y las bitácoras de tiques cerrados).
- [x] `../tiques/INDEX.md` accesible desde el repo de código y actualizado con
      este tique.

## Bitácora

| Fecha | Estado | Nota |
|-------|--------|------|
| 2026-11-29 | abierto | Creado por decisión del usuario: base = documentación y control. |
| 2026-11-29 | hecho | Mudanza + referencias verificadas con grep; commit `a6a466a` (0.37.1) en `feature/entrega-2-ol-gt`, empujado a origin. |
| 2026-11-29 | hecho | **Revertida por decisión del usuario**: la ruta base resultó temporal — `tiques/` regresa DENTRO del repo de código (su ubicación original) con los tiques nuevos TQ-048..050, referencias vueltas a `tiques/` y el repo base destrackea la carpeta. La mudanza y su reversa quedan como registro; la lección: no re-ubicar la carpeta sin confirmar la permanencia de la base. |

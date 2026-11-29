---
id: TQ-048
titulo: Exportaciones CSV/XLSX de inscritos y resultados
tipo: plan
prioridad: P1
estimacion: L
estado: hecho
refiere_a: ISSUE-079, ISSUE-066 (heredadas), criterio de ISSUE-128
parte_de: —
rama: feature/entrega-2-ol-gt
creado: 2026-11-29
actualizado: 2026-11-29
---

# TQ-048 — Exportaciones CSV/XLSX de inscritos y resultados

## Objetivo

El organizador exporta los listados que hoy reconstruye a mano: inscritos (con los filtros
vigentes del gestor) y clasificación, en CSV y XLSX, con columnas configurables. Las
exportaciones con PII quedan registradas (RNF-16) y la PII solo sale para quien tenga la
habilidad elevada del directorio (RF-67).

## Contexto

- SPEC: RF-67 (§3.14), RNF-13/16, invariante de PII (§INV), criterio pendiente de ISSUE-128
  ("exportación de inscritos accesible desde el listado"). ADR-017 delimita PDF (planillas);
  ISSUE-079 = CSV/XLSX.
- Código existente: `app/Actions/Registration/ListEntries.php` (filtros del gestor),
  `app/Actions/Results/ListEventClassification.php` (ranking del panel), openspout ya usado
  por el importador (`app/Actions/Imports/`), permisos `entries.view/manage`,
  `directory.write`, `results.view`.
- Sin activitylog en el stack: "exportación registrada" exige tabla propia.

## Fases

- [x] [TQ-049](TQ-049-exportar-inscritos.md) — Exportación de inscritos (CSV/XLSX) desde el gestor
- [x] [TQ-050](TQ-050-exportar-resultados.md) — Exportación de resultados (clasificación) CSV/XLSX sin PII

## Siguiente paso

Plan completo: las dos fases cerradas (0.38.0 y 0.39.0). Siguientes de F3 según backlog:
exportaciones asíncronas/RF-59 (DEFER), observabilidad (ISSUE-099/100/103), branding (ISSUE-053).

## Bitácora

| Fecha | Estado | Nota |
|-------|--------|------|
| 2026-11-29 | abierto | Creado: corte en 2 fases aprobado por el usuario. |
| 2026-11-29 | en-curso | Arranca TQ-049. |
| 2026-11-29 | en-curso | TQ-049 cerrado: 555/555, commit 6dc9097 (0.38.0). Arranca TQ-050. |
| 2026-11-29 | hecho | TQ-050 cerrado: 561/561, commit e4b876c (0.39.0). Plan completo: exportaciones de inscritos (PII condicional a directory.write) y de resultados (público-seguras) con registro común en `exports`. DEFERs en las bitácoras de cada fase. |

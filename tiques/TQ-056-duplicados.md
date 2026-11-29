---
id: TQ-056
titulo: Detección y fusión auditada de personas duplicadas (RF-24)
tipo: feature
prioridad: P1
estimacion: L
estado: hecho
refiere_a: ISSUE-059 (RF-24) — heredada
parte_de: TQ-054
rama: feature/entrega-2-ol-gt
creado: 2026-11-29
actualizado: 2026-11-29
---

# TQ-056 — Detección y fusión auditada de personas duplicadas (RF-24)

## Objetivo

El directorio detecta candidatas a duplicado (mismo documento, o mismo nombre
y nacimiento) y fusiona la duplicada en la canónica reasignando sus
referencias — con conflicto de inscripción en el mismo evento rechazado con
mensaje accionable y TODO registro en una tabla de auditoría (RNF-16).

## Contexto

- `entries` tiene UNIQUE (event_id, person_id) e INV-04; `accounts` es 1:1 con
  persona (cascade); `team_user` tiene UNIQUE (team_id, person_id).
- Los resultados cuelgan de `entries`: siguen a la inscripción.

## Contratos públicos

- `FindDuplicateCandidates`: pares (canónica/duplicada sugerida) por documento
  exacto o nombre+nacimiento exactos.
- `MergePersons(canonicalUlid, duplicateUlid, actor)`: transaccional;
  reasigna entries sin conflicto, descarta memberships duplicados, elimina la
  persona duplicada (y su cuenta, con confirmación explícita en la UI) y deja
  fila de auditoría.
- Migración `person_merges`: quién, cuándo, canónica (FK) y snapshot de la
  duplicada (documento y nombre en texto — la evidencia del registro).
- Pantalla del directorio con permiso de lectura; fusionar exige
  `directory.write` con tcConfirm.

## Tareas

- [x] Prueba roja: candidatos, fusión, conflicto, auditoría, permisos, reversibilidad.
- [x] Migración + modelo + Actions + pantalla + ruta.
- [x] Verificar: ./vendor/bin/pint && ./vendor/bin/phpstan analyse && ./vendor/bin/pest
- [x] DETENERSE: presentar los cambios para revisión y sugerir mensaje de commit;
      no continuar con otra actividad sin aprobación

## Criterios de aceptación

- [x] Los candidatos salen por documento y por nombre+nacimiento (prueba).
- [x] La fusión reasigna inscripciones y respeta resultados (prueba).
- [x] Conflicto (ambas inscritas en el mismo evento) → ValidationException con
      el evento nombrado y NADA persistido (prueba).
- [x] Auditoría: fila en `person_merges` con actor, canónica y snapshot (prueba).
- [x] Fusionar exige `directory.write`; ver exige `directory.view` (pruebas).
- [x] Migración reversible probada.

## Bitácora

| Fecha | Estado | Nota |
|-------|--------|------|
| 2026-11-29 | abierto | Creado como fase 2 de TQ-054; arranca al cerrar TQ-055. |
| 2026-11-29 | hecho | Roja primero (10 pruebas) → verde. Decisiones: (1) la señal por nombre+nacimiento SIEMPRE pasa por tcConfirm (homónimos posibles); la de documento también (misma confirmación); (2) el conflicto se comprueba ANTES de la transacción: ambas inscritas en el mismo evento romperían el UNIQUE (event_id, person_id) — mensaje con el evento nombrado, nada persistido; (3) la cuenta de acceso de la duplicada muere con ella (cascade del esquema): advertido en el badge y el texto de confirmación (la transferencia de cuentas queda DEFER); (4) auditoría con SNAPSHOT de la duplicada (documento y nombre en texto): la fila desaparece, la evidencia queda; (5) el actor se resuelve dentro de la Action (auth) porque la regla Pest Arch prohíbe `App\Models` en Livewire; (6) memberships: la fila redundante contra la canónica se descarta antes de reasignar (UNIQUE (team_id, person_id) a salvo). Bugs propios cazados por las pruebas: la deduplicación de pares debe acumularse contra el mapa global (un par documento+nombre contaba dos veces) y la iteración de duplicadas debe hacerse sobre la colección ORDENADA. Verificación: Pint ✔, Larastan 0 ✔, Pest **588/588** (10 nuevas). |

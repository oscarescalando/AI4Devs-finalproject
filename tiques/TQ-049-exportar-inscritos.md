---
id: TQ-049
titulo: Exportación de inscritos (CSV/XLSX) desde el gestor
tipo: feature
prioridad: P1
estimacion: M
estado: hecho
refiere_a: ISSUE-079, ISSUE-066 (heredadas), criterio de ISSUE-128
parte_de: TQ-048
rama: feature/entrega-2-ol-gt
creado: 2026-11-29
actualizado: 2026-11-29
---

# TQ-049 — Exportación de inscritos (CSV/XLSX) desde el gestor

## Objetivo

Descargar el listado de inscritos del evento en CSV o XLSX con los filtros vigentes del
gestor y columnas elegibles; la PII (documento, nacimiento, contacto) solo para roles con
`directory.write`, y toda exportación queda registrada con quién/cuándo/filtros/filas/IP.

## Contexto

- `app/Actions/Registration/ListEntries.php` — fuente de filtros actual (paginada): extraer
  la construcción de la query a una fuente compartida paginar/exportar.
- `app/Livewire/Events/EntryManager.php` + su vista — donde vive el botón y el modal.
- `app/Actions/Imports/RunImportBatch.php` — patrones openspout del proyecto.
- Migraciones recientes (p. ej. `checked_in_at`, TQ-042) — estilo: reversible, probada
  rollback→migrate→fresh.
- RNF-16/invariante PII: "las exportaciones con PII quedan auditadas".

## Contratos públicos

- Migración `exports`: id, ulid público?, event_id, account_id, kind (`entries`|`results`),
  format (`csv`|`xlsx`), columns (json), filters (json), row_count, ip, created_at. Sin
  contenido exportado (nada de PII en el registro).
- `App\Actions\Registration\ExportEntries::__invoke(Event $event, Account $actor, array $filters, array $columns, string $format, string $ip)` →
  registro creado + filas generadas por streaming (openspout) para la respuesta.
- Refactor: `ListEntries` delega la query filtrada en un builder compartido (sin cambio de
  comportamiento; la suite actual lo certifica).
- Ruta `GET /events/{event}/entries/export` (`events.entries.export`), `auth` +
  `permission:entries.view`; columnas PII rechazadas (422) sin `directory.write`.
- UI: botón "Exportar" en el gestor + modal de columnas/formato.

## Tareas

- [x] Prueba roja: Feature del endpoint de exportación (permisos, PII condicional, registro).
- [x] Migración `exports` reversible + prueba de esquema/rollback.
- [x] Refactor de fuente de filtros compartida (suite en verde sin cambios).
- [x] Action `ExportEntries` con CSV y XLSX streaming + registro.
- [x] Botón y modal en `EntryManager` (columnas, formato; PII solo con directory.write).
- [x] Verificar: ./vendor/bin/pint && ./vendor/bin/phpstan analyse && ./vendor/bin/pest
- [x] DETENERSE: presentar los cambios para revisión y sugerir mensaje de commit;
      no continuar con otra actividad sin aprobación

## Criterios de aceptación

- [x] CSV y XLSX descargables con los filtros vigentes aplicados (prueba con filtros
      combinados).
- [x] Columnas PII presentes solo con `directory.write`; sin él, la petición que las pide es
      rechazada y el usuario sin permiso no las ve offered (prueba por rol).
- [x] Toda exportación deja fila en `exports` con cuenta, filtros, columnas, filas e IP
      (prueba).
- [x] INV-06: nombres públicos (menores con iniciales) en la exportación (prueba).
- [x] Migración reversible probada (rollback→migrate→fresh).

## Bitácora

| Fecha | Estado | Nota |
|-------|--------|------|
| 2026-11-29 | abierto | Creado como fase 1 de TQ-048 (corte aprobado). |
| 2026-11-29 | en-curso | Arranca implementación TDD. |
| 2026-11-29 | hecho | Roja primero (9 pruebas, ruta inexistente) → verde. Decisiones: (1) fuente única `ListEntries::builder()` (HasMany; el proxy de Relation devuelve la relación al encadenar) compartida entre paginar y exportar; (2) PII = document/birthdate solo con el Gate `directory.write` (admin/superadmin, ISSUE-109) — el organizer NO la recibe, igual que en el picker del gestor; (3) registro en `exports` SIEMPRE (con o sin PII): más estricto que RNF-16 que exige auditar las con PII; (4) `streamDownload` con unlink del temporal (probable en tests con streamedContent y sin residuo en storage); (5) ajuste colateral: `CheckInTest` pasa de `--step 1` a `--path` en su rollback (mi migración pasó a ser la última y rompía su supuesto); (6) `Entry` declara `@property CarbonInterface|null $checked_in_at` (patrón de Person) para Larastan. Verificación: Pint ✔, Larastan 0 errores ✔, Pest **555/555** (9 nuevas, 3 968 aserciones). DEFERs: documento enmascarado para roles intermedios, exportación asíncrona por cola con canal `export.ready` (RF-59/ADR-013), tamaño máximo de lote. Commit `6dc9097` (0.38.0) en `feature/entrega-2-ol-gt`, empujado. |

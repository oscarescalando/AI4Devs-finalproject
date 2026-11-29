---
id: TQ-055
titulo: Rangos de dorsal por carrera (RF-29)
tipo: feature
prioridad: P1
estimacion: M
estado: hecho
refiere_a: ISSUE-063 (RF-29) — heredada
parte_de: TQ-054
rama: feature/entrega-2-ol-gt
creado: 2026-11-29
actualizado: 2026-11-29
---

# TQ-055 — Rangos de dorsal por carrera (RF-29)

## Objetivo

Cada carrera (la distancia) define su bloque de dorsales [desde–hasta]; el
siguiente dorsal libre se calcula dentro del bloque — saltando las ocupadas del
evento — y el rango agotado se rechaza con mensaje accionable. Sin rango, la
secuencia global (MAX+1) no cambia.

## Contexto

- `NextEntryBib` (sugerencia), `CreateEntry::bib()` (alta) y
  `AnalyzeImportFile` (propuesta del importador) eran globales.
- La distancia vive en la carrera (TQ-025): el rango es UNO por carrera.
- La pantalla de importación ya exige carrera/oleada ANTES de analizar.

## Contratos públicos

- Migración reversible `bib_ranges` (UNIQUE race_id, CHECK desde ≤ hasta).
- `NextEntryBib(eventUlid, ?raceUlid)`: siguiente libre del bloque o global.
- `CreateEntry::bib()` con la carrera del alta; `AnalyzeImportFile` recibe la
  carrera; el gestor de eventos edita el rango (dos campos por carrera).

## Tareas

- [x] Prueba roja: rango, salto de ocupadas, agotado, alta, sugerencia,
      importador, edición y reversibilidad.
- [x] Migración + modelo + `Race::bibRange()`.
- [x] NextEntryBib/CreateEntry/AnalyzeImportFile/EventList/gestos de UI.
- [x] Verificar: ./vendor/bin/pint && ./vendor/bin/phpstan analyse && ./vendor/bin/pest
- [x] DETENERSE: presentar los cambios para revisión y sugerir mensaje de commit;
      no continuar con otra actividad sin aprobación

## Criterios de aceptación

- [x] El siguiente libre respeta el bloque y salta las ocupadas del evento (INV-03).
- [x] Rango agotado → ValidationException accionable.
- [x] Sin rango → comportamiento global sin cambios (regresión).
- [x] Alta, sugerencia del gestor (respeta edición manual) e importador usan el rango.
- [x] El gestor de eventos guarda/quita el rango; desde > hasta se rechaza.
- [x] Migración reversible probada.

## Bitácora

| Fecha | Estado | Nota |
|-------|--------|------|
| 2026-11-29 | hecho | Cerrado el mismo día de su creación (fase 1 de TQ-054). Roja primero (8 pruebas) → verde. Decisiones: (1) el rango es por CARRERA (la spec dice "por distancia/categoría": la dimensión categoría queda DEFER — la distancia ya vive en la carrera); (2) "sin huecos forzados" = siguiente libre ascendente saltando las ocupadas DEL EVENTO (la unicidad es del evento, INV-03); el agotado NO desborda a otro bloque: se rechaza; (3) un dorsal PEDIDO explícitamente no se fuerza al rango (el operador manda; solo el automático lo respeta); (4) la sugerencia del gestor re-calcula al cambiar de carrera salvo edición manual (flag `bibTouched`). **Bug preexistente corregido**: `validate()` descarta subclaves sin regla — el `id` de carrera nunca sobrevivía y `UpdateEvent` recreaba las carreras con ids nuevos en cada edición (invisible sin oleadas; con ellas, error falso "retira las oleadas primero"); regla `races.*.id` añadida para que sobreviva. Hallazgo de flujo: `AnalyzeImportFile` ya podía recibir la carrera porque la pantalla la exige antes de analizar. Verificación: Pint ✔, Larastan 0 ✔, Pest **578/578** (8 nuevas). |

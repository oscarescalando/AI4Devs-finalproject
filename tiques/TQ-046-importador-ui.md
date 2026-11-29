---
id: TQ-046
titulo: "Carga, previsualización fiel y ejecución por lotes"
tipo: feature
prioridad: P1
estimacion: L
estado: hecho
refiere_a: ISSUE-166
parte_de: TQ-045
rama: feature/entrega-2-ol-gt
creado: 2026-11-28
actualizado: 2026-11-28
---

# TQ-046 — Carga, previsualación fiel y ejecución por lotes

## Objetivo

Pantalla de importación en el panel del evento: subir .xlsx/.csv, mapear columnas, ver el
veredicto POR FILA antes de ejecutar (nueva/existente/duplicado/error con motivo), ejecutar por
lotes transaccionales reutilizando las Actions existentes y reportar el resultado por fila.

## Contexto

- Lectura streaming con openspout (composer nuevo permitido); archivos a storage/import
  (ignorado) y borrados tras procesar; límite configurable (default 2 MB / 5000 filas).
- Reusar: CreatePerson (documento único), CreateEntry (categoría automática CategoryMatch,
  dorsal auto o columna), ListPersons para detectar existentes.
- Permisos: entries.manage + directory.write para crear personas; 403 probado.

## Tareas

- [x] Acción de análisis: leer archivo, mapear columnas (autodetección por encabezados
      es/nl), devolver filas con veredicto SIN ejecutar; archivo queda referenciado por token.
- [x] UI (Volt/clase según convención): pasos carga → mapeo → previsualización paginada con
      badges de veredicto → ejecución con progreso → informe final (ok/error por fila).
- [x] Ejecución: lotes de 50 transaccionales; lote fallido reportado sin romper anteriores;
      dorsal auto continúa la secuencia; resumen con contadores.
- [x] Pruebas: fixture sintético (nuevas/existentes/duplicados/errores de formato), límites,
      403, sin archivos residuales; E2E del flujo por Livewire.
- [x] Verificar: ./vendor/bin/pint && ./vendor/bin/phpstan analyse && ./vendor/bin/pest
- [ ] DETENERSE: presentar los cambios para revisión y sugerir mensaje de commit;
      no continuar con otra actividad sin aprobación

## Criterios de aceptación

- [x] ISSUE-166 completa: previsualización fiel y lotes transaccionales probados.

## Bitácora

| Fecha | Estado | Nota |
|-------|--------|------|
| 2026-11-28 | abierto | Creado como fase del plan TQ-045 |
| 2026-11-28 | en-curso | Delegado a subagent (orquestador) |
| 2026-11-28 | hecho | Verificado por el orquestador: Pint ✓ · Larastan 8 con 0 errores · Pest 546/546 (14 nuevas) · audit limpio · storage sin residuos · humo 302. Semántica de lote robusta: transacción por lote + savepoint por fila (validación deshace SOLO la fila); TOCTOU de dorsal probado; previsualización usa las MISMAS reglas (rules() públicas); PII solo enmascarada en estado Livewire y archivo releído del disco; personas nuevas exigen directory.write (organizer solo existentes). Diferidos: CSV descargable de errores, equipos masivos, progreso por lote en requests separadas |

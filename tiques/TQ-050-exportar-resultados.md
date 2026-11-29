---
id: TQ-050
titulo: Exportación de resultados (clasificación) CSV/XLSX sin PII
tipo: feature
prioridad: P1
estimacion: S
estado: hecho
refiere_a: ISSUE-079 (heredada), ISSUE-128
parte_de: TQ-048
rama: feature/entrega-2-ol-gt
creado: 2026-11-29
actualizado: 2026-11-29
---

# TQ-050 — Exportación de resultados (clasificación) CSV/XLSX sin PII

## Objetivo

Descargar la clasificación del evento (panel, `results.view`) en CSV/XLSX con columnas
público-seguras (posición, dorsal, nombre público, equipo, categoría, tiempos, estado) — sin
PII en ninguna variante — y registro en `exports`.

## Contexto

- `app/Actions/Results/ListEventClassification.php` — fuente del ranking del panel.
- Reutiliza la migración `exports` y los patrones de TQ-049 (Action + streaming openspout).
- RF-59 completo (result_publications versionadas + exportación asíncrona por cola con canal
  `export.ready`, ADR-013/017) queda DEFER: esta fase es la exportación síncrona de RF-67.

## Contratos públicos

- `App\Actions\Results\ExportResults::__invoke(Event $event, Account $actor, string $format, string $ip)` →
  registro en `exports` (kind `results`) + stream CSV/XLSX.
- Ruta `GET /events/{event}/results/export` (`events.results.export`), `auth` +
  `permission:results.view`.
- Botón en el tablero/ranking del panel.

## Tareas

- [x] Prueba roja: Feature del endpoint (permisos, contenido, sin PII, registro).
- [x] Action `ExportResults` + ruta + botón.
- [x] Verificar: ./vendor/bin/pint && ./vendor/bin/phpstan analyse && ./vendor/bin/pest
- [x] DETENERSE: presentar los cambios para revisión y sugerir mensaje de commit;
      no continuar con otra actividad sin aprobación

## Criterios de aceptación

- [x] CSV/XLSX con la clasificación y su orden (prueba de contenido y primeras filas).
- [x] Ninguna columna PII en ninguna variante (prueba negativa sobre el contenido).
- [x] Registro en `exports` con kind results (prueba).
- [x] 403 para roles sin `results.view` (prueba).

## Bitácora

| Fecha | Estado | Nota |
|-------|--------|------|
| 2026-11-29 | abierto | Creado como fase 2 de TQ-048 (corte aprobado); arranca al cerrar TQ-049. |
| 2026-11-29 | hecho | Roja primero (6 pruebas, ruta inexistente) → verde. Decisiones: (1) refactor de `ListEventClassification`: query del tablero extraída a `board()` privado + `allRows()` público sin paginar — tablero y exportación comparten la MISMA fuente (INV-07 intacto: cero cálculo); (2) columnas público-seguras FIJAS (sin configuración): no hay nada sensible que filtrar y el archivo siempre sale igual; (3) botones CSV/Excel directos en la cabecera del ranking (enlaces GET con filtros vigentes, sin JS); (4) misma mecánica de archivo temporal + `exports` (kind `results`) que TQ-049. Verificación: Pint ✔, Larastan 0 errores ✔ (un ajuste `array_values` para el tipo `list`), Pest **561/561** (6 nuevas, 4 002 aserciones). Commit `e4b876c` (0.39.0) en `feature/entrega-2-ol-gt`, empujado. |

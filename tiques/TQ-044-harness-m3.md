---
id: TQ-044
titulo: "Comando de ensayo M3 + métricas + acta"
tipo: test
prioridad: P1
estimacion: L
estado: hecho
refiere_a: ISSUE-152, ISSUE-146
parte_de: TQ-043
rama: feature/entrega-2-ol-gt
creado: 2026-11-28
actualizado: 2026-11-28
---

# TQ-044 — Comando de ensayo M3 + métricas + acta

## Objetivo

`php artisan ensayo:m3`: siembra un evento de 300, abre 4 estaciones (HTTP real con tokens
device:marks), simula la carrera (llegadas escalonadas con timestamps coherentes), corta la red
de una estación 10 "minutos" (escala configurable — default real 10 min, flag --fast para CI),
reenvía lotes duplicados y mide; escribe el acta con las métricas.

## Tareas

- [x] Comando con flags {--fast} {--event=} {--stations=4} {--runners=300}: crea evento
      sintético dedicado (nunca el demo), tokens por estación, ejecuta el plan de carrera.
- [x] Simulación de estaciones: cliente HTTP real (Laravel Http) contra /api/v1 con lotes de
      50; estación A pierde red 10 min (buffer en memoria + sync posterior); reenvíos de lotes
      completos (idempotencia INV-02); captura cruzada del mismo dorsal por dos estaciones
      (dobles por client_mark_id DISTINTO — el motor toma MIN).
- [x] Métricas: marcas esperadas vs persistidas (0 perdidas), client_mark_id únicos (0
      duplicadas por reenvío), dobles intencionales contados como efectivas MIN, latencia
      POST→results.actualizado p50/p95 (con horizon real), clasificación final conciliada.
- [x] Acta docs/analisis/ensayo-m3-<Ymd-His>.md: condiciones, tabla de métricas, verdes/rojos,
      artefactos (backup previo sugerido), firma pendiente del product owner.
- [x] Prueba Pest que corre la versión --fast (tiempos comprimidos) como regresión del
      contrato del ensayo.
- [x] Verificar: ./vendor/bin/pint && ./vendor/bin/phpstan analyse && ./vendor/bin/pest
- [ ] DETENERSE: presentar los cambios para revisión y sugerir mensaje de commit;
      no continuar con otra actividad sin aprobación

## Criterios de aceptación

- [x] Corrida completa local con acta VERDE (0 perdidas, 0 duplicadas, p95 < 2 s) y la
      versión --fast en la suite.

## Bitácora

| Fecha | Estado | Nota |
|-------|--------|------|
| 2026-11-28 | abierto | Creado como fase del plan TQ-043 |
| 2026-11-28 | en-curso | Delegado a subagent (orquestador) |
| 2026-11-28 | hecho | Verificado por el orquestador: Pint ✓ · Larastan 8 con 0 errores · Pest 532/532 (regresión --fast de 11 s en la suite). ENSAYO REAL VERDE 10/10: 302 marcas, 0 perdidas, 0 duplicadas (100 reenvíos → duplicate), corte de 600 s con buffer y sync, dobles cruzados resueltos por MIN, conciliación 300/300, p95 1797 ms < 2000 (margen estrecho — anotado para ISSUE-152). BONUS: el ensayo destapó y corrigió (roja primero) un bug REAL del motor (INV-07): TIMESTAMPDIFF truncaba y perdía 1000 ms cuando la fracción de la llegada < la de la salida. Acta real en docs/analisis/ensayo-m3-20261128-151145.md (firma humana pendiente) |

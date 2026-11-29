---
id: TQ-057
titulo: Seeder con demo completa (llegadas, check-in y rango de dorsales)
tipo: feature
prioridad: P2
estimacion: M
estado: hecho
refiere_a: ISSUE-155 (heredada, datos sintéticos), soporte de demo de ISSUE-163/165/166
parte_de: —
rama: feature/entrega-2-ol-gt
creado: 2026-11-29
actualizado: 2026-11-29
---

# TQ-057 — Seeder con demo completa (llegadas, check-in y rango de dorsales)

## Objetivo

`migrate:fresh --seed` deja el evento demo LISTO PARA VER: llegadas del día en que corre el
seeder (marcas + recálculo → ranking público con datos), check-in parcial para los
contadores del tablero de salidas y rango de dorsales 100–500 en la carrera principal.

## Contexto

- `DatabaseSeeder` siembra configuración + 114 inscritos pero dejaba marcas/resultados/
  check-in en cero y sin `bib_ranges` (hallazgo 29/11 al pedirlo el usuario).
- Oleadas ya siembran `actual_start_at` con ms → el net es calculable.
- Tests que ya siembran `DatabaseSeeder` (Broadcasting/Chaos) deben seguir en verde.

## Contratos públicos

- `bib_ranges`: 21K con 100–500 (la 10K queda en secuencia global, documentado).
- Llegadas: ~60% de los inscritos individuales + 2 equipos, deterministas por dorsal,
  `captured_at` = salida real de SU oleada + duración según distancia; después
  `RecalculateEventResults` (ranking público poblado).
- Check-in: ~70% (regla determinista) para los KPI Confirmados del tablero.
- Sin PII nueva, todo sintético e idempotente bajo `migrate:fresh`.

## Tareas

- [x] Prueba roja: el seeder deja marcas/resultados/check-in/rango con las relaciones correctas.
- [x] Implementar en `DatabaseSeeder` (bloque "día de carrera sembrado").
- [x] Verificar: ./vendor/bin/pint && ./vendor/bin/phpstan analyse && ./vendor/bin/pest
- [x] DETENERSE: presentar los cambios para revisión y sugerir mensaje de commit;
      no continuar con otra actividad sin aprobación

## Criterios de aceptación

- [x] Tras el seed hay marcas > 0 con resultados equivalentes (una fila por llegada) y el
      ranking público muestra llegadas (prueba).
- [x] Todas las marcas caen en la fecha del evento (el día del seed) y su net es positivo.
- [x] Check-in parcial y rango 100–500 presentes (prueba).
- [x] La suite existente que siembra `DatabaseSeeder` sigue en verde.

## Bitácora

| Fecha | Estado | Nota |
|-------|--------|------|
| 2026-11-29 | abierto | Creado a pedido del usuario: "datos para poder ver en la principal datos de llegada". |
| 2026-11-29 | hecho | Roja primero (2 pruebas) → verde. Decisiones: (1) llegadas ~60% de los individuales + 2 equipos, deterministas por dorsal (mismo seed = misma carrera), `captured_at` = salida real de SU oleada + duración por distancia; (2) check-in ~70%; (3) rango 100–500 SOLO en la 21K (la 10K queda en secuencia global, documentado); (4) hallazgo: 18 tests contaban marcas/resultados en absoluto con el seeder → el bloque queda tras `TC_DEMO_DAY_OF_RACE` (true por defecto, false en phpunit.xml, catálogo en .env.example). Verificación: Pint ✔, Larastan 0 ✔, Pest **594/594** (2 nuevas). |

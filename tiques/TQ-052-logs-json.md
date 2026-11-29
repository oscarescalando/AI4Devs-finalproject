---
id: TQ-052
titulo: Logs estructurados JSON con contexto de request (ISSUE-099)
tipo: feature
prioridad: P1
estimacion: M
estado: hecho
refiere_a: ISSUE-099 (heredada), RNF-24
parte_de: TQ-051
rama: feature/entrega-2-ol-gt
creado: 2026-11-29
actualizado: 2026-11-29
---

# TQ-052 — Logs estructurados JSON con contexto de request

## Objetivo

Toda línea de log del sistema es JSON parseable con contexto técnico de la petición (id
corto de request, método, ruta, evento ULID cuando aplique, cuenta por id interno) — sin PII
jamás — y los errores de operación van a un canal propio separado.

## Contexto

- `config/logging.php` hoy es el stock (single, sin JSON).
- Puntos de log existentes: `RunImportBatch` (error de importación sin PII), broadcast
  best-effort (ShouldRescue, TQ-019), ensayo M3. Migrar a contexto estructurado.
- `.env.example` como catálogo (LOG_*).
- Middleware del panel: ver `bootstrap/app.php`.

## Contratos públicos

- Canal `app`: daily + `Monolog\JsonFormatter`; canal `errors`: daily JSON separado
  (nivel error). Stack por defecto sobre `LOG_STACK`.
- `App\Support\LogContext` (singleton): contexto técnico acumulado por petición.
- Procesador Monolog que inyecta ese contexto en cada registro (extra).
- Middleware web que fija request_id/método/ruta/evento/cuenta.
- `RunImportBatch` y demás `Log::` a eventos estructurados (nombre con punto + contexto);
  errores de operación por el canal `errors`.

## Tareas

- [x] Prueba roja: JSON parseable + contexto en cada línea + sin PII + canal errors separado.
- [x] Canales y procesador + `LogContext` + middleware registrado.
- [x] Migrar los puntos de log existentes a eventos estructurados.
- [x] `.env.example` al día.
- [x] Verificar: ./vendor/bin/pint && ./vendor/bin/phpstan analyse && ./vendor/bin/pest
- [x] DETENERSE: presentar los cambios para revisión y sugerir mensaje de commit;
      no continuar con otra actividad sin aprobación

## Criterios de aceptación

- [x] Una línea del canal `app` es JSON válido con nivel, mensaje y contexto (prueba).
- [x] Cada línea de una petición HTTP lleva request_id + método + ruta; en rutas de evento,
      el ULID; autenticado, el id interno de la cuenta (prueba).
- [x] Sin PII: documento, correo, nombre y nacimiento jamás en las líneas (prueba negativa).
- [x] Los errores de operación escriben en el canal `errors` separado (prueba).

## Bitácora

| Fecha | Estado | Nota |
|-------|--------|------|
| 2026-11-29 | abierto | Creado como fase 1 de TQ-051 (corte aprobado). |
| 2026-11-29 | en-curso | Arranca implementación TDD. |
| 2026-11-29 | hecho | Roja primero (4 pruebas: clases inexistentes) → verde. Decisiones: (1) canales `app` (daily 14 d) y `errors` (daily 30 d, nivel error) ambos JSON con el procesador — el stack por defecto pasa a `app` vía `LOG_STACK`; (2) `LogContext` singleton + `BindLogContext` en web Y api (la estación también correlaciona), return type Symfony Response (el primero `Illuminate\Http\Response` rompía las JsonResponse de la API — 31 tests rojos que lo cazaron); (3) el ULID del evento se toma de `route('event')` como cadena de 26 o modelo enlazado; (4) `import.aborted` en canal `errors` con reason+event_ulid, sin PII; (5) excepciones NO se desvían del canal por defecto (van al JSON de `app` estructurado) — la separación `errors` queda para los puntos de operación que la piden. Verificación: Pint ✔, Larastan 0 ✔, Pest **565/565** (4 nuevas). |

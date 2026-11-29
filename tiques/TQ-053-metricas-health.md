---
id: TQ-053
titulo: Métricas de operación y health checks (RNF-24)
tipo: feature
prioridad: P1
estimacion: M
estado: hecho
refiere_a: RNF-24, ISSUE-100/103 (heredadas)
parte_de: TQ-051
rama: feature/entrega-2-ol-gt
creado: 2026-11-29
actualizado: 2026-11-29
---

# TQ-053 — Métricas de operación y health checks

## Objetivo

El operador ve de un vistazo la salud del día de carrera: latencia de procesado de marcas,
profundidad de la cola de broadcast, actividad de las estaciones (última marca por
dispositivo) y estado del recálculo, más un health check de infraestructura (BD, Redis,
Reverb).

## Contexto

- Reutiliza los logs JSON de TQ-052 (eventos con contexto) para lo derivable.
- Horizon ya expone sus métricas; lo que falta es la vista de operación unificada.
- Riesgo conocido: la introspección exacta de conexiones Reverb puede no ser viable — si no
  lo es, DEFER documentado y métrica proxy (actividad de canales).

## Contratos públicos

- `App\Actions\Ops\GetOpsMetrics` → métricas derivadas del sistema.
- Pantalla mínima del panel con permiso propio (`platform.manage` u otro del catálogo).
- Health check del operador: BD + Redis + Reverb TCP.

## Tareas

- [x] Prueba roja: Action de métricas + ruta/pantalla + health.
- [x] Action + pantalla + permiso.
- [x] Verificar: ./vendor/bin/pint && ./vendor/bin/phpstan analyse && ./vendor/bin/pest
- [x] DETENERSE: presentar los cambios para revisión y sugerir mensaje de commit;
      no continuar con otra actividad sin aprobación

## Criterios de aceptación

- [x] Las métricas reflejan datos reales del sistema (prueba con datos sembrados).
- [x] El health check distingue BD/Redis/Reverb caídos (prueba).
- [x] 403 sin el permiso; invitados al login (prueba).

## Bitácora

| Fecha | Estado | Nota |
|-------|--------|------|
| 2026-11-29 | abierto | Creado como fase 2 de TQ-051 (corte aprobado); arranca al cerrar TQ-052. |
| 2026-11-29 | hecho | Roja primero (5 pruebas: clases inexistentes) → verde. Decisiones: (1) panel POR EVENTO (`/events/{ulid}/ops`, `results.view` — el operador del día) y no global: las métricas de cronometraje son del evento; (2) métricas: marcas 1 h/24 h, edad de la última marca (el pulso), recálculo pendiente = marcas sin fila en `results` (señal de motor atrasado), profundidad de cola global anotada como tal; (3) health best-effort con try/catch y TCP de 0,5 s: un servicio caído es `false`, jamás una excepción; host de Reverb desde `config('reverb.servers.reverb.hostname')` (Larastan prohíbe `env()` fuera de config); (4) sondeo suave 30 s + refresco manual; (5) ajuste: `storage/app/ensayo-tests` ignorado (las actas del ensayo en test se redirigían ahí sin limpiar y un `git add -A` las barrió en f007c8b — se retira el residuo). DEFERs: conexiones exactas de Reverb (sin introspección pública; proxy futuro vía métricas del proceso), panel global multi-evento, latencia p95 continua (el ensayo M3 la mide por corrida). Verificación: Pint ✔, Larastan 0 ✔, Pest **570/570** (5 nuevas). |

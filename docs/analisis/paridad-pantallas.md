# Paridad de las 14 pantallas del panel (ISSUE-140)

> **Tipo:** análisis de paridad · **Refiere:** ISSUE-140 (EP-25), ISSUE-119…139 · **Fecha:** 2026-11-28
> **Fuentes:** [EP-25](../../spec/04-backlog/EP-25-pantallas-livewire.md) (mapeo pantalla → componente → CU → RF), [SRS §6.1](../../spec/02-srs.md) y **el estado REAL del código** en la rama `feature/entrega-2-ol-gt` (rutas verificadas en `routes/web.php`; nombres registrados custodiados por `tests/Feature/Panel/RouteMapTest.php`).

Tabla de paridad formal del panel: cada pantalla del catálogo contra su componente real, con los CU/RF que cubre, su estado y las desviaciones justificadas (referenciando el tique cuya bitácora documentó el DEFER). Es el checklist global que pide ISSUE-140 en su versión de sesión; los recorridos E2E por rol de CI quedan fuera de este documento.

**Criterios de estado**

- **Real:** la pantalla existe con su flujo operativo principal completo (lo que su issue de EP-25 pide en la rebanada construida); puede arrastrar desviaciones menores documentadas.
- **Parcial:** existe y opera, pero con carencias funcionales visibles para el operador (subflujos, filtros o columnas diferidos).
- **Diferida:** no hay pantalla funcional (placeholder declarado o nada).

## Tabla de paridad

| # | Pantalla | Ruta / Componente real | CU del SRS | RF cubiertos | Estado | Desviaciones justificadas |
|---|---|---|---|---|---|---|
| 1 | Login | `/login` · Volt `auth.login` (ISSUE-108) | CU-01 | RF-68 | **Real** | Sin enlace de recuperación de contraseña (ISSUE-044 heredada no traída: el corte no tiene flujo de reset; las cuentas las gestiona el admin). Bloqueo 5/min, remember y solo cuentas activas operativos. |
| 2 | Home / consola | `/home` · Volt `panel.home` (ISSUE-107, TQ-002) | — | RF-02 | **Parcial** | Consola mínima: KPIs globales + próximos eventos con enlace a la vista pública. Faltan los accesos directos por fase a las operativas del evento y los enlaces a estación/liga (ISSUE-120 abierto). |
| 3 | Personas / Cuentas | `/directory/persons` · clase `Directory\PersonManager` (ISSUE-161, TQ-028) | CU-09, CU-10 | RF-21 | **Parcial** | CRUD de personas completo con PII enmascarada (RNF-13) y borrado bloqueado; **sin pestaña de cuentas** (RF-22: invitaciones/roles/estado no tienen pantalla) ni foto/contacto (fuera del esquema v1). RF-23 (buscar para inscribir) cubierto por el picker del gestor de inscripciones (TQ-030). |
| 4 | Organizaciones | `/directory/organizations` · clase `Directory\ManageOrganizations` (ISSUE-110, TQ-003) | CU-08 | RF-17, RF-18 | **Parcial** | CRUD nombre + región con borrado bloqueado y errores por campo; logo y estado no existen en el esquema to-be v1 (RF-17 parcial). Catálogo de regiones sembrado (RF-18). |
| 5 | Equipos | `/directory/teams` · clase `Directory\TeamManager` (ISSUE-161, TQ-028) | CU-11 | RF-19, RF-20 | **Parcial** | CRUD equipo + organización con borrado bloqueado; los miembros (`team_user`) no tienen UI (bitácora TQ-028: «team_user sin UI»). La alineación por evento se resuelve al inscribir el equipo (TQ-039). |
| 6 | Eventos (hub + cierre) | `/events` · clase `Events\EventList` (TQ-025) · `/events/{ulid}` Volt `events.event-hub` (TQ-004) con cierre/reapertura (TQ-034/TQ-037) | CU-03, CU-23 | RF-01…RF-04, RF-56 | **Parcial** | Listado + CRUD con badges de fase, hub con aviso accionable de configuración, cierre con job oficial y reapertura auditada. La **máquina de estados de ISSUE-124 está diferida** (DEFER TQ-024/TQ-026: el estado se edita por lista) y las navegaciones de configuración cuelgan del hub, no de la fila. |
| 7 | Categorías | `/events/{ulid}/categories` · clase `Events\CategoryManager` (TQ-026) | CU-04 | RF-07…RF-10 | **Real** | Validación `min ≤ max` y sin solape por género; recálculo por edad al día del evento con dry-run (TQ-038). El bloqueo por fase (evento finalizado) queda pendiente de la máquina de estados diferida (TQ-026). |
| 8 | Oleadas | `/events/{ulid}/waves` · clase `Events\WaveManager` (TQ-026) | CU-06, CU-07 | RF-13, RF-14 | **Real** | CRUD + reprogramación en bloque transaccional (ISSUE-050, una sola notificación). La columna «Real»/resaltado de salida ≠ programada no se pinta en el editor: la salida real se opera y muestra en Salidas. |
| 9 | Distancias | `/events/{ulid}/distances` · Volt `events.distance-board` (ISSUE-127, TQ-041) | CU-05 | RF-11 | **Real** | Mapa de lectura por carrera — oleadas con hora programada, categorías en uso y KPIs de inscritos/llegadas efectivas — enlazado desde el hub. La distancia vive en el nombre de la carrera (TQ-025: sin `decimal(6,2)`), la edición delega al gestor `?edit` y RF-12 (precios/cupos) queda para la fase SaaS. |
| 10 | Inscripciones (listado, formulario, captura, recálculo) | `/events/{ulid}/entries` · clase `Events\EntryManager` (TQ-030/037/038/039) · captura `/events/{ulid}/arrivals` Volt `events.arrival-capture` (TQ-012) | CU-13, CU-14, CU-15, CU-16, CU-19 | RF-08, RF-26…RF-28, RF-31, RF-32, RF-35, RF-37, RF-38 | **Parcial** | Alta individual y de equipo con categoría automática y dorsal, ajustes acumulables, recategorización con previsualización, planilla PDF y baja lógica reactivable; captura en vivo conectada (la estación offline la reemplaza en meta, TQ-020…023). Faltan: los 10 filtros de RF-35 (hay carrera/categoría/estado + búsqueda), la exportación de inscritos y el estado DSQ (DEFERs TQ-030/TQ-034). |
| 11 | Salidas | `/events/{ulid}/start` · Volt `events.start-board` (TQ-013/TQ-018) | CU-17, CU-18 | RF-15, RF-42 | **Parcial** | Reloj resincronizado cada 60 s (RF-42), marcar/deshacer salida guardando programada ≠ real (RF-15) con reacción WS y sondeo de respaldo; contadores sobre el total de la oleada. El **check-in/confirmaciones de RF-16 (ISSUE-165) sigue en backlog**. |
| 12 | Registros (bitácora + correcciones) | `/events/{ulid}/marks` · Volt `events.mark-log` (TQ-014/TQ-018) | CU-20, CU-21 | RF-45…RF-50, RF-77 | **Parcial** | Bitácora con estados derivados de EffectiveMarks, correcciones 1/2/3 auditadas (append-only, INV-01) y reacción WS con deduplicación por seq. La **foto de llegada vía proxy (ISSUE-136/RF-43) queda para v2** (SRS §6.2: servidor de fotos v2). |
| 13 | Ranking (clasificación en vivo) | `/events/{ulid}/results` Volt `events.result-board` (TQ-015) + pública `/e/{slug}` Volt `public.leaderboard-page` (TQ-032) | CU-22 | RF-51, RF-52, RF-54, RF-55 | **Parcial** | Clasificación panel + pública sin PII (INV-06) con push + resync y modo kiosco. Sin modo de tarjetas «últimas llegadas» (RF-53/ISSUE-138); filas DSQ y exportaciones diferidas (bitácora TQ-015). |
| 14 | Liga (puntos por box + organizaciones) | `/championships` · placeholder Volt `championships.index` (TQ-004) | CU-24, CU-25 | RF-57, RF-58, RF-61, RF-62 | **Diferida** | Sin tablas de liga en v1 (**ADR-015**): la ruta existe para que el mapa y el menú no tengan huecos; los puntos por box y la liga de organizaciones llegan en v2 (ISSUE-139, P2). |

## Resumen

| Estado | Cantidad | Pantallas |
|---|---|---|
| Real | **4** | Login, Categorías, Oleadas, Distancias |
| Parcial | **9** | Home/Consola, Personas, Organizaciones, Equipos, Eventos hub+cierre, Inscripciones, Salidas, Registros, Ranking |
| Diferida | **1** | Liga (v2, ADR-015) |

- **14/14 pantallas tienen ruta real registrada** (verificada por `RouteMapTest`: nombres, permiso por ruta, 404 propia y redirección de invitados): el mapa no tiene rutas fantasma.
- Las desviaciones son los DEFERs ya documentados en las bitácoras de los tiques citados; ninguna contradice un ADR aceptado.
- Los criterios pendientes de ISSUE-140 (recorridos E2E por rol en CI) siguen abiertos y se cierran con las suites Playwright de la entrega.

---

**Firma.** Elaborada el **2026-11-28** sobre el código de la rama `feature/entrega-2-ol-gt` (TQ-041). **Pendiente de revisión y firma del product owner.**

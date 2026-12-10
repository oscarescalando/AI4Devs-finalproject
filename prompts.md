> Detalla en esta sección los prompts principales utilizados durante la creación del proyecto, que justifiquen el uso de asistentes de código en todas las fases del ciclo de vida del desarrollo. Esperamos un máximo de 3 por sección, principalmente los de creación inicial o los de corrección o adición de funcionalidades que consideres más relevantes.

**Nota de contexto:** el proyecto está **construido y operativo hasta la versión 0.45** ([CHANGELOG.md](CHANGELOG.md)): ciclo de vida del evento de punta a punta (configuración → inscripciones → día de carrera offline/tiempo real → correcciones → cierre reversible → PDF/backups), suite de **594 tests Pest** + Playwright E2E en verde y un **ensayo real de sede** con corte de red y cero marcas perdidas ([docs/analisis/](docs/analisis/)). Los prompts que siguen fueron **ejecutados de verdad** en las fases de especificación (Entrega 1), construcción (Entrega 2, tiques TQ-001…TQ-058) y consolidación final; cada uno cita su evidencia (tique, issue del backlog, commit del historial o entrada del CHANGELOG).

**Proyecto:** TDChronos 2.0 · **Autores:** Oscar Ramon Lobo Altuve (oscarescalando@gmail.com) y Gabriel Toro (gabrieltoro77@gmail.com) · **Repositorio:** https://github.com/oscarescalando/AI4Devs-finalproject (rama de la entrega final: `final-project-ol-gt`).

---

## Herramientas, modelos y contexto avanzado

**Asistentes y modelos.** El ciclo se trabajó con dos asistentes de código con agencia (terminal, lectura/escritura de archivos y ejecución de comandos):

- **Claude Code** (Anthropic, modelos Claude) durante la especificación y la construcción: con un **agente orquestador propio** ([.claude/agents/orquestador.md](.claude/agents/orquestador.md)) que delega los cuerpos de trabajo a subagentes con briefs completos, y **skills propios** del repositorio: `commit` (flujo de commit con SemVer + CHANGELOG), `tiques-gestionar` (registro de trabajo), `spec-gestionar` (control de cambios de la spec) y `memoria-gestionar` (memoria entre sesiones).
- **ZCode** (Z.ai, modelo GLM) en las sesiones de consolidación final: empaque de la entrega (readme con credenciales y verificación, este prompts.md y la rama final).

**Contexto avanzado** que se le dio a la IA — la pieza que hizo posible delegar sin perder control:

1. **`spec/` como fuente única de verdad** con identificadores estables (RF/RNF/HU/CU/EP/ISSUE/ADR/G/M/O/INV) que nunca se renumeran: todo prompt de implementación cita los requisitos, ADRs e invariantes que lo acotan.
2. **CLAUDE.md** con el estado vivo del repositorio: arquitectura objetivo, convenciones (Volt funcional para pantallas, clases Livewire para CRUD, Actions `final readonly`, componente → Action → modelo), comandos y reglas de oro.
3. **`tiques/` como registro de trabajo** (TQ-001…TQ-058): un tique por actividad con plantilla única (Objetivo/Contexto/Contratos/Tareas/Criterios), bitácora con hash del commit e índice. **Nada de trabajo sin tique.**
4. **Gates de calidad ejecutables**: Pint → Larastan nivel 8 → Pest (contra MySQL real) → build, en ese orden, replicando el CI ([.github/workflows/ci.yml](.github/workflows/ci.yml)).
5. **Un hook `PreToolUse`** ([.claude/hooks/validate-commit.sh](.claude/hooks/validate-commit.sh)) que **bloquea cualquier commit** con trailers de autoría de IA (Co-Authored-By, «Generated with…») y escanea el stage en busca de secretos: la historia de commits es del equipo, no del modelo.

## Flujo de trabajo con IA (el ciclo real)

1. **SPEC → PLAN → TASKS → BUILD → TEST** por historia/épica ([spec/README.md](spec/README.md) §3): la IA nunca improvisa alcance; toda desviación de la spec exige un ADR nuevo o una enmienda registrada.
2. **Un humano abre el tique** con el plan de la fase (o pide a la IA que lo redacte y lo corrige): objetivo, contratos con la spec, tareas y criterios observables.
3. **El orquestador delega la implementación a un subagente** con un brief que incluye archivos de referencia exactos, convenciones, alcance acotado, pruebas exigidas y la prohibición de commitear; el orquestador (o el humano) **corre los gates y revisa el diff** antes de cerrar.
4. **Una fase = un commit versionado**: mensaje Conventional Commits en español, bump SemVer y entrada en el CHANGELOG (skill `commit`).
5. **El humano valida en el navegador y decide**: el ciclo termina con criterio de negocio, no con el CI en verde como única puerta.

## Criterio humano (decisiones que no tomó la IA)

- **Arranque limpio**: decisión fundacional del equipo — no se migra nada del sistema anterior; la BD nace de migraciones con seeders sintéticos (enmienda al ADR-015). La IA la ejecutó, no la inventó.
- **Enmienda ADR-013 (broadcast best-effort)**: al construir el tiempo real, el equipo decidió que un Reverb caído no debe tumbar la captura de marcas; la desviación se registró como enmienda del ADR, no como silencio en el código.
- **Cierre reversible**: la spec decía cierre irreversible (v1); tras operar el flujo real, el product owner pidió `ReopenEvent` (TQ-037) y el runbook se actualizó — el criterio de operación sobreescribió el diseño inicial, por la vía formal.
- **main intacto por acuerdo**: los 66+ commits de construcción vivieron en la rama de entrega; los merges a `main` los hicieron los humanos con el PR como registro.
- **Ensayar como en la sede**: el equipo no aceptó solo tests sintéticos y pidió un ensayo real (TQ-043/044): 300 inscritos, 4 estaciones, corte de red de 10 min. El ensayo **destapó un bug real del motor** (truncado de milisegundos en `TIMESTAMPDIFF`) que el demo sintético no podía ver — corregido con prueba de regresión roja primero.
- **Paridad firmada**: cada desviación pantalla-a-pantalla contra la spec quedó justificada en tabla y sujeta a revisión del product owner (TQ-041), no asumida por la IA.

## Índice

1. [Descripción general del producto](#1-descripción-general-del-producto)
2. [Arquitectura del sistema](#2-arquitectura-del-sistema)
3. [Tipo de dato / Modelo de datos](#3-modelo-de-datos)
4. [Especificación de la API](#4-especificación-de-la-api)
5. [Historias de usuario](#5-historias-de-usuario)
6. [Tickets de trabajo](#6-tickets-de-trabajo)
7. [Pull requests](#7-pull-requests)

---

## 1. Descripción general del producto

**Prompt 1 (real — Entrega 1, readme de arranque):**

> Redacta `readme.md` con la plantilla AI4Devs (secciones 0–7) para TDChronos 2.0 como sistema nuevo: ficha con los dos autores y sus emails, descripción to-be sin métricas ni defectos de versiones anteriores, instalación limpia (requisitos, docker compose, `.env.example`, `key:generate`, `migrate --seed` con nota explícita de que no se migra nada de versiones anteriores), arquitectura con diagrama mermaid y tabla de componentes, modelo de datos to-be con erDiagram nuevo basado en ADR-015 y SRS §5, API `/api/v1` con OpenAPI (`/time`, leaderboard público sin PII, `POST /events/{e}/timing-marks` idempotente), tres historias de usuario (HU-47, HU-52, HU-49), tres tickets reales del backlog —sustituyendo el ticket de migración ETL por ISSUE-105 de fundaciones— y política de PRs con la DoD G1–G15 como puerta. Enlaza los documentos de `spec/` con rutas relativas y menciona prompts.md.

*Ref:* `readme.md` (commits 1bff889/0e7bb00) · fuentes: `spec/01-prd.md`, `spec/02-srs.md`, `spec/05-dod.md`.

**Prompt 2 (real — TQ-057, v0.44, el seeder que hace la entrega verificable):**

> El seeder debe dejar el evento demo **LISTO PARA VER** al terminar `migrate:fresh --seed`: siembra las llegadas del día en que corre el seeder (~60 % de los inscritos individuales + 2 equipos, deterministas por dorsal, sobre la salida real de cada oleada), ejecuta el recálculo para que el ranking público salga con datos, deja check-in parcial (~70 %) para los KPI del tablero de salidas y el rango de dorsales 100–500 en la 21K. Todo tras el flag `TC_DEMO_DAY_OF_RACE` (true por defecto; false en la suite para no contaminar conteos absolutos).

*Ref:* tique [TQ-057](tiques/TQ-057-seeder-dia-de-carrera.md) · CHANGELOG [0.44.0] · commit dd8f18d.

**Prompt 3 (real — TQ-058, v0.45, navegación pública):**

> Añade navegación pública compartida en toda la superficie (portada `/`, evento `/e/{slug}` y la nueva «Acerca de»): menú superior con marca, Inicio, Acerca de, Iniciar sesión/Ir al panel y conmutador de vista clara reutilizando el mecanismo del panel (`tc.theme` + `.dark`), pie con copyright y año en curso. Portada y clasificación migradas de utilidades oscuras fijas a variables del tema (claro/oscuro real).

*Ref:* tique TQ-058 · CHANGELOG [0.45.0] · commits 53e0511/b4e730b.

---

## 2. Arquitectura del Sistema

**Prompt 1 (real — ISSUE-105, esqueleto del monolito):**

> Monta el esqueleto Laravel 13 + PHP 8.4 del monolito modular (ISSUE-105): `declare(strict_types=1)`, Pint, Larastan nivel 8, Vite + Livewire 4 + Volt + Alpine + Tailwind 4, health check verificable como ejemplo mínimo y reglas de dependencia entre módulos probadas con Pest Arch (componente → Action → modelo; la UI no consume la API — ADR-011/012). Zona horaria `America/Caracas`, IDs públicos ULID con route model binding. La base de datos nace 100 % de migraciones (enmienda ADR-015) con seeders sintéticos y admin bootstrap; nada heredado.

*Ref:* ISSUE-105 de [spec/04-backlog/EP-24-fundaciones-livewire.md](spec/04-backlog/EP-24-fundaciones-livewire.md) · commits f6e3831/2d8a7de · CHANGELOG [0.4–0.6].

**Prompt 2 (real — EP-26, tiempo real con Reverb, tiques TQ-016…019):**

> Infraestructura de tiempo real conforme al ADR-013: Reverb + Redis/Horizon, canales `event.{ulid}.public` (público, sin PII) y `event.{ulid}.ops` (privado) autorizados, eventos de dominio emitidos **tras commit** (`mark.recorded`, `wave.started/undone`, `results.updated`) y sondeo de respaldo de 15 s. El broadcast es **best-effort** (`ShouldRescue`): si Reverb cae, la marca responde 200 y las pantallas degradan a sondeo — registra la enmienda al ADR-013 con el criterio de caos que lo prueba (broker detenido, red intermitente cada 30 s, doble estación).

*Ref:* tiques [TQ-016…019](tiques/INDEX.md) · commits 15fc7c7/6729847/5a315e3 · enmienda ADR-013 · CHANGELOG [0.33.0].

**Prompt 3 (real — EP-27, estación offline, tiques TQ-020…023):**

> Shell de la estación de meta en `/station` (sin sesión): emparejamiento una sola vez con token de dispositivo (ability `device:marks`, `php artisan station:token {ulid}`), captura 100 % local en IndexedDB con `client_mark_id` uuidv7 de cliente, teclado solo (dorsal + Enter; Enter vacío crea huérfana), indicadores permanentes de pendientes y desfase de reloj. Sincronización idempotente por lotes con backoff y reloj por offset contra `GET /time`. Suite E2E Playwright que certifica el ciclo offline completo: capturar sin red, recargar, reconectar y reenviar — cero duplicados (INV-02).

*Ref:* tiques [TQ-020…023](tiques/INDEX.md) · commits d2c2c04/9bf7431/8c7e6ff · ADR-014.

---

## 3. Modelo de Datos

**Prompt 1 (real — ISSUE-157, migraciones del núcleo append-only):**

> Genera las migraciones Laravel (con `down()` reversible) del modelo canónico de [spec/02-srs.md](spec/02-srs.md) §5.1: `persons`+`accounts` (persona ≠ cuenta), `events`/`races`/`waves`/`categories`, `entries` con `UNIQUE (event_id, bib)` y `UNIQUE (event_id, person_id)` + CHECK persona XOR equipo, `timing_marks` **append-only con triggers que rechazan UPDATE/DELETE**, `client_mark_id` UNIQUE con UUIDv7, instantes `datetime(3)` y duraciones `bigint` ms, PK `bigint` + ULID público. Pruebas de esquema escritas antes: recorren `information_schema` y prueban que un UPDATE directo a `timing_marks` es rechazado por la base de datos.

*Ref:* ISSUE-157 · commit 60e051c · pruebas [tests/Feature/Schema/](tests/Feature/Schema/SchemaConstraintsTest.php) · INV-01/03/04.

**Prompt 2 (real — TQ-055, v0.42, dorsales por bloque y bug destapado):**

> Migración reversible `bib_ranges` (UN rango por carrera, CHECK desde ≤ hasta) editable en el gestor: `NextEntryBib` calcula el siguiente libre DENTRO del bloque saltando las ocupadas del evento (INV-03); el rango agotado se rechaza con mensaje accionable; el cálculo alcanza al alta, a la sugerencia del gestor y al importador. Al probarlo sale a la luz un bug preexistente en `UpdateEvent`: `validate()` descarta subclaves sin regla, así que `races.*.id` nunca sobrevivía y la edición recreaba las carreras con ids nuevos — añade la regla para que el id sobreviva, con prueba de regresión.

*Ref:* tique [TQ-055](tiques/TQ-055-bloques-dorsales.md) · CHANGELOG [0.42.0] · commits c9a0fe8 (y corrección del CHANGELOG 0.42).

**Prompt 3 (real — TQ-044, v0.36, el bug que solo un ensayo real puede destapar):**

> El ensayo M3 automatizado destapa que `TIMESTAMPDIFF(SECOND)` trunca y el net pierde 1000 ms cuando la fracción de milisegundos de la llegada es menor que la de la salida real (invisible con el demo, que siembra salidas con `.000`). Escribe primero la **prueba de regresión roja**, corrige el cálculo del net en el motor con ajuste condicional y verifica la conciliación provisional == oficial.

*Ref:* tique [TQ-044](tiques/TQ-044-harness-m3.md) · CHANGELOG [0.36.0] · INV-07.

---

## 4. Especificación de la API

**Prompt 1 (real — ISSUE-156, endpoint idempotente de marcas):**

> Implementa `POST /api/v1/events/{e}/timing-marks`: lotes de hasta 100 marcas en una transacción, idempotencia por `client_mark_id` (reenviar devuelve el mismo resultado), asignación por `(event_id, bib)` con resultado por marca (`assigned` / `orphan` / `duplicate`), auth Sanctum con ability `device:marks`, errores `application/problem+json` y ULIDs. Prueba de extremo a extremo del flujo: lote → duplicado por reenvío → huérfana por dorsal desconocido. La UI no consume esta API (ADR-012): solo la estación y dispositivos.

*Ref:* ISSUE-156 · commit 60e051c · pruebas [tests/Feature/Api/TimingMarksApiTest.php](tests/Feature/Api/TimingMarksApiTest.php).

**Prompt 2 (real — TQ-032, v0.28, kiosco por push y resync por gap):**

> La pantalla pública reacciona **por push** a `mark.recorded` con refetch dirigido (nada se calcula en cliente; resaltado 30 s sellado), `wave.started` también al canal público con cronómetro de carrera, reloj con offset contra `/time` y **resync por gap de seq** con un único refetch (debounce + reconexión). El E2E real debe medir push→fila y reconexión con exactamente 1 refetch. El propio E2E destapa un bug de Livewire 4: un `<script>` antes del div raíz hacía que `wire:id` colgara del script y el morph no actualizara el DOM — muévelo al final de la vista.

*Ref:* tique [TQ-032](tiques/TQ-032-kiosco-reloj-resync.md) · CHANGELOG [0.28.0] · commit 4a39e6a.

**Prompt 3 (real — TQ-044, ensayo M3 contra el sistema real):**

> Comando `ensayo:m3` que monta el escenario completo contra el sistema real: 300 inscritos sintéticos, 4 estaciones con tokens reales por HTTP, **corte de red de 10 minutos** con buffer y sync tardío, reenvío de lotes (idempotencia) y captura cruzada entre estaciones; produce el **acta** en `docs/analisis/` con los criterios del negocio: 0 marcas perdidas, 0 duplicadas, conciliación 300/300 y latencia POST→resultados p95 < 2 s. Versión `--fast` como regresión en la suite.

*Ref:* tique [TQ-044](tiques/TQ-044-harness-m3.md) · acta real [docs/analisis/ensayo-m3-20261128-151145.md](docs/analisis/ensayo-m3-20261128-151145.md) (VERDE 10/10, p95 1797 ms) · CHANGELOG [0.36.0].

---

## 5. Historias de Usuario

**Prompt 1 (real — Entrega 1, mapa de trazabilidad de HUs):**

> Construye el mapa de trazabilidad de historias de usuario: verifica que HU-01…HU-52 de [spec/01-prd.md](spec/01-prd.md) §4 cubran todos los módulos y que cada HU cite sus RF/RNF y su épica; selecciona las tres HU representativas de la entrega (HU-47 estación offline, HU-52 clasificación en vivo, HU-49 correcciones auditadas) y redáctalas con flujo principal, criterios de aceptación y referencias a épicas del backlog.

*Ref:* `readme.md` §5 · `spec/01-prd.md` §4.

**Prompt 2 (real — TQ-056, v0.43, fusión de personas duplicadas):**

> Detección y fusión de personas duplicadas (RF-24): pantalla «Duplicados» del directorio con pares candidatos — mismo documento (señal fuerte) o mismo nombre y nacimiento (señal suave: homónimos posibles) — documento enmascarado y canónica = quien arrastra más inscripciones. La fusión (`directory.write` + confirmación que advierte que la cuenta de la duplicada se elimina) es transaccional: reasigna inscripciones, descarta memberships redundantes, **rechaza ANTES de tocar nada** el conflicto de ambas inscritas en el mismo evento (INV-04) nombrando el evento, y deja auditoría en `person_merges` con actor y snapshot de la duplicada — la fila desaparece, la evidencia queda.

*Ref:* tique [TQ-056](tiques/TQ-056-duplicados.md) · CHANGELOG [0.43.0] · commit 56ee569.

**Prompt 3 (real — TQ-037, v0.31, el cierre se vuelve reversible):**

> El cierre del evento v1 era irreversible; el product owner pide poder reabrir. Implementa `ReopenEvent`: cerrado → live con resultados de vuelta a provisional, permiso `results.publish`, evento `event.reopened` dual (público sin PII + privado) y botón en el hub con confirmación explícita de consecuencias. Actualiza el runbook §3: el cierre ya es reversible. Junto con los ajustes acumulables por inscripción (penalty/bonus/historical con motivo, delta en segundos ±1 decimal → ms) que el motor refleja exactamente en el net.

*Ref:* tiques [TQ-036/037](tiques/INDEX.md) · CHANGELOG [0.31.0] · ISSUE-164.

---

## 6. Tickets de Trabajo

**Prompt 1 (real — Entrega 1, tickets del readme):**

> Sustituye el ticket de migración ETL del histórico del readme §6 —fuera de alcance por el arranque limpio— por un ticket to-be del backlog: toma ISSUE-105 (esqueleto Laravel 13/PHP 8.4 + base de datos por migraciones) de EP-24, ajústala al formato de ticket del readme (tabla Tipo/Prioridad/Estimación/Labels/Depende de + criterios de aceptación) y conserva ISSUE-149 (sincronización idempotente) e ISSUE-137 (clasificación en vivo). Los cinco tickets del readme (ISSUE-105, 137, 149, 156, 157) quedaron **todos hechos**: fundaciones y núcleo (TQ-001…011), clasificación en vivo con push (TQ-015/032) y sync idempotente con E2E offline (TQ-022/023).

*Ref:* `readme.md` §6 · [tiques/INDEX.md](tiques/INDEX.md).

**Prompt 2 (real — TQ-001/TQ-011, el sistema de tiques como control del trabajo):**

> Establece el registro de trabajo por tiques (TQ-NNN): plantilla única con Objetivo/Contexto/Contratos/Tareas/Criterios, bitácora con hash del commit e índice en `tiques/INDEX.md`. Nada de trabajo sin tique; una fase por invocación de subagente; los planes grandes se rebanan en fases entregables — p. ej. TQ-011 «rebanada crítica» del día de carrera: captura de llegadas, tablero de salidas con salida real, bitácora con corrección 1/2/3 y ranking del panel, en una sola pasada contra el sistema real, cada fase con su commit versionado.

*Ref:* [tiques/README.md](tiques/README.md), [tiques/INDEX.md](tiques/INDEX.md) (TQ-001…TQ-058) · skill `.claude/skills/tiques-gestionar`.

**Prompt 3 (real — TQ-041, v0.34, paridad de pantallas firmada):**

> Cierra F2 con la **tabla de paridad de pantallas firmada** en `docs/analisis/paridad-pantallas.md`: 14 pantallas reales (configuración, directorio, inscripciones, salidas, bitácora, resultados, operación…), cada desviación contra la spec justificada con su tique (4 reales · 9 parciales · 1 diferida: Liga → v2). La firma queda sujeta a la revisión del product owner.

*Ref:* tique [TQ-041](tiques/TQ-041-distancias-y-paridad.md) · [docs/analisis/paridad-pantallas.md](docs/analisis/paridad-pantallas.md) · ISSUE-127/140.

---

## 7. Pull Requests

**Prompt 1 (real — Entrega 1, política de ramas y PRs):**

> Define la política de ramas y PRs del repositorio: una rama `feature/entrega-N-<iniciales>` por entrega → PR a `main`, con la DoD G1–G15 como puerta y CI en verde. En la práctica: la Entrega 1 se integró a `main` por merge (commits 1bff889/0e7bb00) y la construcción completa (66+ commits, uno por fase de tique) vivió en `feature/entrega-2-ol-gt` integrada a `main` por las PRs #1, #58 y #59 (mergeadas el 2026-11-29). La **entrega final es la rama `final-project-ol-gt`** — por instrucción del curso, rama + formulario, sin Pull Request.

*Ref:* `readme.md` §7 · PRs #1/#58/#59 del historial de GitHub · CHANGELOG [0.33.1].

**Prompt 2 (real — skill `commit` + hook, el commit como artefacto auditado):**

> Automatiza el flujo de commit: verificar cambios, escanear secretos, redactar mensaje Conventional Commits **en español y sin metadatos de autoría**, bump SemVer, entrada en el CHANGELOG (Keep a Changelog) y push. Un hook `PreToolUse` (`validate-commit.sh`) bloquea cualquier commit con trailers de IA (Co-Authored-By, «Generated with…») y escanea el stage en busca de secretos — la autoría y la responsabilidad del historial son del equipo.

*Ref:* [`.claude/skills/commit/SKILL.md`](.claude/skills/commit/SKILL.md), [`.claude/hooks/validate-commit.sh`](.claude/hooks/validate-commit.sh) · CHANGELOG por versión en cada release.

**Prompt 3 (real — 0.33.1, cierre de sesión con main intacto):**

> Cierra la sesión de trabajo con reporte de estado final: commits de la sesión sobre la rama de entrega (main intacto por acuerdo; el PR queda como registro), gates en verde (Pest + Playwright, Larastan 8/Pint/audit/build), tiques cerrados en el índice y memoria de sesión con los pendientes del product owner (imagen OCI, cobertura con umbral, iconos de branding, CI nocturno) — los pendientes se documentan, no se improvisan.

*Ref:* CHANGELOG [0.33.1] · skill `.claude/skills/memoria-gestionar` · índice [tiques/INDEX.md](tiques/INDEX.md).

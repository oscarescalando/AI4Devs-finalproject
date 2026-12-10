# Changelog

Todos los cambios notables de este proyecto se documentan aquí.
Formato basado en [Keep a Changelog](https://keepachangelog.com/es/1.1.0/); versionado SemVer.

## [0.45.2] - 2026-12-09
### 📝 Documentación
- **URL de producción en el readme**: el proyecto está desplegado y navegable en https://tdchronos-ai4devs-production-5tqpne.laravel.cloud (Laravel Cloud) — §0.4 la declara como URL del proyecto con el evento demo sembrado (día de carrera visible al abrir), §1.3/§1.4 integran el despliegue en la verificación: los pasos 2 y 3 (público sin sesión + panel con credenciales de prueba) se pueden seguir sin instalar nada, y los pasos 1/4/5/6 quedan como verificación local. La evidencia de la entrega pasa a ser **URL desplegada + credenciales de prueba** (la opción más fuerte del checklist), además del repo.

## [0.45.1] - 2026-12-09
### 📝 Documentación
- **Entrega final (rama `final-project-ol-gt`)**: consolidación de la documentación de entrega del proyecto. `readme.md` con **credenciales de prueba** (tabla de cuentas sintéticas del seeder), **pasos de verificación** del flujo principal (demo navegable, panel, estación offline con `station:token`, `pest` 594 tests, `ensayo:m3`), estado real `[✔ Hecho]` de las funcionalidades v0.45 con sus tiques, estado real de los tests (Pest + Playwright + ensayo M3: 0 perdidas/0 duplicadas, p95 1797 ms), PRs reales de las entregas 1 y 2 (mergeadas) y la rama final como entrega (sin PR, por instrucción del curso); retirada la promesa de videotutorial (la evidencia es repo + credenciales). `prompts.md` reescrito con el **registro de IA del ciclo completo**: herramientas y modelos (Claude Code + orquestador/subagentes, ZCode/GLM), contexto avanzado (spec/, CLAUDE.md, tiques, gates, hook anti-autoría), flujo SDD real, **criterio humano** y prompts reales por sección con evidencia tique/commit/CHANGELOG — eliminada la nota de "fase de especificación".

## [0.45.0] - 2026-11-29
### 🚀 Agregado
- **Navegación pública** (TQ-058 · ISSUE-167): menú superior compartido en toda la superficie pública (portada `/`, evento `/e/{slug}` y la nueva **Acerca de**) con marca, Inicio, Acerca de, acceso a Iniciar sesión/Ir al panel y **conmutador de vista clara** reutilizando el mecanismo del panel (`tc.theme` + `.dark`); pie de página con copyright y año en curso. Vista `Acerca de` (`/about`) con el resumen del aplicativo y sus puntos clave. Portada y clasificación pública migradas de utilidades oscuras fijas a variables del tema (claro/oscuro real). Ajuste: `/about` en la lista blanca de rutas públicas del test de middleware. Suite a **594 tests** (4 nuevas).

## [0.44.0] - 2026-11-29
### 🚀 Agregado
- **Día de carrera sembrado** (TQ-057): `migrate:fresh --seed` deja el evento demo LISTO PARA VER — llegadas del día en que corre el seeder (~60% de los individuales + 2 equipos, deterministas por dorsal, sobre la salida real de cada oleada) con su recálculo (ranking público con datos), check-in parcial (~70%) para los KPI del tablero de salidas y **rango de dorsales 100–500** en la 21K. Tras `TC_DEMO_DAY_OF_RACE` (true por defecto; false en la suite para no contaminar conteos absolutos). Suite a **592 tests** (2 nuevas).

## [0.43.1] - 2026-11-29
### 📝 Documentación
- **Índice de tiques al día**: TQ-016 pasa a `hecho` — sus fases (TQ-017..019) cerraron el 27/11 y el índice quedó con el plan en `abierto`; el propio tique ya estaba cerrado. Sincronización previa a publicar los tiques como issues de documentación en GitHub (todos cerrados).

## [0.43.0] - 2026-11-29
### 🚀 Agregado
- **Detección y fusión de personas duplicadas** (TQ-056 · RF-24/ISSUE-059 heredadas, plan TQ-054): pantalla «Duplicados» del directorio (directory.view) con los pares candidatos — mismo documento (señal fuerte) o mismo nombre y nacimiento (señal suave: homónimos posibles) — documento enmascarado (RNF-13) y canónica = quien arrastra más inscripciones. La fusión (`directory.write` + confirmación explícita que advierte que la cuenta de la duplicada se elimina) es transaccional: reasigna inscripciones (los resultados siguen a su entry), descarta memberships redundantes (UNIQUE a salvo), rechaza ANTES de tocar nada el conflicto de ambas inscritas en el mismo evento (INV-04) con el evento nombrado, y deja auditoría en `person_merges` (RNF-16): actor, canónica y snapshot de la duplicada — la fila desaparece, la evidencia queda. Suite a **588 tests** (10 nuevas).

## [0.42.0] - 2026-11-29
### 🚀 Agregado
- **Bloques de dorsales por carrera** (TQ-055 · RF-29/ISSUE-063 heredadas, plan TQ-054): migración reversible `bib_ranges` (UN rango por carrera, CHECK desde ≤ hasta) editable en el gestor de eventos — dos campos por carrera, vacío = secuencia global. `NextEntryBib` calcula el siguiente libre DENTRO del bloque saltando las ocupadas del evento (INV-03) y el agotado se rechaza con mensaje accionable; alcanza al alta (`CreateEntry`), a la sugerencia del gestor (re-sugiere al cambiar de carrera salvo edición manual) y al importador (la Action de análisis recibe la carrera, que la pantalla ya exigía). ### 🐛 Corregido
- **Bug preexistente en `UpdateEvent`**: `validate()` descarta subclaves sin regla, así que el `id` de carrera nunca sobrevivía y la edición recreaba las carreras con ids nuevos (invisible sin oleadas; con ellas, error falso de «retira las oleadas primero»). Regla `races.*.id` añadida para que sobreviva. Suite a **578 tests** (8 nuevas).

## [0.41.0] - 2026-11-29
### 🚀 Agregado
- **Panel de operación y health checks** (TQ-053 · RNF-24, plan TQ-051): `/events/{ulid}/ops` (results.view, entrada «Operación» del menú) con métricas REALES derivadas del sistema — marcas de la última hora y de 24 h, edad de la última llegada (el pulso del cronometraje), recálculo pendiente (inscripciones con marca sin fila en `results`) y profundidad de cola — y health checks **best-effort** de BD, Redis y Reverb (TCP 0,5 s): un servicio caído se pinta en rojo, nunca tumba el panel. Sondeo suave de 30 s + refresco manual; cero cálculo en pantalla (`GetOpsMetrics`/`GetSystemHealth`). Ajuste: las actas residuales del ensayo en `storage/app/ensayo-tests` quedan ignoradas (las barrió un `git add -A` descuidado). Suite a **570 tests** (5 nuevas).

## [0.40.0] - 2026-11-29
### 🚀 Agregado
- **Logs estructurados JSON** (TQ-052 · ISSUE-099 heredada/RNF-24, plan TQ-051): canales `app` y `errors` (daily JSON, archivos y retenciones separadas) con `Monolog\JsonFormatter` y un procesador que inyecta el **contexto técnico de cada petición** — request_id, método, ruta, ULID del evento y cuenta por id interno — en el `extra` de cada línea; lo fija el middleware `BindLogContext` en panel y API (la estación también correlaciona). Sin PII jamás (prueba negativa incluida). El importador interrumpido pasa a `import.aborted` estructurado en el canal `errors`; `.env.example` al día (`LOG_STACK=app`, `LOG_APP_DAYS`/`LOG_ERROR_DAYS`). Suite a **565 tests** (4 nuevas).

## [0.39.1] - 2026-11-29
### 📝 Documentación
- **`tiques/` regresa al repo de código** (reversión de la mudanza de 0.37.1, TQ-047): la raíz del workspace donde se movió resultó **temporal** — por decisión del usuario la carpeta vuelve a su ubicación original dentro del repo, con los tiques nuevos **TQ-048..050** (exportaciones CSV/XLSX, plan completo) y el índice al día. Referencias vueltas a `tiques/` en el mapa del repo, agente orquestador, skill `tiques-gestionar`, plantilla y runbook; el `README.md` del registro recupera sus rutas relativas originales. El repo base destrackea la carpeta en su propio commit.

## [0.39.0] - 2026-11-29
### 🚀 Agregado
- **Exportación de la clasificación CSV/XLSX** (TQ-050 · ISSUE-079/RF-67, plan TQ-048 — la pieza que TQ-015 dejó diferida): botones CSV/Excel en el ranking del panel con los filtros de carrera/categoría vigentes, saliendo de `ListEventClassification::allRows()` — el tablero y la exportación comparten la MISMA query (refactor: `board()` extraído; INV-07: cero cálculo, netos y posiciones tal como los escribió el motor). Columnas público-seguras FIJAS (posición, dorsal, nombre público INV-06, club, carrera, categoría, pos. categoría, neto, diferencia) — sin PII en ninguna variante (RNF-13) — y registro en `exports` con kind `results` (RNF-16). Suite a **561 tests** (6 nuevas).

## [0.38.0] - 2026-11-29
### 🚀 Agregado
- **Exportación de inscritos CSV/XLSX desde el gestor** (TQ-049 · ISSUE-079/RF-67 y 066 heredadas, plan TQ-048, criterio pendiente de ISSUE-128): botón «Exportar» con modal de formato y columnas — formulario GET puro que lleva los filtros vigentes (sin JS, como la planilla PDF) — y descarga en streaming con openspout (CSV con BOM para Excel y XLSX real, por lotes de 500 filas). **Fuente única**: `ListEntries::builder()` compartida entre el listado paginado y la exportación — lo que se ve es lo que se exporta. **PII disciplinada** (RNF-13): documento y nacimiento solo con la habilidad `directory.write` (admin/superadmin) — pedirlos sin ella es un 422 y el modal ni los ofrece; los nombres viajan públicos siempre (INV-06: menores con iniciales). **Registro de exportaciones** (RNF-16): migración reversible `exports` (quién, evento, filtros, columnas, nº de filas, IP; el contenido jamás se guarda) y TODA exportación deja fila. Ajuste colateral: el rollback de `CheckInTest` pasa a `--path` (existen ya migraciones posteriores a la suya). Suite a **555 tests** (9 nuevas).

## [0.37.1] - 2026-11-29
### 📝 Documentación
- **Mudanza del registro de tiques a la raíz del workspace** (TQ-047): la carpeta `tiques/` (48 archivos: TQ-001…046 + índice) sale del repo de código y pasa a la raíz del workspace — la base es documentación y control y este repo queda exclusivamente de código (espeja el patrón vnet base/código). Referencias actualizadas a `../tiques/` en CLAUDE.md, agente orquestador, skill `tiques-gestionar` (descripción, mapa y flujos), plantilla del tique y runbook de operación; `tiques/README.md` ahora apunta a plantilla/skill/spec vía `../AI4Devs-finalproject/`. Quedan intactas las entradas históricas del CHANGELOG y las bitácoras de los tiques cerrados (registro con hashes).

## [0.37.0] - 2026-11-28
### 🚀 Agregado
- **Importador de inscripciones XLSX/CSV** (TQ-046 · ISSUE-166/154 heredadas, F3 arrancada): `/events/{ulid}/entries/import` con openspout (streaming), mapeo autodetectado por sinónimos, **previsualización fiel por fila** (veredictos nueva/existente/duplicado/error con el mensaje exacto de las reglas vivas — `rules()` compartidas con las Actions), dorsal propuesto materializado con detección de choques y TOCTOU, y ejecución **por lotes transaccionales con savepoint por fila** (la validación deshace solo su fila; informe final por fila). PII disciplinada: estado Livewire solo con documentos enmascarados, archivo con token borrado siempre, personas nuevas exigen `directory.write`. Suite a **546 tests** (14 nuevas). DEFERs: CSV de errores descargable, equipos masivos, progreso por lotes en requests separadas.

## [0.36.0] - 2026-11-28
### ✅ Pruebas
- **Ensayo M3 automatizado** (TQ-044 · ISSUE-152/146, plan TQ-043): comando `ensayo:m3` que monta el escenario completo contra el sistema real — 300 inscritos sintéticos, 4 estaciones con tokens reales por HTTP, **corte de red de 10 minutos** con buffer y sync tardío, reenvío de lotes (idempotencia) y captura cruzada entre estaciones — y produce el **acta** en `docs/analisis/`. Corrida real **VERDE 10/10**: 0 perdidas, 0 duplicadas, dobles resueltos por MIN, conciliación 300/300, latencia POST→resultados p95 **1797 ms** (< 2 s, margen estrecho anotado). Versión `--fast` como regresión en la suite (11 s).
### 🐛 Corregido
- **Bug real del motor destapado por el ensayo** (INV-07): `TIMESTAMPDIFF(SECOND)` trunca y el net perdía 1000 ms cuando la fracción de milisegundos de la llegada era menor que la de la salida real (invisible con el demo, que siembra salidas con `.000`). Corregido con ajuste condicional + **prueba de regresión roja primero**.
- Suite a **532 tests**.

## [0.35.0] - 2026-11-28
### 🚀 Agregado
- **Check-in de atletas con contadores reales** (TQ-042 · ISSUE-165/052 heredada): migración reversible `checked_in_at` (probada rollback→migrate→fresh), toggle Confirmar/Desmarcar por inscripción en el tablero de salidas (hora siempre del servidor, idempotente, confirmación para desmarcar, bloqueado en evento cerrado) y KPIs **Confirmados/Finalizados sobre el TOTAL de la oleada** (RF-16 — finalizados derivados del motor: duplicadas/anuladas no suman). Ciclo real verificado vía Livewire. Con esto **el día de carrera no tiene diferidos operativos**. Suite a **530 tests** (9 nuevas).

## [0.34.0] - 2026-11-28
### 🚀 Agregado
- **Pantalla Distancias y paridad formal** (TQ-041 · ISSUE-127/140, plan TQ-040): `/events/{ulid}/distances` con tarjeta por distancia (oleadas con hora mono, categorías en uso con marca de equipo, KPIs de inscritos y llegadas efectivas derivadas de `EffectiveMarks`) y edición delegada al gestor — la 14.ª pantalla, 14/14 con ruta real. **Tabla de paridad firmada** en `docs/analisis/paridad-pantallas.md`: 4 reales · 9 parciales · 1 diferida (Liga → v2), cada desviación justificada con su tique; firma pendiente de la revisión del product owner. Suite a **521 tests** (7 nuevas + mapa).

## [0.33.1] - 2026-11-28
### 📝 Documentación
- **Cierre de sesión** (28/11): 66 commits sobre main en `feature/entrega-2-ol-gt` (main intacto por acuerdo; PR #1 como registro), versión final de la sesión. Estado: 512/512 tests + Playwright 6 specs, Larastan 8/Pint/audit/build verdes, 39 tiques cerrados en `tiques/INDEX.md`, 12 planes completos y ciclo de vida del evento operativo de punta a punta (configuración → inscripciones → día de carrera offline/realtime → correcciones → cierre reversible → PDF/backup/runbook). Pendientes del usuario documentados en la memoria de sesión: imagen OCI, cobertura con umbral, iconos de branding, CI nocturno.

## [0.33.0] - 2026-11-28
### 🚀 Agregado
- **Inscripciones de equipo** (TQ-039 · ISSUE-164 fase final, EP-07 de punta a punta): toggle Individual/Equipo en el gestor con picker de equipos (nombre + organización, sin PII), categoría solo de las `for_teams` (auto si una, select si varias, error accionable si cero), dorsal único como fila única (verificado a nivel Action y BD) y duplicado de equipo por evento como guarda de negocio (cubre canceladas). El listado muestra el nombre del equipo con badge. Suite a **512 tests** (9 nuevas).

## [0.32.0] - 2026-11-28
### 🚀 Agregado
- **Recategorización en bloque con previsualización** (TQ-038 · ISSUE-164/ISSUE-131 heredada): modal con tabla antes/después por inscripción (badges «Cambia», advertencias para quienes no matchean la regla vigente — intactas siempre), confirmación con N cambios y apply transaccional que re-evalúa la regla en servidor (preview y apply comparten `PreviewRecategorization` como única fuente) y dispara el recálculo. Bloqueada en evento cerrado y sin `entries.manage`. Suite a **503 tests** (11 nuevas).

## [0.31.0] - 2026-11-28
### 🚀 Agregado
- **Ajustes acumulables y reapertura del cierre** (TQ-037 · ISSUE-164 fase 1): modal de ajustes por inscripción (penalty/bonus/historical con motivo, delta en segundos ±1 decimal → ms, historial con badges y borrado confirmado; bloqueado en evento cerrado) que el motor refleja exactamente en el net (conciliación ±30000 ms probada); y **`ReopenEvent`** — cerrado → live con resultados de vuelta a provisional, permiso `results.publish`, `event.reopened` dual sin PII y botón en el hub con confirmación de consecuencias (runbook §3 actualizado: el cierre ya es reversible). Suite a **492 tests** (34 nuevas).

## [0.30.0] - 2026-11-28
### 🚀 Agregado
- **Runbook de operación y backups** (TQ-035 · ISSUE-163, cierra los 8 pasos de la noche): comando `ops:backup` (mysqldump vía Process seguro — contraseña en `MYSQL_PWD`, jamás en argv; `--single-transaction`, gzip, borrado de parciales) con backup **real verificado en local** (28 tablas) y prueba automatizada con skip documentado; `docs/procesos/runbook-operacion.md` con arranque, día de carrera en orden operativo con URLs/permisos, cierre (irreversible v1), backups/restauración y emergencias (Reverb caído → sondeo 15 s, cola → Horizon, reversa).
- Suite a **458 tests**.

## [0.29.0] - 2026-11-28
### 🚀 Agregado
- **Cierre y publicación del evento + planilla PDF** (TQ-034 · ISSUE-163 rebanada): `PreviewCloseEvent` como única fuente de guardas accionables (ya cerrado, oleada sin salida nombrada, cero llegadas), `CloseEvent` transaccional que oficializa sincrónicamente (conciliación provisional == official probada) y emite `event.closed` dual sin PII — la pública pasa a OFICIAL al instante; botón en el hub con confirmación y blockers visibles (permiso `results.publish`). **Planilla PDF por inscripción** con dompdf ^3.1 (ADR-017): `/entries/{ulid}/planilla`, dorsal grande mono, nombre público (iniciales si menor), tiempos/posiciones si llegò — sin documento ni nacimiento jamás (probado en binario y vista). Suite a **457 tests** (24 nuevas).

## [0.28.0] - 2026-11-28
### 🚀 Agregado
- **EP-26 completo** (TQ-032 · ISSUE-141/142/143 en su versión de sesión): la pantalla pública reacciona **por push** a `mark.recorded` (refetch dirigido — nada se calcula en cliente; resaltado 30 s sellado), `wave.started` también al canal público sin PII con cronómetro de carrera, reloj con offset contra `/time` y **resync por gap de seq** con un único refetch (debounce + reconexión). Puente `tcBridge` con auto-resuscripción (hallazgo E2E: pusher-js dejaba canales muertos). E2E real: push→fila en 758 ms; reconexión con exactamente 1 refetch.
### 🐛 Corregido
- Bug preexistente destapado por la E2E: un `<script>` antes del div raíz hacía que Livewire 4 colgara `wire:id` del script y el morph no actualizara el DOM de `start-board` — movido al final de la vista.
- Suite a **433 tests**.

## [0.27.0] - 2026-11-28
### 🚀 Agregado
- **Inscripciones: alta con categoría automática, dorsal y listado** (TQ-030 · ISSUE-162 rebanada, EP-07): `/events/{ulid}/entries` real con filtros `#[Url]` (carrera/categoría/estado + búsqueda dorsal/nombre), modal de alta con picker de personas (documento enmascarado), **categoría automática previsualizada en vivo** (edad al día del evento + género vía `CategoryMatch`, compartida entre preview y persistencia — lo visible es lo guardado; cae a categorías sin token para menores), **dorsal automático** MAX+1 editable y baja lógica con reactivación. INV-03/04 con errores de campo claros (duplicado de persona cubre canceladas). Suite a **432 tests** (30 nuevas). DEFERs: ajustes acumulables, recategorización en bloque, equipos, importación.

## [0.26.0] - 2026-11-28
### 🚀 Agregado
- **Directorio de personas y equipos** (TQ-028 · ISSUE-161, cierra EP-06 en panel): `/directory/persons` y `/directory/teams` reales con búsqueda parcial (nombre o documento), documento normalizado `^[VE]-[0-9]{6,8}$` único global, **PII enmascarada en listados** (`MaskDocument` tipo «V-1••••54», RNF-13; nacimiento nunca en lista — solo edad), modal con el documento completo solo con `directory.write`, y borrados bloqueados por inscripciones/cuentas. Suite a **402 tests** (52 nuevas).

## [0.25.0] - 2026-11-28
### 🚀 Agregado
- **Editor de categorías y oleadas + reprogramación en bloque** (TQ-026 · ISSUE-160/ISSUE-050, cierra EP-05 en panel): `/events/{ulid}/categories` y `/waves` reales con validaciones de coherencia de rangos (token de género documentado), horas con milisegundos (`EventTime` pared del evento ↔ zona de la app; `actual_start_at` intocable RF-15), borrados bloqueados por inscripciones, y **reprogramación en bloque** de las oleadas de una carrera (hora inicial + intervalo) en una transacción con `lockForUpdate` y confirmación de N afectadas.
- Suite a **350 tests** (37 nuevas).

## [0.24.0] - 2026-11-28
### 🚀 Agregado
- **CRUD de eventos y carreras** (TQ-025 · ISSUE-160 fase 1): listado real con búsqueda/orden/paginación y counts, modal de alta/edición con repeater de carreras (mismo nombre de ruta, clase Livewire por convención CRUD), slug autogenerado en servidor, carreras en la misma transacción con retiro bloqueado por inscripciones u oleadas (rollback total y error de negocio), estado validado contra `EventStatus::STATUSES` y edición desde el hub. Sin borrado de eventos (se cierran — DEFER).
- Hallazgo documentado: `races` solo tiene nombre (distancia/tipo viajan en él); columnas propias exigirían cambio de esquema con spec.
- Suite a **313 tests** (24 nuevas).

## [0.23.0] - 2026-11-28
### ✅ Pruebas
- **Suite E2E `estacion-offline`** (TQ-023 · ISSUE-152 mínima, cierra EP-27 y TODO el alcance F1 de la sesión): 3 specs con Playwright — captura offline → sync al volver con assert en BD, **reenvío idempotente del mismo lote sin filas nuevas (INV-02)** y desempareje por token revocado. Script `test:e2e:station` separado del smoke (CI nocturno diferido).
- Flakiness cazada por la verificación del orquestador: el badge de red se auto-sana por intervalo (el evento `online` del navegador no siempre llega vía CDP) y el spec (b) tolera la carrera botón-manual vs reintento automático. Certificada **5/5 corridas** en verde.

## [0.22.0] - 2026-11-28
### 🚀 Agregado
- **Sync idempotente y reloj de la estación** (TQ-022 · ISSUE-149/150 mínima F1): flush por lotes de 50 ordenados por `captured_at` (disparo manual, al volver online y cada 30 s con pendientes), estado final por marca persistido en la cola (asignada/huérfana/duplicada), backoff exponiente con reintento manual siempre disponible, desempareje limpio ante 401/403, reloj corregido por mediana de 3 muestras contra `/time` (alerta de desfase > 500 ms) y aviso al cerrar con pendientes. Hallazgo real corregido: los booleanos no son claves IndexedDB → `synced` 0/1 con migración v1→v2. Verificado en Chromium: ciclo offline→online con reenvío idempotente (INV-02).
- Suite **289/289** (contrato HTML servido ampliado).

## [0.21.0] - 2026-11-28
### 🚀 Agregado
- **Shell de la estación de cronometraje** (TQ-021 · ISSUE-147/148 mínima F1, ADR-014): `/station` sin sesión web con emparejamiento por token de dispositivo (`device:marks`) validado contra `/time`, captura 100 % local en IndexedDB (`client_mark_id` UUIDv7 generado en cliente, cola persistente que sobrevive recargas) y service worker que abre la estación offline tras la primera visita. Comando artesanal `station:token {ulid}` (cuenta sintética sin roles) para el emparejamiento.
- Seguridad aditiva: `/api/v1/time` exige Bearer válido con `device:marks` cuando se presenta cabecera (cerraba un hueco del emparejamiento; sin cabecera sigue público por ADR-012).
- Suite a **289 tests**; entry Vite propio para la estación (bundle del panel intacto).

## [0.20.0] - 2026-11-27
### 🚀 Agregado
- **Caos mínimo del tiempo real** (TQ-019 · ISSUE-145/146, cierra el plan TQ-016/EP-26 rebanada F1): fallo de la cola `broadcast` simulado con un driver de caos real → **bug destapado y corregido con prueba roja primero**: el 500 escapaba tras el commit pese a marcas persistidas (violaba INV-08) → los 4 eventos de dominio ahora usan `ShouldRescue` (broadcast *best-effort* con reporte, **enmienda registrada en ADR-013**). Worker real con broadcaster muerto: recálculo intacto y veneno aislado en `failed_jobs`. Ráfaga de 100 marcas con duplicados y huérfanas en 1,59 s: cero duplicados, 89 resultados conciliados exactos.
- Suite a **282 tests**.

## [0.19.0] - 2026-11-27
### 🚀 Agregado
- **Tiempo real en las pantallas** (TQ-018 · EP-26 fase 2): eventos de dominio tras commit — `mark.recorded` (ops con detalle; **public sin PII**: solo dorsal/hora/seq), `wave.undone` y `results.updated` (seq = `MAX(results.id)`) — con puente `tcBridge` (suscripción en init, limpieza en destroy, RF-77), live-indicator ligado a los estados de conexión, render dirigido por seq y **sondeo de respaldo a 15 s** en las cinco pantallas vivas (RF-76). E2E real: llegada visible en pública y bitácora en **1,6 s** por WS; con Reverb caído, indicador degradado y poll manteniendo ambas actualizadas. Fixes a la infra: los estados de conexión de `tcEcho` nunca se emitían.
- Suite a **278 tests** (13 nuevas).

## [0.18.0] - 2026-11-27
### 🚀 Agregado
- **Infraestructura de tiempo real** (TQ-017 · EP-26 fase 1, ADR-013/010): Reverb operativo con colas Redis + Horizon (gate superadmin), canales por evento autorizados — `event.{ulid}.public` anónimo sin PII (valida el evento) y `event.{ulid}.ops` privado para roles operativos (RF-75, probado vía `/broadcasting/auth`) —, evento piloto `WaveStarted` (`ShouldDispatchAfterCommit`, cola broadcast; rollback no emite, INV-08), cliente `tcEcho` (Echo + Pusher, evento `tc-echo-status`) y componente `x-ui.live-indicator` (G13, tres estados accesibles). E2E real verificada: navegador suscrito recibió `wave.started` tras marcar salida; sin WS todo degrada sin errores.
- Suite a **266 tests** (14 nuevas + regla Arch: los eventos de dominio siempre `ShouldBroadcast` + afterCommit). `composer audit` limpio.

## [0.17.0] - 2026-11-27
### 🚀 Agregado
- **Ranking del panel** (TQ-015 · ISSUE-137 variante panel, cierra el plan TQ-011): `/events/{ulid}/results` con KPIs de llegadas/pendientes, filtros por carrera y categoría (en URL), posiciones general/categoría/género y diferencia contra el líder real de la carrera — todo leído de `results`, cero cálculo en pantalla (INV-07, conciliación probada Action↔tabla↔HTML); badge provisional/oficial y enlace a la pública.
- Con esto la **rebanada crítica de EP-25 queda completa**: dar salida → capturar llegadas → corregir marcas → ver clasificación (panel y pública). Suite a **253 tests**.

## [0.16.0] - 2026-11-27
### 🚀 Agregado
- **Bitácora de marcas y corrección 1/2/3** (TQ-014 · ISSUE-134/135): `/events/{ulid}/marks` con contadores por estado derivado (asignada/huérfana/duplicada/anulada/corregida), paginación server-side, sondeo 5 s y modal de corrección con las tres operaciones RF-46…48 (ajustar ±1 s/±0,1 s, reasignar con confirmación cuando el destino ya llegó, anular), motivo obligatorio (INV-11) e historial por marca.
- **Motor con marcas efectivas**: `EffectiveMarks` como fuente única — la última corrección decide (void excluye, reassign re-atribuye por dorsal, adjust desplaza) en SQL; la marca original jamás se toca (append-like, INV-01). Corrección transaccional con recálculo `afterCommit` de origen y destino.
- Suite a **247 tests** (15 nuevas: motor, correcciones E2E, bitácora por rol).

## [0.15.0] - 2026-11-27
### 🚀 Agregado
- **Tablero de salidas** (TQ-013 · ISSUE-132/133, mínima F1): `/events/{ulid}/start` con reloj vivo resincronizado con el servidor cada 60 s (offset, deriva < 1 s/h — RF-42), tabla de oleadas con inscritos sobre el TOTAL (RF-16), «Marcar salida» solo en la primera oleada pendiente guardando programada ≠ real (RF-15) y deshacer confirmado en orden inverso; 403 por rol probado. Diferidos documentados: check-in (ISSUE-052/F2), broadcast `wave.started` (EP-26) y auditoría del deshacer (F2). Suite a **229 tests**.

## [0.14.0] - 2026-11-27
### 🚀 Agregado
- **Captura de llegadas en vivo** (TQ-012 · ISSUE-130, mínima F1): `/events/{ulid}/arrivals` (marks.manage) con input de dorsal solo-teclado que recupera el foco tras cada envío, llegadas recientes con sondeo 5 s (dorsal mono tabular, nombre, club, hora `FormatClock` en zona del evento), huérfanas visibles y duplicados rechazados sin segunda fila. `RegisterManualArrival` reutiliza el conducto del batch (UUIDv7 del servidor, transacción, job `afterCommit`) — hereda idempotencia INV-02. Suite a **222 tests**.

## [0.13.5] - 2026-11-27
### 📝 Documentación
- Plan **TQ-011** (rebanada crítica de EP-25: captura de llegadas, salidas, bitácora/corrección y ranking del panel) con sus fases TQ-012…015 registradas. Acuerdo de sesión: la base es `feature/entrega-2-ol-gt` y no se envía nada a main.

## [0.13.4] - 2026-11-27
### 🧹 Otros
- gitleaks (Gate 5) fallaba sin hallazgos: con checkout superficial no podía resolver el diff del PR y escaneaba 0 bytes. El checkout del pipeline ahora trae el historial completo (`fetch-depth: 0`).

## [0.13.3] - 2026-11-27
### 🐛 Corregido
- El Gate 3 (Pest) del CI fallaba con `ViteManifestNotFoundException`: el build de assets ahora corre antes de la suite en el pipeline (la imagen OCI sigue siendo el gate 8) y la suite es independiente del build (`withoutVite` en el `TestCase` base, verificado con `public/build` ausente).

## [0.13.2] - 2026-11-27
### 🧹 Otros
- Se rastrea `bootstrap/cache/.gitignore` y se deja de ignorar el directorio en el `.gitignore` raíz (patrón del esqueleto Laravel): sin él, los checkouts limpios —como el runner de CI— no tienen el directorio y `package:discover` falla en el post-autoload-dump.

## [0.13.1] - 2026-11-27
### 🐛 Corregido
- Iconos Lucide no renderizaban en el navegador (TQ-010, hallazgo de la revisión de la mañana): `createIcons` exige el objeto `icons` y se llamaba sin él (además el `root` iba como segundo argumento ignorado). Ahora `tcRenderIcons` llama `createIcons({ icons, nameAttr, root })`; build y suite reverificados.

## [0.13.0] - 2026-11-27
### 🚀 Agregado
- **Pruebas de la capa TALL y CI** (TQ-008 · ISSUE-116/117/109): reglas Pest Arch (Livewire sin BD ni modelos: componente → Action), inspección de auth/permission por ruta, pruebas de autorización del kit y del CRUD por rol (Gate `directory.write` = admin/superadmin como convención hasta `directory.manage`), **Playwright smoke** (landing, login→consola, pantalla pública; `npm run test:e2e`) y **pipeline de GitHub Actions** con los gates en orden: Pint → Larastan 8 → Pest con MySQL 8 → Pest Arch → gitleaks → composer audit → build Vite + verificación de manifest → Playwright (PRs a main).
- Con esto **cierra el plan TQ-001** (EP-24 al día): 8 fases en la noche autónoma. Suite final **209 tests**.
- DEFER documentado: imagen OCI al etiquetar (registry/runtime) y cobertura con umbral — decisión de la mañana, anotada en el workflow y las bitácoras.

## [0.12.0] - 2026-11-27
### 🚀 Agregado
- **i18n es-VE completo** (TQ-007 · ISSUE-118): 199 claves en `lang/es/ui.php` por dominio (panel, auth, nav, roles, events, directory, kit, profile, públicas y errores) con los textos renderizados idénticos; el config entrega claves y las vistas traducen (evita congelar traducciones con `config:cache`).
- `FormatDate` (dd/mm/yyyy en UI, ISO en BD) con pruebas de bisiesto/fin de mes, y chequeo automatizado **NoInlineTextTest** que falla con archivo:línea:texto ante literales de interfaz en vistas (excepciones documentadas).
- Suite a **191 tests**. Pint, Larastan 8 y humo HTTP en verde.

## [0.11.0] - 2026-11-27
### 🚀 Agregado
- **PWA base instalable** (TQ-006 · ISSUE-114): manifest (standalone, tema chrono, iconos 192/512 + maskable placeholder), service worker a mano (precache del shell e iconos, assets por hash, navegaciones network-first con fallback a `/offline.html`, `/livewire*` y `/api/` nunca interceptados), pantalla offline en español y registro en los layouts de panel e invitado (el público queda siempre fresco). Ajuste del orquestador: el estático del manifest bajaba como `octet-stream` → ruta canónica `/pwa/manifest` con `application/manifest+json`.
- Suite a **183 tests** (9 nuevas de PWA). Pint, Larastan 8, build y humo HTTP en verde.

## [0.10.0] - 2026-11-27
### 🚀 Agregado
- **Perfil propio** (TQ-005 · ISSUE-113/RF-71): `/profile` con dos tarjetas — Cuenta (nombre, correo y roles en badges, solo lectura: sin selector de rol ni control de estado) y Contraseña (actual obligatoria, nueva + confirmación con política mínima `min:8` documentada, campos vacíos tras guardar y toast). `UpdateOwnPassword` valida en servidor, cifrá con el cast `hashed` e **invalida las demás sesiones** (borra en `sessions` las filas ajenas a la sesión activa). Entradas desde el dropdown del avatar y el grupo Principal del menú.
- Clave `validation.confirmed` en español. Suite a **174 tests** (12 nuevas). Pint, Larastan 8 y humo HTTP en verde.

## [0.9.0] - 2026-11-27
### 🚀 Agregado
- **Mapa de rutas to-be del panel** (TQ-004 · ISSUE-115): el evento en el path con binding por ULID (patrón de ruta; id entero o ULID inexistente → 404 propia) y middleware `permission:` en todas: `events.index`/`events.show` (hub con KPIs, tarjetas operativas por permiso y aviso accionable si falta configuración), `events.entries|start|marks|results`, `events.categories|waves`, `directory.persons|teams`, `championships.index` — placeholders navegables con aviso «Llega con EP-25» y sin rutas fantasma (chequeo estático anti-`Route::resource`).
- **Navegación por evento**: `PanelNav::href` enlaza las operativas con el ULID activo en sesión (`tc.event_ulid`, fijado por el hub) y cae al listado de eventos si no hay; lista real de inscripciones con dorsales en mono tabular y sin documento (INV-06).
- Actions `ListEvents`, `GetEventHub`, `ListEventEntries`; `EventStatus` (etiqueta+badge sin hex); 11 Volt con el kit.
- Suite a **162 tests** (RouteMapTest: 26 casos — nombres como código, invitado→login en todas, 403/200 por rol, 404s, sesión de evento, aviso del hub). Pint, Larastan 8 y humo HTTP en verde.

## [0.8.0] - 2026-11-27
### 🚀 Agregado
- **Kit de componentes `x-ui.*`** (TQ-003 · ISSUE-110/111): button, icon-button (tip obligatorio), form-group (foco al primer inválido), table (cabeceras ordenables por enlaces compartibles, compact, footer), badge, alert, modal, empty-state, card, kpi, page-header y pagination con vista propia en español; `tcToast` (rol `status`, cierre automático) y `tcConfirm` (Promise) en `app.js` con listener del evento `toast` de Livewire.
- **CRUD demo Organizaciones** en `/directory/organizations` (auth + `permission:directory.view`, la entrada del menú aparece sola): búsqueda, orden solo por lista blanca (columna o dirección inválidas caen al default), paginación con skeleton, modal de alta/edición con validación de servidor bajo el campo, eliminación con confirmación y rechazo de organizaciones con equipos; escrituras/lecturas vía Actions (`List/Find/Create/Update/DeleteOrganization`, `ListRegions`).
- Datos sintéticos ampliados: `RegionFactory` + `OrganizationFactory`, 3 regiones y 22 organizaciones en el seeder.
- `lang/es/validation.php` y `lang/es/pagination.php`; locale por defecto `es`.
- Suite a **123 tests** (56 nuevas: kit + CRUD por rol). Pint, Larastan 8 y build en verde.
### 🎨 Corregido (auditoría contra `spec/09-ui-estilo.md`)
- Sin hex ni `style` inline en vistas: hero del login, páginas de error (clases `.error-*`), cabecera del menú de cuenta, consola (`.kpi-icon/.kpi-value/.text-strong/.list-divide`); `<style>` del layout público → `.public-body`.
- Pantalla pública: **mono tabular en Pos, dorsal y reloj** (§1.3), `scope="col"` en cabeceras y paleta cruda → tokens (`emerald→success`, `amber→accent`, `slate→neutral`) también en la landing.
- Panel: confirmación al cerrar sesión, `aria-haspopup`/`:aria-expanded` del menú de cuenta, logo configurable (`TC_LOGO`) con fallback al monograma; eliminada `welcome.blade.php` muerta.

## [0.7.2] - 2026-11-27
### 📝 Documentación
- Agente `orquestador` (`.claude/agents/`): coordina el desarrollo por tiques — valida la fase cerrada, delega implementación a subagentes con briefs completos, corre los gates (Pint → Larastan 8 → Pest → build), commitea cada fase y mantiene el registro; documentado en `CLAUDE.md`.

## [0.7.1] - 2026-11-27
### 🧹 Otros
- Se ignora `public/fonts-manifest.dev.json` (artefacto del dev server de Vite que se coló en el commit anterior) y se saca del repositorio.

## [0.7.0] - 2026-11-27
### 🚀 Agregado
- **Acceso y shell del panel** (TQ-002 · ISSUE-108 completa, ISSUE-159 nueva en el backlog): login por sesiones en Volt (documento **o** correo + contraseña, remember, bloqueo 5/min por usuario+IP con mensaje de reintentos, redirect intended, solo cuentas activas), logout por POST con invalidación de sesión y **419 → login con mensaje conservando el destino** (HttpException capturado tras la conversión de TokenMismatch).
- **Roles y permisos** (RF-69): spatie/laravel-permission con teams — convención **equipo 0 = plataforma** para roles globales (superadmin, admin, organizer, official, timekeeper, athlete; los por evento usarán `team_id = event_id`) —, migración `accounts.active` reversible, `RolesPermissionsSeeder` con la matriz base del SRS §2 y cuentas demo por rol; middleware `role:`/`permission:` registrados.
- **Layout del panel** (ISSUE-107, núcleo): sidebar 264px con menú generado desde `config/tc-ui.nav` filtrado por ruta existente y permiso real (`PanelNav`), header sticky con título/breadcrumb/tema/avatar+salir, branding por configuración y modo oscuro persistido (arranque en oscuro). `Account` ahora `Authenticatable` + `Authorizable` + `HasRoles`.
- **Base visual de la guía** (`spec/09-ui-estilo.md`): tokens `@theme` (chrono sky · live ámbar · semánticos) + `theme.css` con variables `--tc-*` (botones, formularios, tarjetas, badges, alertas, skeleton/spinner, shell sidebar/header, login guest); iconos Lucide (`x-ui.icon`, `tcRenderIcons`); páginas de error 403/404/419/500 propias; locale `es` con `lang/es/auth.php`.
- Pruebas: 67 (21 nuevas — login completo, menú por permisos, 403 por rol, matriz SRS, esquema de permisos); ISSUE-108 marcada en EP-24.
- Entorno local macOS/Herd documentado en bitácora del tique: dependencias symfony actualizadas (`composer audit` verde).

## [0.6.1] - 2026-11-26
### 📝 Documentación
- Guía de estilo de la interfaz `spec/09-ui-estilo.md` (TQ-009, ISSUE-107/110): principios, stack, tokens con valores (chrono sky · live ámbar · mono tabular para cronometraje), layout del panel, inventario del kit `x-ui.*` con API de props y componentes de dominio (`time-cell`, `bib`, `delta`, `live-indicator`), estados, iconos Lucide, formato de datos, WCAG 2.1 AA, i18n y pantallas públicas. Arquitectura adaptada del sistema de diseño previo del equipo con identidad TDChronos; registrada en el mapa de artefactos de `spec/README.md` §5.
- TQ-009 cerrado (hecho) y plan TQ-001/índice actualizados.

## [0.6.0] - 2026-11-26
### 📝 Documentación
- Sistema de tiques (registro de trabajo por actividad): carpeta `tiques/` con índice de control (`INDEX.md`), plan **TQ-001** (cierre de EP-24: fundaciones del panel) y sus siete fases **TQ-002…008** — login por sesiones + layout con menú por permisos, kit CRUD + estados de carga/error, rutas to-be, perfil, PWA base, i18n es-VE y pruebas TALL + CI.
- Skill `tiques-gestionar` (.claude/skills/): plantilla única de tique (frontmatter con serie TQ-NNN, estados, tipos del backlog), ciclo de vida, corte en rebanadas verticales con aprobación, bitácora por commit y regla "nada de trabajo sin tique".
- `CLAUDE.md` documenta el registro de trabajo y la regla de tique obligatorio.

## [0.5.0] - 2026-11-23
### 🚀 Agregado
- Base TALL (ISSUE-106): Livewire 4 + Volt + Alpine sobre el Tailwind 4 del esqueleto, `VoltServiceProvider` y convención documentada (pantallas = Volt funcional; CRUD = clases Livewire).
- **Pantalla pública de clasificación** `/e/{slug}` (ISSUE-137, versión mínima del corte 1): componente Volt con sondeo `wire:poll.4s` al leaderboard, filtros por categoría y distancia, resaltado de llegadas nuevas, reloj en vivo, modo kiosco, cero PII y landing `/` con los eventos del calendario.
- `FormatDuration` (ISSUE-118 parcial): formato único `h:mm:ss` desde ms con soporte > 24 h, décimas opcionales y diferencias negativas, con pruebas.
- Suite a 46 tests (esquema + API + resultados + pantalla pública + arquitectura).

## [0.4.0] - 2026-11-23
### 🚀 Agregado
- Motor de resultados del servidor (ISSUE-158): `RecalculateEventResults` computa `net_ms = primera llegada − salida real + Σ ajustes` con `RANK() OVER` por carrera, género y categoría (aritmética SQL a prueba de desbordes), reemplaza la tabla derivada `results` en una transacción y marca provisional/official según el estado del evento. Job en cola `afterCommit` disparado por cada lote de marcas — la respuesta de la marca nunca espera al recálculo (INV-07/INV-08).
- Leaderboard público `GET /api/v1/public/events/{ulid}/leaderboard`: sin login ni PII (INV-06), menores con iniciales, contrato `v`/`seq` para el sondeo de la pantalla en vivo y `Cache-Control` corto.
- Precisión de milisegundos garantizada en `timing_marks.captured_at` y las horas de oleada (`dateFormat` con `.v`).
- Tests del motor (net con ajustes, empates RANK, clasificación por carrera, > 24 h, disparo por marca, conciliación en vivo ↔ oficial) y del leaderboard (PII, menores, seq creciente); regla de arquitectura: `results` solo desde el motor. Suite: 36 tests.

## [0.3.0] - 2026-11-23
### 🚀 Agregado
- Esqueleto Laravel 13 / PHP 8.4 del monolito en la raíz del repo (ISSUE-105): Sanctum con abilities para dispositivos, aliases `ability`/`abilities`, sesión database sobre `accounts`, timezone `America/Caracas`, locale de Faker `es_VE`.
- Migraciones del núcleo con pruebas de esquema (ISSUE-157): directorio (persona ≠ cuenta), eventos/carreras/oleadas/categorías, inscripciones con `UNIQUE (event_id, bib)` y `(event_id, person_id)` + CHECK persona XOR equipo, `timing_marks` append-only con triggers que rechazan UPDATE/DELETE en MySQL, correcciones auditadas y `results` derivado. PK `bigint` + ULID público (trait `HasPublicUlid`).
- API `/api/v1` (ISSUE-156): `GET /time` (hora oficial), `POST /events/{ulid}/timing-marks` (lote transaccional idempotente por `client_mark_id`, respuesta assigned/orphan/duplicate) y `GET /events/{ulid}/entries` (roster de la estación con solo campos públicos; menores con iniciales).
- Seeders sintéticos (ADR-015): evento demo `vuela-caracas-21k` con 114 inscritos, 4 menores para INV-06 y admin bootstrap.
- Calidad: Pest 26 tests (esquema + API + arquitectura Pest Arch) contra MySQL real, Larastan nivel 8 limpio, Pint aplicado, assets Vite compilados.

## [0.2.0] - 2026-11-23
### 📝 Documentación
- Correcciones del feedback de la entrega 1 (revisión LIDR): alcance recortado a un **primer corte** explícito en `readme.md` (evento sembrado → estación offline → clasificación en servidor → pantalla pública), con cada funcionalidad marcada como [Corte 1]/[v2]/[Simulado], y bocetos de la pantalla de estación y de la clasificación pública.
- Modelo de datos: clave primaria unificada en el diagrama (`bigint` PK + ULID `char(26)` público UNIQUE, el entero nunca sale al exterior) y liga movida a un diagrama v2 sin la relación "vía standings".
- API: endpoints nuevos de emparejamiento de la estación (`POST /station/pairing`) y descarga del roster de inscritos (`GET /events/{e}/entries`) en `readme.md` y `spec/02-srs.md` §5.3.
- Invariante INV-06 precisada: nombre y club públicos por diseño, iniciales/pseudónimo para menores.
- Backlog: issues nuevas ISSUE-156 (endpoint idempotente de marcas), ISSUE-157 (migraciones del núcleo con pruebas de esquema) e ISSUE-158 (motor de resultados) — traen al repo las piezas heredadas que necesita el primer corte; ISSUE-149 reclasificada como cliente de la estación.
- `.claude/` limpiado: eliminados agentes y skills del proyecto anterior de pagos; `spec-gestionar` reescrito para las rutas de `spec/`.

## [0.1.1] - 2026-10-20
### 📝 Documentación
- `readme.md`: línea de autores en el encabezado del documento, alineada con `spec/README.md` (Oscar Ramon Lobo Altuve · Gabriel Toro, con sus emails).

## [0.1.0] - 2026-10-20
### 🚀 Agregado
- Especificación de la Entrega 1 de TDChronos 2.0 en `spec/`: PRD, SRS, ADR-010…018, épicas EP-24…27 (issues ISSUE-105…155), DoD G1–G15, invariantes INV-01…14, estrategia de pruebas y roadmap F1–F4 (hitos M0–M6).
- `readme.md` de la entrega con la plantilla AI4Devs (ficha, arquitectura, modelo de datos, API `/api/v1`, historias y tickets de ejemplo, política de PRs) y `prompts.md` del curso.
- Base del repositorio: `.gitignore`, `CLAUDE.md` y configuración `.claude/` (hook de validación de commits, skills y agentes).

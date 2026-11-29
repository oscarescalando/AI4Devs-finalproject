---
id: TQ-058
titulo: Navegación pública (menú superior, tema claro, Acerca de y pie)
tipo: feature
prioridad: P2
estimacion: M
estado: hecho
refiere_a: ISSUE-167
parte_de: —
rama: feature/entrega-2-ol-gt
creado: 2026-11-29
actualizado: 2026-11-29
---

# TQ-058 — Navegación pública (menú superior, tema claro, Acerca de y pie)

## Objetivo

La portada `/` y la pantalla pública del evento ganan un menú superior compartido (marca,
portada, Acerca de, acceso a sesión/panel y conmutador de tema claro/oscuro), una página
pública **Acerca de** con el resumen del aplicativo y un pie con copyright y año.

## Contexto

- ISSUE-167 (spec/04-backlog, creado para esta actividad).
- Ya existe layout compartido `components/layouts/public.blade.php` y el mecanismo de tema
  (`tc.theme` + `.dark` + `window.tcToggleTheme` en app.js).
- El cuerpo público usa utilidades oscuras fijas: hay que volverlo sensible al tema.

## Contratos públicos

- Menú superior en el layout público: marca → `/`, Inicio, Acerca de (`/about`, nueva ruta
  pública), Iniciar sesión (o Panel si hay sesión) y botón de tema.
- `/about`: vista pública con resumen del aplicativo (mismo layout).
- Pie: `© {año} TDChronos` + lema, en todas las vistas públicas.
- Textos por `lang/es/ui.php`; tema claro/oscuro persistente compartido con el panel.

## Tareas

- [x] Prueba roja: menú/pie/acerca de presentes en portada y evento; `/about` pública.
- [x] Layout público con nav+pie+tema; vista Acerca de + ruta + textos.
- [x] Ajuste de utilidades oscuras fijas a clases del tema en portada/evento.
- [x] Verificar: ./vendor/bin/pint && ./vendor/bin/phpstan analyse && ./vendor/bin/pest
- [x] DETENERSE: presentar los cambios para revisión y sugerir mensaje de commit;
      no continuar con otra actividad sin aprobación

## Criterios de aceptación

- [x] Menú (con tema y acceso a sesión) y pie (© año) en portada, evento y Acerca de (prueba).
- [x] `/about` pública con el resumen; invitado ve «Iniciar sesión», autenticado ve «Panel».
- [x] ISSUE-167: criterios marcados en el backlog.

## Bitácora

| Fecha | Estado | Nota |
|-------|--------|------|
| 2026-11-29 | abierto | Creado a pedido del usuario junto con ISSUE-167; arranca al cerrar TQ-057. |
| 2026-11-29 | hecho | Roja primero (4 pruebas) → verde. Decisiones: (1) TODO en el layout público compartido (nav+pie una sola vez para portada, evento y Acerca de); (2) el tema claro reutiliza el mecanismo del panel (`tc.theme` + `.dark` + `window.tcToggleTheme`) y el body pasa a `tc-shell` con vars — las utilidades neutras fijas de portada y leaderboard se cambiaron por variables del tema (17 en el leaderboard); (3) `.public-body` sigue el esquema del tema en vez de `color-scheme` fijo; (4) invitado ve «Iniciar sesión», autenticado ve «Ir al panel»; (5) ajuste colateral: `/about` entra a la lista blanca de rutas públicas del `RouteMiddlewareTest`. Verificación: Pint ✔, Larastan 0 ✔, Pest **594/594** (4 nuevas). |

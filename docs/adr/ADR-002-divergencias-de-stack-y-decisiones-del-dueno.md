# ADR-002 — Divergencias de stack y decisiones pendientes del dueño

Estado: **propuesto** (no cambia código). Fecha: 2026-12-07.

APYGG es un boilerplate de API para varios productos. Algunos productos del dueño fijan su
propio estándar de stack; estas son las diferencias reales y la recomendación de cada una.
Ninguna se cambia sin decisión del dueño.

| # | Tema | APYGG hoy | Estándar de producto | Recomendación |
|---|---|---|---|---|
| 1 | Base de datos | PostgreSQL 18 (`jsonb`, `ILIKE`, bloqueos, `ON CONFLICT`) | MySQL 9.7 LTS | **Mantener PostgreSQL** en APYGG. Cambiarla obliga a reescribir migraciones, `jsonb`, `ILIKE` y el linter de migraciones. Un producto con MySQL no hereda de APYGG: toma de él solo lo que no depende de la BD. |
| 2 | Autenticación de la API | JWT (`php-open-source-saver`) + API Keys; sesiones por dispositivo, refresh rotado, impersonación y 2FA construidos sobre JWT | Sanctum | **Mantener JWT**: las sesiones por dispositivo y el refresh rotado no existen en Sanctum. Sanctum no está instalado. |
| 3 | Imagen base | `dunglas/frankenphp:1.13.6-php8.5.13-bookworm` | trixie | Subir a trixie cuando FrankenPHP publique la etiqueta estable y pasen la imagen y el E2E. Es un cambio de una línea en `docker/app/Dockerfile` (y el repo de `apt.postgresql.org`). |
| 4 | Laravel | `^13.12` en `composer.json`; `composer.lock` fija 13.45 | `^13.43` | (Pendiente de aprobación) subir el mínimo de `composer.json` a `^13.45` (el lock ya lo exige). |
| 5 | Admin | No hay modelo `Admin` ni guard aparte: el back-office usa `users` + permiso `backoffice.access` + MFA | — | **Mantener**. Un guard/tabla aparte duplica sesiones, 2FA y auditoría. Si un producto necesita aislar de verdad a los administradores, que lo haga él. |
| 6 | Identificadores | Entero autoincremental; `HasUuid` para lo que se expone (ver `docs/id-strategy.md`) | UUID v7/ULID | **Decisión del dueño.** Cambiar el `Model` base afecta a todas las migraciones, factories y FKs. Si se quiere, hacerlo en el boilerplate antes del primer proyecto, no después. |

## Qué no es una divergencia

- Los probes de `HealthController` (`/health/*`) devuelven JSON simple a propósito: lo consumen
  Kubernetes/balanceadores, no clientes de la API.
- `.env.example` lleva valores de ejemplo (`REDIS_PASSWORD`, `REVERB_APP_SECRET`,
  `AWS_SECRET_ACCESS_KEY`) que `make init` sustituye por aleatorios y que `ProductionConfigGuard`
  rechaza en producción (`tests/Unit/Security/ProductionConfigGuardTest.php`).

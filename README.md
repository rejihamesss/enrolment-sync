# Enrolment Sync

Loads enrolment CSV exports from a student information system into PostgreSQL.
One import core (PHP 8.4) with three entry points: a CLI, an HTTP API, and a
React web UI. Flow: upload -> parse -> validate -> diff preview -> apply.

Full design: see `BLUEPRINT.md` in the parent directory.

## Quick start

```bash
cp .env.example .env          # adjust credentials if needed
docker compose up -d --build  # starts db (PostgreSQL 16), api, web
docker compose exec api php bin/sync create-schema
docker compose exec api php tests/run.php
```

## CLI

```bash
php bin/sync create-schema
php bin/sync import --file <csv> [--dry-run] [--format=json|text]
```

`--dry-run` never modifies the database. `--format=json` prints exactly:

```json
{"rows":[{"line":1,"action":"create","reason":"ok"}]}
```

## Configuration

Connection settings come from the environment only (never hard-coded):
`DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASSWORD`, `DB_NAME`.

## Layout

- `bin/sync` — CLI entry point
- `src/` — import core (Config, Schema, parser, diff engine)
- `public/` — HTTP API (added in a later step)
- `web/` — React + TypeScript UI (Vite, added in a later step)
- `tests/` — zero-dependency test runner (`php tests/run.php`)
- `sample/` — example CSV export
- `tools/env.sh` — shell helper for this dev machine (PATH/DOCKER_CONFIG quirks)

## Status

Steps 1-3 done: compose wiring, config, schema. Next: parser/validator,
diff engine, apply, CLI import, API, UI.

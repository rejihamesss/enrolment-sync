# Enrolment Sync

Loads enrolment CSV exports from a student information system into PostgreSQL.
One import core (PHP 8.4) with three entry points: a CLI, an HTTP API, and a
React web UI. Flow: upload -> parse -> validate -> diff preview -> apply.

Full design: see `BLUEPRINT.md`. See `DECISIONS.md` for the unclear parts of
the brief and how I resolved them, and `AI_USAGE.md` for where AI tools helped
and where their output was wrong.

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

## HTTP API

Served on http://localhost:8080 (plain PHP front controller, JSON only).

```bash
curl http://localhost:8080/api/health
curl -F "file=@sample/enrolments_sample.csv" http://localhost:8080/api/imports
# -> {"run_id":"...","file_name":"enrolments_sample.csv","counts":{"create":N,...}}

curl "http://localhost:8080/api/imports/<run_id>/lines?action=skip&page=1"
curl -X POST http://localhost:8080/api/imports/<run_id>/apply
curl -OJ http://localhost:8080/api/imports/<run_id>/rejects.csv
```

`POST /api/imports` is the preview: it stores the upload, classifies it and
returns per-action counts without writing anything. `apply` re-runs the diff
under an advisory lock and upserts create/update rows.

## Web UI

Open http://localhost:5173 (the `web` container runs the Vite dev server and
proxies `/api` to the api container). One page: upload a CSV, review the
preview (filter by action/reason, 50 rows per page), Apply, and download
`rejects.csv`. No UI library, just plain React + fetch.

## Configuration

Connection settings come from the environment only (never hard-coded):
`DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASSWORD`, `DB_NAME`.

## Layout

- `bin/sync`: CLI entry point
- `src/`: import core (Config, Schema, parser, diff engine)
- `public/`: HTTP API front controller
- `src/Http/Api.php`: API handlers
- `var/uploads/`: uploaded CSVs kept per run (gitignored)
- `web/`: React + TypeScript UI (Vite dev server on :5173, proxies /api)
- `tests/`: zero-dependency test runner (`php tests/run.php`)
- `sample/`: example CSV export
- `tools/env.sh`: shell helper for this dev machine (PATH/DOCKER_CONFIG quirks)

## Status

Steps 1-10 done: schema, parser/validator, diff engine, apply, CLI import,
HTTP API incl. rejects.csv download, React UI, and big-file + concurrency
tests (all green, incl. a 200k-row dry run under `memory_limit=128M`).
The optional MCP server was considered and deliberately left out
(see DECISIONS.md #16).

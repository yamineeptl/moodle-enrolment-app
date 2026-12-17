# Enrolment Sync

Loads student-information-system (SIS) enrolment exports (CSV) into PostgreSQL through a **web UI**, a **CLI**
and a small **HTTP API**, all sharing one import core (`src/Import/ImportPlanner.php`).

```
Upload -> Parse -> Validate -> Diff preview -> Apply
```

Every row is classified `create | update | unchanged | skip | conflict` with a reason code *before* anything is
written. Rejected rows can be downloaded as `rejects.csv` (the original columns plus `line, action, reason,
message`; the importer ignores unknown columns, so the fixed file can be re-uploaded as is).

## Quick start (Docker)

```bash
docker compose up --build
```

| Service | URL / port | Notes |
|---|---|---|
| web (Vite dev server) | http://localhost:5173 | the UI; proxies `/api` to the API |
| api (PHP 8.4) | http://localhost:8080 | creates the schema on start |
| db (PostgreSQL 16) | localhost:5432 | data kept in the `dbdata` volume |

Try it with `sample/enrolments_sample.csv`.

## CLI

```bash
docker compose exec api php bin/sync create-schema            # idempotent
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv
```

Without Docker: PHP 8.4 with `pdo_pgsql`, `mbstring` and `intl`, a PostgreSQL database, and the `DB_*` variables (below).
On Windows (cmd): `set DB_HOST=127.0.0.1` etc., then `php bin\sync ...`.

`--format=json` prints exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}, ...]}` on stdout (a summary goes to
stderr). `--dry-run` runs in a read-only transaction. Exit codes: `0` ok (rejected rows are reported, not fatal),
`2` bad arguments, `3` file problem (missing/unreadable/empty/bad header), `4` database problem, `5` another import is running.

## HTTP API

| | |
|---|---|
| `POST /api/previews` (multipart `file`) | classify the file; returns `{token, summary}`; writes nothing |
| `GET /api/previews/{token}/rows?action=&reason=&q=&offset=&limit=` | filtered, paged rows with the reason and what would change |
| `GET /api/previews/{token}/rejects.csv` | rows that need fixing |
| `POST /api/previews/{token}/apply` | apply exactly the previewed bytes |
| `GET /api/health` | liveness |

Errors are `{"error":{"code","message"}}` with a suitable HTTP status. There is no authentication: run it on a trusted network.

## MCP server (optional)

`php bin/mcp` speaks MCP over stdio with `preview_import {path}` and `apply_import {path, token}`. `apply_import` refuses
without a token issued by `preview_import` for the same file content. Example client config:

```json
{ "mcpServers": { "enrolment-sync": { "command": "php", "args": ["/path/to/enrolment-sync/bin/mcp"],
  "env": { "DB_HOST": "127.0.0.1", "DB_NAME": "sync", "DB_USER": "sync", "DB_PASSWORD": "sync" } } } }
```

## Tests

```bash
docker compose exec api php tests/run.php            # everything, including the 200,000-row / 128M test
docker compose exec api php tests/run.php --fast     # skip the 200k-row test
docker compose exec api php tests/run.php Concurrent # run tests whose name contains a string
```

No Composer packages are needed (a ~60-line runner lives in `tests/`). Database tests use their own database
(`TEST_DB_NAME`, default `sync_test`, created automatically and wiped per test) and are skipped if PostgreSQL is
unreachable. UI type-check/build: `cd web && npm install && npm run build`.

What the tests prove: the brief's reason codes on an empty database; "invalid rows take no part in in-file checks";
normalisation and UTC storage; importing twice changes nothing; stale data never overwrites newer data; dry runs write
nothing; a failing import rolls back completely; concurrent imports are atomic and cannot deadlock (the test fails if the
advisory lock is removed); a 200k-row file imports within `memory_limit=128M`; the API store/token rules; MCP apply
refusal; CLI shape, arguments and exit codes.

## Configuration

All via environment variables (see `.env.example`; Docker Compose reads a `.env` file).

| Variable | Default | Meaning |
|---|---|---|
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `5432` | PostgreSQL location (`db` inside Compose) |
| `DB_NAME` / `DB_USER` / `DB_PASSWORD` | `sync` / `sync` / `sync` | credentials |
| `STORAGE_DIR` | `./storage` | uploaded files and preview results (API/MCP) |
| `LOCK_TIMEOUT_MS` | `30000` | how long an import waits for another running import |
| `PREVIEW_TTL` | `3600` | seconds a preview token stays valid |
| `TEST_DB_NAME` | `sync_test` | database used by the test-suite |

## Layout

```
bin/sync, bin/mcp          entry points            src/Domain/   normalisation, dates, validation (pure)
public/index.php           API entry point         src/Csv/      streaming CSV reader
src/Import/ImportPlanner   the shared core         src/Db/       PostgreSQL store, bulk writer, schema
src/Import/ImportService   preview()/apply()       src/Cli, Http, Mcp   thin adapters
web/                       React + TypeScript UI   tests/        runner + tests
```

Design choices and every ambiguity found in the brief are in [DECISIONS.md](DECISIONS.md).
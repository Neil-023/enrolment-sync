# Enrolment Sync

A Student Information System (SIS) CSV enrolment sync tool that validates, previews diffs, and applies enrolments into PostgreSQL 16 via a shared PHP 8.4 import core, CLI, HTTP API, and React + TypeScript (Vite) web UI.

## Prerequisites

- Docker & Docker Compose
- Git

*(PHP 8.4, Composer, Node 22, and PostgreSQL 16 all run inside Docker containers—no local runtimes required.)*

## Configuration

Copy `.env.example` to `.env` and adjust values as needed. Connection settings are read from environment variables and are never hard-coded:

| Variable | Default | Description |
| :--- | :--- | :--- |
| `DB_HOST` | `db` | PostgreSQL hostname (inside Docker network) |
| `DB_PORT` | `5432` | PostgreSQL container port |
| `DB_PORT_EXTERNAL` | `5432` | Host port mapped to PostgreSQL |
| `DB_USER` | `sync` | PostgreSQL username |
| `DB_PASSWORD` | `sync` | PostgreSQL password |
| `DB_NAME` | `sync` | PostgreSQL database name |
| `API_PORT` | `8080` | Host port mapped to the PHP HTTP API |
| `WEB_PORT` | `5173` | Host port mapped to the Vite dev server |
| `VITE_API_URL` | `http://localhost:8080` | API base URL used by the web UI |

## Setup & Running

Start all services (PostgreSQL 16, PHP 8.4 API, Node 22 Vite UI):
   ```bash
   docker compose up --build -d
   ```
## Verify Services
- Web UI: http://localhost:5173
- API health check: http://localhost:8080/api/health

## Running Tests
```bash
docker compose exec -T api vendor/bin/phpunit
docker compose run --rm --no-deps web npx tsc --noEmit
docker compose run --rm --no-deps web npm run lint
docker compose run --rm --no-deps web npm run build
```

## CLI Usage

Initialize (or idempotently verify) the PostgreSQL schema:

```bash
docker compose exec -T api php bin/sync create-schema
```
Preview an import without modifying the database (--dry-run):

```bash
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=text
```

Apply an import to PostgreSQL:

```bash
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv --format=text
```

### 200,000-Row / 128 MB Memory Benchmark
Verify large-file streaming under the strict memory_limit=128M constraint:
```bash
docker compose exec -T api php -d memory_limit=128M tests/benchmark_200k.php
```

## HTTP API
Base URL: `http://localhost:8080`

| Method & Path | Description |
| :--- | :--- |
| `GET /api/health` | Health check |
| `POST /api/imports` | Upload CSV (`multipart/form-data`, field `file`) and generate a persisted diff preview |
| `GET /api/imports/{batchId}` | Fetch batch summary and action/reason counts |
| `GET /api/imports/{batchId}/rows` | Paginated preview rows (`?action=&reason=&search=&page=1&per_page=50`) |
| `POST /api/imports/{batchId}/apply` | Apply a previewed batch inside a PostgreSQL advisory lock |
| `GET /api/imports/{batchId}/rejects.csv` | Stream `skip` and `conflict` rows as CSV for remediation |

## Web UI

Open `http://localhost:5173`:

1. Drag and drop or select a CSV file (e.g., `sample/enrolments_sample.csv`) and click **Upload & Preview Diff**.
2. Review summary counts (`Create`, `Update`, `Unchanged`, `Skip`, `Conflict`), filter by action/reason or search by email/course, and inspect field-level diffs before anything is written.
3. Click **Download rejects.csv** to export `skip` and `conflict` rows with line numbers and reasons for remediation.
4. Click **Apply Import** to commit valid creates/updates atomically into PostgreSQL.

## MCP Server (Stdio)

The import core is also exposed as a Model Context Protocol (MCP) JSON-RPC 2.0 server over stdio via `php bin/mcp`:

```bash
docker compose exec -T api php bin/mcp
```
Exposed tools:
- `preview_import` (`{ "file": "<path>" }`): validates and previews a CSV without modifying enrolment tables, returning summary counts, sample issues, and a preview_token.

- `apply_import` (`{ "file": "<path>", "preview_token": "<token>" }`): verifies that preview_token was issued for the exact SHA-256 contents of file before applying the batch.

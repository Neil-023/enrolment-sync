# Decisions & Ambiguities

This document covers the gaps and ambiguities I found in the challenge brief, how I chose to resolve them, and the main technical trade-offs behind the implementation.

## Ambiguities in the Brief

### 1. Upserts vs. Deleting Missing Records
The brief mentions that *"after an import, the database must match the file"* while also noting that *"files come from several exporting systems."* However, the diff specification (`create`, `update`, `unchanged`, `skip`, `conflict`) has no `delete` action for records absent from a CSV.

- **Decision:** Treat each import as an additive upsert keyed on `(email, course_code)`. Enrolments missing from a file are left untouched so importing from one SIS does not wipe out records managed by another.

### 2. Duplicate Rows Within the Same File
One general rule says *"never overwrite stored data with older data,"* while the CLI specification states that for `duplicate_in_file`, *"the first occurrence wins and the later row is skipped,"* and `stale_source` applies when a later duplicate has an older `source_updated_at`.

- **Decision:** Follow the CLI contract strictly. Within a single CSV, the first valid occurrence of `(email, course_code, role)` wins. Any later row with the same key and an older `source_updated_at` is skipped as `stale_source`; any other later duplicate is skipped as `duplicate_in_file`. When comparing against existing records in PostgreSQL, incoming rows with an older `source_updated_at` than the stored row are skipped as `stale_source`.

### 3. Role Conflicts Take Precedence Over `stale_source`
In `sample/enrolments_sample.csv`, row 15 (`user15@example.com`, `ENG120`, `assistant`, `2026-02-14`) and row 16 (`USER15@EXAMPLE.COM`, `ENG120`, `teacher`, `2026-02-11`) refer to the same user and course with different roles, and row 16 has an older timestamp.

- **Decision:** Normalise email casing before grouping rows. Because `stale_source` only applies when email, course, **and role** match, rows sharing `(email, course_code)` with different roles are all flagged as `conflict` (`role_conflict_in_file`), regardless of their timestamps.

### 4. Role Changes Across Separate Imports
While `role_conflict_in_file` flags differing roles for the same `(email, course_code)` within a single file, the brief does not prohibit a user changing roles over time across separate imports.

- **Decision:** Flag differing roles within the same file as `conflict` (`role_conflict_in_file`). Across separate imports, a row with a newer `source_updated_at` and a changed role is treated as a valid `update`, while an older timestamp is skipped as `stale_source`.

### 5. Change Detection (`update` vs. `unchanged`) and User Display Names
When re-importing an existing enrolment with `source_updated_at >= stored`, the brief does not specify whether a changed `first_name` or `last_name` (when enrolment fields themselves are identical) counts as an `update`, or how a multi-course CSV with differing names for the same user should behave.

- **Decision:** Exclude DB-stale rows first, then rank remaining rows per `email` by `(source_updated_at DESC, line_number ASC)`. Classify a row as `update` if any enrolment field (`role`, `starts_at`, `ends_at`, `status`) changed, or if it is the top-ranked row for that user (`source_updated_at >= users.source_updated_at`) and `first_name` or `last_name` changed. During apply, `users` ranking includes `create`, `update`, and `unchanged` rows so a newer `unchanged` row prevents an older `update` row from overwriting the user's name, while the outer upsert filters to `create`/`update` winners so pure re-imports remain zero-write. Name-only updates also advance `enrolments.source_updated_at`, and `previous_state.applies_user_name` keeps the Web UI diff column aligned with what the backend actually updates.

### 6. Extra Columns in Input CSVs
The brief lists 9 input columns, but `sample/enrolments_sample.csv` includes a 10th `notes` column (populated on row 20).

- **Decision:** Map CSV columns by normalized header name instead of column position. Extra unrecognised columns are tolerated and ignored during persistence rather than failing the row.

### 7. Validation Precedence and Fixed Reason Codes
A malformed row can violate several rules at once, and the JSON output schema defines a fixed list of 8 reason codes without separate codes for invalid `role`, invalid `status`, malformed CSV column counts, or invalid UTF-8 bytes.

- **Decision:** Validate rows in a fixed order and stop at the first failure so invalid rows never participate in duplicate or role-conflict checks:
  1. Malformed CSV structure or invalid UTF-8 bytes
  2. Empty required field (`missing_field`)
  3. Invalid `role` or `status` value
  4. Invalid email address (`invalid_email`)
  5. Invalid timestamp (`bad_date`)
  6. `ends_at < starts_at` (`ends_before_start`)

  Invalid `role`, invalid `status`, malformed rows, and invalid UTF-8 map to `skip` / `missing_field` to stay strictly within the 8-code JSON schema, while recording a specific human-readable `detail` message for the Web UI and `rejects.csv`.

### 8. Course Code Normalisation and Equal Start/End Timestamps
The brief does not state whether `course_code` matching is case-sensitive or whether `ends_at == starts_at` is valid.

- **Decision:** Normalise `course_code` by trimming, collapsing internal whitespace, and uppercasing (`cs101` -> `CS101`) so case variants do not split courses or hide `role_conflict_in_file`. Allow `ends_at == starts_at` because only `ends_at < starts_at` triggers `ends_before_start` (enforced both in `RowValidator` and in PostgreSQL via `CHECK (ends_at >= starts_at)`).

### 9. Display Name Normalisation and `Pacific/Auckland` DST Edge Cases
The brief requires normalising display names and converting offset-free `Pacific/Auckland` local timestamps to UTC, without defining casing rules, explicit offsets, or daylight-saving transitions.

- **Decision:**
  - **Display names:** Normalise using Unicode NFC (`ext-intl`), trim leading/trailing whitespace (including non-breaking spaces), and collapse repeated internal spaces while preserving existing casing and punctuation (such as `O'Brien` or Māori macrons).
  - **Timestamps:** Reject values containing explicit offsets (`Z`, `+13:00`) or missing time components as `bad_date`. Detect non-existent DST spring-forward times (such as `2026-09-27T02:30:00`) via local round-trip checks and reject them as `bad_date`. Ambiguous DST fall-back times (such as `2026-04-05T02:30:00`) resolve deterministically through PHP's `DateTimeZone('Pacific/Auckland')` parser.

## Architecture & Setup Trade-Offs

- **Chunked Streaming into PostgreSQL (`memory_limit=128M`):** To process 200,000 rows within PHP's 128 MB limit, `memory_limit=128M` is enforced in `docker/php/php.ini` from the start and upload limits are raised to `64M` (`post_max_size = 70M`) for large CSV files. CSV rows are streamed via PHP generators, inserted in 1,000-row parameterized batches into PostgreSQL for SQL-based deduplication and diffing, and streamed back out via keyset pagination (`LIMIT 2000`) rather than holding the dataset in PHP arrays.

- **Zero-Footprint CLI `--dry-run` & Post-Commit Streaming:** CLI imports stage rows into a session-scoped `CREATE TEMP TABLE ... ON COMMIT PRESERVE ROWS` (explicitly dropped in a `finally` block). Dry runs stream the classified diff and always roll back so zero persistent tables are touched; live runs execute `COMMIT` *before* streaming `--format=json` to `STDOUT` so a failed commit never emits applied output. Both paths share the exact same SQL classification logic as the persistent HTTP preview workflow.

- **Concurrency Control via `pg_advisory_xact_lock`:** All mutating imports acquire PostgreSQL transaction-scoped advisory lock `7302027` and re-classify against the latest committed database state inside the transaction. Because the lock is transaction-scoped, PostgreSQL releases it automatically on `COMMIT` or `ROLLBACK`, avoiding leaked locks if a worker fails.

- **Multi-Worker Built-in PHP Server:** The `api` container runs PHP's built-in server with `PHP_CLI_SERVER_WORKERS=4` so simultaneous HTTP import requests execute in parallel against PostgreSQL locking instead of blocking each other on a single worker. (In production, PHP-FPM behind Nginx would replace the built-in server.)

- **Explicit TypeScript Strictness:** Added `"strict": true` explicitly to `web/tsconfig.app.json` to match `docs/CONVENTIONS.md`.

- **`rejects.csv` Contents & Fidelity:** `rejects.csv` includes all rows classified as `skip` or `conflict`, preserving the original CSV columns plus appended `line_number`, `action`, `reason`, and `detail` columns so registrars can fix and re-upload records directly. Rows are streamed in 2,000-row chunks using RFC 4180 quoting (`fputcsv` with `$escape = ''`).

- **Startup Schema Initialization & Fresh-Clone Bootstrap:** On startup, the `api` container auto-installs Composer dependencies if `vendor/autoload.php` is absent (matching `web`'s `npm install`) and runs the idempotent `php bin/sync create-schema` before starting the HTTP server, so a fresh `docker compose up` works out of the box without a `.env` file. `DatabaseConfig` also accepts standard libpq `PG*` variables (`PGHOST`–`PGPASSWORD`) as fallbacks and preserves raw password whitespace without trimming.

- **Server-Side Paginated Preview in Web UI:** Rather than parsing or storing 200,000 rows in browser memory, the React UI fetches paginated, filterable slices (`GET /api/imports/{id}/rows`) directly from PostgreSQL staging. This keeps the browser responsive on large exports while showing field-level before/after diffs (`previous_state`) for `update` rows.

- **MCP Token-to-File Binding (`bin/mcp`):** `apply_import` verifies both the `preview_token` and the current SHA-256 digest of the target file against `import_batches.file_sha256` inside `ImportEngine::applyByPreviewToken()`. This prevents an agent from previewing one file and applying a different or modified file with the same token, while keeping the MCP server dependency-free over stdio JSON-RPC 2.0.

## What I Would Improve With More Time

- **Production Web Server:** Replace PHP's multi-worker built-in server (`PHP_CLI_SERVER_WORKERS=4`) with PHP-FPM behind Nginx for production-grade timeouts, request buffering, and graceful worker restarts.
- **Staging Table Retention:** Add a scheduled cleanup job (or TTL) to purge old `import_batches` and `import_staging_rows` records after a configurable retention window so large 200k-row uploads do not grow storage indefinitely.
- **Frontend Automated Tests:** Add Vitest + React Testing Library tests covering file upload validation, filter state transitions, and diff rendering alongside the existing backend unit and integration test suites.
- **Optional Soft-Deactivation Mode:** If a single authoritative SIS ever requires full-snapshot reconciliation, add an opt-in `--reconcile-missing` mode scoped by source system rather than implicitly deleting rows from multi-SIS exports.

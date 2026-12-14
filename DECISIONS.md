# Decisions & Ambiguities

This document covers the gaps and ambiguities I found in the challenge brief, how I chose to handle them, and the main technical trade-offs behind the setup.

## Ambiguities in the Brief

### 1. Upserts vs. Deleting Missing Records
The brief mentions that *"after an import, the database must match the file"* while also noting that *"files come from several exporting systems."* However, the diff specification (`create`, `update`, `unchanged`, `skip`, `conflict`) has no `delete` action for records absent from a CSV.

- **Decision:** Treat each import as an additive upsert keyed on `(email, course_code)`. Enrolments missing from a file are left untouched so importing from one SIS does not wipe out enrolments managed by another.

### 2. Duplicate Rows Within the Same File
One general rule says *"never overwrite stored data with older data,"* while the CLI specification states that for `duplicate_in_file`, *"the first occurrence wins and the later row is skipped,"* and `stale_source` applies when a later duplicate has an older `source_updated_at`.

- **Decision:** Follow the CLI contract strictly. Within a single CSV, the first valid occurrence of `(email, course_code, role)` wins. Any later row with the same key and an older `source_updated_at` is skipped as `stale_source`; any other later duplicate is skipped as `duplicate_in_file`. When comparing against existing records in PostgreSQL, incoming rows with an older `source_updated_at` than the stored row are skipped as `stale_source`.

### 3. Role Conflicts Take Precedence Over `stale_source`
In `sample/enrolments_sample.csv`, row 15 (`user15@example.com`, `ENG120`, `assistant`, `2026-02-14`) and row 16 (`USER15@EXAMPLE.COM`, `ENG120`, `teacher`, `2026-02-11`) refer to the same user and course with different roles, and row 16 has an older timestamp.

- **Decision:** Normalise email casing before grouping rows. Because `stale_source` only applies when email, course, **and role** match, rows sharing `(email, course_code)` with different roles are all flagged as `conflict` (`role_conflict_in_file`), regardless of their timestamps.

### 4. Extra Columns in Input CSVs
The brief lists 9 input columns, but `sample/enrolments_sample.csv` includes a 10th `notes` column (used on row 20).

- **Decision:** Map CSV columns by normalized header name instead of column position. Extra unrecognised columns are ignored during import rather than failing the row.

### 5. Validation Order and Fixed Reason Codes
A malformed row can break more than one rule at once (for example, an empty `last_name` and an invalid `email`), and the JSON output schema defines a fixed list of 8 reason codes without separate codes for invalid `role` or `status` values.

- **Decision:** Run row validation in a fixed order—`missing_field` -> `invalid_email` -> `bad_date` -> `ends_before_start`—and stop on the first failure. Failed rows are excluded from duplicate and role-conflict checks. *(Mapping for invalid `role` and `status` values will be finalized alongside the validator.)*

### 6. Display Name Normalisation and `Pacific/Auckland` DST Edge Cases
The brief requires normalising display names and converting `Pacific/Auckland` local timestamps (with no offset) to UTC, without defining casing rules or daylight-saving edge cases.

- **Decision:** Normalise display names using Unicode NFC (`ext-intl`), trim leading/trailing whitespace (including non-breaking spaces), and collapse repeated internal spaces while keeping existing casing and punctuation intact (such as `O'Brien` or Māori macrons). For `Pacific/Auckland` timestamps, non-existent spring-forward times will be rejected as `bad_date` via round-trip date checks, and fall-back overlap handling will be documented with the timestamp parser.

## Architecture & Setup Trade-Offs

- **Streaming Batches into PostgreSQL (`memory_limit=128M`):** To process 200,000 rows within PHP's 128 MB limit, `memory_limit=128M` is enforced in `docker/php/php.ini` from the start, and upload limits are bumped to `64M` for large CSV files. Rather than loading an entire CSV into PHP arrays, rows will be streamed in small batches into PostgreSQL so deduplication and diffing happen in SQL.
- **Concurrent API Workers in Docker:** The `api` container runs PHP's built-in server with `PHP_CLI_SERVER_WORKERS=4` so simultaneous HTTP import requests actually run in parallel against PostgreSQL locks instead of blocking each other on a single worker. (In production, PHP-FPM behind Nginx would replace the built-in server.)
- **TypeScript Strictness:** Added `"strict": true` explicitly to `web/tsconfig.app.json` to match `docs/CONVENTIONS.md`.

### 7. Validation Precedence & Fixed Reason Code Set
- **Ambiguity:** A row may fail multiple checks simultaneously, and the 8 CLI JSON reason codes do not include dedicated codes for invalid `role`, invalid `status`, malformed CSV column counts, or invalid UTF-8 bytes.
- **Resolution:** Evaluate row validation in a fixed order: malformed CSV/invalid UTF-8 -> empty required field -> invalid `role`/`status` -> `invalid_email` -> `bad_date` -> `ends_before_start`. Invalid `role`, `status`, malformed rows, and invalid UTF-8 map to `skip` / `missing_field` to stay strictly within the 8-code JSON schema, while recording a specific human-readable `detail` message for the UI and `rejects.csv`.

### 8. Course Code Normalisation & Equal Start/End Timestamps
- **Ambiguity:** The brief does not state whether `course_code` matching is case-sensitive or whether `ends_at == starts_at` is valid.
- **Resolution:** Normalise `course_code` by trimming, collapsing internal whitespace, and uppercasing (`cs101` -> `CS101`) so case variants do not split courses or mask `role_conflict_in_file`. Allow `ends_at == starts_at` because only `ends_at < starts_at` constitutes `ends_before_start` (enforced both in `RowValidator` and the PostgreSQL `CHECK (ends_at >= starts_at)` constraint).

### 9. Strict ISO-8601 Local Timestamps & `Pacific/Auckland` DST Transitions
- **Ambiguity:** The brief specifies offset-free ISO-8601 timestamps in `Pacific/Auckland` without defining handling for explicit offsets (`Z`, `+13:00`), date-only values, or DST gaps/folds.
- **Resolution:** Reject timestamps containing explicit offsets or missing time components as `bad_date`. Detect non-existent spring-forward times (e.g., `2026-09-27T02:30:00`) via local round-trip verification and reject them as `bad_date`. Ambiguous fall-back times (e.g., `2026-04-05T02:30:00`) resolve deterministically via PHP's `DateTimeZone('Pacific/Auckland')` parser.


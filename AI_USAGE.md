# AI Tool Usage

I used Gemini as a technical and pair-programming assistant while building this project. Every config file, command, and line of code was reviewed, run locally, and verified before committing.

## Where AI Helped

- **Reviewing the Brief & Sample Data:** Used AI to break down the requirements, surface ambiguities in the specification (such as additive upserts across multiple exporting systems and `role_conflict_in_file` taking precedence over `stale_source` on rows 15–16 of `sample/enrolments_sample.csv`), and identify edge cases like `Pacific/Auckland` daylight-saving transitions and Unicode NFC normalisation.

- **Docker & Initial Project Setup:** Used AI to draft the PHP 8.4 Dockerfile (`pdo_pgsql`, `intl`, Composer), `php.ini` resource limits, `docker-compose.yml`, and the Vite + React + TypeScript scaffolding steps.

- **Schema, Parsing & Validation Layer:** Assisted with drafting idempotent PostgreSQL DDL (`SchemaManager`), streaming `fgetcsv` parsing (including PHP 8.4's explicit `$escape` parameter), Unicode NFC normalisation, and `Pacific/Auckland` DST round-trip validation tests.

- **PostgreSQL Staging Engine & Concurrency Tests:** Assisted in designing the set-based SQL diff queries (`role_conflict_in_file`, `duplicate_in_file`, `stale_source`, and `DISTINCT ON` user upserts), transaction-scoped `pg_advisory_xact_lock` coordination, streaming JSON CLI writer, and multi-process concurrency integration tests.

- **HTTP API & Streaming Rejects Export:** Assisted with structuring `ImportQueryService` (paginated preview filtering and chunked CSV streaming), a global-state-free `ImportController` + `HttpRequest`/`HttpResponse` layer, and end-to-end API integration tests.

- **React + TypeScript Web UI:** Assisted with scaffolding the strict-TypeScript API client (`web/src/api/client.ts`), filterable paginated diff preview table with field-level before/after diff rendering, upload form, and summary cards.

- **Stdio MCP Server:** Assisted with implementing the zero-dependency JSON-RPC 2.0 stdio transport (`src/Mcp/McpServer.php`, `bin/mcp`), SHA-256 preview-token verification in `ImportEngine::applyByPreviewToken()`, and integration tests covering token/file-mismatch refusals.

- **Independent AI Audit Pass:** Ran a fresh-context review of the full repository against the challenge brief before submission to surface subtle SQL precedence, Linux compatibility, and frontend state edge cases.

## Where AI Output Needed Correcting

1. **Docker Commands on Windows Git Bash:**
   - **What went wrong:** The initial `docker compose run -w /app ...` and `docker compose exec db ...` commands failed on Windows because Git Bash automatically rewrites `/app` into a Windows path and does not allocate an interactive TTY by default.
   - **How I noticed & fixed it:** Running the commands locally surfaced the path-mapping and TTY errors right away. Fixed by prefixing path-sensitive commands with `MSYS_NO_PATHCONV=1` and passing `-T` to `docker compose exec` in non-interactive shells.

2. **TypeScript `strict` Mode in the Vite Template:**
   - **What went wrong:** The generated `web/tsconfig.app.json` did not include `"strict": true`, which is required by `docs/CONVENTIONS.md`.
   - **How I noticed & fixed it:** Inspected `web/tsconfig.app.json` directly after scaffolding the frontend, added `"strict": true` explicitly, and verified the build with `npx tsc --noEmit`.

3. **POST Size Headroom in `php.ini`:**
   - **What went wrong:** Both `upload_max_filesize` and `post_max_size` were initially set to `64M`, leaving no headroom for HTTP `multipart/form-data` boundaries and form fields on a 64 MB upload.
   - **How I noticed & fixed it:** While reviewing `docker/php/php.ini`, bumped `post_max_size` to `70M` so multipart overhead does not reject a valid 64 MB file.

4. **React 19 `set-state-in-effect` Rule in `web/src/App.tsx`:**
   - **What went wrong:** The initial `App.tsx` triggered `loadRows()` (which synchronously called `setIsLoadingRows(true)`) inside a `useEffect` watching `[batch, filters]`, violating React 19's `react-hooks/set-state-in-effect` lint rule and causing duplicate row fetches when `handleApply` updated `batch`.
   - **How I noticed & fixed it:** Running `npx eslint src` flagged it immediately. Refactored row loading to be event-driven from the upload, apply, and filter handlers with a `requestIdRef` sequence guard to discard stale out-of-order responses.

5. **Pre-Submission Audit: SQL Precedence, False-Positive Test & Non-Brief Review Trap:**
   - **What went wrong:** Pre-submission auditing and fresh-clone testing uncovered a multi-course `user_rank` / `unchanged` user-upsert divergence in `ImportEngine.php`, a false-positive `DatabaseConfigTest::testThrowsWhenPortIsNotNumeric()` test (it omitted `DB_PASSWORD` and passed on the missing-password exception instead of testing `DB_PORT`), missing `vendor/` auto-install on fresh `docker compose up`, lowercase `docker/php/dockerfile`, and Windows CRLF line endings. The independent AI review also erroneously flagged an undocumented starter-file HTML comment as a critical missing requirement.
   - **How I noticed & fixed it:** Cross-checked every finding against the challenge brief before acting: rejected the non-brief HTML comment suggestion, added `expectExceptionMessage('Invalid DB_PORT')` with `DB_PASSWORD` in `DatabaseConfigTest`, wrote failing regression tests first for the multi-course SQL bugs, aligned the UI name-diff display (`applies_user_name`), added Composer bootstrap to `docker-compose.yml`, renamed `Dockerfile`, and enforced LF endings via `.gitattributes`.
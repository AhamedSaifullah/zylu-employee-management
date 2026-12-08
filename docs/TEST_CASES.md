# TEST_CASES.md — Verification plan

Status: planned; no tests executed. References: SPECIFICATION.md, ARCHITECTURE.md, API_CONTRACT.md.

## Setup and fixtures

Use isolated SQLite test databases, fictional users and frozen UTC dates. Create admin, active owner, another active employee, inactive employee and soft-deleted employee. Use 2026-12-08 as default reference; use explicit leap-year dates for AT-08. Assert database state as well as HTTP responses. Never use a real employee database. Flutter tests use injected fake repositories; integration tests use the actual API.

## Traceable acceptance matrix

| ID | Trace | Scenario / expected outcome | Test layer | Status |
|---|---|---|---|---|
| AT-01 | FR-01,12 | Authenticated seeded list returns all non-deleted records once. | Backend feature | Not run |
| AT-02 | BR-01, FR-03 | Active >5 years: true and green label. | Backend unit | Not run |
| AT-03 | BR-01 | Exactly five years: false. | Backend unit | Not run |
| AT-04 | BR-01 | Five years plus one day: true. | Backend unit | Not run |
| AT-05 | BR-01 | One day short: false. | Backend unit | Not run |
| AT-06 | BR-03 | Inactive long-serving: visible, neutral. | Backend feature | Not run |
| AT-07 | BR-03 | Inactive recent: visible, neutral. | Backend feature | Not run |
| AT-08 | BR-02 | Joined 2020-02-29; 2025-02-28 false, 2025-03-01 true. | Backend unit | Not run |
| AT-09 | BR-05 | Invalid/future date rejected on create and edit. | Backend feature | Not run |
| AT-10 | FR-02, BR-04 | Correct response types and calendar tenure. | Backend feature | Not run |
| AT-11 | FR-05 | Loading state visible. | Flutter widget/state | Not run |
| AT-12 | FR-05 | Empty authenticated directory: 200 and empty UI. | Backend feature | Not run |
| AT-13 | FR-06 | Timeout/error then retry success. | Flutter widget/state | Not run |
| AT-14 | FR-07 | Mixed case, whitespace and literal wildcard search. | Backend feature | Not run (P1) |
| AT-15 | FR-08 | Combined filters and reset correct. | Backend feature | Not run (P1) |
| AT-16 | API 9 | Invalid query returns 422. | Backend feature | Not run (P1) |
| AT-17 | FR-09 | Summary unchanged by filters; excludes deleted. | Backend feature | Not run (P1) |
| AT-18 | FR-10,23 | Refresh/mutation updates list and summary. | Backend feature | Not run |
| AT-19 | FR-11 | Mobile and desktop no overflow. | Flutter widget/state + manual | Not run (P1) |
| AT-20 | FR-07–08 | Rapid searches: latest selection wins. | Flutter widget/state | Not run (P1) |
| AT-21 | NFR-04,08 | Fresh clone runs using README. | Fresh-clone manual | Not run |
| AT-22 | FR-03 | Widget highlights eligible only. | Flutter widget/state | Not run |
| AT-23 | BR-02 | Advance frozen date: eligibility changes without write. | Backend unit | Not run |
| AT-24 | FR-13 | Valid admin and employee login returns token and role. | Backend feature | Not run |
| AT-25 | BR-08 | Wrong password, inactive/deleted login returns generic 401. | Backend feature | Not run |
| AT-26 | FR-14 | Registration creates active employee and hashed user, login works. | Backend feature | Not run |
| AT-27 | BR-06 | Duplicate normalized email returns 422, no partial records. | Backend feature | Not run |
| AT-28 | BR-06 | Failed profile insert rolls back user creation. | Backend feature | Not run |
| AT-29 | FR-21 | Guest list/detail/mutation/me/logout rejected 401. | Backend feature | Not run |
| AT-30 | FR-16 | Admin creates employee; employee POST returns 403. | Backend feature | Not run |
| AT-31 | FR-17 | Owner updates name/email successfully. | Backend feature | Not run |
| AT-32 | FR-21 | Employee edits another employee: 403, unchanged DB. | Backend feature | Not run |
| AT-33 | BR-07 | Owner attempts status/date/role/code update: 403, unchanged DB. | Backend feature | Not run |
| AT-34 | FR-17 | Admin changes joining date; eligibility recalculated. | Backend feature | Not run |
| AT-35 | FR-18 | Deactivate: all existing tokens revoked; login blocked; record visible neutral. | Backend feature | Not run |
| AT-36 | FR-18 | Reactivate: fresh login succeeds, old tokens fail. | Backend feature | Not run |
| AT-37 | FR-19 | Admin soft-delete retains DB rows, excludes directory/detail/summary, revokes tokens. | Backend feature | Not run |
| AT-38 | FR-21 | Employee delete returns 403; record unchanged. | Backend feature | Not run |
| AT-39 | FR-15 | Logout revokes current token; other valid sessions unaffected. | Backend feature | Not run |
| AT-40 | BR-08 | Expired/revoked token returns 401; client clears state and routes Login. | Backend feature | Not run |
| AT-41 | BR-06 | Registration role/status injection rejected; no admin creation. | Backend feature | Not run |
| AT-42 | FR-20 | Five screens reachable by correct roles; forbidden routes guarded. | Flutter widget/state + manual | Not run |
| AT-43 | FR-22 | Field errors displayed; pending submit disabled. | Flutter widget/state | Not run |
| AT-44 | FR-19 | Cancel delete leaves data unchanged; confirm calls API. | Flutter widget/state | Not run |
| AT-45 | BR-09 | Deleted ID detail/update/delete returns 404 for admin; email remains reserved. | Backend feature | Not run |
| AT-46 | NFR-03 | API responses/logs omit password/token hashes and credentials. | Backend feature + manual | Not run |
| AT-47 | BR-08 | Concurrent login/deactivation cannot leave usable inactive session. | SQLite concurrency integration | Not run |
| AT-48 | FR-23 | Failed mutation preserves prior UI data and reports error. | Flutter widget/state | Not run |
| AT-49 | FR-21 | Authenticated employee can read another non-deleted employee. | Backend feature | Not run |
| AT-50 | BR-07 | Duplicate email on edit returns 422; transaction unchanged. | Backend feature | Not run |

## Execution details

- Backend unit: freeze clock; test anniversary boundaries, leap day and changing reference date without a database write.
- Backend feature: use JSON requests with real Sanctum tokens for lifecycle tests; assert status, schema, database rows, token counts and absence of secrets. Test rollback by inducing a controlled profile-insert failure. Test duplicate normalized emails on create and edit.
- Concurrency: use a temporary file-backed SQLite database, independent connections/processes and coordinated login/deactivation attempts in both orderings; assert inactive account cannot use any resulting token and no usable token survives. Record lock errors and retry behavior.
- Flutter: fake success, empty, 401, 403, 422, timeout and out-of-order responses; assert navigation, field errors, pending buttons, eligibility style and retained data on failure.
- Manual end-to-end: register, login, list, edit own name/email, attempt forbidden edit via API, logout; admin login, add, change joining date, deactivate, reactivate and delete. Verify a second employee session is invalidated. Verify mobile and web separately.
- Fresh clone: follow README in a clean directory; install dependencies, configure SQLite, migrate/seed, run backend and frontend, verify demo credentials and core flows.

## Commands (planned, verify after scaffolding)

From `backend/`: `php artisan test`. From `frontend/`: `flutter analyze` and `flutter test`. Record command, environment, exit code, pass/fail counts and evidence in the development log.

## Exit criteria

All P0 cases pass; P1 cases pass if implemented or are explicitly deferred. No known authorization bypass, credential leak or broken eligibility. Document untested platforms and blockers; never mark a test passed without evidence.

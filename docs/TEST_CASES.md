# TEST_CASES.md — Verification plan

Status: acceptance plan reconciled under D01–D10. The matrix records acceptance results through Phase 7. All 44 P0 cases passed. Six P1 cases are deferred. References: SPECIFICATION.md, ARCHITECTURE.md, API_CONTRACT.md.

## Setup and fixtures

Use isolated SQLite test databases, fictional users and frozen UTC dates. Create admin, active owner, another active employee, inactive employee and soft-deleted employee. Use 2026-12-08 as default reference; use explicit leap-year dates for AT-08. Assert database state as well as HTTP responses. Never use a real employee database. Flutter tests use injected fake repositories; integration tests use the actual API.

## Traceable acceptance matrix

| ID | Trace | Scenario / expected outcome | Test layer | Status |
|---|---|---|---|---|
| AT-01 | FR-01,12 | Authenticated seeded list returns all non-deleted records once. | Backend feature | Passed |
| AT-02 | BR-01, FR-03 | Backend verifies eligibility and a true is_long_serving flag for an active employee past five years. Flutter verifies green highlighting and the textual indicator. | Backend unit and feature + Flutter widget | Passed |
| AT-03 | BR-01 | Exactly five years: false. | Backend unit | Passed |
| AT-04 | BR-01 | Five years plus one day: true. | Backend unit | Passed |
| AT-05 | BR-01 | One day short: false. | Backend unit | Passed |
| AT-06 | BR-03 | Backend returns the inactive long-serving employee with false eligibility. Flutter renders neutral styling. | Backend feature + Flutter widget | Passed |
| AT-07 | BR-03 | Backend returns the inactive recent employee with false eligibility. Flutter renders neutral styling. | Backend feature + Flutter widget | Passed |
| AT-08 | BR-02 | Joined 2020-02-29; 2025-02-28 false, 2025-03-01 true. | Backend unit | Passed |
| AT-09 | BR-05 | Invalid/future date rejected on create and edit. | Backend feature | Passed |
| AT-10 | FR-02, BR-04 | Correct response types and calendar tenure. | Backend feature | Passed |
| AT-11 | FR-05 | Loading state visible. | Flutter widget/state | Passed |
| AT-12 | FR-05 | Backend verifies 200 with an empty data array and no metadata dependency. Flutter verifies the empty-state presentation. | Backend feature + Flutter widget/state | Passed |
| AT-13 | FR-06 | Timeout/error then retry success. | Flutter widget/state | Passed |
| AT-14 | FR-07 | Verify trimmed, case-insensitive literal substring search across name, code and department, including literal wildcard characters. | Backend feature | Deferred (P1) |
| AT-15 | FR-08 | Verify exact department matching regardless of case, trimming of surrounding whitespace, omission leaving departments unrestricted, AND with search and other filters, and 200 with an empty data array for a valid unmatched department. Flutter verifies reset restores the default unfiltered directory. | Backend feature + Flutter widget/state | Deferred (P1) |
| AT-16 | API contract §6.1 | P1 invalid directory queries return 422 with validation errors. Include department arrays, objects, empty or whitespace-only values, and values exceeding the employee department field limit. | Backend feature | Deferred (P1) |
| AT-17 | FR-09 | Summary counts exclude deleted employees and remain unchanged under filters, including department filters that match employees or return an empty data array. | Backend feature | Deferred (P1) |
| AT-18 | FR-10,23 | P0 backend returns updated directory data after mutation, and Flutter refreshes the list on success. With P1, verify the department and other filters are preserved after successful mutations and the refreshed summary still counts the unfiltered workforce. | Backend feature + Flutter widget/state | Passed (P0) |
| AT-19 | FR-11 | Mobile and desktop no overflow. | Flutter widget/state + manual | Deferred (P1) |
| AT-20 | FR-07–08 | Flutter keeps the latest selection and ignores obsolete responses during rapid searches. | Flutter widget/state | Deferred (P1) |
| AT-21 | NFR-04,08 | Fresh clone runs using README. | Fresh-clone manual | Passed |
| AT-22 | FR-03 | Widget highlights eligible only. | Flutter widget/state | Passed |
| AT-23 | BR-02 | Advance frozen date: eligibility changes without write. | Backend unit | Passed |
| AT-24 | FR-13 | Valid admin and employee login returns token and role. | Backend feature | Passed |
| AT-25 | BR-08 | Wrong password, inactive/deleted login returns generic 401. | Backend feature | Passed |
| AT-26 | FR-14 | Registration creates active employee and hashed user, login works. | Backend feature | Passed |
| AT-27 | BR-06 | Duplicate normalized email, including concurrent registration, returns 422 without partial records. | Backend feature + SQLite concurrency integration | Passed |
| AT-28 | BR-06 | Failed profile insert rolls back user creation. | Backend feature | Passed |
| AT-29 | FR-21 | Guest list/detail/mutation/me/logout rejected 401. | Backend feature | Passed |
| AT-30 | FR-16 | Admin creates employee; employee POST returns 403. | Backend feature | Passed |
| AT-31 | FR-17 | Owner updates name/email successfully. | Backend feature | Passed |
| AT-32 | FR-21 | Employee edits another employee: 403, unchanged DB. | Backend feature | Passed |
| AT-33 | BR-07 | Owner attempts status/date/role/code update: 403, unchanged DB. | Backend feature | Passed |
| AT-34 | FR-17 | Admin changes joining date; eligibility recalculated. | Backend feature | Passed |
| AT-35 | FR-18 | Backend verifies deactivation revokes all tokens, blocks login and keeps the record visible with false eligibility. Flutter verifies neutral styling. | Backend feature + Flutter widget | Passed |
| AT-36 | FR-18 | Reactivate: fresh login succeeds, old tokens fail. | Backend feature | Passed |
| AT-37 | FR-19 | Backend soft-delete retains rows, excludes the employee from list/detail and revokes tokens. With P1, verify exclusion from summary counts. | Backend feature | Passed |
| AT-38 | FR-21 | Employee delete returns 403; record unchanged. | Backend feature | Passed |
| AT-39 | FR-15 | Logout revokes current token; other valid sessions unaffected. | Backend feature | Passed |
| AT-40 | BR-08 | Backend verifies protected 401 for expired or revoked tokens. Flutter clears authentication and directory state and routes to Login. | Backend feature + Flutter widget/state | Passed |
| AT-41 | BR-06 | Registration role/status injection rejected; no admin creation. | Backend feature | Passed |
| AT-42 | FR-20 | Five screens reachable by correct roles; forbidden routes guarded. | Flutter widget/state + manual | Passed |
| AT-43 | FR-22 | Field errors displayed; pending submit disabled. | Flutter widget/state | Passed |
| AT-44 | FR-19 | Cancel delete leaves data unchanged; confirm calls API. | Flutter widget/state | Passed |
| AT-45 | BR-09 | Deleted ID detail/update/delete returns 404 for admin; email remains reserved. | Backend feature | Passed |
| AT-46 | NFR-03 | API responses never expose plaintext passwords, password hashes or stored token hashes. Only a successful login response may contain the newly issued plaintext bearer token. Backend logs must never contain plaintext bearer tokens, passwords, password hashes or stored token hashes. Flutter logs and debugging output must never contain authentication secrets. Redact Authorization headers and other sensitive request data from logging. Permission to return a token at login never permits logging it. | Backend feature + manual backend and Flutter log review | Passed |
| AT-47 | BR-08 | File-backed SQLite verifies both login/deactivation orderings, all-token revocation and rejection of inactive sessions. Old tokens fail after reactivation. Verify relevant concurrent soft deletion as well. | SQLite concurrency integration | Passed |
| AT-48 | FR-23 | Failed mutation preserves prior UI data and reports error. | Flutter widget/state | Passed |
| AT-49 | FR-21 | Authenticated employee can read another non-deleted employee. | Backend feature | Passed |
| AT-50 | BR-07 | Duplicate email on edit returns 422; transaction unchanged. | Backend feature | Passed |

## Final acceptance evidence

- **AT-21.** Installed locked Composer and Flutter dependencies in a temporary local clone of `ac78dfe` with a fresh environment file, key, and SQLite database. All six migrations ran, the demo seeder completed, and real Chrome login and directory access succeeded with isolated ports. Final documentation was applied and its local links checked. The install check used a local Git clone.
- **AT-42.** Exercised Login, Registration, Employee Directory, Add Employee and Edit Employee in Chrome. Guest access to a protected entry point was guarded. The employee role could edit its own record and lacked admin and other-employee actions. Flutter widget tests rejected direct admin and other-profile routes. A real forbidden edit returned 403 and preserved the employee session.
- **AT-46.** Backend feature tests checked sanitized error and log output with synthetic sensitive sentinels. In Chrome, scanned 19 API response bodies and 16 console records, along with isolated server and browser logs, for synthetic passwords, captured bearers and database password/token hashes. The only bearer exposure was in the authorized login response. Source review checked frontend transport and session code for credential logging.

## Authentication subcases under existing IDs

- **AT-24, AT-25, AT-26 and AT-29.** Exercise real bearer tokens, the guest-only 403 for eligible callers, session-only rejection on protected routes, and invalid or ineligible bearers on guest routes. Verify that guest checks create, revoke and modify no tokens or accounts. Confirm generic unavailable-account or invalid-credential 401 behavior.
- **AT-26, AT-27 and AT-41.** Verify canonical Unicode email handling on controlled writes, reserved emails, strict UTC joining dates, UTF-8 password limits, and exact password and confirmation preservation. Confirm the approved order for rate admission, transport, shape, guest authorization, forbidden keys, unknown keys and ordinary value errors. Include accepted JSON media types and UTF-8 parameters, malformed or empty JSON, unsupported media types, empty objects versus arrays, query/body separation, embedded U+0000 rejection and mixed forbidden and invalid input. Check that unsupported JSON keys and values are absent from responses and actual captured logs, that unsupported registration metadata receives 422, and that permitted-field errors identify the relevant field. Verify employee-code format and bounded retries for confirmed code collisions.
- **AT-24–26 and AT-41.** Verify five admissions and a sixth 429 with Retry-After, separate login and registration keys, normalization and IP isolation, malformed-attempt counting, the 60-second window, and no reset after success. Test lock acquisition failure and release on exceptions. Freeze admission time, step it backward until persisted expiry exceeds its permitted future bound, and verify sanitized failure, unchanged state and lock release. Use independent workers sharing a temporary rate directory to verify strict admission. Stall an owner between reading and persisting beyond the old five-second lease and verify that a contender times out. Cover process termination before and after persistence, corrupted counters, short writes, failed replacement, independent keys and stable lock-file identity.
- **AT-29, AT-40 and AT-46.** Verify JSON without Accept, 404 and 405 with relevant headers, generic 500 under debug mode, and absence of test or diagnostic production routes. Verify both rendered responses and actual isolated log output omit synthetic password, confirmation, bearer, hash and SQL-binding sentinels.
- **AT-47.** Exercise busy commit cleanup with separate SQLite connections. Check both Laravel and PDO state, successful rollback or connection discard after cleanup failure, bounded retries and exhaustion. Verify issuing the bearer only after commit and rechecking credentials and eligibility after reserving the writer. An ambiguous commit must not be retried.

These subcases retain the existing top-level IDs and statuses. Batch C owns account creation and its write-path checks. Batch D owns real login issuance, the eligibility-aware guest check and the SQLite helper. Phase 3.6 owns complete application-level lifecycle race verification.

## Execution details

- Backend unit: freeze clock; test anniversary boundaries, leap day and changing reference date without a database write.
- Backend feature: use JSON requests with real Sanctum tokens for lifecycle tests; assert status, schema, database rows, token counts and absence of secrets. Test rollback by inducing a controlled profile-insert failure. Test duplicate normalized emails on create and edit.
- Concurrency: use a temporary file-backed SQLite database, independent connections/processes and coordinated login/deactivation attempts in both orderings; assert inactive account cannot use any resulting token and no usable token survives or returns after reactivation. Exercise relevant concurrent login/soft-deletion behavior and verify revocation and retained rows. Also verify concurrent duplicate normalized-email registration with separate connections and assert 422 and no partial records. Record lock errors and retry behavior. Investigate at 3.3 and verify at 3.6.
- Flutter: fake success, empty, 401, 403, 422, timeout and out-of-order responses; assert navigation, field errors, pending buttons, eligibility style and retained data on failure.
- Manual end-to-end: register, login, list, edit own name/email, attempt forbidden edit via API, logout; admin login, add, change joining date, deactivate, reactivate and delete. Verify a second employee session is invalidated. Verify mobile and web separately.
- Fresh clone: follow README in a clean directory; install dependencies, configure SQLite, migrate/seed, run backend and frontend, verify demo credentials and core flows.

## Commands (planned, verify after scaffolding)

From `backend/`: `php8.3 artisan test`. From `frontend/`: `flutter analyze` and `flutter test`. Use architecture §14 for the local server commands and URLs. Record command, environment, exit code, pass/fail counts and evidence in the development log.

## Exit criteria

All P0 cases pass; P1 cases pass if implemented or are explicitly deferred. P0 exit does not depend on query handling or summary metadata. No known authorization bypass, credential leak or broken eligibility. Document untested platforms and blockers; never mark a test passed without evidence.

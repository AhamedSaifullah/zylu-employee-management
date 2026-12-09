# Employee Management System — Software Specification

| Attribute | Value |
| --- | --- |
| Project | Zylu Employee Management |
| Assessment | AI-Native Full-Stack Engineer (Flutter + PHP) |
| Version | 1.1.0 |
| Date | 2026-12-08 |
| Status | Business scope and D01–D10 approved. Implementation verification pending. |
| Repository | zylu-employee-management |

## 1. Purpose and source requirements

Build a Laravel and Flutter employee management application backed by a real database. Display all non-deleted employees to authenticated users and highlight active employees with strictly more than five years of service in green. Use specification-driven AI-assisted development, review generated code, and submit source, specification and reproducible run instructions.

The candidate's HR clarification requires at least five Flutter screens (Login, Registration, Employee Listing, Edit Employee, Add Employee) and backend CRUD. Employees may self-register or be created by a Super Admin. All authenticated users can view the directory; only Super Admin can edit other employees. The candidate approved soft deletion, immediate active registration, personal-only self-editing and blocking inactive logins with session revocation. These supersede the read-only scope of v1.0.0.

## 2. Scope and priorities

P0: authentication, registration, authorization, five screens, employee create/read/update/soft-delete, eligibility, seed data, loading/error/empty states, validation, automated core tests and setup documentation.

P1: search, department and employment-status filtering, the active long-serving filter, directory query validation, workforce summaries, filter-preserving refresh, enhanced responsive web/mobile layout and additional tests. P0 refreshes the directory after successful mutations and works without summary metadata. Implement P1 only after the relevant P0 functionality is verified and the developer authorizes the work. Document deferred enhancements.

Out of scope: payroll, attendance, leave, uploads, production hosting, microservices, runtime AI features, pagination, password recovery, email verification, registration approval, Super Admin account management and self-edit, role administration, restoring or permanently deleting employees. Use fictional data only.

## 3. Actors and authorization

| Action | Guest | Employee | Super Admin |
| --- | --- | --- | --- |
| Login / register | Yes | No | No |
| View directory and employee details | No | Yes | Yes |
| View own account | No | Yes | Yes |
| Edit own employee name and email | No | Yes | No |
| Edit another employee | No | No | Yes |
| Change employment details/status | No | No | Yes |
| Add employee | No | No | Yes |
| Soft-delete employee | No | No | Yes |
| Logout | No | Yes | Yes |

Login and registration are guest-only. A valid bearer token for a currently eligible account receives HTTP 403 on either endpoint. Missing, invalid, expired or revoked tokens, tokens for ineligible accounts, and web sessions do not establish an API identity for this check.

All authenticated permissions require a valid token and an active, non-deleted employee account, or a valid Super Admin account. The initial Super Admin is seeded, has no employee profile and is not listed. No API can create or promote a Super Admin. Laravel policies enforce object-level access and request validation enforces field-level access; hiding UI controls is not security. Never trust client-supplied role, ownership or eligibility.

## 4. User stories

| ID | Story | Priority |
| --- | --- | --- |
| US-01 | As a guest, I can register as an employee and immediately log in. | P0 |
| US-02 | As an authorized user, I can log in and log out. | P0 |
| US-03 | As an authenticated user, I can see all non-deleted employees, including inactive ones. | P0 |
| US-04 | As an authenticated user, I can distinguish eligible long-serving employees. | P0 |
| US-05 | As an employee, I can edit my own name and email, but not other employees or employment fields. | P0 |
| US-06 | As a Super Admin, I can add and edit employees. | P0 |
| US-07 | As a Super Admin, I can deactivate, reactivate and soft-delete employees. | P0 |
| US-08 | As an authenticated user, I can recover from failed requests. | P0 |
| US-09 | As a viewer, I can search, filter and see summary counts. | P1 |
| US-10 | As a reviewer, I can reproduce and verify the application. | P0 |

## 5. Technical design

| Layer | Selection |
| --- | --- |
| Backend | PHP 8.3, Laravel 12 |
| Frontend | Flutter stable / Dart; Web and Android |
| Database | SQLite, migrations and seeders |
| API | Versioned REST JSON |
| Authentication | Laravel Sanctum bearer tokens |
| Authorization | Laravel policies and middleware |
| HTTP / state | Dio / Provider (ChangeNotifier) |
| Tests | PHPUnit / Flutter Test |
| AI agent | Codex primary; equivalent agents permitted |
| Repository | Git monorepo: backend/, frontend/, docs/ |

Flutter screens → providers → repositories/Dio → Laravel middleware/routes/controllers → services/policies/Eloquent → SQLite. API resources serialize approved fields. Laravel owns eligibility and authorization. Verify SDK versions and commit lockfiles. The architecture and API contract define the approved local environment and the interface for this revision. Sanctum installation is approved specifically for the separately authorized Phase 3.3 checkpoint.

## 6. Data model

### 6.1 users

| Field | Type | Constraint |
| --- | --- | --- |
| id | Integer | Generated primary key |
| name | String(150) | Required, nonblank |
| email | String(150) | Required, unique, normalized lowercase |
| password | String(255) | Laravel password hash; never serialized |
| role | String(30) | employee or super_admin; server assigned |
| created_at / updated_at | Timestamp | Laravel managed |

### 6.2 employees

| Field | Type | Constraint |
| --- | --- | --- |
| id | Integer | Generated primary key |
| user_id | Integer | Required unique foreign key to users.id |
| employee_code | String(20) | Required unique, server generated, immutable |
| department | String(100) | Required |
| designation | String(100) | Required |
| joining_date | Date | Required, valid, not future |
| is_active | Boolean | Required, default true |
| deleted_at | Nullable timestamp | Laravel SoftDeletes |
| created_at / updated_at | Timestamp | Laravel managed |

### 6.3 personal_access_tokens

Use Sanctum's standard migration and token hashing. One user may have multiple tokens. One employee has exactly one user; a Super Admin has no employee record. Enable foreign key enforcement. Do not persist tenure or eligibility.

Soft deletion retains both the employee and associated user record, marks the employee inactive, sets deleted_at and revokes all tokens in one transaction. Email and employee code remain reserved; deleted accounts cannot register again with the same email. No restore endpoint is planned. Inactive non-deleted employees remain visible and may be reactivated by Super Admin; reactivation requires fresh login.

## 7. Business rules

### BR-01 — Eligibility

Eligible if and only if the employee is non-deleted, active and the reference date is strictly later than the fifth calendar anniversary of joining. Exactly five years is not eligible; five years plus one day is eligible. Do not use truncated integer years, fixed day counts or seconds.

### BR-02 — Calendar convention

Use one backend reference date per request in UTC. February 29 anniversaries in non-leap years fall on February 28; eligibility begins the next day. Freeze dates in tests.

### BR-03 — Status and visibility

Inactive employees remain visible but never green. Deleted employees are excluded from list, detail, search and summaries. Inactive and deleted employee accounts cannot authenticate or use existing sessions. Tenure for inactive employees is elapsed time since joining, not actual employment duration.

### BR-04 — Tenure

Return completed calendar years and remaining completed months (0–11). Eligibility is independent of display rounding. A displayed 5y 0m may be eligible after the anniversary.

### BR-05 — Invalid dates

Reject missing, malformed or future joining dates on create/update. If invalid persisted data is encountered, fail safely with generic error and server-side diagnostics; never silently mark eligible.

### BR-06 — Creation

Self-registration creates an employee-role user and active employee profile atomically. Super Admin creation uses the same transactional service, may set initial active status (default true), and supplies initial credentials. Generate employee codes server-side as EMP- followed by 12 uppercase hexadecimal characters from six cryptographically random bytes. Enforce uniqueness in the database and allow at most three candidates for confirmed employee-code collisions. Use one trim and Unicode-lowercase rule for all controlled email writes, login and login rate keys. Retained users and profiles reserve their emails and codes. Reject role, code, ownership, deleted_at and eligibility inputs. Registration also rejects client-supplied status. Duplicate normalized email returns 422, including concurrent duplicate attempts. No partial account may survive failure.

### BR-07 — Editing

Employee may change own name and email only. Super Admin may change employee name, email, department, designation, joining date and active status. Reject unauthorized fields with 403 and invalid allowed values with 422; never silently accept privilege escalation. Employee code, user_id, role and derived fields are immutable through these endpoints. Password changes/reset are outside scope; initial passwords are set during creation only. Update user and employee fields atomically.

### BR-08 — Authentication lifecycle

Login checks credentials and account eligibility before issuing a token. Invalid credentials or inactive/deleted accounts return a generic 401. Logout revokes current token. Deactivation or soft deletion revokes all tokens atomically with the state change. Protected middleware checks current account status on every request, including tokens issued before a concurrent status change; serialize account state changes and token issuance as needed. Reactivation does not restore tokens. Tokens expire 24 hours after issuance. Login admits five attempts per 60 seconds per normalized email and IP. Registration admits five attempts per 60 seconds per IP. The window begins with the first admitted attempt. Successful, failed and malformed attempts count. Successful login leaves the counter intact. Exhaustion returns 429 with Retry-After before request validation. Admission infrastructure failures return a sanitized 500 and cannot bypass the quota. Expired/revoked tokens return 401. Flutter clears local authentication on protected-request 401 and returns to Login; 403 does not log out the user.

### BR-09 — Deletion

Super Admin only. Confirm deletion in UI; soft-delete rather than hard-delete. Repeated requests for a deleted ID return 404. No Super Admin deletion endpoint. Failed operations preserve previous state.

### BR-10 — Registration trust boundary

Self-registration accepts self-reported department, designation and joining date and activates immediately, as approved. This is a demo assumption, not verified employment identity. A production deployment would require invitation or verification; do not expose this demo publicly with real data.

### Eligibility examples (reference date 2026-12-08)

| Joining date | Active | Eligible |
| --- | --- | --- |
| 2018-06-15 | Yes | Yes |
| 2021-12-07 | Yes | Yes |
| 2021-12-08 | Yes | No |
| 2021-12-09 | Yes | No |
| 2016-01-01 | No | No |
| 2026-12-08 | Yes | No |

## 8. Functional requirements

| ID | Priority | Acceptance criterion |
| --- | --- | --- |
| FR-01 | P0 | Default authenticated directory lists every non-deleted employee exactly once, including inactive employees. |
| FR-02 | P0 | Show name, code, department, designation, joining date, tenure and explicit status; email available in API. |
| FR-03 | P0 | Green row/card and textual eligibility indicator only for is_long_serving=true. |
| FR-04 | P0 | Backend computes eligibility per request; Flutter does not duplicate rule. |
| FR-05 | P0 | Distinct loading and empty states. |
| FR-06 | P0 | Readable errors and retry; no stack traces or false empty success. |
| FR-07 | P1 | Case-insensitive literal substring search by name, code or department; trim input. |
| FR-08 | P1 | Combine search with supplied filters using AND. Include a case-insensitive exact department filter, All/Active/Inactive status and the Active >5 years filter. Reset restores the default unfiltered directory. |
| FR-09 | P1 | Total, active, inactive and eligible counts reflect unfiltered non-deleted dataset. |
| FR-10 | P1 | Refresh preserves filters and retrieves latest data. |
| FR-11 | P1 | Responsive table/list and mobile cards without overflow. |
| FR-12 | P0 | Reproducible migrations, seeds and run instructions. |
| FR-13 | P0 | Login validates credentials and routes authorized users to directory. |
| FR-14 | P0 | Registration creates active employee and user atomically, then routes to Login. |
| FR-15 | P0 | Logout revokes current token and clears client state. |
| FR-16 | P0 | Super Admin adds employees; regular employees receive 403. |
| FR-17 | P0 | Owner or Super Admin edits employee with BR-07 field restrictions. |
| FR-18 | P0 | Super Admin deactivates/reactivates employees; inactive tokens revoked. |
| FR-19 | P0 | Super Admin soft-deletes with confirmation; record disappears and tokens revoked. |
| FR-20 | P0 | Five distinct Flutter screens with guarded navigation and role-aware actions. |
| FR-21 | P0 | Unauthorized direct API calls cannot bypass role or ownership checks. |
| FR-22 | P0 | Form validation errors mapped to fields; prevent duplicate submits while pending. |
| FR-23 | P0 | Successful mutations refresh directory and eligibility; failures do not show false success. |

## 9. Preliminary API contract

Detailed API_CONTRACT.md will define exact payloads and schemas; this section is normative for routes, access and outcomes.

| Method | Path (prefix /api/v1) | Access | Success |
| --- | --- | --- | --- |
| POST | /auth/register | Guest only | 201 |
| POST | /auth/login | Guest only | 200 |
| GET | /auth/me | Authenticated | 200 |
| POST | /auth/logout | Authenticated | 204 |
| GET | /employees | Authenticated | 200 |
| GET | /employees/{id} | Authenticated | 200 |
| POST | /employees | Super Admin | 201 |
| PATCH | /employees/{id} | Owner or Super Admin | 200 |
| DELETE | /employees/{id} | Super Admin | 204 |

Registration/add fields: name, email, department, designation, joining_date, password, password_confirmation; admin add additionally accepts is_active. Login: email, password. Password minimum eight characters, maximum 72 UTF-8 bytes for bcrypt compatibility; confirmation required on creation. Normalize email and trim the designated text fields. Reject U+0000 in passwords with 422. Preserve all other password and password_confirmation contents exactly, including whitespace. Enforce documented character limits in application validation and uniqueness in the database. PATCH accepts only role-authorized fields; reject empty updates. IDs refer to employees.id, not users.id.

Login response includes bearer token, expiry and user identity/role/employee_id (null for Super Admin). /auth/me returns identity without token. Employee resource includes id, employee_code, name, email, department, designation, joining_date (YYYY-MM-DD), is_active, tenure_years, tenure_months, is_long_serving. Never return passwords or token hashes. P0 lists employees in deterministic employee_code order and returns 200 with an empty data array when there are no employees. P0 clients can consume the response without meta.summary. Once the P1 summary is implemented, counts cover the unfiltered non-deleted workforce. P1 query parameters include search (max 150), department, status (all/active/inactive) and long_serving (true restricts to eligible employees, false adds no restriction). Search uses literal case-insensitive substring matching across name, code and department. The optional department string is trimmed and matches the exact department name case-insensitively. Omission leaves all departments eligible for the results. Reject malformed, blank or overlong department values with 422 using the existing employee department field limit. Combine all supplied conditions with AND. A valid unmatched department returns 200 with an empty data array and preserves any unfiltered summary. See API contract §6.1.

Errors: 401 unauthenticated/invalid login; 403 forbidden; 404 missing/deleted employee; 422 validation; 429 rate limit; 500 generic unexpected failure. JSON message and field errors where applicable. 204 responses have no body. Protected calls use Authorization: Bearer token and Accept: application/json. No credentials in URLs or logs.

## 10. UI specification

| Screen | Access | Required behavior |
| --- | --- | --- |
| Login | Guest | Email/password, validation, errors, link to registration |
| Registration | Guest | Personal/employment fields, date picker, password confirmation; success returns to Login |
| Employee Listing | Authenticated | All employees, eligibility legend, own profile action, logout; admin add/edit/delete actions; P1 filters/summary |
| Edit Employee | Owner or Super Admin | Pre-filled form; role-restricted fields; admin status control; save/cancel; Super Admin delete confirmation |
| Add Employee | Super Admin | Employee and initial credential form; status defaults active; save/cancel |

Super Admin has no employee profile; omit own employee edit action. Employees see edit only for their own record. Route guards protect direct navigation; backend remains authoritative. Reuse form widgets without merging the five distinct screens. Confirm deletion with employee name and irreversible-in-demo warning. Show success only after API confirmation. On mutation success reload the directory. With P1 enabled, refresh the summary and explain or reset any filter that hides a new record. Disable repeated submissions while pending.

Use Material components, readable contrast, green tint/border plus textual eligibility label; neutral status labels for other records. Loading, empty dataset, no matches, error and retry states are distinct. Proposed responsive breakpoint 768 logical pixels; verify 360 and 1280 widths. For P1, debounce server search 300 ms and prevent stale responses. Preserve data on refresh failure with visible error. Clear cached employee data on logout or session expiry.

## 11. Non-functional requirements

Local Laravel runs at `http://127.0.0.1:8000`, and Flutter Web runs at `http://localhost:3000`, the allowed local Web CORS origin. The Web API base URL is `http://127.0.0.1:8000/api/v1`. The Android emulator API base URL is `http://10.0.2.2:8000/api/v1`. Use the commands in architecture §14, with explicit PHP 8.3 for Laravel and Composer. API connectivity, CORS configuration and Android HTTP configuration remain pending.

| ID | Requirement |
| --- | --- |
| NFR-01 | Separate HTTP, auth, policy, business logic, persistence, serialization and UI state; avoid unnecessary layers. |
| NFR-02 | Deterministic date tests, transactional writes, unique constraints and safe network failures. |
| NFR-03 | Hash passwords and tokens, validate allowlisted inputs, enforce policies, rate-limit login/register, restrict CORS, never commit secrets or log credentials. |
| NFR-04 | Commit lockfiles, migrations, seeders and .env.example; document verified setup. |
| NFR-05 | Eager-load user relationship; avoid N+1 queries; bounded 12–20 employee demo; no production throughput claim. |
| NFR-06 | Accessible controls, readable contrast and non-color eligibility indicators. |
| NFR-07 | Verify Web and Android independently; disclose untested platforms. |
| NFR-08 | Configurable API URL; document web localhost and Android emulator host mapping; HTTPS outside local demo. |
| NFR-09 | Run backend tests, Flutter tests and flutter analyze; record actual results. |
| NFR-10 | Android token stored in secure storage; web token in memory (refresh requires login). Validate restored Android token via /auth/me. Never persist password. |
| NFR-11 | Restrict demo to local use and synthetic data; public registration is not production identity verification. |

## 12. Seed data

Seed one Super Admin without employee profile and 12–20 fictional employee accounts with hashed demo passwords. Include active/inactive, exact five-year boundary, one day above/below, recent joiners and inactive long-serving examples. Use relative dates at seeding and frozen independent test dates. Document demo credentials as local-only, never real secrets. Provide reproducible reset/seed instructions with destructive-reset warning. Seed reruns must not create duplicates or overwrite real data; document intended demo-only behavior.

## 13. Acceptance tests

All tests are planned, not executed. P1 cases apply if implemented.

| ID | Trace | Scenario / expected outcome |
| --- | --- | --- |
| AT-01 | FR-01,12 | Authenticated seeded list returns all non-deleted records once. |
| AT-02 | BR-01, FR-03 | Backend verifies eligibility and a true is_long_serving flag for an active employee past five years. Flutter verifies green highlighting and the textual indicator. |
| AT-03 | BR-01 | Exactly five years: false. |
| AT-04 | BR-01 | Five years plus one day: true. |
| AT-05 | BR-01 | One day short: false. |
| AT-06 | BR-03 | Backend returns the inactive long-serving employee with false eligibility. Flutter renders neutral styling. |
| AT-07 | BR-03 | Backend returns the inactive recent employee with false eligibility. Flutter renders neutral styling. |
| AT-08 | BR-02 | Joined 2020-02-29; 2025-02-28 false, 2025-03-01 true. |
| AT-09 | BR-05 | Invalid/future date rejected on create and edit. |
| AT-10 | FR-02, BR-04 | Correct response types and calendar tenure. |
| AT-11 | FR-05 | Loading state visible. |
| AT-12 | FR-05 | Backend verifies 200 with an empty data array and no metadata dependency. Flutter verifies the empty-state presentation. |
| AT-13 | FR-06 | Timeout/error then retry success. |
| AT-14 | FR-07 | Verify trimmed, case-insensitive literal substring search across name, code and department, including literal wildcard characters. |
| AT-15 | FR-08 | Verify exact department matching regardless of case, trimming of surrounding whitespace, omission leaving departments unrestricted, AND with search and other filters, and 200 with an empty data array for a valid unmatched department. Flutter verifies reset restores the default unfiltered directory. |
| AT-16 | API contract §6.1 | P1 invalid directory queries return 422 with validation errors. Include department arrays, objects, empty or whitespace-only values, and values exceeding the employee department field limit. |
| AT-17 | FR-09 | Summary counts exclude deleted employees and remain unchanged under filters, including department filters that match employees or return an empty data array. |
| AT-18 | FR-10,23 | P0 backend returns updated directory data after mutation, and Flutter refreshes the list on success. With P1, verify the department and other filters are preserved after successful mutations and the refreshed summary still counts the unfiltered workforce. |
| AT-19 | FR-11 | Mobile and desktop no overflow. |
| AT-20 | FR-07–08 | Flutter keeps the latest selection and ignores obsolete responses during rapid searches. |
| AT-21 | NFR-04,08 | Fresh clone runs using README. |
| AT-22 | FR-03 | Widget highlights eligible only. |
| AT-23 | BR-02 | Advance frozen date: eligibility changes without write. |
| AT-24 | FR-13 | Valid admin and employee login returns token and role. |
| AT-25 | BR-08 | Wrong password, inactive/deleted login returns generic 401. |
| AT-26 | FR-14 | Registration creates active employee and hashed user, login works. |
| AT-27 | BR-06 | Duplicate normalized email, including concurrent registration, returns 422 without partial records. |
| AT-28 | BR-06 | Failed profile insert rolls back user creation. |
| AT-29 | FR-21 | Guest list/detail/mutation/me/logout rejected 401. |
| AT-30 | FR-16 | Admin creates employee; employee POST returns 403. |
| AT-31 | FR-17 | Owner updates name/email successfully. |
| AT-32 | FR-21 | Employee edits another employee: 403, unchanged DB. |
| AT-33 | BR-07 | Owner attempts status/date/role/code update: 403, unchanged DB. |
| AT-34 | FR-17 | Admin changes joining date; eligibility recalculated. |
| AT-35 | FR-18 | Backend verifies deactivation revokes all tokens, blocks login and keeps the record visible with false eligibility. Flutter verifies neutral styling. |
| AT-36 | FR-18 | Reactivate: fresh login succeeds, old tokens fail. |
| AT-37 | FR-19 | Backend soft-delete retains rows, excludes the employee from list/detail and revokes tokens. With P1, verify exclusion from summary counts. |
| AT-38 | FR-21 | Employee delete returns 403; record unchanged. |
| AT-39 | FR-15 | Logout revokes current token; other valid sessions unaffected. |
| AT-40 | BR-08 | Backend verifies protected 401 for expired or revoked tokens. Flutter clears authentication and directory state and routes to Login. |
| AT-41 | BR-06 | Registration role/status injection rejected; no admin creation. |
| AT-42 | FR-20 | Five screens reachable by correct roles; forbidden routes guarded. |
| AT-43 | FR-22 | Field errors displayed; pending submit disabled. |
| AT-44 | FR-19 | Cancel delete leaves data unchanged; confirm calls API. |
| AT-45 | BR-09 | Deleted ID detail/update/delete returns 404 for admin; email remains reserved. |
| AT-46 | NFR-03 | API responses never expose plaintext passwords, password hashes or stored token hashes. Only a successful login response may contain the newly issued plaintext bearer token. Backend logs must never contain plaintext bearer tokens, passwords, password hashes or stored token hashes. Flutter logs and debugging output must never contain authentication secrets. Redact Authorization headers and other sensitive request data from logging. Permission to return a token at login never permits logging it. |
| AT-47 | BR-08 | File-backed SQLite verifies both login/deactivation orderings, all-token revocation and rejection of inactive sessions. Old tokens fail after reactivation. Verify relevant concurrent soft deletion as well. |
| AT-48 | FR-23 | Failed mutation preserves prior UI data and reports error. |
| AT-49 | FR-21 | Authenticated employee can read another non-deleted employee. |
| AT-50 | BR-07 | Duplicate email on edit returns 422; transaction unchanged. |

Use backend unit tests for calendar logic; feature tests for auth, authorization, CRUD, transactions and serialization; Flutter unit/widget tests for forms, routing, state and styling; manual end-to-end tests for real connectivity and fresh setup.

## 14. AI-assisted development protocol

1. Commit approved specification before implementation; reconcile architecture and API contract.
2. Create AGENTS.md with scope, security constraints, verification commands and change-control rules.
3. Give agents small tasks referencing requirement IDs and acceptance tests; require a plan before substantial edits.
4. Review diffs, especially auth, ownership, field allowlists, token revocation, transactions and date arithmetic.
5. Execute tests and static analysis; record actual results and corrections, never fabricated passes.
6. Commit reviewed changes incrementally; maintain docs/AI_DEVELOPMENT_LOG.md with actual tool, task, prompt summary, changes, human review, corrections, verification and commit reference. Do not record secrets.

AI is a development tool, not a runtime feature. Developer remains accountable and must explain generated code.

## 15. Implementation sequence

| Phase | Scope |
| --- | --- |
| 0 | Requirements Analysis and Clarification |
| 1 | Specification and Architecture |
| 2 | Project and Environment Setup |
| 3 | Laravel Backend Development |
| 4 | Flutter Frontend Development |
| 5 | End-to-End API Integration |
| 6 | Acceptance Testing and Code Review |
| 7 | Documentation and GitHub Submission |
| 8 | Technical Interview Preparation |

### Phase 2 checkpoints

- 2.1 — Verify project structure and documentation.
- 2.2 — Verify development environment.
- 2.3 — Initialize Git and connect personal GitHub.
- 2.4 — Commit approved planning documentation.
- 2.5 — Initialize Laravel backend.
- 2.6 — Initialize Flutter frontend.
- 2.7 — Verify both applications independently.
- 2.8 — Development connectivity conventions and Git verification.
- 2.9 — Codex onboarding and review.
- 2.9.1 — Documentation reconciliation.
- 2.10 — Review and commit initial framework scaffolding.

### Phase 3 checkpoints

- 3.1 — Database schema, models and factories.
- 3.2 — Synthetic seed data and tenure calculation.
- 3.3 — Authentication and account creation, including the SQLite serialization investigation.
- 3.4 — Employee directory and authorization.
- 3.5 — Employee CRUD and token revocation.
- 3.6 — Backend testing and concurrency verification.

### Phase 4 checkpoints

- 4.1 — Foundation and dependencies.
- 4.2 — Login and registration.
- 4.3 — Employee directory.
- 4.4 — Add and edit employee.
- 4.5 — Frontend testing.

Follow the approval gates in AGENTS.md. Phase 2.10 requires review and explicit commit authorization. Stop for approval after 3.2, 3.6 and the subsequent implementation gates. P1 requires verified relevant P0 functionality and developer approval. Roadmap approval does not authorize implementation.

## 16. Definition of done

- [ ] All P0 requirements verified; P1 implemented or documented as deferred.
- [ ] Five Flutter screens, registration, login/logout, role-aware CRUD and soft deletion work.
- [ ] Ownership and field-level access tested against direct API calls.
- [ ] Inactive/deleted login blocked and all existing tokens revoked.
- [ ] Eligibility boundary, leap day and inactive visibility verified.
- [ ] Migrations and demo seed data reproducible.
- [ ] Backend tests, Flutter tests and static analysis executed successfully.
- [ ] Web and Android results recorded, limitations disclosed.
- [ ] README includes prerequisites, setup, demo credentials, run/test commands and troubleshooting.
- [ ] Specification, aligned architecture/API contract and actual AI development log included.
- [ ] No secrets, real employee data, dependency folders or local database artifacts committed.
- [ ] Fresh-clone setup verified and source shared via accessible repository or attachment.
- [ ] Developer can explain architecture, AI contributions and trade-offs.

## 17. Assumptions and change control

Approved business decisions are recorded in sections 1, 3 and 7. D10 approves the P1 department filter interface in API contract §6.1. D01–D09 approve the local development conventions, priority split, Super Admin scope, acceptance responsibilities, SQLite investigation constraints, Sanctum dependency, authentication defaults, roadmap and documentation ownership. AUTH-D01–D06 and AUTH-R01–R09 approve the authentication and SQLite design described in the architecture and API contract. Implementation and end-to-end verification remain subject to their checkpoint gates. Separate users and employees, immutable codes, reserved deleted emails and UTC/leap-day handling remain as documented. Self-registration uses unverified employment information. Business implementation and acceptance verification are pending.

Material changes require updating this specification, affected tests and dependent documents before coding.

## 18. Version history

| Version | Date | Change |
| --- | --- | --- |
| 1.0.0 | 2026-12-08 | Initial read-only directory proposal. |
| 1.1.0 | 2026-12-08 | HR clarification and approved business rules: five screens, auth/RBAC, self-registration, admin creation, restricted self-edit, soft deletion and inactive session revocation. |

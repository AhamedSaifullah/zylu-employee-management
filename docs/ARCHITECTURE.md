# Employee Management System — Technical Architecture

| Attribute | Value |
| --- | --- |
| Project | Zylu Employee Management |
| Version | 1.1.0 |
| Date | 2026-12-08 |
| Baseline | docs/SPECIFICATION.md v1.1.0 |
| Status | Business scope and D01–D10 approved. Implementation and remaining design choices pending. |

## 1. Purpose and constraints

Implement the five-screen authenticated employee management system defined in the specification. The specification is authoritative for behavior; this document defines component boundaries and implementation choices. Deliver P0 before P1. Use synthetic data and local deployment only. No runtime AI, microservices, queues, payroll, password recovery, role administration or restoration. No implementation or test results are claimed.

## 2. Stack and topology

| Layer | Selection |
| --- | --- |
| Backend | PHP 8.3, Laravel 12, Eloquent, Sanctum |
| Database | SQLite with foreign keys enabled |
| Frontend | Flutter stable, Dart, Material, Web and Android |
| State / HTTP | Provider (ChangeNotifier), Dio |
| Authentication | Sanctum bearer tokens, 24-hour lifetime |
| Authorization | Laravel policies, account-status middleware, field allowlists |
| Tests | PHPUnit, Flutter Test |
| Repository | Git monorepo |

Verify SDK and dependency compatibility during setup and commit lockfiles. Sanctum is approved for installation at the separately authorized Phase 3.3 checkpoint. Provider, Dio and Flutter Secure Storage remain planned for the Phase 4.1 approval gate. No separate database server is required.

```mermaid
flowchart TD
  UI[Five Flutter screens] --> AP[AuthProvider]
  UI --> EP[EmployeeProvider]
  AP --> AR[AuthRepository]
  EP --> ER[EmployeeRepository]
  AR --> D[Dio client]
  ER --> D
  D -->|REST JSON / Bearer token| M[Laravel routes and middleware]
  M --> C[Controllers / Form Requests]
  C --> P[EmployeePolicy]
  C --> S[Auth and Employee services]
  S --> T[EmployeeTenureService]
  S --> E[Eloquent models]
  E --> DB[(SQLite)]
  C --> R[API Resources]
  R --> D
```

## 3. Repository layout

```text
zylu-employee-management/
  backend/
  frontend/
  docs/
    SPECIFICATION.md
    ARCHITECTURE.md
    API_CONTRACT.md
    TEST_CASES.md
    AI_DEVELOPMENT_LOG.md
  AGENTS.md
  README.md
  .gitignore
```

Keep generated dependencies, local databases, secrets and build outputs out of Git. Historical documentation is retained in Git history; the root AGENTS.md directs agents to current docs.

## 4. Backend component design

```text
backend/
  app/
    Models/User.php
    Models/Employee.php
    Http/Controllers/Api/V1/AuthController.php
    Http/Controllers/Api/V1/EmployeeController.php
    Http/Middleware/EnsureAccountActive.php
    Http/Requests/Auth/{RegisterRequest,LoginRequest}.php
    Http/Requests/Employee/{IndexRequest,StoreRequest,UpdateRequest}.php
    Http/Resources/{UserResource,EmployeeResource}.php
    Policies/EmployeePolicy.php
    Services/{AuthService,EmployeeAccountService,EmployeeDirectoryService,EmployeeTenureService}.php
  bootstrap/app.php
  config/{auth,sanctum,cors}.php
  routes/api.php
  database/{migrations,factories,seeders}/
  tests/{Unit,Feature}/
```

Names are proposed, not generated files. Controllers coordinate validated requests, policies, services and resources; they do not implement calendar arithmetic or multi-table writes. Form Requests validate types, lengths and field allowlists. Policy handles object-level access. Services own transactions and business rules. Eloquent is the persistence abstraction; no generic repository wrapper is needed. Resources expose explicit public fields only. Laravel container resolves services; inject dependencies for tests.

| Component | Responsibility |
| --- | --- |
| AuthService | Credential verification, token issuance/revocation, account eligibility |
| EmployeeAccountService | Shared registration/admin creation, atomic updates, deactivation, soft deletion |
| EmployeeDirectoryService | Eager-loaded listing/detail, optional filters and summaries |
| EmployeeTenureService | Calendar tenure and strict eligibility, explicit reference date |
| EmployeePolicy | View, create, update and delete permissions |
| EnsureAccountActive | Reject inactive, deleted or missing employee profiles on protected requests |

## 5. Persistence and integrity

```mermaid
erDiagram
  USERS ||--o| EMPLOYEES : owns
  USERS ||--o{ PERSONAL_ACCESS_TOKENS : authenticates
  USERS {
    integer id PK
    string name
    string email UK
    string password
    string role
  }
  EMPLOYEES {
    integer id PK
    integer user_id FK,UK
    string employee_code UK
    string department
    string designation
    date joining_date
    boolean is_active
    timestamp deleted_at
  }
  PERSONAL_ACCESS_TOKENS {
    integer id PK
    integer tokenable_id
    string tokenable_type
    string token UK
    timestamp expires_at
  }
```

Use Laravel timestamps and standard Sanctum polymorphic token schema (the diagram shows logical ownership, not a token foreign key). Follow specification section 6 for lengths and constraints. Every employee-role user must have exactly one employee profile; the seeded Super Admin has none. Enforce unique user_id, normalized email and employee_code at database level. Employee uses SoftDeletes; user is retained after deletion. No cascade hard-delete workflow. Employee code is immutable. Generate EMP- plus 12 uppercase hexadecimal characters from six cryptographically random bytes. Use at most three candidates for confirmed employee-code uniqueness collisions. Apply one trim and UTF-8 Unicode lowercase rule before email validation, lookup, persistence, and limiter key derivation. Use PHP Unicode lowercase for non-ASCII addresses. Retain database uniqueness as the final check on canonical writes and audit existing values for noncanonical spellings and collisions before any separately authorized rewrite. Translate duplicate-email constraint errors into 422 even under concurrent requests.

Seed one admin and 12–20 fictional employees, including active/inactive and relative anniversary boundaries. Seed reruns must not overwrite existing accounts; document reset as destructive and local-only. Use frozen dates in independent tests. Do not store computed tenure or eligibility.

## 6. Authentication and authorization

Register and login are guest-only. An eligible bearer-authenticated caller receives 403. Ineligible accounts and invalid bearers do not establish an identity for the guest check. Batch D will integrate this check with account eligibility. Protected routes apply auth:sanctum followed by account-status middleware. Apply policies before mutations.

Mount the Laravel API route file under /api and add v1 once. Keep the web route intact. Apply rate admission before strict JSON transport and object validation, then guest authorization, forbidden and unknown key checks, and field validation. Validate the decoded body and preserve password and confirmation contents. Render API errors as JSON even without Accept and preserve Allow and Retry-After. Record sanitized diagnostics without raw exception messages or SQL bindings, credentials, request bodies or Authorization headers. Verify actual log output with isolated captures. Keep diagnostic fixtures in tests.

Use a private local filesystem directory for authentication rate admission. Login keys digest the canonical email and resolved client IP, with one invalid-email bucket per IP. Registration keys use the operation and IP. Admit five attempts per 60 seconds from first admission, including successful, failed and malformed requests. Leave the default cache and session stores unchanged.

AUTH-B05–B08 replace the expiring cache lease. Every worker takes a nonblocking exclusive `flock()` on the same stable per-key file, with a one-second monotonic acquisition deadline and short retry waits. Keep the handle open during the counter read, capacity check and persistence, then close it before downstream work. A stalled owner keeps the lock and contenders fail closed when their deadline expires. The OS releases the lock when its owning process and handles terminate. Lock-file identity must stay stable while workers might use it. Separate keys do not share a lock.

Each counter stores the window expiry and admitted-attempt count. Write the new state to a private temporary file on the same filesystem, confirm its write, flush and close, then atomically create the first counter with a no-clobber hard link or rename over an existing counter. The lock file is left in place. A storage, lock, corruption or persistence failure returns a sanitized 500. Persisted admissions stay counted if a worker exits before responding. Atomic replacement prevents other workers from seeing a partial counter, but the write and flush sequence does not guarantee crash or power-loss durability. This protocol assumes one host and a filesystem with local advisory locks, atomic hard-link creation and atomic same-filesystem rename.

Persist window expiration as a UTC wall-clock timestamp so independent processes share the same time reference. Use monotonic elapsed time for lock acquisition so wall-clock corrections cannot extend or shorten that deadline. A significant backward clock step can put a saved expiration beyond the permitted future bound. Admission then returns a sanitized 500 and preserves the counter until the clock makes it valid again. This prioritizes strict admission over availability during clock inconsistency and assumes a reasonably synchronized host clock.

Temporary-file cleanup is best effort. Failed deletion or abrupt process termination can leave orphaned temporary files. Admission reads only the counter at its designated path, so an orphan cannot grant an extra admission. Preserve stable lock-file identity and keep lock files in place while any worker may be using them. Operational file cleanup requires controlled conditions with workers quiesced. Automated production cleanup is outside this assessment.

The application limiter requires PHP filesystem operations and a monotonic clock on the supported local filesystem. It does not require PHP's pcntl or posix extensions to admit a request. The independent-worker tests additionally require PHP CLI process spawning and termination through Symfony Process (proc_open, process status and signaling support), Linux/POSIX signals including SIGKILL and SIGXFSZ, pcntl_signal, and posix_setrlimit with POSIX_RLIMIT_FSIZE to induce short writes. Document these runtime and test prerequisites separately in the Phase 7 README, including the supported filesystem, clock and controlled cleanup assumptions.

| Action | Employee | Super Admin |
| --- | --- | --- |
| List/detail | All non-deleted records | All non-deleted records |
| Create | No (public self-registration is separate) | Yes |
| Update | Own employee ID only; name/email | Any employee; allowed personal and employment fields |
| Delete | No | Yes, soft delete |
| Own identity | Yes | Yes, with employee_id null |

Super Admin account self-edit is outside scope. The seeded account has no employee profile.

Policy ownership compares authenticated users.id to employees.user_id, not employee ID to user ID. No role promotion API. Registration always assigns employee role and active status. Admin creation also assigns employee role and may choose initial status. Reject injected role, ownership, employee code, eligibility and deleted_at. Registration rejects status. Update rejects forbidden fields with 403 and invalid permitted fields with 422. Empty PATCH is invalid. Password changes are outside scope. Authorization is enforced independently of Flutter.

### Token lifecycle

Use controlled Composer resolution for Sanctum 4.x and publish only its configuration and token migration. Disable session guards, stateful SPA middleware, cookie helpers and last-used timestamp writes where supported. Enforce a 1,440-minute global bound and persist an explicit per-token expiry on issuance in Batch D. Store SHA-256 token hashes and expose plaintext only after a successful login commit. Scheduled pruning is deferred. Login verifies normalized email and password hash, then current account status before issuing a token. Return generic 401 for invalid credentials or inactive/deleted accounts. Tokens expire 24 hours after issuance; logout revokes current token only. Deactivation and deletion revoke every token of the target user in the same transaction. Reactivation never restores tokens. Middleware checks current status on every protected request, including missing or soft-deleted profiles. No token refresh endpoint.

### SQLite concurrency

Investigate serialization at Phase 3.3 and complete concurrency verification at Phase 3.6. In installed Laravel 12.75.0, the SQLite connection explicitly uses the configured transaction mode to begin transactions on PHP 8.4 and newer. On PHP 8.3 it calls PDO's beginTransaction(). Changing transaction_mode to IMMEDIATE alone is insufficient on the approved stack.

Batch A verified that SQLite omits the SELECT FOR UPDATE lock and that a first-statement zero-row update reserves the writer slot without row changes or trigger firing. A busy commit can leave PDO in a transaction after Laravel reports level zero. The approved Batch D design owns the outermost transaction and reserves the writer before authoritative reads on the same connection used for token writes. Use a 250 ms timeout per lock wait and at most three transaction attempts with short bounded jitter. Retry only verified SQLite busy contention after checking Laravel and PDO state and rolling back any transaction still owned by the operation. Discard the connection if cleanup fails. Ambiguous commit outcomes are terminal. Return a sanitized 500 after exhaustion. Implementation remains pending.

Perform expensive password verification outside the writer lock and revalidate identity, password hash, role and current status in the serialized operation before issuing a token. Coordinate login with deactivation, reactivation and soft deletion. Deactivation and soft deletion must revoke all target tokens in the same transaction as the state change. Keep the current-account-status middleware as defense in depth. Requests authorized before deactivation may finish. New protected requests after commit must reject the inactive account.

Verify both login/deactivation orderings, all-token revocation, stale-token prevention after reactivation, relevant login/soft-deletion behavior and concurrent duplicate-email registration. Use isolated file-backed SQLite with independent connections or processes. In-memory tests cover ordinary feature behavior but cannot verify concurrency.

## 7. Transactional workflows

### Registration and admin creation

```mermaid
sequenceDiagram
  participant F as Flutter
  participant C as Laravel controller
  participant S as EmployeeAccountService
  participant D as SQLite
  F->>C: Registration or admin create payload
  C->>C: Validate and authorize
  C->>S: Approved fields
  S->>D: Begin transaction
  S->>D: Insert user with hashed password and employee role
  S->>D: Insert employee with unique code
  S->>D: Commit
  S-->>C: Created employee
  C-->>F: 201
```

Hash initial password using Laravel Hash; enforce specification password length and confirmation. Any failure rolls back both records. Registration returns to Login; admin creation refreshes directory and never changes admin session. No password is returned in the response.

### Update

Resolve non-deleted employee; enforce owner/admin policy and field allowlist. Validate normalized email uniqueness excluding the target user, date and status. Within one transaction update user personal fields and employee employment fields; if transitioning to inactive revoke all target tokens. Return fresh resource with recalculated eligibility. A failed write rolls back all changes. Recheck relevant state within serialized writes to avoid stale status decisions.

### Soft delete

Admin confirms deletion in UI. Backend policy authorizes; within transaction set is_active=false, soft-delete employee and revoke all target tokens. Keep user and reserved email/code. Return 204 only after commit. Deleted IDs are excluded by default Eloquent scope; repeated admin deletion returns 404. No restore or hard-delete API.

## 8. Calendar logic and directory reads

Use one UTC reference date per request. Compare reference date strictly after the fifth calendar anniversary, with February 29 clamped to February 28 in non-leap years. Compute completed years and remaining completed months independently of eligibility; do not use integer years >5 or fixed day counts. Reject future dates on writes and fail safely on invalid persisted dates. Inactive tenure is elapsed time since joining, not actual duration of employment.

Directory eagerly loads user relation, excludes soft-deleted employees, includes inactive employees, sorts by employee_code. For the bounded demo dataset, compute eligibility once per employee and apply P1 queries in memory. Search uses literal case-insensitive substring matching across name, code and department. The separate optional department string uses case-insensitive exact matching after trimming. Validate supplied department values against the existing employee department field limit and API contract §6.1. Omission adds no department restriction. Combine search, department, status and long-serving conditions with AND. P0 returns data independently of summary metadata, including an empty array for an empty directory. With P1, summary counts use the unfiltered non-deleted dataset, including when a valid department filter matches no records and the data array is empty. No pagination in scope; for large datasets use indexed database filtering, pagination and a tested equivalent anniversary predicate. No performance claims without measurements.

## 9. API boundary

All paths below are prefixed /api/v1. Detailed JSON shapes belong in API_CONTRACT.md, not this document.

| Method | Path | Access | Success |
| --- | --- | --- | --- |
| POST | /auth/register | Guest only | 201 |
| POST | /auth/login | Guest only | 200 |
| GET | /auth/me | Authenticated | 200 |
| POST | /auth/logout | Authenticated | 204 |
| GET | /employees | Authenticated | 200 |
| GET | /employees/{id} | Authenticated | 200 |
| POST | /employees | Super Admin | 201 |
| PATCH | /employees/{id} | Owner/Admin | 200 |
| DELETE | /employees/{id} | Super Admin | 204 |

IDs are employee IDs. UserResource exposes identity, role and nullable employee_id. EmployeeResource exposes approved directory fields and derived tenure/eligibility; never credentials or token hashes. Login alone returns plaintext issued token and expiry. Error mapping: 401 authentication, 403 authorization, 404 missing/deleted, 422 validation, 429 throttling, 500 generic unexpected failure. 204 has no body. Accept application/json; use Authorization: Bearer on protected calls. Do not leak stack traces or SQL in API errors.

## 10. Flutter component design

```text
frontend/lib/
  main.dart
  app/{app,router,theme}.dart
  core/config/api_config.dart
  core/network/{api_client,api_exception}.dart
  core/session/{token_store,session_coordinator}.dart
  features/auth/
    models/auth_identity.dart
    repositories/auth_repository.dart
    providers/auth_provider.dart
    screens/{login_screen,registration_screen}.dart
  features/employees/
    models/{employee,employee_summary,employee_query}.dart
    repositories/employee_repository.dart
    providers/employee_provider.dart
    screens/{employee_list_screen,edit_employee_screen,add_employee_screen}.dart
    widgets/{employee_form,employee_card,employee_table,employee_filters}.dart
frontend/test/
```

Use constructor injection and Provider at application scope for auth, and session-scoped employee state. Keep widgets free of HTTP calls and eligibility calculations. Repositories map JSON to typed models; Dio client handles transport, timeouts and normalized errors. Use explicit loading, success, empty, failure and refreshing states. Form submission state is separate from list loading. No global service locator required.

## 11. Navigation and five screens

| Route (proposed) | Screen | Guard |
| --- | --- | --- |
| /login | Login | Guest |
| /register | Registration | Guest |
| /employees | Employee Listing | Authenticated |
| /employees/add | Add Employee | Super Admin |
| /employees/:id/edit | Edit Employee | Owner or Super Admin |

Use Flutter Navigator or a small declarative router; choose during setup. Register static add route before dynamic IDs. Initial auth state is unknown until token restoration completes; avoid flashing protected content. Guest routes redirect authenticated users to listing. Forbidden deep links return to listing with explanation. Backend remains authoritative. Admin has no own employee profile action. Employee sees edit only for own record. Delete is a confirmation dialog, not a sixth screen. Reuse form widgets while retaining distinct registration/add/edit screens. Registration returns to Login; successful add/edit/delete returns to listing and refreshes data. Cancel preserves existing data. Disable duplicate submissions.

## 12. Client session lifecycle

Android: use platform secure storage for bearer token; validate restored token via /auth/me. Web: memory-only token; reload requires login. Never store passwords. Dio attaches bearer token only to configured API origin and protected requests; never log authorization headers. On protected 401, clear token, identity and employee state and navigate to Login. Login 401 displays credential error without global redirect. 403 displays permission error and preserves session. Use session generation identifiers so late responses from a previous login cannot overwrite or clear a newer session. Cancel in-flight requests on logout; clear cached data immediately. Logout calls server revocation and clears local session even on network failure; disclose that remote revocation is unconfirmed if offline (token expires normally). Do not falsely report successful server revocation. Proposed connection/receive timeout: 10 seconds each.

## 13. UI state and data synchronization

Default directory lists all non-deleted employees. Green tint/border plus textual label only when is_long_serving=true; other status labels neutral. Do not recalculate tenure on device. P1 responsive breakpoint 768 logical pixels: mobile cards and desktop table; verify 360/1280 widths. P1 search debounce 300 ms, cancel obsolete requests and use request generation checks. Preserve existing data on refresh failure with visible retry; distinguish empty dataset from no matches. After a successful mutation refresh the directory. With P1, preserve the department and other filters, refresh the unfiltered summary, and explain when a filter hides a new or updated record. If mutation succeeds but refresh fails, report saved state and retry refresh, not a failed mutation. Map 422 errors to form fields, 403 to permission feedback, 404 to missing-record feedback. No optimistic writes or automatic mutation retries.

## 14. Environment and security

| Environment | API base URL |
| --- | --- |
| Flutter Web | http://127.0.0.1:8000/api/v1 |
| Android emulator | http://10.0.2.2:8000/api/v1 |
| Physical device | Explicit developer host LAN URL, if tested |

Use configurable build-time API URL (dart-define). Laravel runs at http://127.0.0.1:8000. Flutter Web runs at http://localhost:3000, the exact allowed local Web CORS origin. Restrict CORS to required methods and headers. Bearer mode needs no credentialed cookies. Android INTERNET permission and debug-only cleartext allowance for local HTTP; production requires HTTPS. Bind backend locally unless device testing requires controlled LAN access. Keep APP_KEY and local credentials out of Git; use .env.example. Disable debug error exposure for reviewer-facing API. Rate-limit public auth, validate all inputs and use parameterized Eloquent queries. Redact Authorization headers and other sensitive request data from backend and Flutter logging. Never log plaintext passwords, bearer tokens, password hashes or stored token hashes. Flutter debugging output must also omit authentication secrets. Only the successful login response may contain the newly issued plaintext token. Public self-registration accepts unverified employment claims; do not deploy with real data or public access. No email verification or password reset in scope.

Run the local development servers from separate shells.

```bash
cd backend
php8.3 artisan serve --host=127.0.0.1 --port=8000
```

```bash
cd frontend
flutter run -d chrome --web-hostname=localhost --web-port=3000
```

Run all Laravel and Composer commands with PHP 8.3. Use `php8.3 "$(command -v composer)"` followed by Composer arguments. API connectivity, CORS configuration and Android HTTP configuration remain pending implementation.

## 15. Testing and traceability

| Area | Specification references | Verification |
| --- | --- | --- |
| Calendar logic | BR-01–05, AT-02–10,23 | Frozen-date unit tests, leap-day and exact boundary |
| Registration/creation | BR-06, AT-26–28,30,41 | Feature tests, duplicate email, rollback, role injection |
| Authorization | BR-07, AT-29,31–33,38,49–50 | Direct API calls, ownership and forbidden fields |
| Session lifecycle | BR-08, AT-24–25,35–40,47 | Token expiry/revocation, independent connection race test |
| Deletion | BR-09, AT-37,44–45 | Retained DB rows, hidden record, reserved email |
| Directory | FR-01–10, AT-01,12–18,20 | Listing, filtering, counts and refresh |
| Flutter | FR-03,05–06,20–23 | Widget/provider tests, five screens, guards, errors |
| Setup/security | NFR-03–11, AT-19,21,46 | Fresh clone, secret review, Android/Web smoke tests |

Run backend tests (php8.3 artisan test), Flutter tests (flutter test), and static analysis (flutter analyze). Test real integration with both roles and two employee accounts. Verify status changes revoke all sessions and inactive records remain visible to other users. Record actual commands/results and untested platforms in TEST_CASES.md and AI development log. Business acceptance tests remain Not Run. See the AI development log for developer-reported scaffold checks.

## 16. Implementation order and exit gates

The specification §15 owns the full roadmap and AGENTS.md owns the approval gates. Phase 2.10 reviews the initial scaffolding before any authorized commit. Phase 3.1–3.2 delivers schema, models, factories, seeds and tenure tests. Phase 3.3 investigates SQLite serialization and implements auth/account creation after approval. Phase 3.4–3.5 covers directory, authorization, CRUD and token revocation. Phase 3.6 verifies the backend contract and concurrency before review. Phase 4 covers the five Flutter screens and frontend tests, Phase 5 integrates the real API, and Phase 6 verifies acceptance and reviews code. Phase 7 covers documentation and submission. Phase 8 covers interview preparation. Implement P1 only after the relevant P0 checks pass and the developer approves the enhancement work.

## 17. Decisions and trade-offs

SQLite simplifies review but serializes writes; concurrency must be verified, not assumed. Separate users/employees preserves auth boundaries but requires transactional writes. Sanctum avoids custom JWT lifecycle complexity; web memory tokens sacrifice persistence. Server-owned eligibility avoids duplicate business rules. In-memory filtering is limited to the small demo dataset. Soft deletion preserves records but reserves emails indefinitely and has no restore flow. Public registration is intentionally unverified. AUTH-D01–D06 and AUTH-R01–R09 approve the auth design above. Proposed session generation guards and route naming retain their existing status. These are not HR requirements. Exact package versions and router choice remain open. Implement the approved SQLite transaction mechanism in Batch D and verify lifecycle concurrency in Phase 3.6. Any material change requires updating specification and dependent documents before coding.

## 18. Version history

| Version | Date | Change |
| --- | --- | --- |
| 1.0.0 | 2026-12-08 | Read-only directory architecture |
| 1.1.0 | 2026-12-08 | Five screens, Sanctum, RBAC, transactional CRUD, soft deletion, session revocation and updated testing |

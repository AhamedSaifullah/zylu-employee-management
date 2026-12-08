# Zylu Employee Management — API Contract

**Status:** Business scope and D01–D10 approved. API implementation and verification pending.

**References:** `SPECIFICATION.md`, `ARCHITECTURE.md` (latest).

This document defines the interface, not implementation code. The specification takes precedence on business behavior. Examples are fictional and illustrative.

## 1. Transport and conventions

- Laravel base URL is `http://127.0.0.1:8000`. Flutter Web origin and the allowed local Web CORS origin are `http://localhost:3000`. Flutter Web uses `http://127.0.0.1:8000/api/v1`. Android emulator uses `http://10.0.2.2:8000/api/v1`. See architecture §14 for explicit PHP 8.3 and Flutter development commands. API connectivity and local HTTP configuration remain pending.
- Send `Accept: application/json` on all calls; send `Content-Type: application/json` for JSON request bodies.
- Protected endpoints require `Authorization: Bearer <access_token>` (Laravel Sanctum). Public calls omit this header. Never put credentials in URLs or logs.
- Use HTTPS outside local development. Restrict CORS to configured origins, methods and headers; no credentialed cookies in bearer mode.
- JSON keys use snake_case. IDs are positive integers; employee route IDs refer to `employees.id`, not `users.id`. Dates use `YYYY-MM-DD`; timestamps use ISO 8601 UTC. Booleans in JSON are actual booleans, not strings or integers.
- Successful responses with bodies use a `data` envelope. List responses also include `meta` when summary enhancement is delivered. HTTP 204 has no body, not even an empty JSON object.
- No pagination, refresh-token endpoint, password reset, Super Admin account self-edit or management, role management, restore or hard delete in scope.

## 2. Endpoint inventory

| Method | Path | Access | Success |
|---|---|---|---|
| POST | /auth/register | Public | 201 |
| POST | /auth/login | Public | 200 |
| GET | /auth/me | Authenticated | 200 |
| POST | /auth/logout | Authenticated | 204 |
| GET | /employees | Authenticated | 200 |
| GET | /employees/{id} | Authenticated | 200 |
| POST | /employees | Super Admin | 201 |
| PATCH | /employees/{id} | Owner or Super Admin | 200 |
| DELETE | /employees/{id} | Super Admin | 204 |

## 3. Shared response schemas

### 3.1 UserIdentity

| Field | Type | Meaning |
|---|---|---|
| id | integer | User account ID |
| name | string | Display name |
| email | string | Normalized email |
| role | string | `employee` or `super_admin` |
| employee_id | integer or null | Employee record ID; null for Super Admin |

Example identity envelope (also the registration and me response shape):

```json
{
  "data": {
    "id": 21,
    "name": "Arun Kumar",
    "email": "arun@example.com",
    "role": "employee",
    "employee_id": 12
  }
}
```

### 3.2 EmployeeResource

| Field | Type | Meaning |
|---|---|---|
| id | integer | Employee record ID |
| employee_code | string | Immutable unique server-generated code |
| name | string | From related user |
| email | string | From related user |
| department | string | Employment department |
| designation | string | Job title |
| joining_date | string | Calendar date YYYY-MM-DD |
| is_active | boolean | Employment status |
| tenure_years | integer | Completed calendar years, >= 0 |
| tenure_months | integer | Remaining completed months, 0–11 |
| is_long_serving | boolean | Active and strictly past fifth anniversary |

Example single-resource envelope, reference date 2026-12-08:

```json
{
  "data": {
    "id": 12,
    "employee_code": "EMP-A3F91B72C048",
    "name": "Arun Kumar",
    "email": "arun@example.com",
    "department": "Engineering",
    "designation": "Senior Developer",
    "joining_date": "2018-06-15",
    "is_active": true,
    "tenure_years": 8,
    "tenure_months": 5,
    "is_long_serving": true
  }
}
```

All listed resource fields are required and non-null. Never expose password, password confirmation, token hashes, internal ownership fields or deleted_at. The Super Admin is not an employee resource. Flutter compares identity.employee_id with resource.id for edit affordances; backend policy independently checks users.id against employees.user_id.

### 3.3 Directory metadata (P1)

`meta.summary` contains integer fields `total`, `active`, `inactive`, `long_serving`. Counts cover all non-deleted employees, independent of filters; active + inactive = total, long_serving <= active. Flutter must tolerate absent meta until P1 is implemented. Once P1 is delivered, summary is present on every list response.

## 4. Shared validation

| Field | Rule |
|---|---|
| name | Required nonblank trimmed string, max 150 characters |
| email | Required valid email, trim and lowercase, max 150 characters, unique across all users including deleted employee accounts |
| department | Required nonblank trimmed string, max 100 characters |
| designation | Required nonblank trimmed string, max 100 characters |
| joining_date | Required real calendar date, exact YYYY-MM-DD, not later than backend UTC today |
| password | Required string, minimum 8 characters, maximum 72 UTF-8 bytes, no trimming |
| password_confirmation | Required on creation, exact match to password |
| is_active | JSON boolean; admin creation optional, default true; admin PATCH optional |

Required means non-null; PATCH fields are optional but must satisfy the same rules when supplied. Email update uniqueness excludes the target user only. Database uniqueness is authoritative, including concurrent requests. Password hashing uses Laravel Hash. Unknown input fields are rejected with 422, except explicitly forbidden privilege/ownership/derived fields which return 403. Registration rejects client-supplied status with 403. PATCH rejects any known field not authorized for the caller with 403; empty PATCH returns 422. Do not silently discard unauthorized fields. Invalid JSON returns 400. Require JSON object bodies for register/login/create/PATCH; invalid body shape returns 422. Login validates email syntax and nonempty password (maximum 72 bytes), not registration minimum length.

## 5. Authentication endpoints

Sanctum bearer authentication is approved. Install the approved Sanctum dependency at Phase 3.3 after that checkpoint is authorized.

### 5.1 POST /auth/register

Public; rate limit five attempts per minute per IP (configurable). Creates a user and employee atomically, assigns employee role and active status on server, generates employee code. No token issued. Registration redirects to Login.

Request:

```json
{
  "name": "Arun Kumar",
  "email": "arun@example.com",
  "department": "Engineering",
  "designation": "Senior Developer",
  "joining_date": "2018-06-15",
  "password": "DemoPass123!",
  "password_confirmation": "DemoPass123!"
}
```

Success: 201 with UserIdentity envelope (§3.1). Failures: 400 malformed JSON; 403 forbidden fields (role, status, employee_code, user_id, deleted_at, id, derived fields); 422 invalid/missing fields or duplicate email; 429 rate limit; 500 unexpected failure. No partial records on failure. Self-reported employment information is unverified, intentionally accepted for this local assessment.

### 5.2 POST /auth/login

Public; rate limit five attempts per minute per normalized email/IP combination (configurable).

Request:

```json
{"email":"arun@example.com","password":"DemoPass123!"}
```

Success: 200.

```json
{
  "data": {
    "access_token": "example-only-not-a-real-token",
    "token_type": "Bearer",
    "expires_at": "2026-12-09T12:00:00Z",
    "user": {
      "id": 21,
      "name": "Arun Kumar",
      "email": "arun@example.com",
      "role": "employee",
      "employee_id": 12
    }
  }
}
```

Token lifetime: 24 hours from issuance. Only login returns the plaintext token. Super Admin has employee_id null. Inactive, deleted, missing-profile employee accounts and incorrect credentials return the same generic 401 message. Invalid request format/fields return 400/422; rate limit 429; unexpected failure 500. No token is issued for blocked accounts. Serialize issuance and status changes as necessary; middleware checks current account state on every protected request.

### 5.3 GET /auth/me

Authenticated; no request body. Returns 200 with UserIdentity envelope (§3.1). Used for Android session restoration and refreshing identity after own profile update. Invalid, expired, revoked token or inactive/deleted account: 401. Unexpected failure: 500.

### 5.4 POST /auth/logout

Authenticated; no request body. Revokes only the current token; returns 204. Invalid/expired/revoked token: 401. Unexpected failure: 500. Flutter clears local session regardless of network outcome; if remote revocation cannot be confirmed, disclose that limitation. Other tokens remain valid unless account is deactivated/deleted.

## 6. Employee endpoints

All require valid authentication and current account eligibility. Missing/invalid/expired/revoked tokens return 401. Super Admin has no employee profile and bypasses employee-status check, not authentication. All endpoints may return generic 500 on unexpected failure.

### 6.1 GET /employees

Default: every non-deleted employee, including inactive, sorted ascending by employee_code. No request body. P0 returns a `data` array, including `{"data":[]}` for an empty directory, without requiring `meta.summary`.

The following query parameters and their validation are P1.

| Query parameter | Accepted values | Default |
|---|---|---|
| search | Trimmed string max 150 characters; case-insensitive literal substring of name, code or department | empty |
| department | Trimmed nonblank string within the employee department field limit in §4. Matches the exact department name case-insensitively. | All departments when omitted |
| status | all, active, inactive | all |
| long_serving | literal query strings true or false | false |

All supplied search and filter conditions combine using AND. Within `search`, a literal case-insensitive substring match in any of name, code or department qualifies. Treat wildcard characters literally. The separate `department` filter matches the full trimmed department value case-insensitively. `long_serving=false` adds no eligibility restriction. Inactive employees remain visible unless excluded by a supplied condition. Resetting filters restores the default unfiltered directory.

Reject unknown parameters, array or object inputs, invalid enum or boolean values, and supplied department values that are blank after trimming or exceed the existing department field limit. Return 422 using the §7 validation error contract. A valid unmatched department returns 200 with an empty `data` array and preserves any unfiltered summary.

- Department only: `GET /api/v1/employees?department=Engineering`
- Combined filters: `GET /api/v1/employees?department=Engineering&status=active`

Success: 200. `data` is an array of complete EmployeeResource objects. Example filtered response (reference date 2026-12-08):

```json
{
  "data": [
    {
      "id": 12,
      "employee_code": "EMP-A3F91B72C048",
      "name": "Arun Kumar",
      "email": "arun@example.com",
      "department": "Engineering",
      "designation": "Senior Developer",
      "joining_date": "2018-06-15",
      "is_active": true,
      "tenure_years": 8,
      "tenure_months": 5,
      "is_long_serving": true
    }
  ],
  "meta": {"summary":{"total":12,"active":9,"inactive":3,"long_serving":4}}
}
```

An empty directory returns 200 with `data: []`. With P1 summary enabled, an empty workforce has zero counts and a filter that matches nothing leaves the unfiltered counts unchanged. Deleted records are excluded from the list and any summary. Once P1 query handling is implemented, invalid filters return 422.

### 6.2 GET /employees/{id}

Any authenticated user may view any non-deleted employee, including inactive employees. No body. Success: 200 with EmployeeResource envelope (§3.2). Missing/deleted or invalid route ID: 404. Used to populate the edit screen after UI permission check; read access does not grant update access.

### 6.3 POST /employees

Super Admin only. Same creation fields and validation as registration; optional `is_active` defaults to true. Creates user and employee atomically through shared account service; role always employee. No token issued and admin session remains unchanged.

```json
{
  "name": "Priya Sharma",
  "email": "priya@example.com",
  "department": "Finance",
  "designation": "Analyst",
  "joining_date": "2024-01-15",
  "password": "DemoPass456!",
  "password_confirmation": "DemoPass456!",
  "is_active": true
}
```

Success: 201 with newly created EmployeeResource envelope. Failures: 403 non-admin or forbidden fields; 400 malformed JSON; 422 invalid fields/duplicate email. Inactive created accounts cannot log in until reactivated. Refresh directory after success.

### 6.4 PATCH /employees/{id}

Super Admin or employee owning the target record. Partial update, at least one allowed field required. No password changes. Omitted fields retain current values. All changes are atomic.

| Field | Owner | Super Admin |
|---|---|---|
| name | yes | yes |
| email | yes | yes |
| department | no | yes |
| designation | no | yes |
| joining_date | no | yes |
| is_active | no | yes |
| id, user_id, employee_code, role, password, deleted_at, derived fields | no | no |

Owner example:

```json
{"name":"Arun K Kumar","email":"arun.k@example.com"}
```

Admin example:

```json
{"designation":"Lead Developer","is_active":false}
```

Success: 200 with complete updated EmployeeResource envelope. Recalculate tenure and eligibility using current request reference date. Deactivation revokes all target tokens in the same transaction; reactivation does not restore them. Email changes do not revoke tokens in this proposed contract; refresh own identity using /auth/me. Failures: 403 unauthorized target or fields; 404 missing/deleted target; 400 malformed JSON; 422 invalid values/duplicate email/empty patch. Reject entire request on any forbidden field, even if other fields are valid. No partial update.

### 6.5 DELETE /employees/{id}

Super Admin only; no body. UI requires confirmation. In one transaction mark inactive, soft-delete employee, retain related user, revoke all target tokens. Email and employee code remain reserved. Success: 204, no body. Subsequent delete or detail request for same ID: 404. Regular employees cannot delete even their own profile: 403. No restore or hard-delete API. Refresh directory after success.

## 7. Error contract

All API errors use JSON, never HTML redirects or stack traces. `message` is required; `errors` is present for 422 and maps field names to arrays of strings. Clients must not parse message text to determine behavior.

| Status | Meaning | Flutter action |
|---|---|---|
| 400 | Malformed JSON | Show request error |
| 401 | Invalid credentials or authentication/account state | Login: show generic error; protected: clear session and navigate to Login |
| 403 | Forbidden action or field | Show permission error, preserve session |
| 404 | Missing/deleted resource | Show unavailable record, refresh directory |
| 405 | Unsupported method | Show generic request error |
| 422 | Validation failure | Map field errors, show form-level errors if needed |
| 429 | Rate limited | Show retry guidance; respect Retry-After if supplied |
| 500 | Unexpected failure | Generic error; no sensitive diagnostics |

Examples:

```json
{"message":"Invalid credentials or account unavailable."}
```

```json
{"message":"This action is forbidden."}
```

```json
{
  "message":"The given data was invalid.",
  "errors":{"email":["The email has already been taken."],"joining_date":["The joining date must not be in the future."]}
}
```

```json
{"message":"An unexpected error occurred."}
```

For protected requests authenticate and check account status first. For admin-only actions check role before resource lookup; for owner/admin PATCH resolve non-deleted target then enforce ownership before field validation. A regular employee attempting DELETE receives 403 regardless of target existence. Malformed transport may be rejected before application authorization. Do not expose SQL errors, secrets, stack traces or account-state details in login failures. API responses never include plaintext passwords, password hashes or stored token hashes. Only a successful login response may contain the newly issued plaintext bearer token. Backend logs must never contain any of those secrets, including the token returned at login. Redact Authorization headers and other sensitive request data from backend and Flutter logs. Flutter debugging output must omit authentication secrets.

## 8. Business rule and date contract

Laravel computes tenure and eligibility once per employee using one UTC reference date per request. Eligibility is true only when active, non-deleted and reference date is strictly later than the fifth calendar anniversary. February 29 anniversaries clamp to February 28 in non-leap years. Do not derive eligibility from truncated integer years or fixed day counts. Tenure is elapsed calendar years and remaining completed months, including for inactive employees; not actual service duration for inactive records. Invalid persisted dates fail safely with generic 500 and sanitized diagnostics.

| Joining date | Reference date | Active | Eligible |
|---|---|---|---|
| 2021-12-07 | 2026-12-08 | true | true |
| 2021-12-08 | 2026-12-08 | true | false |
| 2021-12-09 | 2026-12-08 | true | false |
| 2016-01-01 | 2026-12-08 | false | false |
| 2020-02-29 | 2025-02-28 | true | false |
| 2020-02-29 | 2025-03-01 | true | true |

Flutter renders the server flag, never recomputes it. Use green tint/border and text indicator only for eligible employees.

## 9. Flutter integration and lifecycle

| Screen/action | API sequence |
|---|---|
| Login | POST login → store identity/token → GET employees |
| Registration | POST register → Login |
| Directory | GET employees; optional P1 search/filter query |
| Edit employee | GET employee detail → PATCH employee → refresh list; GET me if own identity changed |
| Add employee | POST employees → refresh list |
| Delete confirmation | DELETE employee → refresh list |
| Android startup with saved token | GET me → GET employees if valid |
| Logout | POST logout → clear local identity/token/data |

Android uses secure storage; Web keeps token in memory (reload requires login). Dio attaches token only to configured API origin and protected requests. Do not log secrets. Proposed 10-second connection and receive timeouts. Search debounce 300 ms; cancel obsolete requests and guard against stale responses and old session generations. Protected 401 clears authentication and directory state and navigates to Login; login 401 is a form error. 403 never clears session. Preserve existing list on refresh failure and distinguish empty results from errors. Do not automatically retry mutations or optimistically report success. If mutation succeeds but refresh fails, report saved state and offer refresh retry. If mutation times out, outcome is unknown; refresh/check before resubmitting. Clear sensitive cached state on logout.

## 10. Contract verification checklist

- [ ] All nine endpoints match method, path, access and success status.
- [ ] Public registration creates active employee and user atomically; no token returned.
- [ ] Admin creation shares service, accepts initial status and preserves admin session.
- [ ] Login returns identity, token and expiry; inactive/deleted/invalid credentials return generic 401.
- [ ] Current token logout and all-token deactivation/deletion revocation are verified.
- [ ] Employee ownership and field restrictions are enforced server-side, including crafted requests.
- [ ] Duplicate normalized email, including concurrent requests and deleted accounts, returns 422.
- [ ] Failed multi-table writes roll back; concurrency cannot leave usable inactive sessions.
- [ ] Directory includes inactive, excludes deleted and sorts deterministically.
- [ ] P0 empty results return a data array without requiring summary metadata.
- [ ] If P1 is delivered, verify query validation, department normalization and exact matching, AND combination with search and other filters, false long_serving semantics and summary counts unaffected by department filtering.
- [ ] Exact anniversary, one day before/after, leap day and inactive cases use frozen dates.
- [ ] JSON errors and empty 204 bodies match the contract. Verify response secret exclusions and logging redaction separately from the authorized login token response.
- [ ] Flutter parses all success/error shapes, handles 401/403 correctly and refreshes after writes.
- [ ] Android and Web connectivity, CORS and token storage are tested.

## 11. Decisions and limitations

Wire-level defaults introduced here: data envelope, access_token/token_type/expires_at/user keys, meta.summary keys, registration identity response, strict JSON booleans, literal query booleans, unknown-field rejection, 400/405 handling, authorization precedence, and keeping sessions after email change. D01–D09 approve the identified scope and authentication defaults. D10 approves the P1 department filter interface. P1 implementation requires verified relevant P0 functionality and separate developer authorization. Other wire choices retain their existing status. Rate limits, token lifetime and storage choices follow the approved defaults. Date conventions follow the specification. Public self-registration and visible employee emails are acceptable only for the fictional local assessment; real deployment needs identity verification and privacy review. No application code, endpoint execution, package compatibility or test results are claimed. Resolve any discrepancy with the specification before implementation and update the latest documents together.

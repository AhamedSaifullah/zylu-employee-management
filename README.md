# Zylu Employee Management

A Laravel and Flutter application for the Zylu AI-Native Full-Stack Engineer assessment. The original task asked for an employee directory that highlights eligible employees in green. This implementation also provides employee self-registration, sign-in, role-based editing, and an account lifecycle managed by a Super Admin.

The directory shows every employee profile that has not been soft-deleted, including inactive profiles. **Only active employees who have strictly exceeded five calendar years of service are highlighted.** Laravel evaluates eligibility using the current UTC calendar date. The fifth anniversary itself is ineligible. Flutter displays the server’s eligibility flag as a green card and a “Long-serving” label.

## Screenshots

![Employee directory with green long-serving cards and neutral inactive cards](docs/screenshots/employee-directory.png)

[Login](docs/screenshots/login.png) · [Registration](docs/screenshots/registration.png) · [Add employee](docs/screenshots/add-employee.png) · [Edit employee](docs/screenshots/edit-employee.png) · [Employee self-edit](docs/screenshots/employee-role.png)

## Stack and architecture

Flutter and Dart render a Material 3 UI. Provider manages state, Dio calls the versioned Laravel REST API, and Flutter Secure Storage stores the Android bearer in platform secure storage. Laravel Sanctum authenticates bearer tokens. Laravel policies, services, and Eloquent enforce authorization and manage employee records and tokens in SQLite.

```text
Flutter UI → Provider → repositories / Dio
                          ↓
            Laravel REST API + Sanctum
                          ↓
            policies → services → SQLite
```

Verified toolchain versions were PHP 8.3.37, Laravel 12.75.0, Sanctum 4.5.0, SQLite 3.45.1, Flutter 3.47.9, and Dart 3.13.7. The locked application uses Dio 5.11.1, Provider 6.1.5+1, and Flutter Secure Storage 9.2.4. [Detailed architecture](docs/ARCHITECTURE.md)

## Prerequisites

- Git, Composer 2, and PHP **8.3** available as `php8.3` for the Ubuntu commands below. The Composer manifest permits PHP 8.2 and later in the PHP 8 series. The assessment toolchain was verified on 8.3.
- PHP PDO SQLite and SQLite3 extensions, plus the extensions checked by Composer, such as Mbstring, OpenSSL, and XML. On Ubuntu, the SQLite extension package is `php8.3-sqlite3`.
- Flutter stable with Dart 3.13.7 or a compatible newer Dart 3 release, as required by `frontend/pubspec.yaml`. Chrome is needed for Web. Android builds require a configured Android toolchain. SDK 36 and build-tools 36.1.0 were used for the debug build.

## Fresh installation

Clone the repository and set up the backend. These commands assume a fresh checkout.

```bash
git clone https://github.com/AhamedSaifullah/zylu-employee-management.git
cd zylu-employee-management/backend
php8.3 "$(command -v composer)" install --no-interaction --prefer-dist
cp .env.example .env
php8.3 artisan key:generate
touch database/database.sqlite
php8.3 artisan migrate --seed
php8.3 artisan serve --host=127.0.0.1 --port=8000
```

The default SQLite path is `backend/database/database.sqlite`. The seeder creates fictional accounts and UTC-relative joining dates. To reproduce the exact anniversary demo fixtures on a later date, seed a new disposable database.

In a separate terminal, open the repository and run Flutter Web.

```bash
cd zylu-employee-management/frontend
flutter pub get
flutter run -d chrome --web-hostname=localhost --web-port=3000
```

Open `http://localhost:3000`. Laravel CORS permits that exact Web origin. The Web API URL defaults to `http://127.0.0.1:8000/api/v1`.

For Android, start a configured emulator, then run the following from `frontend/`. Replace `emulator-5554` with the ID shown by `flutter devices`.

```bash
flutter devices
flutter run -d emulator-5554 --dart-define=API_BASE_URL=http://10.0.2.2:8000/api/v1
```

The emulator URL above is also the Android default. To set a different API address, append `--dart-define=API_BASE_URL=<url-ending-in-/api/v1>` to `flutter run` or `flutter build`. The debug Android configuration allows local HTTP on emulator and loopback hosts. Use HTTPS outside local development.

## Demo accounts and usage

These credentials are for the seeded local demonstration. All three accounts use the synthetic password `ZyluLocalDemo2026!`.

| Account | Role or status |
| --- | --- |
| `admin@example.test` | Super Admin |
| `employee01@example.test` | Active employee |
| `employee10@example.test` | Inactive employee |

1. Sign in as Super Admin and inspect the directory. The green cards also display “Long-serving.”
2. Add a disposable employee, open their Edit screen, and change their employment details. Turn off **Active employee** and confirm deactivation. The profile remains listed, and the account loses sign-in and session access. Reactivation permits a fresh sign-in.
3. Sign out and use **Create an employee account**. Registration returns to Login. Sign in with the new account and edit its name or email from the directory.
4. Sign back in as Super Admin, open the disposable employee’s Edit screen, and choose **Delete employee**. Confirming removes the profile from the directory and revokes its sessions. The retained account email stays reserved.

| Action | Super Admin | Employee |
| --- | --- | --- |
| View directory and employee records | Yes | Yes |
| Add employee | Yes | Via guest self-registration |
| Edit name and email | Any employee profile | Own profile |
| Edit employment fields or status | Yes | No |
| Soft-delete employee | Yes | No |

## REST API

All paths below are relative to `/api/v1`. Protected calls use a Sanctum bearer token. [API contract](docs/API_CONTRACT.md)

| Method | Path | Access |
| --- | --- | --- |
| POST | `/auth/register` | Guest |
| POST | `/auth/login` | Guest |
| GET | `/auth/me` | Authenticated |
| POST | `/auth/logout` | Authenticated |
| GET | `/employees` | Authenticated |
| GET | `/employees/{id}` | Authenticated |
| POST | `/employees` | Super Admin |
| PATCH | `/employees/{id}` | Super Admin or profile owner, subject to field permissions |
| DELETE | `/employees/{id}` | Super Admin |

## Verification

Run the backend checks from `backend/`.

```bash
php8.3 artisan test
php8.3 vendor/bin/pint --test
php8.3 "$(command -v composer)" check-platform-reqs
php8.3 "$(command -v composer)" validate
```

Run the Flutter checks from `frontend/`.

```bash
dart format --output=none --set-exit-if-changed lib test
flutter analyze
flutter test
flutter build web
```

The automated suites passed **174 Laravel tests with 2,020 assertions** and **12 Flutter tests**. Formatting, static analysis, and the JavaScript Web build passed. A fresh local clone passed installation, migrations, seeding, and live Chrome connectivity. Chrome also verified registration, role restrictions, deletion, session handling, and all four UTC tenure boundary scenarios. All 44 mandatory acceptance cases passed. Six P1 cases are deferred. The Android debug APK built, and a native Android 36 emulator verified launch, sign-in, directory connectivity, secure-storage session restoration, and logout across an app restart. [Acceptance matrix](docs/TEST_CASES.md) · [Development log](docs/AI_DEVELOPMENT_LOG.md)

## Repository and development workflow

```text
backend/          Laravel API, migrations, seeders, and automated tests
frontend/         Flutter screens, client state, API integration, and tests
docs/             Specification, architecture, contract, evidence, and screenshots
AGENTS.md         Repository rules and approval gates
```

The owner clarified requirements and approved checkpoints. ChatGPT assisted with planning and review, and Codex implemented and tested changes against the specification, API contract, acceptance criteria, and repository guidance. The development log distinguishes owner-executed checks from Codex checks and records corrections and Git checkpoints. [Repository guidance](AGENTS.md) · [Specification](docs/SPECIFICATION.md) · [Architecture](docs/ARCHITECTURE.md) · [API contract](docs/API_CONTRACT.md) · [Acceptance cases](docs/TEST_CASES.md) · [AI development log](docs/AI_DEVELOPMENT_LOG.md)

## Known limitations

- P1 directory search, department and status filters, the long-serving filter, workforce counts, and related query and responsive enhancements are deferred.
- Web sessions are memory-only and require sign-in after a reload. Android uses secure storage and validates a restored token with the API. Native runtime verification used one Android 36 emulator.
- The verified Web build targets JavaScript. The transitive secure-storage Web plugin reports incompatibilities in Flutter’s Wasm dry run.
- This is a local assessment with synthetic data and unverified self-registration. Keep the demo on loopback. A real deployment requires HTTPS and identity verification.

import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:zylu_employee_management/core/network/api_client.dart';
import 'package:zylu_employee_management/core/network/api_exception.dart';
import 'package:zylu_employee_management/core/session/session_coordinator.dart';
import 'package:zylu_employee_management/features/auth/models/auth_identity.dart';
import 'package:zylu_employee_management/features/auth/providers/auth_provider.dart';
import 'package:zylu_employee_management/features/auth/repositories/auth_repository.dart';
import 'package:zylu_employee_management/features/employees/models/employee.dart';
import 'package:zylu_employee_management/features/employees/providers/employee_provider.dart';
import 'package:zylu_employee_management/features/employees/repositories/employee_repository.dart';

import 'fake_api.dart';

void main() {
  test('parses identity, login expiry, and strict employee fields', () {
    final login = LoginResponse.fromJson(loginData());
    expect(login.user.role, Role.employee);
    expect(login.user.id, 100);
    expect(login.user.employeeId, 1);
    expect(login.user.canEdit(1), isTrue);
    expect(login.user.canEdit(100), isFalse);
    expect(login.expiresAt.isUtc, isTrue);
    expect(AuthIdentity.fromJson(identity(admin: true)).isAdmin, isTrue);

    final row = Employee.fromJson(employeeData(1, eligible: true));
    expect(row.longServing, isTrue);
    expect(row.joiningDate, '2020-12-08');
    expect(row.years, 5);
    expect(row.months, 0);
    expect(
      () => Employee.fromJson({...employeeData(1), 'is_active': 1}),
      throwsA(isA<TypeError>()),
    );
  });

  test('maps 422 field errors, 429 retry guidance, and empty 204', () async {
    final fake = FakeApi(
      (request) async => switch (request.path) {
        '/validation' => jsonResponse({
          'message': 'Invalid',
          'errors': {
            'email': ['Email is already taken.'],
          },
        }, 422),
        '/limited' => jsonResponse(
          {'message': 'Limited'},
          429,
          {
            'retry-after': ['27'],
          },
        ),
        _ => voidResponse(),
      },
    );
    final api = ApiClient('http://localhost/api/v1', adapter: fake);
    await expectLater(
      api.request('POST', '/validation', (_) {}),
      throwsA(
        isA<ApiException>().having(
          (e) => e.fields['email'],
          'email error',
          'Email is already taken.',
        ),
      ),
    );
    await expectLater(
      api.request('POST', '/limited', (_) {}),
      throwsA(
        isA<ApiException>().having(
          (e) => e.message,
          'retry guidance',
          contains('27 seconds'),
        ),
      ),
    );
    await api.request<void>(
      'DELETE',
      '/employees/1',
      (data) => expect(data, isNull),
    );
    expect(fake.requests.last.uri.path, '/api/v1/employees/1');
  });

  test(
    'restores through me, keeps 403 session, clears protected 401',
    () async {
      var directoryStatus = 200;
      final fake = FakeApi(
        (request) async => switch (request.path) {
          '/auth/login' => success(loginData()),
          '/auth/me' => success(identity()),
          '/employees' when directoryStatus == 200 => success([
            employeeData(1),
          ]),
          _ => failure(directoryStatus),
        },
      );
      final api = ApiClient('http://localhost/api/v1', adapter: fake);
      final store = FakeStore();
      final first = SessionCoordinator(api);
      final signedIn = AuthProvider(AuthRepository(api, first), first, store);
      await signedIn.restore();
      await signedIn.login('test@example.com', '  exact  ');
      expect((fake.requests.first.data as Json)['password'], '  exact  ');
      expect(fake.requests.first.headers['Authorization'], isNull);
      expect(store.token?.value, 'test-token');
      signedIn.dispose();

      final second = SessionCoordinator(api);
      final restored = AuthProvider(AuthRepository(api, second), second, store);
      final directory = EmployeeProvider(EmployeeRepository(second), restored);
      addTearDown(restored.dispose);
      addTearDown(directory.dispose);
      await restored.restore();
      expect(fake.requests.last.path, '/auth/me');
      expect(fake.requests.last.headers['Authorization'], 'Bearer test-token');
      await directory.refresh();
      expect(directory.employees, hasLength(1));

      directoryStatus = 403;
      await directory.refresh();
      expect(restored.user?.employeeId, 1);
      expect(directory.employees, hasLength(1));
      expect(directory.error, contains('permission'));

      directoryStatus = 401;
      await directory.refresh();
      expect(restored.user, isNull);
      expect(directory.employees, isNull);
      expect(store.token, isNull);
    },
  );

  test(
    'late directory response after offline logout cannot repopulate data',
    () async {
      final oldResponse = Completer<ResponseBody>();
      final started = Completer<void>();
      final fake = FakeApi(
        (request) async => switch (request.path) {
          '/auth/login' => success(loginData()),
          '/employees' => (() {
            started.complete();
            return oldResponse.future;
          })(),
          _ => throw DioException.connectionError(
            requestOptions: request,
            reason: 'Offline',
          ),
        },
      );
      final api = ApiClient('http://localhost/api/v1', adapter: fake);
      final session = SessionCoordinator(api);
      final auth = AuthProvider(
        AuthRepository(api, session),
        session,
        FakeStore(),
      );
      final directory = EmployeeProvider(EmployeeRepository(session), auth);
      addTearDown(auth.dispose);
      addTearDown(directory.dispose);
      await auth.restore();
      await auth.login('test@example.com', 'password');
      final load = directory.refresh();
      await started.future;
      await auth.logout();
      expect(auth.user, isNull);
      expect(auth.notice, contains('revocation could not be confirmed'));
      expect(fake.requests.last.headers['Authorization'], 'Bearer test-token');
      oldResponse.complete(success([employeeData(1)]));
      await load;
      expect(directory.employees, isNull);
      expect(directory.error, isNull);
    },
  );
}

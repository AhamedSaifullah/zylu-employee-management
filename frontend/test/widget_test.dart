import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:zylu_employee_management/app/app.dart';
import 'package:zylu_employee_management/core/network/api_client.dart';
import 'package:zylu_employee_management/core/session/token_store.dart';
import 'package:zylu_employee_management/features/employees/widgets/employee_card.dart';

import 'fake_api.dart';

Finder field(String label) => find.byWidgetPredicate(
  (widget) => widget is TextField && widget.decoration?.labelText == label,
);

Future<void> mount(
  WidgetTester tester,
  FakeApi fake, {
  Size size = const Size(1280, 1000),
}) async {
  await tester.binding.setSurfaceSize(size);
  addTearDown(() => tester.binding.setSurfaceSize(null));
  await tester.pumpWidget(
    ZyluApp(
      api: ApiClient('http://localhost/api/v1', adapter: fake),
      tokenStore: MemoryOnlyTokenStore(),
    ),
  );
  await tester.pumpAndSettle();
}

Future<void> press(
  WidgetTester tester,
  Finder finder, {
  bool settle = true,
}) async {
  await tester.ensureVisible(finder);
  await tester.tap(finder);
  if (settle) {
    await tester.pumpAndSettle();
  } else {
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 100));
  }
}

Future<void> signIn(WidgetTester tester, {bool settle = true}) async {
  await tester.enterText(field('Email'), 'test@example.com');
  await tester.enterText(field('Password'), '  exact  ');
  await press(tester, find.text('Sign in'), settle: settle);
}

Future<void> fillCreation(WidgetTester tester) async {
  for (final entry in {
    'Full name': 'New Employee',
    'Email': 'new@example.com',
    'Department': 'Operations',
    'Designation': 'Analyst',
    'Password': '  exact  ',
    'Confirm password': '  exact  ',
  }.entries) {
    await tester.ensureVisible(field(entry.key));
    await tester.enterText(field(entry.key), entry.value);
  }
  await press(tester, find.byTooltip('Choose joining date'));
  await press(tester, find.text('OK'));
}

void main() {
  testWidgets(
    'login, loading, network error, retry, empty list, and protected 401',
    (tester) async {
      final pending = Completer<void>();
      var calls = 0;
      final fake = FakeApi((request) async {
        if (request.path == '/auth/login') return success(loginData());
        calls++;
        if (calls == 1) {
          await pending.future;
          throw DioException.connectionTimeout(
            timeout: const Duration(seconds: 10),
            requestOptions: request,
          );
        }
        if (calls == 2) return success([]);
        return failure(401);
      });
      await mount(tester, fake);
      await signIn(tester, settle: false);
      await tester.pump();
      expect(find.text('Employee directory'), findsOneWidget);
      expect(find.text('Sign in'), findsNothing);
      expect(find.byType(LinearProgressIndicator), findsOneWidget);
      pending.complete();
      await tester.pumpAndSettle();
      expect(find.textContaining('Could not reach'), findsOneWidget);
      await press(tester, find.text('Retry'));
      expect(find.text('No employees in the directory.'), findsOneWidget);
      await press(tester, find.byTooltip('Refresh directory'));
      expect(find.text('Sign in'), findsOneWidget);
      expect(find.text('Employee directory'), findsNothing);
    },
  );

  testWidgets(
    'only backend-eligible card is green; employee can edit only own profile',
    (tester) async {
      final fake = FakeApi(
        (request) async => switch (request.path) {
          '/auth/login' => success(loginData()),
          '/employees/1' when request.method == 'GET' => success(
            employeeData(1),
          ),
          '/employees/1' => success({...employeeData(1), 'name': 'Updated'}),
          '/auth/me' => success({...identity(), 'name': 'Updated Identity'}),
          _ => success([
            employeeData(1, eligible: true),
            employeeData(2),
            employeeData(3, active: false, years: 11),
            employeeData(4, active: false, years: 1),
          ]),
        },
      );
      await mount(tester, fake, size: const Size(360, 800));
      await signIn(tester);
      for (final id in [1, 2, 3, 4]) {
        final card = tester.widget<Card>(find.byKey(ValueKey('employee-$id')));
        if (id == 1) {
          expect(card.color, EmployeeCard.eligibleBackground);
        } else {
          expect(card.color, isNot(EmployeeCard.eligibleBackground));
        }
      }
      expect(find.text('Long-serving'), findsOneWidget);
      expect(find.text('Add employee'), findsNothing);
      expect(find.byTooltip('Edit Employee 2'), findsNothing);
      await press(tester, find.byTooltip('Edit Employee 1'));
      expect(field('Department'), findsNothing);
      expect(find.text('Engineering'), findsOneWidget);
      expect(field('Email'), findsOneWidget);
      expect(find.text('Delete employee'), findsNothing);
      await tester.enterText(field('Full name'), 'Updated');
      await press(tester, find.text('Save changes'));
      expect(fake.requests.singleWhere((r) => r.method == 'PATCH').data, {
        'name': 'Updated',
      });
      expect(fake.requests.where((r) => r.path == '/employees'), hasLength(2));
      expect(find.text('Updated Identity'), findsOneWidget);
      expect(tester.takeException(), isNull);
    },
  );

  testWidgets(
    'registration preserves password, shows 201 feedback, and returns to login',
    (tester) async {
      final fake = FakeApi((_) async => success(identity(), 201));
      await mount(tester, fake);
      await press(tester, find.text('Create an employee account'));
      await fillCreation(tester);
      await press(tester, find.text('Register'));
      expect(fake.requests.single.path, '/auth/register');
      final body = fake.requests.single.data as Json;
      expect(body['password'], '  exact  ');
      expect(body['password_confirmation'], '  exact  ');
      expect(body['joining_date'], matches(RegExp(r'^\d{4}-\d{2}-\d{2}$')));
      expect(body.containsKey('is_active'), isFalse);
      expect(
        find.text('Registration complete. You can now sign in.'),
        findsOneWidget,
      );
      expect(find.text('Sign in'), findsOneWidget);
    },
  );

  testWidgets(
    'admin add blocks duplicate submission, displays 422, and refreshes after success',
    (tester) async {
      final pending = Completer<ResponseBody>();
      var listCalls = 0;
      var createCalls = 0;
      final fake = FakeApi((request) async {
        if (request.path == '/auth/login') {
          return success(loginData(admin: true));
        }
        if (request.method == 'GET') {
          return success(++listCalls == 1 ? [] : [employeeData(1)]);
        }
        if (++createCalls == 1) return pending.future;
        return success(employeeData(1), 201);
      });
      await mount(tester, fake);
      await signIn(tester);
      await press(tester, find.text('Add employee'));
      await fillCreation(tester);
      await press(tester, find.text('Create employee'), settle: false);
      expect(
        tester
            .widget<FilledButton>(
              find.widgetWithText(FilledButton, 'Create employee'),
            )
            .onPressed,
        isNull,
      );
      await tester.tap(find.text('Create employee'));
      expect(createCalls, 1);
      pending.complete(
        jsonResponse({
          'errors': {
            'email': ['Email is already taken.'],
          },
        }, 422),
      );
      await tester.pumpAndSettle();
      expect(find.text('Email is already taken.'), findsOneWidget);
      await tester.enterText(field('Email'), 'another@example.com');
      await press(tester, find.text('Create employee'));
      expect(createCalls, 2);
      expect(listCalls, 2);
      expect(find.text('Employee 1'), findsOneWidget);
      expect(find.text('Employee added.'), findsOneWidget);
    },
  );

  testWidgets(
    'admin deletion requires confirmation and refreshes after empty 204',
    (tester) async {
      var deleted = false;
      var listCalls = 0;
      final fake = FakeApi((request) async {
        if (request.path == '/auth/login') {
          return success(loginData(admin: true));
        }
        if (request.method == 'DELETE') {
          deleted = true;
          return voidResponse();
        }
        if (request.path == '/employees/1') return success(employeeData(1));
        listCalls++;
        return success(deleted ? [] : [employeeData(1)]);
      });
      await mount(tester, fake);
      await signIn(tester);
      await press(tester, find.byTooltip('Edit Employee 1'));
      await press(tester, find.text('Delete employee'));
      await press(tester, find.text('Cancel'));
      expect(deleted, isFalse);
      await press(tester, find.text('Delete employee'));
      await press(tester, find.text('Delete'));
      expect(deleted, isTrue);
      expect(listCalls, 2);
      expect(find.text('No employees in the directory.'), findsOneWidget);
    },
  );

  testWidgets(
    'failed deactivation keeps the directory and neutralizes no records locally',
    (tester) async {
      final fake = FakeApi(
        (request) async => switch (request.path) {
          '/auth/login' => success(loginData(admin: true)),
          '/employees/1' when request.method == 'PATCH' => failure(403),
          '/employees/1' => success(employeeData(1, eligible: true)),
          _ => success([employeeData(1, eligible: true)]),
        },
      );
      await mount(tester, fake);
      await signIn(tester);
      await press(tester, find.byTooltip('Edit Employee 1'));
      await press(tester, find.byType(Switch));
      await press(tester, find.text('Save changes'));
      expect(find.textContaining('revokes existing sessions'), findsOneWidget);
      await press(tester, find.text('Deactivate'));
      expect(find.textContaining('permission'), findsOneWidget);
      expect(fake.requests.singleWhere((r) => r.method == 'PATCH').data, {
        'is_active': false,
      });
      await press(tester, find.byTooltip('Back'));
      expect(find.text('Long-serving'), findsOneWidget);
      expect(fake.requests.where((r) => r.path == '/employees'), hasLength(1));
    },
  );

  testWidgets(
    'a timed-out edit checks the saved record before allowing retry',
    (tester) async {
      var record = employeeData(1);
      var details = 0;
      var writes = 0;
      final fake = FakeApi((request) async {
        if (request.path == '/auth/login') {
          return success(loginData(admin: true));
        }
        if (request.path == '/employees') return success([record]);
        if (request.method == 'GET') {
          details++;
          return success(record);
        }
        writes++;
        record = {...record, ...(request.data as Json)};
        throw DioException.receiveTimeout(
          timeout: const Duration(seconds: 10),
          requestOptions: request,
        );
      });
      await mount(tester, fake);
      await signIn(tester);
      await press(tester, find.byTooltip('Edit Employee 1'));
      await tester.enterText(field('Full name'), 'Saved before timeout');
      await press(tester, find.text('Save changes'));
      expect(
        tester
            .widget<FilledButton>(
              find.widgetWithText(FilledButton, 'Save changes'),
            )
            .onPressed,
        isNull,
      );
      expect(find.textContaining('outcome is uncertain'), findsOneWidget);
      await press(tester, find.text('Check latest records'));
      expect(writes, 1);
      expect(details, 2);
      expect(find.text('Saved before timeout'), findsOneWidget);
      expect(
        find.text('The latest records confirm the change.'),
        findsOneWidget,
      );
    },
  );

  testWidgets('employee navigation rejects admin and other-profile routes', (
    tester,
  ) async {
    final fake = FakeApi(
      (request) async => request.path == '/auth/login'
          ? success(loginData())
          : success([employeeData(1), employeeData(2)]),
    );
    await mount(tester, fake);
    await signIn(tester);
    final navigator = Navigator.of(
      tester.element(find.text('Employee directory')),
    );
    for (final route in ['/employees/add', '/employees/2/edit']) {
      unawaited(navigator.pushNamed(route));
      await tester.pumpAndSettle();
      expect(find.text('You do not have access to this page.'), findsOneWidget);
      navigator.pop();
      await tester.pumpAndSettle();
    }
    expect(fake.requests.map((request) => request.path), [
      '/auth/login',
      '/employees',
    ]);
  });
}

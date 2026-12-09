import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:zylu_employee_management/core/network/api_client.dart';
import 'package:zylu_employee_management/core/session/token_store.dart';

class FakeApi implements HttpClientAdapter {
  FakeApi(this.respond);
  final Future<ResponseBody> Function(RequestOptions) respond;
  final requests = <RequestOptions>[];

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? stream,
    Future<void>? cancelFuture,
  ) {
    requests.add(options);
    return respond(options);
  }

  @override
  void close({bool force = false}) {}
}

class FakeStore implements TokenStore {
  StoredToken? token;
  @override
  Future<void> clear() async => token = null;
  @override
  Future<StoredToken?> read() async => token;
  @override
  Future<void> write(StoredToken token) async => this.token = token;
}

ResponseBody jsonResponse(
  Object body, [
  int status = 200,
  Map<String, List<String>> headers = const {},
]) => ResponseBody.fromString(
  jsonEncode(body),
  status,
  headers: {
    Headers.contentTypeHeader: [Headers.jsonContentType],
    ...headers,
  },
);

ResponseBody success(Object data, [int status = 200]) =>
    jsonResponse({'data': data}, status);
ResponseBody voidResponse() => ResponseBody.fromString('', 204);
ResponseBody failure(int status) =>
    jsonResponse({'message': 'Fixture error'}, status);

Json identity({bool admin = false}) => {
  'id': 100,
  'name': admin ? 'Test Admin' : 'Test Employee',
  'email': 'test@example.com',
  'role': admin ? 'super_admin' : 'employee',
  'employee_id': admin ? null : 1,
};

Json loginData({bool admin = false}) => {
  'access_token': 'test-token',
  'token_type': 'Bearer',
  'expires_at': DateTime.now()
      .toUtc()
      .add(const Duration(hours: 24))
      .toIso8601String(),
  'user': identity(admin: admin),
};

Json employeeData(
  int id, {
  bool eligible = false,
  bool active = true,
  int years = 5,
}) => {
  'id': id,
  'employee_code': 'EMP-000$id',
  'name': 'Employee $id',
  'email': 'employee$id@example.com',
  'department': 'Engineering',
  'designation': 'Developer',
  'joining_date': '2020-12-08',
  'is_active': active,
  'tenure_years': years,
  'tenure_months': 0,
  'is_long_serving': eligible,
};

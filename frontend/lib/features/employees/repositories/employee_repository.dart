import '../../../core/network/api_client.dart';
import '../../../core/session/session_coordinator.dart';
import '../models/employee.dart';

class EmployeeRepository {
  EmployeeRepository(this.session);
  final SessionCoordinator session;

  Future<List<Employee>> list() => session.request(
    'GET',
    '/employees',
    (data) => (data as List<dynamic>)
        .map((item) => Employee.fromJson(item as Json))
        .toList(growable: false),
  );

  Future<Employee> detail(int id) => session.request(
    'GET',
    '/employees/$id',
    (data) => Employee.fromJson(data as Json),
  );

  Future<Employee> create(Json body) => session.request(
    'POST',
    '/employees',
    (data) => Employee.fromJson(data as Json),
    body: body,
  );

  Future<Employee> update(int id, Json body) => session.request(
    'PATCH',
    '/employees/$id',
    (data) => Employee.fromJson(data as Json),
    body: body,
  );

  Future<void> delete(int id) =>
      session.request<void>('DELETE', '/employees/$id', (_) {});
}

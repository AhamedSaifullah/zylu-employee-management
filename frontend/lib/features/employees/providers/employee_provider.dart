import 'package:flutter/foundation.dart';

import '../../../core/network/api_exception.dart';
import '../../auth/providers/auth_provider.dart';
import '../models/employee.dart';
import '../repositories/employee_repository.dart';

class EmployeeProvider extends ChangeNotifier {
  EmployeeProvider(this.repository, this.auth)
    : _generation = auth.session.generation {
    auth.addListener(_onAuth);
  }

  final EmployeeRepository repository;
  final AuthProvider auth;

  List<Employee>? employees;
  bool loading = false;
  String? error;
  int _generation;
  int _request = 0;
  bool _disposed = false;

  void _onAuth() {
    final generation = auth.session.generation;
    if (generation == _generation) return;
    _generation = generation;
    _request++;
    employees = null;
    loading = false;
    error = null;
    notifyListeners();
  }

  Future<void> refresh() async {
    if (_disposed || auth.user == null) return;
    final request = ++_request;
    loading = true;
    error = null;
    notifyListeners();
    try {
      final result = await repository.list();
      if (request == _request) employees = List.unmodifiable(result);
    } on ApiException catch (failure) {
      if (request == _request) error = failure.message;
    } finally {
      if (request == _request) {
        loading = false;
        notifyListeners();
      }
    }
  }

  @override
  void dispose() {
    _disposed = true;
    _request++;
    auth.removeListener(_onAuth);
    super.dispose();
  }
}

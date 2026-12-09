import 'package:flutter/material.dart';

import '../core/widgets/form_controls.dart';
import '../features/auth/providers/auth_provider.dart';
import '../features/auth/screens/login_screen.dart';
import '../features/auth/screens/registration_screen.dart';
import '../features/employees/screens/add_employee_screen.dart';
import '../features/employees/screens/edit_employee_screen.dart';
import '../features/employees/screens/employee_list_screen.dart';

class AppRouter {
  AppRouter(this.auth);
  final AuthProvider auth;

  Widget get home =>
      auth.user == null ? const LoginScreen() : const EmployeeListScreen();

  Widget? _screen(String? name) {
    final identity = auth.user;
    if (identity == null) {
      return name == '/register' && !auth.signingOut
          ? const RegistrationScreen()
          : null;
    }
    if (name == '/employees/add' && identity.isAdmin) {
      return const AddEmployeeScreen();
    }
    final match = RegExp(r'^/employees/([1-9][0-9]*)/edit$')
        .firstMatch(name ?? '');
    final id = int.tryParse(match?.group(1) ?? '');
    if (id != null && identity.canEdit(id)) return EditEmployeeScreen(id: id);
    return null;
  }

  Route<dynamic> route(RouteSettings settings) {
    final screen = _screen(settings.name);
    return MaterialPageRoute<dynamic>(
      settings: settings,
      builder: (context) =>
          screen ??
          Scaffold(
            appBar: AppBar(
              title: Text(auth.user == null ? 'Sign in' : 'Employee directory'),
            ),
            body: FormPanel(
              children: [
                const FeedbackText('You do not have access to this page.'),
                OutlinedButton(
                  onPressed: () => Navigator.of(context).pop(),
                  child: const Text('Back'),
                ),
              ],
            ),
          ),
    );
  }

  List<Route<dynamic>> initialRoutes(String name) {
    final screen = _screen(name);
    final root = auth.user == null ? '/login' : '/employees';
    return [
      MaterialPageRoute<dynamic>(
        settings: RouteSettings(name: root),
        builder: (context) {
          if (screen == null &&
              !['/', '/login', '/employees', root].contains(name) &&
              auth.user != null) {
            WidgetsBinding.instance.addPostFrameCallback((_) {
              if (context.mounted) {
                showFeedback(context, 'You do not have access to this page.');
              }
            });
          }
          return home;
        },
      ),
      if (screen != null)
        MaterialPageRoute<dynamic>(
          settings: RouteSettings(name: name),
          builder: (_) => screen,
        ),
    ];
  }
}

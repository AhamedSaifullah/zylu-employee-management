import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../../core/widgets/form_controls.dart';
import '../../employees/widgets/employee_form.dart';
import '../providers/auth_provider.dart';

class RegistrationScreen extends StatelessWidget {
  const RegistrationScreen({super.key});

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('Employee registration')),
    body: EmployeeForm(
      admin: false,
      submitLabel: 'Register',
      onSaved: (_) =>
          showFeedback(context, 'Registration complete. You can now sign in.'),
      submit: (body) async {
        await context.read<AuthProvider>().repository.register(body);
      },
    ),
  );
}

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../../core/network/api_exception.dart';
import '../../../core/widgets/form_controls.dart';
import '../providers/employee_provider.dart';
import '../widgets/employee_form.dart';

class AddEmployeeScreen extends StatelessWidget {
  const AddEmployeeScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final directory = context.read<EmployeeProvider>();
    final repository = directory.repository;
    return Scaffold(
      appBar: AppBar(title: const Text('Add employee')),
      body: EmployeeForm(
        admin: true,
        submitLabel: 'Create employee',
        onSaved: (verified) {
          showFeedback(
            context,
            verified
                ? 'A matching employee record was found.'
                : 'Employee added.',
          );
          directory.refresh();
        },
        submit: (body) async {
          await repository.create(body);
        },
        verify: (body) async {
          final employees = await repository.list();
          for (final employee in employees) {
            if (employee.email != body['email']) continue;
            if (body.entries.every(
              (field) => employee.editableValues[field.key] == field.value,
            )) {
              return true;
            }
            throw const ApiException(
              'An employee already uses this email. Check that record in the directory.',
              status: 409,
            );
          }
          return false;
        },
      ),
    );
  }
}

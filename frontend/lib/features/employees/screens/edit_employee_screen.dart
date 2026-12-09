import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../../core/network/api_exception.dart';
import '../../../core/widgets/form_controls.dart';
import '../../auth/providers/auth_provider.dart';
import '../models/employee.dart';
import '../providers/employee_provider.dart';
import '../widgets/employee_form.dart';

class EditEmployeeScreen extends StatefulWidget {
  const EditEmployeeScreen({super.key, required this.id});
  final int id;

  @override
  State<EditEmployeeScreen> createState() => _EditEmployeeScreenState();
}

class _EditEmployeeScreenState extends State<EditEmployeeScreen> {
  late Future<Employee> _detail;
  bool _identityRefreshFailed = false;

  @override
  void initState() {
    super.initState();
    _detail = context.read<EmployeeProvider>().repository.detail(widget.id);
  }

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final provider = context.read<EmployeeProvider>();
    final repository = provider.repository;
    final admin = auth.user?.isAdmin ?? false;

    Future<void> refreshOwner() async {
      if (auth.user?.employeeId != widget.id) return;
      _identityRefreshFailed = false;
      try {
        await auth.refreshIdentity();
      } on ApiException catch (error) {
        _identityRefreshFailed = error.status != 401;
      }
    }

    Future<bool> verifyDelete() async {
      try {
        await repository.detail(widget.id);
        return false;
      } on ApiException catch (error) {
        if (error.status == 404) return true;
        rethrow;
      }
    }

    return Scaffold(
      appBar: AppBar(title: const Text('Edit employee')),
      body: FutureBuilder<Employee>(
        future: _detail,
        builder: (context, snapshot) {
          if (snapshot.connectionState != ConnectionState.done) {
            return const Center(
              child: CircularProgressIndicator(
                semanticsLabel: 'Loading employee',
              ),
            );
          }
          if (snapshot.error case final ApiException error) {
            return FormPanel(
              children: [
                FeedbackText(error.message),
                if (error.status == 404)
                  OutlinedButton(
                    onPressed: () {
                      provider.refresh();
                      Navigator.pop(context);
                    },
                    child: const Text('Back to directory'),
                  )
                else
                  OutlinedButton(
                    onPressed: () =>
                        setState(() => _detail = repository.detail(widget.id)),
                    child: const Text('Retry'),
                  ),
              ],
            );
          }
          final employee = snapshot.requireData;
          return EmployeeForm(
            employee: employee,
            admin: admin,
            submitLabel: 'Save changes',
            onMissing: provider.refresh,
            onSaved: (verified) {
              showFeedback(
                context,
                _identityRefreshFailed
                    ? 'Profile saved. Account details could not be refreshed.'
                    : verified
                    ? 'The latest records confirm the change.'
                    : 'Employee directory updated.',
              );
              provider.refresh();
            },
            submit: (body) async {
              await repository.update(widget.id, body);
              await refreshOwner();
            },
            verify: (body) async {
              final fresh = (await repository.detail(widget.id)).editableValues;
              final saved = body.entries.every(
                (field) => fresh[field.key] == field.value,
              );
              if (saved) await refreshOwner();
              return saved;
            },
            delete: admin ? () => repository.delete(widget.id) : null,
            verifyDelete: admin ? verifyDelete : null,
          );
        },
      ),
    );
  }
}

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../../core/widgets/form_controls.dart';
import '../../auth/providers/auth_provider.dart';
import '../providers/employee_provider.dart';
import '../widgets/employee_card.dart';

class EmployeeListScreen extends StatefulWidget {
  const EmployeeListScreen({super.key});
  @override
  State<EmployeeListScreen> createState() => _EmployeeListScreenState();
}

class _EmployeeListScreenState extends State<EmployeeListScreen> {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) context.read<EmployeeProvider>().refresh();
    });
  }

  bool _opening = false;

  Future<void> _open(String route) async {
    if (_opening) return;
    _opening = true;
    try {
      await Navigator.of(context).pushNamed(route);
    } finally {
      _opening = false;
    }
  }

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final state = context.watch<EmployeeProvider>();
    final user = auth.user;
    if (user == null) return const SizedBox.shrink();
    final records = state.employees;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Employee directory'),
        actions: [
          IconButton(
            tooltip: 'Refresh directory',
            onPressed: state.loading ? null : state.refresh,
            icon: const Icon(Icons.refresh),
          ),
          IconButton(
            tooltip: 'Sign out',
            onPressed: auth.logout,
            icon: const Icon(Icons.logout),
          ),
        ],
      ),
      body: SafeArea(
        child: RefreshIndicator(
          onRefresh: state.refresh,
          child: ListView(
            physics: const AlwaysScrollableScrollPhysics(),
            padding: const EdgeInsets.fromLTRB(16, 20, 16, 32),
            children: [
              Center(
                child: ConstrainedBox(
                  constraints: const BoxConstraints(maxWidth: 1000),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    spacing: 16,
                    children: [
                      Wrap(
                        spacing: 20,
                        runSpacing: 12,
                        alignment: WrapAlignment.spaceBetween,
                        crossAxisAlignment: WrapCrossAlignment.center,
                        children: [
                          Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                user.name,
                                style: Theme.of(context).textTheme.titleLarge,
                              ),
                              Text(user.isAdmin ? 'Super Admin' : 'Employee'),
                            ],
                          ),
                          if (user.isAdmin)
                            FilledButton.icon(
                              onPressed: () => _open('/employees/add'),
                              icon: const Icon(Icons.person_add_outlined),
                              label: const Text('Add employee'),
                            ),
                        ],
                      ),
                      if (state.loading)
                        const LinearProgressIndicator(
                          semanticsLabel: 'Loading directory',
                        ),
                      if (state.error case final error?) ...[
                        FeedbackText(error),
                        Align(
                          alignment: Alignment.centerLeft,
                          child: OutlinedButton(
                            onPressed: state.refresh,
                            child: const Text('Retry'),
                          ),
                        ),
                      ],
                      if (records != null && records.isEmpty && !state.loading)
                        const Text('No employees in the directory.'),
                      if (records != null)
                        LayoutBuilder(
                          builder: (context, constraints) {
                            final columns = constraints.maxWidth >= 760 ? 2 : 1;
                            final width =
                                (constraints.maxWidth - (columns - 1) * 16) /
                                columns;
                            return Wrap(
                              spacing: 16,
                              runSpacing: 16,
                              children: [
                                for (final employee in records)
                                  SizedBox(
                                    width: width,
                                    child: EmployeeCard(
                                      employee: employee,
                                      onEdit: user.canEdit(employee.id)
                                          ? () => _open(
                                              '/employees/${employee.id}/edit',
                                            )
                                          : null,
                                    ),
                                  ),
                              ],
                            );
                          },
                        ),
                    ],
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

import 'package:flutter/material.dart';

import '../models/employee.dart';

class EmployeeCard extends StatelessWidget {
  const EmployeeCard({super.key, required this.employee, this.onEdit});
  final Employee employee;
  final VoidCallback? onEdit;
  static const eligibleBackground = Color(0xffe6f5e8);
  static const eligibleBorder = Color(0xff55805a);

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    final eligible = employee.longServing;
    return Card(
      key: ValueKey('employee-${employee.id}'),
      margin: EdgeInsets.zero,
      elevation: 0,
      color: eligible ? eligibleBackground : colors.surface,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(16),
        side: BorderSide(
          color: eligible ? eligibleBorder : colors.outlineVariant,
        ),
      ),
      child: Padding(
        padding: const EdgeInsets.all(18),
        child: Column(
          spacing: 10,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        employee.name,
                        style: Theme.of(context).textTheme.titleLarge,
                      ),
                      Text(
                        employee.code,
                        style: Theme.of(context).textTheme.bodySmall,
                      ),
                    ],
                  ),
                ),
                if (onEdit != null)
                  IconButton(
                    tooltip: 'Edit ${employee.name}',
                    onPressed: onEdit,
                    icon: const Icon(Icons.edit_outlined),
                  ),
              ],
            ),
            Text('${employee.designation} · ${employee.department}'),
            SelectableText(employee.email),
            Text('Joined ${employee.joiningDate}'),
            Text('Tenure: ${employee.years} yr ${employee.months} mo'),
            Wrap(
              spacing: 12,
              runSpacing: 6,
              children: [
                Text(
                  employee.active ? 'Active' : 'Inactive',
                  style: const TextStyle(fontWeight: FontWeight.w600),
                ),
                if (eligible)
                  const Text(
                    'Long-serving',
                    style: TextStyle(
                      color: Color(0xff20562a),
                      fontWeight: FontWeight.w700,
                    ),
                  ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}

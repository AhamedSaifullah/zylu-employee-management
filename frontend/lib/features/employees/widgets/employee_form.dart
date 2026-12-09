import 'package:flutter/material.dart';

import '../../../core/network/api_client.dart';
import '../../../core/network/api_exception.dart';
import '../../../core/widgets/form_controls.dart';
import '../models/employee.dart';

typedef VerifyWrite = Future<bool> Function(Json body);

class EmployeeForm extends StatefulWidget {
  const EmployeeForm({
    super.key,
    this.employee,
    required this.admin,
    required this.submitLabel,
    required this.submit,
    required this.onSaved,
    this.onMissing,
    this.verify,
    this.delete,
    this.verifyDelete,
  });

  final Employee? employee;
  final bool admin;
  final String submitLabel;
  final Future<void> Function(Json) submit;
  final ValueChanged<bool> onSaved;
  final VoidCallback? onMissing;
  final VerifyWrite? verify;
  final Future<void> Function()? delete;
  final Future<bool> Function()? verifyDelete;

  @override
  State<EmployeeForm> createState() => _EmployeeFormState();
}

class _EmployeeFormState extends State<EmployeeForm> {
  final _form = GlobalKey<FormState>();
  late final Map<String, TextEditingController> _inputs;
  final _edited = <String>{};
  bool get _create => widget.employee == null;
  bool get _employmentEditable => _create || widget.admin;
  late bool _active;
  bool _pending = false;
  bool _confirming = false;
  ApiException? _error;
  String? _notice;
  Future<bool> Function()? _verify;
  bool _unknown = false;
  String? _missing;
  bool get _enabled => !_pending && !_unknown && _missing == null;

  @override
  void initState() {
    super.initState();
    final original = widget.employee?.editableValues ?? {};
    _active = original['is_active'] as bool? ?? true;
    _inputs = {
      for (final field in [
        'name',
        'email',
        'department',
        'designation',
        'joining_date',
      ])
        field: TextEditingController(text: original[field] as String?),
      if (_create) 'password': TextEditingController(),
      if (_create) 'password_confirmation': TextEditingController(),
    };
  }

  @override
  void dispose() {
    for (final controller in _inputs.values) {
      controller.dispose();
    }
    super.dispose();
  }

  Future<bool> _confirm(String title, String message, String action) async {
    setState(() => _confirming = true);
    try {
      return await showDialog<bool>(
            context: context,
            builder: (context) => AlertDialog(
              title: Text(title),
              content: Text(message),
              actions: [
                TextButton(
                  onPressed: () => Navigator.pop(context, false),
                  child: const Text('Cancel'),
                ),
                FilledButton(
                  onPressed: () => Navigator.pop(context, true),
                  child: Text(action),
                ),
              ],
            ),
          ) ??
          false;
    } finally {
      if (mounted) setState(() => _confirming = false);
    }
  }

  Future<void> _submit() async {
    if (!_enabled) return;
    setState(() {
      _pending = true;
      _error = null;
      _notice = null;
    });
    try {
      await WidgetsBinding.instance.endOfFrame;
      if (!mounted || !_form.currentState!.validate()) return;
      final body = <String, dynamic>{
        for (final entry in _inputs.entries)
          if (_employmentEditable ||
              entry.key == 'name' ||
              entry.key == 'email')
            entry.key: entry.key.startsWith('password')
                ? entry.value.text
                : entry.key == 'email'
                ? entry.value.text.trim().toLowerCase()
                : entry.value.text.trim(),
        if (widget.admin) 'is_active': _active,
      };
      final original = widget.employee?.editableValues;
      body.removeWhere((key, value) => original?[key] == value);
      if (body.isEmpty) {
        setState(() => _notice = 'Make a change before saving.');
        return;
      }
      if (widget.employee?.active == true && body['is_active'] == false) {
        final confirmed = await _confirm(
          'Deactivate employee?',
          'Deactivation prevents sign-in and revokes existing sessions.',
          'Deactivate',
        );
        if (!mounted || !confirmed) return;
      }
      final verify = widget.verify;
      // Verification never retains password values.
      final check = Map<String, dynamic>.of(body)
        ..remove('password')
        ..remove('password_confirmation');
      await _write(
        () => widget.submit(body),
        verify == null ? null : () => verify(check),
      );
    } finally {
      if (mounted) setState(() => _pending = false);
    }
  }

  Future<void> _delete() async {
    if (!_enabled) return;
    setState(() => _pending = true);
    try {
      final confirmed = await _confirm(
        'Delete employee?',
        'This removes the employee from the directory and revokes their sessions.',
        'Delete',
      );
      if (!mounted || !confirmed) return;
      await _write(widget.delete!, widget.verifyDelete);
    } finally {
      if (mounted) setState(() => _pending = false);
    }
  }

  Future<void> _write(
    Future<void> Function() request,
    Future<bool> Function()? verify,
  ) async {
    try {
      await request();
      if (mounted) _finish(verified: false);
    } on ApiException catch (error) {
      if (!mounted) return;
      setState(() {
        _edited.clear();
        _error = error;
        if (error.status == 404) {
          _missing = error.message;
          widget.onMissing?.call();
        }
        if (error.ambiguous) {
          _unknown = true;
          _verify = verify;
          if (verify == null) {
            _inputs['password']?.clear();
            _inputs['password_confirmation']?.clear();
          }
        }
      });
    }
  }

  Future<void> _verifyOutcome() async {
    if (_pending) return;
    setState(() => _pending = true);
    try {
      final saved = await _verify!();
      if (!mounted) return;
      if (saved) {
        _finish(verified: true);
      } else {
        setState(() {
          _unknown = false;
          _verify = null;
          _error = null;
          _notice = 'The latest employee records did not confirm the change. Review before trying again.';
        });
      }
    } on ApiException catch (error) {
      if (mounted) {
        setState(() {
          _error = error;
          if (error.status == 404) {
            _missing = error.message;
            widget.onMissing?.call();
          }
        });
      }
    } finally {
      if (mounted) setState(() => _pending = false);
    }
  }

  void _finish({required bool verified}) {
    widget.onSaved(verified);
    Navigator.pop(context);
  }

  Future<void> _pickDate() async {
    if (!_enabled) return;
    final now = DateTime.now().toUtc();
    final today = DateTime(now.year, now.month, now.day);
    final current = DateTime.tryParse(_inputs['joining_date']!.text);
    final first = DateTime(1);
    final date = await showDatePicker(
      context: context,
      initialDate: current != null && !current.isAfter(today) ? current : today,
      firstDate: first,
      lastDate: today,
    );
    if (!mounted || date == null) return;
    setState(() {
      _inputs['joining_date']!.text = date.toIso8601String().split('T').first;
      _edited.add('joining_date');
    });
  }

  String? _fieldError(String key) =>
      _edited.contains(key) ? null : _error?.fields[key];

  Widget _field(
    String key,
    String label,
    FormFieldValidator<String> validator, {
    bool editable = true,
  }) {
    if (!editable) return _ReadOnlyField(label, _inputs[key]!.text);
    return FormFieldInput(
      label: label,
      controller: _inputs[key]!,
      validator: validator,
      enabled: _enabled,
      error: _fieldError(key),
      password: key.startsWith('password'),
      email: key == 'email',
      onChanged: (_) => setState(() => _edited.add(key)),
    );
  }

  @override
  Widget build(BuildContext context) => PopScope(
    canPop: !_pending,
    child: Form(
      key: _form,
      child: FormPanel(
        children: [
          if (_error case final error?)
            FeedbackText(error.fields['body'] ?? error.message),
          if (_notice case final notice?) FeedbackText(notice, error: false),
          if (_missing != null)
            OutlinedButton(
              onPressed: () => Navigator.pop(context, false),
              child: const Text('Back to directory'),
            ),
          if (_unknown && _missing == null) ...[
            FeedbackText(
              _verify == null
                  ? 'Registration may have completed. Return to sign in with the submitted credentials before trying again.'
                  : 'The outcome is uncertain. Check the latest employee records before retrying.',
            ),
            if (_verify != null)
              OutlinedButton(
                onPressed: _pending ? null : _verifyOutcome,
                child: const Text('Check latest records'),
              )
            else
              OutlinedButton(
                onPressed: () => Navigator.pop(context),
                child: const Text('Back to sign in'),
              ),
          ],
          if (widget.employee case final employee?)
            _ReadOnlyField('Employee code', employee.code),
          _field('name', 'Full name', (value) => requiredText(value, 150)),
          _field('email', 'Email', emailError),
          _field(
            'department',
            'Department',
            (value) => requiredText(value, 100),
            editable: _employmentEditable,
          ),
          _field(
            'designation',
            'Designation',
            (value) => requiredText(value, 100),
            editable: _employmentEditable,
          ),
          if (_employmentEditable)
            TextFormField(
              controller: _inputs['joining_date'],
              readOnly: true,
              enabled: _enabled,
              onTap: _pickDate,
              forceErrorText: _fieldError('joining_date'),
              validator: (value) => requiredText(value, 10),
              decoration: InputDecoration(
                labelText: 'Joining date',
                hintText: 'YYYY-MM-DD',
                suffixIcon: IconButton(
                  tooltip: 'Choose joining date',
                  onPressed: _enabled ? _pickDate : null,
                  icon: const Icon(Icons.calendar_today_outlined),
                ),
              ),
            )
          else
            _ReadOnlyField('Joining date', _inputs['joining_date']!.text),
          if (widget.admin)
            SwitchListTile(
              contentPadding: EdgeInsets.zero,
              title: const Text('Active employee'),
              value: _active,
              onChanged: _enabled
                  ? (value) => setState(() => _active = value)
                  : null,
              subtitle: _fieldError('is_active') == null
                  ? null
                  : Text(_fieldError('is_active')!),
            )
          else if (!_create)
            _ReadOnlyField('Status', _active ? 'Active' : 'Inactive'),
          if (_create) ...[
            _field(
              'password',
              'Password',
              (value) => passwordError(value, minimum: 8),
            ),
            _field(
              'password_confirmation',
              'Confirm password',
              (value) => value != _inputs['password']!.text
                  ? 'Passwords must match exactly.'
                  : passwordError(value),
            ),
          ],
          if (_pending && !_confirming)
            const LinearProgressIndicator(
              semanticsLabel: 'Request in progress',
            ),
          FilledButton(
            onPressed: _enabled ? _submit : null,
            child: Text(widget.submitLabel),
          ),
          if (widget.delete != null)
            OutlinedButton(
              style: OutlinedButton.styleFrom(
                foregroundColor: Theme.of(context).colorScheme.error,
              ),
              onPressed: _enabled ? _delete : null,
              child: const Text('Delete employee'),
            ),
        ],
      ),
    ),
  );
}

class _ReadOnlyField extends StatelessWidget {
  const _ReadOnlyField(this.label, this.value);
  final String label, value;

  @override
  Widget build(BuildContext context) => InputDecorator(
    decoration: InputDecoration(labelText: label),
    child: Text(value),
  );
}

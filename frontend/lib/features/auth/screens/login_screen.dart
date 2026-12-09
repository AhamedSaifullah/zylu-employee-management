import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../../core/network/api_exception.dart';
import '../../../core/widgets/form_controls.dart';
import '../providers/auth_provider.dart';

class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});
  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final _form = GlobalKey<FormState>();
  final _email = TextEditingController();
  final _password = TextEditingController();
  ApiException? _error;
  final _edited = <String>{};
  bool _pending = false;

  Future<void> _submit() async {
    final auth = context.read<AuthProvider>();
    if (_pending || auth.signingOut || auth.user != null) return;
    setState(() => _error = null);
    // Forced server errors are removed after the next build.
    await WidgetsBinding.instance.endOfFrame;
    if (!mounted || _pending || !_form.currentState!.validate()) return;
    setState(() {
      _pending = true;
      _edited.clear();
    });
    try {
      await auth.login(_email.text.trim(), _password.text);
      if (mounted) _password.clear();
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error);
    } finally {
      if (mounted) setState(() => _pending = false);
    }
  }

  @override
  void dispose() {
    _email.dispose();
    _password.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final enabled = !_pending && !auth.signingOut;
    return Scaffold(
      body: Form(
        key: _form,
        child: FormPanel(
          width: 420,
          children: [
            Align(
              alignment: Alignment.centerLeft,
              child: Icon(
                Icons.badge_outlined,
                size: 44,
                color: Theme.of(context).colorScheme.primary,
              ),
            ),
            Text(
              'Zylu Employee Management',
              style: Theme.of(context).textTheme.headlineMedium,
            ),
            Text(
              'Sign in to the employee directory',
              style: Theme.of(context).textTheme.titleMedium,
            ),
            if (auth.notice case final notice?)
              FeedbackText(notice, error: false),
            if (_error case final error?) FeedbackText(error.message),
            FormFieldInput(
              label: 'Email',
              controller: _email,
              enabled: enabled,
              email: true,
              validator: emailError,
              error: _edited.contains('email') ? null : _error?.fields['email'],
              onChanged: (_) => setState(() => _edited.add('email')),
            ),
            FormFieldInput(
              label: 'Password',
              controller: _password,
              enabled: enabled,
              validator: passwordError,
              password: true,
              error: _edited.contains('password')
                  ? null
                  : _error?.fields['password'],
              onChanged: (_) => setState(() => _edited.add('password')),
              onSubmitted: _submit,
            ),
            FilledButton(
              onPressed: enabled ? _submit : null,
              child: Text(
                _pending
                    ? 'Signing in…'
                    : auth.signingOut
                    ? 'Signing out…'
                    : 'Sign in',
              ),
            ),
            TextButton(
              onPressed: enabled
                  ? () => Navigator.of(context).pushNamed('/register')
                  : null,
              child: const Text('Create an employee account'),
            ),
          ],
        ),
      ),
    );
  }
}

import 'dart:convert';

import 'package:flutter/material.dart';

String? requiredText(String? value, int max) {
  final text = (value ?? '').trim();
  if (text.isEmpty) return 'This field is required.';
  if (text.runes.length > max) return 'Use at most $max characters.';
  return null;
}

String? emailError(String? value) {
  final required = requiredText(value, 150);
  if (required != null) return required;
  if (!RegExp(r'^[^\s@]+@[^\s@]+$').hasMatch(value!.trim())) {
    return 'Enter a valid email address.';
  }
  return null;
}

String? passwordError(String? value, {int minimum = 1}) {
  final text = value ?? '';
  if (text.runes.length < minimum) {
    return minimum == 1
        ? 'Enter your password.'
        : 'Use at least $minimum characters.';
  }
  if (utf8.encode(text).length > 72) return 'Use at most 72 UTF-8 bytes.';
  if (text.contains('\u0000')) return 'Remove the NUL character.';
  return null;
}

class FormPanel extends StatelessWidget {
  const FormPanel({super.key, required this.children, this.width = 560});
  final List<Widget> children;
  final double width;

  @override
  Widget build(BuildContext context) => SafeArea(
    child: Center(
      child: SingleChildScrollView(
        padding: const EdgeInsets.all(24),
        child: ConstrainedBox(
          constraints: BoxConstraints(maxWidth: width),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            spacing: 16,
            children: children,
          ),
        ),
      ),
    ),
  );
}

class FormFieldInput extends StatefulWidget {
  const FormFieldInput({
    super.key,
    required this.label,
    required this.controller,
    this.error,
    this.validator,
    this.password = false,
    this.email = false,
    this.enabled = true,
    this.onChanged,
    this.onSubmitted,
  });

  final String label;
  final TextEditingController controller;
  final String? error;
  final FormFieldValidator<String>? validator;
  final bool password, email, enabled;
  final ValueChanged<String>? onChanged;
  final VoidCallback? onSubmitted;

  @override
  State<FormFieldInput> createState() => _FormFieldInputState();
}

class _FormFieldInputState extends State<FormFieldInput> {
  bool _visible = false;

  @override
  Widget build(BuildContext context) => TextFormField(
    controller: widget.controller,
    validator: widget.validator,
    forceErrorText: widget.error,
    enabled: widget.enabled,
    keyboardType: widget.email
        ? TextInputType.emailAddress
        : TextInputType.text,
    obscureText: widget.password && !_visible,
    autocorrect: !widget.password && !widget.email,
    enableSuggestions: !widget.password,
    onChanged: widget.onChanged,
    onFieldSubmitted: widget.onSubmitted == null
        ? null
        : (_) => widget.onSubmitted!(),
    decoration: InputDecoration(
      labelText: widget.label,
      suffixIcon: widget.password
          ? IconButton(
              tooltip: _visible ? 'Hide password' : 'Show password',
              onPressed: () => setState(() => _visible = !_visible),
              icon: Icon(
                _visible
                    ? Icons.visibility_off_outlined
                    : Icons.visibility_outlined,
              ),
            )
          : null,
    ),
  );
}

class FeedbackText extends StatelessWidget {
  const FeedbackText(this.message, {super.key, this.error = true});
  final String message;
  final bool error;

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    return Semantics(
      liveRegion: true,
      child: DecoratedBox(
        decoration: BoxDecoration(
          color: error ? colors.errorContainer : colors.secondaryContainer,
          borderRadius: BorderRadius.circular(12),
        ),
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Text(
            message,
            style: TextStyle(
              color: error
                  ? colors.onErrorContainer
                  : colors.onSecondaryContainer,
            ),
          ),
        ),
      ),
    );
  }
}

void showFeedback(BuildContext context, String message) {
  final messenger = ScaffoldMessenger.of(context);
  messenger.hideCurrentSnackBar();
  messenger.showSnackBar(SnackBar(content: Text(message)));
}

import 'package:flutter/material.dart';

ThemeData buildTheme() {
  final palette = ColorScheme.fromSeed(seedColor: const Color(0xff086b71));
  return ThemeData(
    useMaterial3: true,
    colorScheme: palette,
    scaffoldBackgroundColor: palette.surfaceContainerLowest,
    inputDecorationTheme: const InputDecorationTheme(
      border: OutlineInputBorder(
        borderRadius: BorderRadius.all(Radius.circular(12)),
      ),
    ),
    filledButtonTheme: FilledButtonThemeData(
      style: FilledButton.styleFrom(minimumSize: const Size(64, 48)),
    ),
    outlinedButtonTheme: OutlinedButtonThemeData(
      style: OutlinedButton.styleFrom(minimumSize: const Size(64, 48)),
    ),
  );
}

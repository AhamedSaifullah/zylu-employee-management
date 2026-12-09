import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../core/network/api_client.dart';
import '../core/session/session_coordinator.dart';
import '../core/session/token_store.dart';
import '../core/widgets/form_controls.dart';
import '../features/auth/providers/auth_provider.dart';
import '../features/auth/repositories/auth_repository.dart';
import '../features/employees/providers/employee_provider.dart';
import '../features/employees/repositories/employee_repository.dart';
import 'router.dart';
import 'theme.dart';

class ZyluApp extends StatelessWidget {
  const ZyluApp({super.key, required this.api, required this.tokenStore});
  final ApiClient api;
  final TokenStore tokenStore;

  @override
  Widget build(BuildContext context) => MultiProvider(
    providers: [
      ChangeNotifierProvider(
        create: (_) {
          final session = SessionCoordinator(api);
          return AuthProvider(AuthRepository(api, session), session, tokenStore)
            ..restore();
        },
      ),
      ChangeNotifierProvider(
        create: (context) {
          final auth = context.read<AuthProvider>();
          return EmployeeProvider(EmployeeRepository(auth.session), auth);
        },
      ),
    ],
    child: const _SessionApp(),
  );
}

class _SessionApp extends StatefulWidget {
  const _SessionApp();

  @override
  State<_SessionApp> createState() => _SessionAppState();
}

class _SessionAppState extends State<_SessionApp> {
  String? _startupRoute;

  @override
  void initState() {
    super.initState();
    _startupRoute = WidgetsBinding.instance.platformDispatcher.defaultRouteName;
  }

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final router = AppRouter(auth);
    final awaitingRestore = auth.restoring || auth.restoreError != null;
    final startupRoute = awaitingRestore ? null : _startupRoute;
    if (!awaitingRestore) _startupRoute = null;
    return MaterialApp(
      key: ValueKey((
        auth.session.generation,
        auth.user != null,
        awaitingRestore,
      )),
      title: 'Zylu Employee Management',
      theme: buildTheme(),
      debugShowCheckedModeBanner: false,
      initialRoute: startupRoute ?? '/',
      onGenerateInitialRoutes: awaitingRestore ? null : router.initialRoutes,
      onGenerateRoute: awaitingRestore ? null : router.route,
      home: awaitingRestore
          ? Scaffold(
              body: auth.restoring
                  ? const Center(
                      child: CircularProgressIndicator(
                        semanticsLabel: 'Checking session',
                      ),
                    )
                  : FormPanel(
                      children: [
                        FeedbackText(auth.restoreError!),
                        FilledButton(
                          onPressed: auth.restore,
                          child: const Text('Retry session check'),
                        ),
                        TextButton(
                          onPressed: auth.logout,
                          child: const Text('Clear saved session'),
                        ),
                      ],
                    ),
            )
          : null,
    );
  }
}

import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../../core/network/api_exception.dart';
import '../../../core/session/session_coordinator.dart';
import '../../../core/session/token_store.dart';
import '../models/auth_identity.dart';
import '../repositories/auth_repository.dart';

class AuthProvider extends ChangeNotifier {
  AuthProvider(this.repository, this.session, this.store) {
    session.onUnauthorized = _invalidate;
  }

  final AuthRepository repository;
  final SessionCoordinator session;
  final TokenStore store;

  AuthIdentity? user;
  bool restoring = true;
  bool signingOut = false;
  String? notice;
  String? restoreError;
  Timer? _expiry;
  bool _disposed = false;
  Future<void> _clearing = Future.value();

  Future<void> restore() async {
    restoring = true;
    restoreError = null;
    notifyListeners();
    try {
      final saved = await store.read();
      if (_disposed || saved == null) return;
      session.token = saved;
      final current = session.generation;
      final identity = await repository.me();
      if (_disposed || session.generation != current) return;
      user = identity;
      _scheduleExpiry(saved);
    } on ApiException catch (error) {
      if (error.status != 401) restoreError = error.message;
    } catch (_) {
      restoreError = 'Could not read the saved session.';
    } finally {
      restoring = false;
      if (!_disposed) notifyListeners();
    }
  }

  Future<void> login(String email, String password) async {
    await _clearing;
    final attempt = session.generation;
    final response = await repository.login(email, password);
    if (_disposed || attempt != session.generation) return;
    final saved = StoredToken(response.token, response.expiresAt);
    if (!saved.expiry.isAfter(DateTime.now())) {
      throw const ApiException('The issued session has expired.');
    }
    try {
      await store.write(saved);
    } catch (_) {
      throw const ApiException('Could not save the session securely.');
    }
    if (_disposed || attempt != session.generation) return;
    session.token = saved;
    notice = null;
    user = response.user;
    _scheduleExpiry(saved);
    notifyListeners();
  }

  Future<void> refreshIdentity() async {
    final current = session.generation;
    final identity = await repository.me();
    if (_disposed || current != session.generation) return;
    user = identity;
    notifyListeners();
  }

  Future<void> logout() async {
    if (signingOut) return;
    signingOut = true;
    final revoked = session.token;
    final local = _invalidate(message: null);
    var confirmed = revoked == null;
    if (revoked != null) {
      try {
        await repository.logout(revoked.value);
        confirmed = true;
      } on ApiException catch (error) {
        confirmed = error.status == 401;
      }
    }
    await local;
    if (!confirmed) {
      notice = [
        notice,
        'Server revocation could not be confirmed.',
      ].nonNulls.join(' ');
    }
    signingOut = false;
    restoreError = null;
    if (!_disposed) notifyListeners();
  }

  Future<void> _invalidate({
    String? message = 'Your session ended. Sign in again.',
  }) {
    _expiry?.cancel();
    session.clear();
    user = null;
    notice = message;
    _clearing = _clearing.then((_) async {
      try {
        await store.clear();
      } catch (_) {
        notice = [
          notice,
          'Could not remove the saved session from this device.',
        ].nonNulls.join(' ');
        if (!_disposed) notifyListeners();
      }
    });
    if (!_disposed) notifyListeners();
    return _clearing;
  }

  void _scheduleExpiry(StoredToken saved) {
    _expiry?.cancel();
    _expiry = Timer(
      saved.expiry.difference(DateTime.now()),
      () => unawaited(_invalidate()),
    );
  }

  @override
  void dispose() {
    _disposed = true;
    _expiry?.cancel();
    session.onUnauthorized = null;
    session.clear();
    super.dispose();
  }
}

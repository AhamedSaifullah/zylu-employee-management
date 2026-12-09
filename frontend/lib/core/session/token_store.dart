import 'dart:convert';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';

class StoredToken {
  const StoredToken(this.value, this.expiry);
  final String value;
  final DateTime expiry;
}

abstract interface class TokenStore {
  Future<StoredToken?> read();
  Future<void> write(StoredToken token);
  Future<void> clear();
}

// The authenticated Web session lives in the session coordinator.
class MemoryOnlyTokenStore implements TokenStore {
  @override
  Future<StoredToken?> read() async => null;
  @override
  Future<void> write(StoredToken token) async {}
  @override
  Future<void> clear() async {}
}

class AndroidTokenStore implements TokenStore {
  static const _key = 'zylu_session';
  static const _storage = FlutterSecureStorage(
    aOptions: AndroidOptions(encryptedSharedPreferences: true),
  );

  @override
  Future<StoredToken?> read() async {
    final value = await _storage.read(key: _key);
    if (value == null) return null;
    final data = jsonDecode(value) as Map<String, dynamic>;
    return StoredToken(
      data['token'] as String,
      DateTime.parse(data['expiry'] as String),
    );
  }

  @override
  Future<void> write(StoredToken token) => _storage.write(
    key: _key,
    value: jsonEncode({
      'token': token.value,
      'expiry': token.expiry.toIso8601String(),
    }),
  );

  @override
  Future<void> clear() => _storage.delete(key: _key);
}

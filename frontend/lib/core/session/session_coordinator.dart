import 'package:dio/dio.dart';

import '../network/api_client.dart';
import '../network/api_exception.dart';
import 'token_store.dart';

class SessionCoordinator {
  SessionCoordinator(this.api);
  final ApiClient api;

  int generation = 0;
  StoredToken? token;
  CancelToken _cancellation = CancelToken();
  Future<void> Function()? onUnauthorized;

  void clear() {
    generation++;
    token = null;
    _cancellation.cancel();
    _cancellation = CancelToken();
  }

  Future<T> request<T>(
    String method,
    String path,
    T Function(dynamic) decode, {
    Json? body,
  }) async {
    final current = generation;
    final bearer = token;
    try {
      if (bearer == null || !bearer.expiry.isAfter(DateTime.now())) {
        throw const ApiException('Your session has expired.', status: 401);
      }
      final result = await api.request(
        method,
        path,
        decode,
        body: body,
        bearer: bearer.value,
        cancellation: _cancellation,
      );
      if (generation != current) {
        throw const ApiException('The session has ended.', status: 401);
      }
      return result;
    } on ApiException catch (error) {
      if (error.status == 401 && generation == current) {
        await onUnauthorized?.call();
      }
      rethrow;
    }
  }
}

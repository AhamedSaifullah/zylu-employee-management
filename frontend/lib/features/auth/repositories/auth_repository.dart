import '../../../core/network/api_client.dart';
import '../../../core/session/session_coordinator.dart';
import '../models/auth_identity.dart';

class AuthRepository {
  AuthRepository(this.api, this.session);
  final ApiClient api;
  final SessionCoordinator session;

  Future<AuthIdentity> register(Json body) => api.request(
    'POST',
    '/auth/register',
    (data) => AuthIdentity.fromJson(data as Json),
    body: body,
  );

  Future<LoginResponse> login(String email, String password) => api.request(
    'POST',
    '/auth/login',
    (data) => LoginResponse.fromJson(data as Json),
    body: {'email': email, 'password': password},
  );

  Future<AuthIdentity> me() => session.request(
    'GET',
    '/auth/me',
    (data) => AuthIdentity.fromJson(data as Json),
  );

  Future<void> logout(String bearer) =>
      api.request<void>('POST', '/auth/logout', (_) {}, bearer: bearer);
}

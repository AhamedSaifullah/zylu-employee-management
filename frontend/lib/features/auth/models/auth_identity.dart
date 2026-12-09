import '../../../core/network/api_client.dart';

enum Role { employee, superAdmin }

class AuthIdentity {
  const AuthIdentity(
    this.id,
    this.name,
    this.email,
    this.role,
    this.employeeId,
  );
  factory AuthIdentity.fromJson(Json json) => AuthIdentity(
    json['id'] as int,
    json['name'] as String,
    json['email'] as String,
    switch (json['role']) {
      'employee' => Role.employee,
      'super_admin' => Role.superAdmin,
      _ => throw const FormatException('Unknown role'),
    },
    json['employee_id'] as int?,
  );

  final int id;
  final String name;
  final String email;
  final Role role;
  final int? employeeId;

  bool get isAdmin => role == Role.superAdmin;
  bool canEdit(int profileId) => isAdmin || employeeId == profileId;
}

class LoginResponse {
  LoginResponse.fromJson(Json json)
    : token = json['access_token'] as String,
      expiresAt = DateTime.parse(json['expires_at'] as String),
      user = AuthIdentity.fromJson(json['user'] as Json) {
    if (json['token_type'] != 'Bearer' || token.isEmpty) {
      throw const FormatException('Invalid bearer');
    }
  }

  final String token;
  final DateTime expiresAt;
  final AuthIdentity user;
}

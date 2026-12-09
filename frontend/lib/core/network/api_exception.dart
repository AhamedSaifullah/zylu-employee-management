import 'package:dio/dio.dart';

class ApiException implements Exception {
  const ApiException(this.message, {this.status, this.fields = const {}});

  final String message;
  final int? status;
  final Map<String, String> fields;

  bool get ambiguous => status == null || status! >= 500;

  factory ApiException.fromDio(DioException error) {
    final response = error.response;
    final status = response?.statusCode;
    final body = response?.data;
    final rawFields = body is Map ? body['errors'] : null;
    final retry = int.tryParse(response?.headers.value('retry-after') ?? '');
    return ApiException(
      switch (status) {
        null => 'Could not reach the API. Check your connection.',
        401 => 'Invalid credentials or account unavailable.',
        403 => 'You do not have permission for this action.',
        404 => 'This employee is no longer available.',
        422 => 'Check the highlighted fields and try again.',
        429 =>
          retry == null
              ? 'Too many attempts. Please wait before trying again.'
              : 'Too many attempts. Try again in $retry seconds.',
        >= 500 => 'The server encountered an unexpected error.',
        _ => 'The request could not be completed.',
      },
      status: status,
      fields: {
        if (rawFields is Map)
          for (final entry in rawFields.entries)
            if (entry.key is String &&
                entry.value is List &&
                (entry.value as List).isNotEmpty &&
                (entry.value as List).first is String)
              entry.key as String: (entry.value as List).first as String,
      },
    );
  }
}

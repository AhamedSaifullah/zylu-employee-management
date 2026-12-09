import 'package:dio/dio.dart';

import 'api_exception.dart';

typedef Json = Map<String, dynamic>;

class ApiClient {
  ApiClient(String baseUrl, {HttpClientAdapter? adapter})
    : _dio = Dio(
        BaseOptions(
          baseUrl: baseUrl,
          connectTimeout: const Duration(seconds: 10),
          receiveTimeout: const Duration(seconds: 10),
          sendTimeout: const Duration(seconds: 10),
          followRedirects: false,
          headers: {'Accept': 'application/json'},
        ),
      ) {
    if (adapter != null) _dio.httpClientAdapter = adapter;
  }

  final Dio _dio;

  Future<T> request<T>(
    String method,
    String path,
    T Function(dynamic) decode, {
    Json? body,
    String? bearer,
    CancelToken? cancellation,
  }) async {
    try {
      final response = await _dio.request<dynamic>(
        path,
        data: body,
        cancelToken: cancellation,
        options: Options(
          method: method,
          contentType: body == null ? null : Headers.jsonContentType,
          headers: {if (bearer != null) 'Authorization': 'Bearer $bearer'},
        ),
      );
      return decode(
        response.statusCode == 204 ? null : (response.data as Json)['data'],
      );
    } on DioException catch (error) {
      throw ApiException.fromDio(error);
    } on FormatException {
      throw const ApiException('The API returned an invalid response.');
    } on TypeError {
      throw const ApiException('The API returned an invalid response.');
    }
  }
}

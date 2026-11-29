import 'dart:convert';
import 'package:http/http.dart';

class ApiException implements Exception {
  final int code;
  final String? message;
  final Map? errors;

  /// A stable code from the server for errors the app acts on, such as `display_paused`.
  /// Null for every other error.
  final String? errorCode;

  /// The display's name, sent along with a paused or waiting-for-Pro answer.
  final String? displayName;

  ApiException({required this.code, this.message, this.errors, this.errorCode, this.displayName});

  static ApiException fromResponse(Response response) {
    final body = _decode(response.body);

    return ApiException(
        code: response.statusCode,
        message: body?['message'],
        errors: _mapErrors(body?['errors']),
        errorCode: body?['error_code'] is String ? body!['error_code'] : null,
        displayName: body?['display'] is Map && body!['display']['name'] is String ? body['display']['name'] : null,
    );
  }

  static Map? _decode(String body) {
    try {
      final decoded = jsonDecode(body);
      return decoded is Map ? decoded : null;
    } catch (_) {
      return null;
    }
  }

  static Map? _mapErrors(Map? errors) {
    return errors?.map((key, value) {
      return MapEntry(key, value?.isNotEmpty ? value.first : '');
    });
  }

  @override
  String toString() => 'ApiException: $code - $message';
}

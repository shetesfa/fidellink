// ignore_for_file: avoid_web_libraries_in_flutter, deprecated_member_use
import 'dart:html' as html;

void scrubAuthParamsFromUrl() {
  final uri = Uri.base;
  if (!uri.queryParameters.containsKey('token') &&
      !uri.queryParameters.containsKey('user') &&
      !uri.queryParameters.containsKey('code')) {
    return;
  }
  final cleaned = Map<String, String>.from(uri.queryParameters)
    ..remove('token')
    ..remove('user')
    ..remove('code');
  final newUri = uri.replace(
    queryParameters: cleaned.isEmpty ? null : cleaned,
  );
  html.window.history.replaceState(null, '', newUri.toString());
}

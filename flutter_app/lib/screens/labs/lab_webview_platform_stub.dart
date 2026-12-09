import 'package:flutter/material.dart';
import 'package:webview_flutter/webview_flutter.dart';

class LabPlatformController {
  final WebViewController _controller;

  LabPlatformController._(this._controller);

  static LabPlatformController create({
    required String assetPath,
    required VoidCallback onStarted,
    required VoidCallback onFinished,
    required VoidCallback onError,
  }) {
    final controller = WebViewController()
      ..setJavaScriptMode(JavaScriptMode.unrestricted)
      ..setBackgroundColor(const Color(0xFF0A0A1A))
      ..setNavigationDelegate(NavigationDelegate(
        onPageStarted: (_) => onStarted(),
        onPageFinished: (_) => onFinished(),
        onWebResourceError: (err) {
          if (err.isForMainFrame == true) {
            onError();
          }
        },
      ))
      ..loadFlutterAsset(assetPath);
    return LabPlatformController._(controller);
  }

  void loadAsset(String assetPath) {
    _controller.loadFlutterAsset(assetPath);
  }

  Widget buildView() => WebViewWidget(controller: _controller);
}

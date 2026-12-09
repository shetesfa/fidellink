// ignore_for_file: avoid_web_libraries_in_flutter, deprecated_member_use
import 'dart:html' as html;
import 'dart:ui_web' as ui_web;
import 'package:flutter/material.dart';

class LabPlatformController {
  static int _viewCounter = 0;
  late final String _viewType;
  late final html.IFrameElement _iframe;
  final VoidCallback _onStarted;
  final VoidCallback _onFinished;
  final VoidCallback _onError;

  LabPlatformController._(
    this._viewType,
    this._iframe,
    this._onStarted,
    this._onFinished,
    this._onError,
  );

  static LabPlatformController create({
    required String assetPath,
    required VoidCallback onStarted,
    required VoidCallback onFinished,
    required VoidCallback onError,
  }) {
    final viewType = 'fidellink-lab-iframe-${_viewCounter++}';
    final iframe = html.IFrameElement()
      ..style.border = 'none'
      ..style.width = '100%'
      ..style.height = '100%'
      ..style.backgroundColor = '#0A0A1A'
      ..allow = 'fullscreen'
      ..src = 'assets/$assetPath';

    final instance = LabPlatformController._(
      viewType,
      iframe,
      onStarted,
      onFinished,
      onError,
    );

    iframe.onLoad.listen((_) => instance._onFinished());
    iframe.onError.listen((_) => instance._onError());

    ui_web.platformViewRegistry.registerViewFactory(
      viewType,
      (int viewId) => iframe,
    );

    return instance;
  }

  void loadAsset(String assetPath) {
    _onStarted();
    _iframe.src = 'assets/$assetPath';
  }

  Widget buildView() => HtmlElementView(viewType: _viewType);
}

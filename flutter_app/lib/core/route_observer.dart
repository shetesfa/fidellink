import 'package:flutter/material.dart';

/// Shared route observer so screens can refresh when the user returns
/// to them from a pushed page (e.g. the dashboard after grading an
/// assignment). Registered on the MaterialApp in main.dart.
final RouteObserver<PageRoute<dynamic>> routeObserver =
    RouteObserver<PageRoute<dynamic>>();

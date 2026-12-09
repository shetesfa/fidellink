import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../core/api_client.dart';

class SettingsProvider extends ChangeNotifier {
  final ApiClient _api = ApiClient();

  bool darkMode = false;
  String language = 'en'; // en | am | om | ti | so | ar | fr
  bool useEthiopianCalendar = false;

  SettingsProvider() {
    _loadLocalPrefs();
  }

  Future<void> _loadLocalPrefs() async {
    try {
      final prefs = await SharedPreferences.getInstance();
      darkMode = prefs.getBool('dark_mode') ?? false;
      language = prefs.getString('app_language') ?? 'en';
      useEthiopianCalendar = prefs.getBool('use_ethiopian_calendar') ?? false;
      notifyListeners();
    } catch (_) {}
  }

  Future<void> loadFromUserSettings(Map<String, dynamic>? settings) async {
    if (settings == null) return;
    if (settings['dark_mode'] is bool) {
      darkMode = settings['dark_mode'] as bool;
    }
    if (settings['language'] is String && (settings['language'] as String).isNotEmpty) {
      language = settings['language'] as String;
    }
    notifyListeners();
    try {
      final prefs = await SharedPreferences.getInstance();
      await prefs.setBool('dark_mode', darkMode);
      await prefs.setString('app_language', language);
    } catch (_) {}
  }

  Future<void> toggleEthiopianCalendar(bool value) async {
    useEthiopianCalendar = value;
    notifyListeners();
    try {
      final prefs = await SharedPreferences.getInstance();
      await prefs.setBool('use_ethiopian_calendar', value);
    } catch (_) {}
  }

  Future<void> toggleDarkMode(bool value) async {
    darkMode = value;
    notifyListeners();
    try {
      final prefs = await SharedPreferences.getInstance();
      await prefs.setBool('dark_mode', value);
    } catch (_) {}
    await _api.safeCall(() => _api.dio.put('/settings', data: {'dark_mode': value}));
  }

  Future<void> changeLanguage(String value) async {
    language = value;
    notifyListeners();
    try {
      final prefs = await SharedPreferences.getInstance();
      await prefs.setString('app_language', value);
    } catch (_) {}
    await _api.safeCall(() => _api.dio.put('/settings', data: {'language': value}));
  }
}

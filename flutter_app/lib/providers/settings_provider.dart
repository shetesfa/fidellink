import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../core/api_client.dart';

class SettingsProvider extends ChangeNotifier {
  final ApiClient _api = ApiClient();

  bool darkMode = false;
  String language = 'en'; // en | am
  bool useEthiopianCalendar = false;

  SettingsProvider() {
    _loadLocalPrefs();
  }

  Future<void> _loadLocalPrefs() async {
    try {
      final prefs = await SharedPreferences.getInstance();
      useEthiopianCalendar = prefs.getBool('use_ethiopian_calendar') ?? false;
      notifyListeners();
    } catch (_) {}
  }

  void loadFromUserSettings(Map<String, dynamic>? settings) {
    if (settings == null) return;
    darkMode = settings['dark_mode'] ?? false;
    language = settings['language'] ?? 'en';
    notifyListeners();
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
    await _api.safeCall(() => _api.dio.put('/settings', data: {'dark_mode': value}));
  }

  Future<void> changeLanguage(String value) async {
    language = value;
    notifyListeners();
    await _api.safeCall(() => _api.dio.put('/settings', data: {'language': value}));
  }
}

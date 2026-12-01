import 'dart:async';
import 'dart:convert';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:shared_preferences/shared_preferences.dart';

class StudyAlarm {
  final String id;
  final String title;
  final String category; // Study, Assignment, Quiz, Class
  final DateTime dateTime;
  final bool repeatDaily;
  final bool isEnabled;

  const StudyAlarm({
    required this.id,
    required this.title,
    required this.category,
    required this.dateTime,
    this.repeatDaily = false,
    this.isEnabled = true,
  });

  StudyAlarm copyWith({
    String? title,
    String? category,
    DateTime? dateTime,
    bool? repeatDaily,
    bool? isEnabled,
  }) {
    return StudyAlarm(
      id: id,
      title: title ?? this.title,
      category: category ?? this.category,
      dateTime: dateTime ?? this.dateTime,
      repeatDaily: repeatDaily ?? this.repeatDaily,
      isEnabled: isEnabled ?? this.isEnabled,
    );
  }

  Map<String, dynamic> toJson() => {
        'id': id,
        'title': title,
        'category': category,
        'dateTime': dateTime.toIso8601String(),
        'repeatDaily': repeatDaily,
        'isEnabled': isEnabled,
      };

  factory StudyAlarm.fromJson(Map<String, dynamic> json) => StudyAlarm(
        id: json['id'] as String,
        title: json['title'] as String,
        category: (json['category'] as String?) ?? 'Study',
        dateTime: DateTime.parse(json['dateTime'] as String),
        repeatDaily: (json['repeatDaily'] as bool?) ?? false,
        isEnabled: (json['isEnabled'] as bool?) ?? true,
      );
}

class AlarmProvider extends ChangeNotifier {
  static const _storageKey = 'fidellink_alarms';
  final List<StudyAlarm> _alarms = [];
  final Set<String> _triggeredKeys = {};
  StudyAlarm? _activeAlarm;
  Timer? _timer;

  List<StudyAlarm> get alarms => List.unmodifiable(_alarms);
  StudyAlarm? get activeAlarm => _activeAlarm;

  AlarmProvider() {
    _loadAlarms();
    _timer = Timer.periodic(const Duration(seconds: 15), (_) => _checkAlarms());
  }

  Future<void> _loadAlarms() async {
    try {
      final prefs = await SharedPreferences.getInstance();
      final raw = prefs.getString(_storageKey);
      if (raw != null && raw.isNotEmpty) {
        final decoded = jsonDecode(raw) as List<dynamic>;
        _alarms
          ..clear()
          ..addAll(decoded.map((e) => StudyAlarm.fromJson(e as Map<String, dynamic>)));
        notifyListeners();
      }
    } catch (_) {}
  }

  Future<void> _saveAlarms() async {
    try {
      final prefs = await SharedPreferences.getInstance();
      await prefs.setString(
        _storageKey,
        jsonEncode(_alarms.map((a) => a.toJson()).toList()),
      );
    } catch (_) {}
  }

  void _checkAlarms() {
    final now = DateTime.now();
    for (final alarm in _alarms) {
      if (!alarm.isEnabled) continue;
      final sameMinute = alarm.dateTime.hour == now.hour && alarm.dateTime.minute == now.minute;
      final sameDay = alarm.repeatDaily ||
          (alarm.dateTime.year == now.year &&
              alarm.dateTime.month == now.month &&
              alarm.dateTime.day == now.day);
      final triggerKey = '${alarm.id}_${now.year}_${now.month}_${now.day}_${now.hour}_${now.minute}';
      if (sameMinute && sameDay && !_triggeredKeys.contains(triggerKey)) {
        _triggeredKeys.add(triggerKey);
        _activeAlarm = alarm;
        SystemSound.play(SystemSoundType.alert);
        notifyListeners();
        break;
      }
    }
  }

  Future<void> addAlarm({
    required String title,
    required String category,
    required DateTime dateTime,
    bool repeatDaily = false,
  }) async {
    final alarm = StudyAlarm(
      id: DateTime.now().microsecondsSinceEpoch.toString(),
      title: title,
      category: category,
      dateTime: dateTime,
      repeatDaily: repeatDaily,
      isEnabled: true,
    );
    _alarms.insert(0, alarm);
    notifyListeners();
    await _saveAlarms();
  }

  Future<void> toggleAlarm(String id, bool enabled) async {
    final idx = _alarms.indexWhere((a) => a.id == id);
    if (idx == -1) return;
    _alarms[idx] = _alarms[idx].copyWith(isEnabled: enabled);
    notifyListeners();
    await _saveAlarms();
  }

  Future<void> deleteAlarm(String id) async {
    _alarms.removeWhere((a) => a.id == id);
    if (_activeAlarm?.id == id) {
      _activeAlarm = null;
    }
    notifyListeners();
    await _saveAlarms();
  }

  void dismissActiveAlarm() {
    _activeAlarm = null;
    notifyListeners();
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }
}

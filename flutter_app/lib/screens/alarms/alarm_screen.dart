import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import '../../core/ethiopian_calendar.dart';
import '../../providers/alarm_provider.dart';
import '../../providers/settings_provider.dart';
import '../../widgets/app_widgets.dart';
import '../../core/app_theme.dart';

class AlarmScreen extends StatelessWidget {
  const AlarmScreen({super.key});

  Future<void> _showAddAlarmDialog(BuildContext context) async {
    final titleController = TextEditingController();
    String category = 'Study';
    bool repeatDaily = false;
    DateTime selectedDate = DateTime.now();
    TimeOfDay selectedTime = TimeOfDay.now();

    await showDialog<void>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) {
          final useEthiopian = ctx.read<SettingsProvider>().useEthiopianCalendar;
          final combined = DateTime(
            selectedDate.year,
            selectedDate.month,
            selectedDate.day,
            selectedTime.hour,
            selectedTime.minute,
          );
          return AlertDialog(
            title: const Text('New Reminder / ማንቂያ'),
            content: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  TextField(
                    controller: titleController,
                    decoration: const InputDecoration(
                      labelText: 'Title (e.g. Math Homework / የሂሳብ ጥናት)',
                      border: OutlineInputBorder(),
                    ),
                  ),
                  const SizedBox(height: 12),
                  DropdownButtonFormField<String>(
                    initialValue: category,
                    decoration: const InputDecoration(
                      labelText: 'Category',
                      border: OutlineInputBorder(),
                    ),
                    items: const [
                      DropdownMenuItem(value: 'Study', child: Text('Study / ጥናት')),
                      DropdownMenuItem(value: 'Assignment', child: Text('Assignment / የቤት ስራ')),
                      DropdownMenuItem(value: 'Quiz', child: Text('Quiz / ፈተና')),
                      DropdownMenuItem(value: 'Class', child: Text('Class / ክፍል')),
                    ],
                    onChanged: (v) {
                      if (v != null) setDialogState(() => category = v);
                    },
                  ),
                  const SizedBox(height: 12),
                  ListTile(
                    contentPadding: EdgeInsets.zero,
                    leading: const Icon(Icons.calendar_today),
                    title: Text(AppDateFormatter.format(combined, useEthiopian: useEthiopian)),
                    onTap: () async {
                      final picked = await showDatePicker(
                        context: ctx,
                        initialDate: selectedDate,
                        firstDate: DateTime.now().subtract(const Duration(days: 1)),
                        lastDate: DateTime.now().add(const Duration(days: 365)),
                      );
                      if (picked != null) {
                        setDialogState(() => selectedDate = picked);
                      }
                    },
                  ),
                  ListTile(
                    contentPadding: EdgeInsets.zero,
                    leading: const Icon(Icons.access_time),
                    title: Text(selectedTime.format(ctx)),
                    onTap: () async {
                      final picked = await showTimePicker(
                        context: ctx,
                        initialTime: selectedTime,
                      );
                      if (picked != null) {
                        setDialogState(() => selectedTime = picked);
                      }
                    },
                  ),
                  SwitchListTile(
                    contentPadding: EdgeInsets.zero,
                    title: const Text('Repeat Daily / በየቀኑ ይድገም'),
                    value: repeatDaily,
                    onChanged: (v) => setDialogState(() => repeatDaily = v),
                  ),
                ],
              ),
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(ctx),
                child: const Text('Cancel'),
              ),
              FilledButton(
                onPressed: () {
                  final title = titleController.text.trim();
                  if (title.isEmpty) return;
                  context.read<AlarmProvider>().addAlarm(
                        title: title,
                        category: category,
                        dateTime: combined,
                        repeatDaily: repeatDaily,
                      );
                  Navigator.pop(ctx);
                },
                child: const Text('Save Alarm'),
              ),
            ],
          );
        },
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final alarmProvider = context.watch<AlarmProvider>();
    final useEthiopian = context.watch<SettingsProvider>().useEthiopianCalendar;
    final alarms = alarmProvider.alarms;

    return Scaffold(
      appBar: gradientAppBar(
        title: const Text('Alarms & Reminders / ማንቂያ'),
      ),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => _showAddAlarmDialog(context),
        icon: const Icon(Icons.alarm_add),
        label: const Text('Add Alarm'),
      ),
      body: alarms.isEmpty
          ? const EmptyState(
              icon: Icons.alarm_rounded,
              message: 'No alarms yet.\nTap "Add Alarm" to set a study, assignment, or class reminder.',
            )
          : ListView.builder(
              padding: const EdgeInsets.all(16),
              itemCount: alarms.length,
              itemBuilder: (context, index) {
                final alarm = alarms[index];
                return Card(
                  margin: const EdgeInsets.only(bottom: 12),
                  child: ListTile(
                    leading: Container(
                      width: 44,
                      height: 44,
                      decoration: BoxDecoration(
                        gradient: alarm.isEnabled ? AppGradients.sunset : null,
                        color: alarm.isEnabled ? null : Colors.grey.withValues(alpha: 0.2),
                        borderRadius: BorderRadius.circular(14),
                      ),
                      child: Icon(
                        alarm.isEnabled ? Icons.alarm_on_rounded : Icons.alarm_off_rounded,
                        color: alarm.isEnabled ? Colors.white : Colors.grey,
                      ),
                    ),
                    title: Text(
                      alarm.title,
                      style: const TextStyle(fontWeight: FontWeight.bold),
                    ),
                    subtitle: Text(
                      '${alarm.category} • ${AppDateFormatter.format(alarm.dateTime, useEthiopian: useEthiopian, includeTime: true)}'
                      '${alarm.repeatDaily ? ' (Daily)' : ''}',
                    ),
                    trailing: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Switch(
                          value: alarm.isEnabled,
                          onChanged: (v) => alarmProvider.toggleAlarm(alarm.id, v),
                        ),
                        IconButton(
                          icon: const Icon(Icons.delete_outline, color: Colors.red),
                          onPressed: () => alarmProvider.deleteAlarm(alarm.id),
                        ),
                      ],
                    ),
                  ),
                );
              },
            ),
    );
  }
}

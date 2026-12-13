import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import '../../l10n/app_localizations.dart';
import '../../models/school_class.dart';
import '../../providers/auth_provider.dart';
import '../analytics/teacher_analytics_screen.dart';
import '../lessons/lessons_tab.dart';
import '../assignments/assignments_tab.dart';
import '../quizzes/quizzes_tab.dart';
import 'class_qr_dialog.dart';
import 'announcements_tab.dart';
import 'progress_tab.dart';
import 'students_tab.dart';
import '../../widgets/app_widgets.dart';

class ClassDetailScreen extends StatelessWidget {
  final SchoolClass schoolClass;
  const ClassDetailScreen({super.key, required this.schoolClass});

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context)!;
    final user = context.watch<AuthProvider>().currentUser;
    final role = user?.roleName ?? 'student';
    final isManager = role == 'teacher' ||
        role == 'school_admin' ||
        role == 'super_admin' ||
        role == 'admin' ||
        user?.id == schoolClass.teacherId;

    return DefaultTabController(
      length: 6,
      child: Scaffold(
        appBar: gradientAppBar(
          title: Text(schoolClass.name),
          bottom: gradientTabBar(isScrollable: true, tabs: [
            Tab(text: l10n.lessons),
            Tab(text: l10n.assignments),
            Tab(text: l10n.quizzes),
            const Tab(text: 'Announcements'),
            const Tab(text: 'Students'),
            Tab(text: l10n.progress),
          ]),
          actions: [
            if (isManager)
              IconButton(
                icon: const Icon(Icons.analytics_outlined),
                tooltip: l10n.analytics,
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => TeacherAnalyticsScreen(
                      classId: schoolClass.id,
                      className: schoolClass.name,
                    ),
                  ),
                ),
              ),
            IconButton(
              icon: const Icon(Icons.qr_code),
              tooltip: 'Show join QR code',
              onPressed: () => showDialog(
                context: context,
                builder: (_) => ClassQrDialog(className: schoolClass.name, joinCode: schoolClass.joinCode),
              ),
            ),
          ],
        ),
        body: TabBarView(children: [
          LessonsTab(classId: schoolClass.id),
          AssignmentsTab(classId: schoolClass.id),
          QuizzesTab(classId: schoolClass.id),
          AnnouncementsTab(classId: schoolClass.id),
          StudentsTab(classId: schoolClass.id),
          ProgressTab(classId: schoolClass.id, className: schoolClass.name),
        ]),
      ),
    );
  }
}

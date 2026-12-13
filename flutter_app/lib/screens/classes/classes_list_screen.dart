import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import '../../providers/auth_provider.dart';
import '../../providers/class_provider.dart';
import '../../models/school_class.dart';
import 'class_detail_screen.dart';
import 'join_class_dialog.dart';
import 'create_class_dialog.dart';
import 'scan_class_qr_screen.dart';
import '../../core/app_theme.dart';
import '../../widgets/app_widgets.dart';

class ClassesListScreen extends StatefulWidget {
  const ClassesListScreen({super.key});

  @override
  State<ClassesListScreen> createState() => _ClassesListScreenState();
}

class _ClassesListScreenState extends State<ClassesListScreen> {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      final userId = context.read<AuthProvider>().currentUser?.id;
      context.read<ClassProvider>().loadClasses(userId);
    });
  }

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final isTeacher = ['teacher', 'school_admin', 'super_admin'].contains(auth.currentUser?.roleName);
    final classProvider = context.watch<ClassProvider>();

    final teaching = classProvider.teaching;
    final enrolled = classProvider.enrolled;

    return Scaffold(
      extendBodyBehindAppBar: true,
      appBar: AppBar(title: const Text('My Classes')),
      body: GradientBackground(
        child: SafeArea(
          child: RefreshIndicator(
            onRefresh: () => context.read<ClassProvider>().loadClasses(auth.currentUser?.id),
            child: classProvider.isLoading
                ? const Center(child: CircularProgressIndicator())
                : ListView(
                    physics: const AlwaysScrollableScrollPhysics(),
                    padding: const EdgeInsets.fromLTRB(16, 8, 16, 100),
                    children: [
                      if (isTeacher) ...[
                        _SectionHeader(title: 'Teaching', count: teaching.length, icon: Icons.co_present_rounded),
                        const SizedBox(height: 10),
                        if (teaching.isEmpty)
                          const _EmptyState(
                            icon: Icons.add_circle_outline_rounded,
                            text: 'You have no classes yet.\nTap "Create class" to start.',
                          ),
                        for (var i = 0; i < teaching.length; i++)
                          FadeSlideIn(index: i, child: _ClassCard(schoolClass: teaching[i])),
                        const SizedBox(height: 20),
                      ],
                      _SectionHeader(title: 'Enrolled', count: enrolled.length, icon: Icons.school_rounded),
                      const SizedBox(height: 10),
                      if (enrolled.isEmpty)
                        const _EmptyState(
                          icon: Icons.qr_code_2_rounded,
                          text: 'No classes yet.\nJoin one with a code!',
                        ),
                      for (var i = 0; i < enrolled.length; i++)
                        FadeSlideIn(index: i, child: _ClassCard(schoolClass: enrolled[i])),
                    ],
                  ),
          ),
        ),
      ),
      floatingActionButton: isTeacher
          ? FloatingActionButton.extended(
              icon: const Icon(Icons.add),
              label: const Text('Create class'),
              onPressed: () => showDialog(context: context, builder: (_) => const CreateClassDialog()),
            )
          : FloatingActionButton.extended(
              icon: const Icon(Icons.qr_code_scanner),
              label: const Text('Join class'),
              onPressed: () => showModalBottomSheet(
                context: context,
                builder: (_) => SafeArea(
                  child: Wrap(children: [
                    ListTile(
                      leading: const Icon(Icons.qr_code_scanner),
                      title: const Text('Scan QR code'),
                      onTap: () {
                        Navigator.pop(context);
                        Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ScanClassQrScreen()));
                      },
                    ),
                    ListTile(
                      leading: const Icon(Icons.keyboard),
                      title: const Text('Enter code manually'),
                      onTap: () {
                        Navigator.pop(context);
                        showDialog(context: context, builder: (_) => const JoinClassDialog());
                      },
                    ),
                  ]),
                ),
              ),
            ),
    );
  }
}

class _SectionHeader extends StatelessWidget {
  final String title;
  final int count;
  final IconData icon;
  const _SectionHeader({required this.title, required this.count, required this.icon});

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Row(
      children: [
        Container(
          padding: const EdgeInsets.all(8),
          decoration: BoxDecoration(
            gradient: AppGradients.brand,
            borderRadius: BorderRadius.circular(12),
          ),
          child: Icon(icon, color: Colors.white, size: 18),
        ),
        const SizedBox(width: 10),
        Text(title, style: theme.textTheme.titleLarge?.copyWith(fontSize: 19)),
        const SizedBox(width: 8),
        Container(
          padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 3),
          decoration: BoxDecoration(
            color: theme.colorScheme.primary.withValues(alpha: 0.14),
            borderRadius: BorderRadius.circular(20),
          ),
          child: Text(
            '$count',
            style: TextStyle(
              color: theme.colorScheme.primary,
              fontWeight: FontWeight.w800,
              fontSize: 12,
            ),
          ),
        ),
      ],
    );
  }
}

class _EmptyState extends StatelessWidget {
  final IconData icon;
  final String text;
  const _EmptyState({required this.icon, required this.text});

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 22),
      child: Center(
        child: Column(
          children: [
            Icon(icon, size: 52, color: theme.colorScheme.primary.withValues(alpha: 0.5)),
            const SizedBox(height: 10),
            Text(text, textAlign: TextAlign.center, style: theme.textTheme.bodySmall?.copyWith(fontSize: 14)),
          ],
        ),
      ),
    );
  }
}

class _ClassCard extends StatelessWidget {
  final SchoolClass schoolClass;
  const _ClassCard({required this.schoolClass});

  Color _parseColor(String hex) {
    try {
      final cleaned = hex.replaceAll('#', '');
      return Color(int.parse('FF$cleaned', radix: 16));
    } catch (_) {
      return AppColors.violet;
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final color = _parseColor(schoolClass.color);
    final subtitle = schoolClass.subject ?? schoolClass.teacherName ?? '';

    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: SoftCard(
        padding: const EdgeInsets.all(14),
        onTap: () => Navigator.of(context).push(
          MaterialPageRoute(builder: (_) => ClassDetailScreen(schoolClass: schoolClass)),
        ),
        child: Row(
          children: [
            Container(
              width: 54,
              height: 54,
              decoration: BoxDecoration(
                gradient: LinearGradient(
                  begin: Alignment.topLeft,
                  end: Alignment.bottomRight,
                  colors: [color, color.withValues(alpha: 0.65)],
                ),
                borderRadius: BorderRadius.circular(16),
                boxShadow: [
                  BoxShadow(
                    color: color.withValues(alpha: 0.35),
                    blurRadius: 14,
                    offset: const Offset(0, 6),
                  ),
                ],
              ),
              child: const Icon(Icons.class_rounded, color: Colors.white, size: 26),
            ),
            const SizedBox(width: 14),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    schoolClass.name,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: theme.textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800, fontSize: 16),
                  ),
                  if (subtitle.isNotEmpty) ...[
                    const SizedBox(height: 3),
                    Text(
                      subtitle,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: theme.textTheme.bodySmall,
                    ),
                  ],
                  const SizedBox(height: 8),
                  Container(
                    padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                    decoration: BoxDecoration(
                      color: color.withValues(alpha: 0.14),
                      borderRadius: BorderRadius.circular(20),
                    ),
                    child: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Icon(Icons.people_alt_rounded, size: 14, color: color),
                        const SizedBox(width: 5),
                        Text(
                          '${schoolClass.studentsCount} students',
                          style: TextStyle(color: color, fontSize: 12, fontWeight: FontWeight.w700),
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
            Icon(Icons.chevron_right_rounded, color: theme.textTheme.bodySmall?.color),
          ],
        ),
      ),
    );
  }
}

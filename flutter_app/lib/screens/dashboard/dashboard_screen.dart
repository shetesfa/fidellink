import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import '../../core/api_client.dart';
import '../../core/route_observer.dart';
import '../../providers/auth_provider.dart';
import '../../l10n/app_localizations.dart';
import '../../providers/settings_provider.dart';
import '../ai/ai_screen.dart';
import '../classes/classes_list_screen.dart';
import '../classes/create_class_dialog.dart';
import '../labs/labs_list_screen.dart';
import '../assignments/assignments_tab.dart';
import '../notifications/notifications_screen.dart';
import '../search/search_screen.dart';
import '../meetings/meetings_screen.dart';
import '../study_rooms/study_rooms_screen.dart';
import '../books/book_reader_screen.dart';
import '../exams/past_exams_screen.dart';
import '../../core/app_theme.dart';
import '../../widgets/app_widgets.dart';


// Brand colors matching the web app
class EduColors {
  static const brand600 = Color(0xFF7C3AED);
  static const brand100 = Color(0xFFEDE9FE);
  static const bg = Color(0xFFF8FAFC);
  static const card = Colors.white;
  static const textPrimary = Color(0xFF111827);
  static const textSecondary = Color(0xFF6B7280);
  static const textMuted = Color(0xFF9CA3AF);
  static const border = Color(0xFFF3F4F6);

  static const colorViolet = Color(0xFF7C3AED);
  static const colorBlue = Color(0xFF2563EB);
  static const colorGreen = Color(0xFF059669);
  static const colorAmber = Color(0xFFD97706);
  static const colorRed = Color(0xFFDC2626);
  static const colorCyan = Color(0xFF0891B2);

  static LinearGradient get brandGradient => const LinearGradient(
    begin: Alignment.topLeft,
    end: Alignment.bottomRight,
    colors: [Color(0xFF4F46E5), Color(0xFF7C3AED), Color(0xFFC026D3)],
  );
}

class DashboardScreen extends StatefulWidget {
  const DashboardScreen({super.key});

  @override
  State<DashboardScreen> createState() => _DashboardScreenState();
}

class _DashboardScreenState extends State<DashboardScreen> with RouteAware {
  final _api = ApiClient();
  Map<String, dynamic>? _data;
  bool _isLoading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final route = ModalRoute.of(context);
    if (route is PageRoute) routeObserver.subscribe(this, route);
  }

  @override
  void dispose() {
    routeObserver.unsubscribe(this);
    super.dispose();
  }

  /// A pushed page (e.g. an assignment detail) was closed and we are back
  /// on Home — reload quietly so counts like Pending Grades are current
  /// instead of showing the pre-grading numbers.
  @override
  void didPopNext() {
    _load(silent: true);
  }

  Future<void> _load({bool silent = false}) async {
    // Silent reloads (returning from a pushed page) keep the current
    // content on screen instead of flashing the loading skeleton.
    if (!silent || _data == null) {
      setState(() { _isLoading = true; _error = null; });
    }
    final result = await _api.safeCall(() => _api.dio.get('/dashboard'));
    if (mounted) {
      setState(() {
        _isLoading = false;
        if (result.success && result.data != null) {
          _data = result.data!['data'] ?? result.data;
        } else {
          _error = result.message;
        }
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final user = context.watch<AuthProvider>().currentUser;
    final role = user?.roleName ?? 'student';

    final width = MediaQuery.sizeOf(context).width;
    final isDesktop = width >= 900;
    final horizontalPadding = isDesktop ? 32.0 : 16.0;

    return Scaffold(
      // Respect the selected light/dark theme instead of forcing a pale
      // background when dark mode is enabled.
      backgroundColor: Theme.of(context).scaffoldBackgroundColor,
      body: _isLoading
          ? const _DashboardSkeleton()
          : RefreshIndicator(
              color: EduColors.brand600,
              onRefresh: _load,
              child: CustomScrollView(
                slivers: [
                  _buildSliverAppBar(user),
                  SliverPadding(
                    padding: EdgeInsets.fromLTRB(horizontalPadding, isDesktop ? 28 : 16, horizontalPadding, 24),
                    sliver: SliverList(
                      delegate: SliverChildListDelegate([
                        if (_error != null) _buildError(),
                        if (role == 'student') ..._buildStudentDashboard(isDesktop),
                        if (role == 'teacher') ..._buildTeacherDashboard(),
                        if (role == 'admin' || role == 'school_admin' || role == 'super_admin') ..._buildAdminDashboard(),
                        const SizedBox(height: 24),
                      ]),
                    ),
                  ),
                ],
              ),
            ),
    );
  }

  Widget _buildSliverAppBar(user) {
    final hour = DateTime.now().hour;
    final l10n = AppLocalizations.of(context)!;
    final greeting = hour < 12 ? l10n.goodMorning : hour < 17 ? l10n.goodAfternoon : l10n.goodEvening;
    final emoji = hour < 12 ? '☀️' : hour < 17 ? '👋' : '🌙';

    return SliverAppBar(
      expandedHeight: 192,
      pinned: true,
      backgroundColor: EduColors.brand600,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(bottom: Radius.circular(28)),
      ),
      clipBehavior: Clip.antiAlias,
      flexibleSpace: FlexibleSpaceBar(
        background: Container(
          decoration: BoxDecoration(gradient: EduColors.brandGradient),
          child: Stack(
            children: [
              Positioned(
                top: -60,
                right: -40,
                child: Container(
                  width: 200,
                  height: 200,
                  decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    gradient: RadialGradient(colors: [Colors.white.withValues(alpha: 0.22), Colors.white.withValues(alpha: 0)]),
                  ),
                ),
              ),
              Positioned(
                bottom: -70,
                left: -50,
                child: Container(
                  width: 190,
                  height: 190,
                  decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    gradient: RadialGradient(colors: [const Color(0xFF06B6D4).withValues(alpha: 0.35), const Color(0xFF06B6D4).withValues(alpha: 0)]),
                  ),
                ),
              ),
              SafeArea(
            child: Padding(
              padding: const EdgeInsets.fromLTRB(20, 12, 20, 0),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                        decoration: BoxDecoration(
                          color: Colors.white.withValues(alpha: 0.2),
                          borderRadius: BorderRadius.circular(20),
                        ),
                        child: Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            const Text('🎓', style: TextStyle(fontSize: 14)),
                            const SizedBox(width: 4),
                            Text(l10n.appName, style: const TextStyle(color: Colors.white, fontSize: 12, fontWeight: FontWeight.bold)),
                          ],
                        ),
                      ),
                      const Spacer(),
                      // Language quick toggle
                      Consumer<SettingsProvider>(
                        builder: (ctx, sp, _) => GestureDetector(
                          onTap: () {
                            sp.changeLanguage(sp.language == 'en' ? 'am' : 'en');
                          },
                          child: Container(
                            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                            decoration: BoxDecoration(
                              color: Colors.white.withValues(alpha: 0.2),
                              borderRadius: BorderRadius.circular(20),
                            ),
                            child: Row(
                              mainAxisSize: MainAxisSize.min,
                              children: [
                                const Icon(Icons.language, color: Colors.white, size: 14),
                                const SizedBox(width: 4),
                                Text(
                                  sp.language == 'en' ? 'EN' : 'አማ',
                                  style: const TextStyle(color: Colors.white, fontSize: 11, fontWeight: FontWeight.bold),
                                ),
                              ],
                            ),
                          ),
                        ),
                      ),
                      const SizedBox(width: 8),
                      GestureDetector(
                        onTap: () => Navigator.of(context).push(
                          MaterialPageRoute(builder: (_) => const SearchScreen()),
                        ),
                        child: Container(
                          width: 36,
                          height: 36,
                          decoration: BoxDecoration(
                            color: Colors.white.withValues(alpha: 0.2),
                            shape: BoxShape.circle,
                          ),
                          child: const Icon(Icons.search, color: Colors.white, size: 18),
                        ),
                      ),
                      const SizedBox(width: 8),
                      GestureDetector(
                        onTap: () => Navigator.of(context).push(
                          MaterialPageRoute(builder: (_) => const NotificationsScreen()),
                        ),
                        child: Container(
                          width: 36,
                          height: 36,
                          decoration: BoxDecoration(
                            color: Colors.white.withValues(alpha: 0.2),
                            shape: BoxShape.circle,
                          ),
                          child: const Icon(Icons.notifications_outlined, color: Colors.white, size: 18),
                        ),
                      ),
                    ],

                  ),
                  const SizedBox(height: 14),
                  RichText(
                    text: TextSpan(
                      style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 27, color: Colors.white, letterSpacing: -0.3),
                      children: [
                        TextSpan(text: '$greeting, ${user?.firstName ?? ''} $emoji'),
                      ],
                    ),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    _formatDate(),
                    style: TextStyle(color: Colors.white.withValues(alpha: 0.75), fontSize: 12),
                  ),
                ],
              ),
            ),
          ),
              const Positioned(left: 0, right: 0, bottom: 0, child: TricolorBar()),
            ],
          ),
        ),
      ),
    );
  }

  Widget _buildError() {
    return Container(
      padding: const EdgeInsets.all(16),
      margin: const EdgeInsets.only(bottom: 16),
      decoration: BoxDecoration(
        color: const Color(0xFFFFF1F2),
        border: Border.all(color: const Color(0xFFFECACA)),
        borderRadius: BorderRadius.circular(12),
      ),
      child: Row(
        children: [
          const Icon(Icons.error_outline, color: Color(0xFFEF4444), size: 20),
          const SizedBox(width: 10),
          Expanded(child: Text(_error ?? 'Failed to load dashboard', style: const TextStyle(color: Color(0xFFDC2626), fontSize: 13))),
          TextButton(onPressed: _load, child: const Text('Retry')),
        ],
      ),
    );
  }

  List<Widget> _buildStudentDashboard(bool isDesktop) {
    final stats = _data?['stats'] as Map<String, dynamic>? ?? {};
    final upcoming = ((_data?['upcoming_assignments'] ?? []) as List).map((x) => x as Map<String, dynamic>).toList();
    final recentLessons = ((_data?['recent_lessons'] ?? []) as List).map((x) => x as Map<String, dynamic>).toList();
    final notifications = ((_data?['notifications'] ?? []) as List).map((x) => x as Map<String, dynamic>).toList();

    return [
      // Stat Cards
      _buildStatCards([
        _StatCard(label: 'Classes Joined', value: '${stats['classes'] ?? 0}', icon: Icons.school_outlined, color: EduColors.colorViolet, bg: EduColors.brand100),
        _StatCard(label: 'Lessons Viewed', value: '${stats['lessons'] ?? 0}', icon: Icons.play_circle_outline, color: EduColors.colorBlue, bg: const Color(0xFFDBEAFE)),
        _StatCard(label: 'Assignments Done', value: '${stats['assignments'] ?? 0}', icon: Icons.check_circle_outline, color: EduColors.colorGreen, bg: const Color(0xFFD1FAE5)),
        _StatCard(label: 'Quiz Average', value: '${stats['avg_quiz'] ?? 0}%', icon: Icons.emoji_events_outlined, color: EduColors.colorAmber, bg: const Color(0xFFFEF3C7)),
      ]),
      const SizedBox(height: 20),
      // AI Quick Access
      _buildAIBanner(),
      const SizedBox(height: 12),
      // 3D Interactive Science Labs Banner
      _build3DLabsBanner(),
      const SizedBox(height: 12),
      _buildQuickShortcuts(),
      const SizedBox(height: 20),
      // Due Soon + Continue Learning in a row
      if (isDesktop)
        Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Expanded(flex: 3, child: _buildDueSoon(upcoming)),
            const SizedBox(width: 20),
            Expanded(flex: 2, child: _buildWeeklyActivity()),
          ],
        )
      else ...[
        _buildDueSoon(upcoming),
        const SizedBox(height: 12),
        _buildWeeklyActivity(),
      ],
      const SizedBox(height: 20),
      // Continue Learning
      _buildContinueLearning(recentLessons, (stats['classes'] ?? 0) > 0),
      const SizedBox(height: 20),
      // Recent notifications
      if (notifications.isNotEmpty) _buildNotifications(notifications),
    ];
  }

  List<Widget> _buildTeacherDashboard() {
    final stats = _data?['stats'] as Map<String, dynamic>? ?? {};
    final classes = ((_data?['classes'] ?? []) as List).map((x) => x as Map<String, dynamic>).toList();
    final pending = ((_data?['pending_submissions'] ?? []) as List).map((x) => x as Map<String, dynamic>).toList();

    return [
      // Teacher stat cards
      _buildStatCards([
        _StatCard(label: 'My Classes', value: '${stats['total_classes'] ?? 0}', icon: Icons.class_outlined, color: EduColors.colorViolet, bg: EduColors.brand100),
        _StatCard(label: 'Total Students', value: '${stats['total_students'] ?? 0}', icon: Icons.people_outline, color: EduColors.colorCyan, bg: const Color(0xFFCFFAFE)),
        _StatCard(label: 'Pending Grades', value: '${stats['pending_grades'] ?? 0}', icon: Icons.access_time_outlined, color: EduColors.colorAmber, bg: const Color(0xFFFEF3C7)),
        _StatCard(label: 'Avg Quiz Score', value: '${stats['avg_quiz'] ?? 0}%', icon: Icons.emoji_events_outlined, color: EduColors.colorGreen, bg: const Color(0xFFD1FAE5)),
      ]),
      const SizedBox(height: 20),
      // Quick actions row
      _buildTeacherQuickActions(),
      const SizedBox(height: 20),
      // Needs grading
      _buildNeedsGrading(pending),
      const SizedBox(height: 20),
      // My classes
      _buildMyClasses(classes),
    ];
  }

  List<Widget> _buildAdminDashboard() {
    final stats = _data ?? {};
    return [
      _buildStatCards([
        _StatCard(label: 'Total Users', value: '${stats['total_users'] ?? 0}', icon: Icons.people_outline, color: EduColors.colorViolet, bg: EduColors.brand100),
        _StatCard(label: 'Classes', value: '${stats['total_classes'] ?? 0}', icon: Icons.class_outlined, color: EduColors.colorBlue, bg: const Color(0xFFDBEAFE)),
        _StatCard(label: 'New (7d)', value: '${stats['new_users_last_7_days'] ?? 0}', icon: Icons.person_add_outlined, color: EduColors.colorGreen, bg: const Color(0xFFD1FAE5)),
        _StatCard(label: 'Schools', value: '${stats['total_schools'] ?? 0}', icon: Icons.account_balance_outlined, color: EduColors.colorAmber, bg: const Color(0xFFFEF3C7)),
      ]),
    ];
  }

  Widget _buildStatCards(List<_StatCard> cards) {
    final width = MediaQuery.sizeOf(context).width;
    final columns = width >= 1180 ? 4 : 2;
    return GridView(
      shrinkWrap: true,
      physics: const NeverScrollableScrollPhysics(),
      gridDelegate: SliverGridDelegateWithFixedCrossAxisCount(
        crossAxisCount: columns,
        crossAxisSpacing: 12,
        mainAxisSpacing: 12,
        mainAxisExtent: 132,
      ),
      children: cards.map((s) => _buildStatCardWidget(s)).toList(),
    );
  }

  Widget _buildStatCardWidget(_StatCard s) {
    final top = Color.lerp(s.color, Colors.white, 0.10) ?? s.color;
    final bottom = Color.lerp(s.color, Colors.black, 0.28) ?? s.color;
    return InkWell(
      onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ClassesListScreen())),
      borderRadius: BorderRadius.circular(22),
      child: Container(
        clipBehavior: Clip.antiAlias,
        decoration: BoxDecoration(
          gradient: LinearGradient(begin: Alignment.topLeft, end: Alignment.bottomRight, colors: [top, bottom]),
          borderRadius: BorderRadius.circular(22),
          boxShadow: [BoxShadow(color: s.color.withValues(alpha: 0.35), blurRadius: 22, offset: const Offset(0, 10))],
        ),
        child: Stack(
          children: [
            Positioned(
              right: -18,
              top: -18,
              child: Container(
                width: 88,
                height: 88,
                decoration: BoxDecoration(shape: BoxShape.circle, color: Colors.white.withValues(alpha: 0.13)),
              ),
            ),
            Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  Container(
                    width: 40,
                    height: 40,
                    decoration: BoxDecoration(color: Colors.white.withValues(alpha: 0.22), borderRadius: BorderRadius.circular(13)),
                    child: Icon(s.icon, color: Colors.white, size: 21),
                  ),
                  Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(s.value, style: const TextStyle(fontSize: 28, fontWeight: FontWeight.w900, color: Colors.white, height: 1.1)),
                      const SizedBox(height: 2),
                      Text(s.label, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 12, color: Colors.white.withValues(alpha: 0.85), fontWeight: FontWeight.w600)),
                    ],
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildAIBanner() {
    return InkWell(
      borderRadius: BorderRadius.circular(26),
      onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const AiScreen())),
      child: Container(
        clipBehavior: Clip.antiAlias,
        padding: const EdgeInsets.all(20),
        decoration: BoxDecoration(
          gradient: const LinearGradient(
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
            colors: [Color(0xFF312E81), Color(0xFF7C3AED), Color(0xFFC026D3)],
          ),
          borderRadius: BorderRadius.circular(26),
          boxShadow: [BoxShadow(color: AppColors.violet.withValues(alpha: 0.45), blurRadius: 30, offset: const Offset(0, 14))],
        ),
        child: Stack(
          children: [
            Positioned(
              right: -30,
              top: -30,
              child: Container(
                width: 150,
                height: 150,
                decoration: BoxDecoration(shape: BoxShape.circle, color: Colors.white.withValues(alpha: 0.10)),
              ),
            ),
            Row(
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                        decoration: BoxDecoration(color: Colors.white.withValues(alpha: 0.2), borderRadius: BorderRadius.circular(20)),
                        child: const Text('✨ AI TUTOR · TEXTBOOK POWERED', style: TextStyle(color: Colors.white, fontSize: 10, fontWeight: FontWeight.w800, letterSpacing: 0.6)),
                      ),
                      const SizedBox(height: 12),
                      const Text('Ask anything from your textbook', style: TextStyle(color: Colors.white, fontWeight: FontWeight.w900, fontSize: 19, height: 1.2)),
                      const SizedBox(height: 6),
                      Text(
                        'Get the exact page, a clear answer and a quiz.\nAmharic & English · every grade.',
                        style: TextStyle(color: Colors.white.withValues(alpha: 0.85), fontSize: 12, height: 1.45),
                      ),
                      const SizedBox(height: 14),
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 10),
                        decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(24)),
                        child: const Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            Text('Start asking', style: TextStyle(color: Color(0xFF5B21B6), fontWeight: FontWeight.w900, fontSize: 13)),
                            SizedBox(width: 6),
                            Icon(Icons.arrow_forward_rounded, size: 16, color: Color(0xFF5B21B6)),
                          ],
                        ),
                      ),
                    ],
                  ),
                ),
                const SizedBox(width: 12),
                Container(
                  width: 64,
                  height: 64,
                  decoration: BoxDecoration(
                    color: Colors.white.withValues(alpha: 0.18),
                    borderRadius: BorderRadius.circular(22),
                    border: Border.all(color: Colors.white.withValues(alpha: 0.3)),
                  ),
                  child: const Icon(Icons.auto_awesome_rounded, color: Colors.white, size: 32),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }

  Widget _build3DLabsBanner() {
    return InkWell(
      borderRadius: BorderRadius.circular(22),
      onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const LabsListScreen())),
      child: Container(
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(
          borderRadius: BorderRadius.circular(22),
          gradient: const LinearGradient(
            colors: [Color(0xFF0F172A), Color(0xFF1E1B4B)],
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
          ),
          border: Border.all(color: AppColors.cyan.withValues(alpha: 0.35)),
          boxShadow: [BoxShadow(color: AppColors.cyan.withValues(alpha: 0.18), blurRadius: 24, offset: const Offset(0, 10))],
        ),
        child: Row(
          children: [
            Container(
              width: 50,
              height: 50,
              decoration: BoxDecoration(gradient: AppGradients.ocean, borderRadius: BorderRadius.circular(16)),
              child: const Icon(Icons.biotech_rounded, color: Colors.white, size: 26),
            ),
            const SizedBox(width: 14),
            const Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text('3D Interactive Science Labs', style: TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 14.5)),
                  SizedBox(height: 3),
                  Text('Chemistry, Biology, Geometry & Physics in 3D', style: TextStyle(color: Colors.white70, fontSize: 11.5, height: 1.4)),
                ],
              ),
            ),
            Container(
              width: 36,
              height: 36,
              decoration: BoxDecoration(color: Colors.white.withValues(alpha: 0.12), shape: BoxShape.circle),
              child: const Icon(Icons.arrow_forward_rounded, color: Colors.white, size: 18),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildDueSoon(List<Map<String, dynamic>> upcoming) {
    return _SectionCard(
      title: 'Due Soon',
      trailing: InkWell(
        onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ClassesListScreen())),
        child: const Text('View all', style: TextStyle(color: EduColors.brand600, fontSize: 12, fontWeight: FontWeight.w600)),
      ),
      child: upcoming.isEmpty
          ? const Padding(
              padding: EdgeInsets.symmetric(vertical: 16),
              child: Center(child: Text('No upcoming assignments 🎉', style: TextStyle(color: EduColors.textMuted, fontSize: 12))),
            )
          : Column(
              children: upcoming.take(4).map((a) {
                final assignmentId = (a['id'] as num?)?.toInt();
                return InkWell(
                  onTap: assignmentId != null
                      ? () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => AssignmentDetailScreen(assignmentId: assignmentId)))
                      : null,
                  child: _AssignmentRow(assignment: a),
                );
              }).toList(),
            ),
    );
  }

  Widget _buildQuickShortcuts() {
    final l10n = AppLocalizations.of(context)!;
    return Row(
      children: [
        Expanded(
          child: _ShortcutTile(
            icon: Icons.menu_book_rounded,
            label: 'Books',
            gradient: AppGradients.brand,
            onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const BookReaderScreen())),
          ),
        ),
        const SizedBox(width: 10),
        Expanded(
          child: _ShortcutTile(
            icon: Icons.quiz_rounded,
            label: 'Past Exams',
            gradient: AppGradients.sunset,
            onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const PastExamsScreen())),
          ),
        ),
        const SizedBox(width: 10),
        Expanded(
          child: _ShortcutTile(
            icon: Icons.videocam_rounded,
            label: l10n.meetings,
            gradient: AppGradients.ocean,
            onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const MeetingsScreen())),
          ),
        ),
        const SizedBox(width: 10),
        Expanded(
          child: _ShortcutTile(
            icon: Icons.groups_2_rounded,
            label: l10n.studyRooms,
            gradient: const LinearGradient(
              begin: Alignment.topLeft,
              end: Alignment.bottomRight,
              colors: [Color(0xFF2563EB), Color(0xFF4F46E5)],
            ),
            onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const StudyRoomsScreen())),
          ),
        ),
      ],
    );
  }

  Widget _buildWeeklyActivity() {
    final l10n = AppLocalizations.of(context)!;
    final days = ['M', 'T', 'W', 'T', 'F', 'S', 'S'];
    final activity = (_data?['activity'] as List? ?? []);
    if (activity.isEmpty) {
      return _SectionCard(
        title: l10n.thisWeek,
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 20),
          child: Center(
            child: Text(l10n.noActivityYet, style: const TextStyle(color: EduColors.textMuted, fontSize: 12)),
          ),
        ),
      );
    }
    return _SectionCard(
      title: l10n.thisWeek,
      child: Column(
        children: [
          const SizedBox(height: 8),
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceAround,
            crossAxisAlignment: CrossAxisAlignment.end,
            children: List.generate(7, (i) {
              final val = i < activity.length ? (activity[i]['lessons'] as num?)?.toDouble() ?? 0.0 : 0.0;
              const maxVal = 5.0;
              final height = (val / maxVal * 60).clamp(4.0, 60.0);
              final isToday = i == DateTime.now().weekday - 1;
              return Column(
                children: [
                  Container(
                    width: 16,
                    height: height,
                    decoration: BoxDecoration(
                      color: isToday ? EduColors.brand600 : EduColors.brand600.withValues(alpha: 0.25),
                      borderRadius: BorderRadius.circular(4),
                    ),
                  ),
                  const SizedBox(height: 4),
                  Text(days[i], style: TextStyle(fontSize: 9, color: isToday ? EduColors.brand600 : EduColors.textMuted, fontWeight: isToday ? FontWeight.bold : FontWeight.normal)),
                ],
              );
            }),
          ),
          const SizedBox(height: 8),
        ],
      ),
    );
  }

  Widget _buildContinueLearning(List<Map<String, dynamic>> lessons, bool hasClasses) {
    return _SectionCard(
      title: 'Continue Learning',
      trailing: InkWell(
        onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ClassesListScreen())),
        child: const Text('All classes', style: TextStyle(color: EduColors.brand600, fontSize: 12, fontWeight: FontWeight.w600)),
      ),
      child: lessons.isEmpty
          ? Padding(
              padding: const EdgeInsets.symmetric(vertical: 20),
              child: Column(
                children: [
                  const Icon(Icons.menu_book_outlined, color: EduColors.textMuted, size: 32),
                  const SizedBox(height: 8),
                  Text(hasClasses ? 'No lessons in your classes yet' : 'Join a class to start learning', style: const TextStyle(color: EduColors.textMuted, fontSize: 13)),
                  const SizedBox(height: 10),
                  TextButton.icon(
                    onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ClassesListScreen())),
                    icon: const Icon(Icons.add, size: 14),
                    label: const Text('Browse classes'),
                    style: TextButton.styleFrom(foregroundColor: EduColors.brand600),
                  ),
                ],
              ),
            )
          : Column(
              children: lessons.take(3).map((l) => InkWell(
                onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ClassesListScreen())),
                child: _LessonRow(lesson: l),
              )).toList(),
            ),
    );
  }

  Widget _buildNotifications(List<Map<String, dynamic>> notifications) {
    return _SectionCard(
      title: 'Recent Notifications',
      child: Column(
        children: notifications.take(4).map((n) => ListTile(
          dense: true,
          leading: Container(
            width: 32,
            height: 32,
            decoration: BoxDecoration(color: EduColors.brand100, borderRadius: BorderRadius.circular(8)),
            child: const Icon(Icons.notifications_outlined, color: EduColors.brand600, size: 16),
          ),
          title: Text(n['title'] ?? '', style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600)),
          subtitle: Text(n['body'] ?? '', style: const TextStyle(fontSize: 11, color: EduColors.textMuted)),
          contentPadding: const EdgeInsets.symmetric(horizontal: 0),
        )).toList(),
      ),
    );
  }

  Widget _buildTeacherQuickActions() {
    final actions = [
      _QuickAction(
        label: 'Upload\nLesson',
        icon: Icons.upload_outlined,
        color: EduColors.colorViolet,
        bg: EduColors.brand100,
        onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ClassesListScreen())),
      ),
      _QuickAction(
        label: 'Create\nAssignment',
        icon: Icons.assignment_outlined,
        color: EduColors.colorBlue,
        bg: const Color(0xFFDBEAFE),
        onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ClassesListScreen())),
      ),
      _QuickAction(
        label: 'Create\nQuiz',
        icon: Icons.quiz_outlined,
        color: EduColors.colorGreen,
        bg: const Color(0xFFD1FAE5),
        onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ClassesListScreen())),
      ),
      _QuickAction(
        label: 'New\nClass',
        icon: Icons.add_circle_outline,
        color: EduColors.colorAmber,
        bg: const Color(0xFFFEF3C7),
        onTap: () => showDialog(context: context, builder: (_) => const CreateClassDialog()),
      ),
    ];
    return Row(
      children: actions.map((a) => Expanded(
        child: GestureDetector(
          onTap: a.onTap,
          child: Container(
            margin: const EdgeInsets.symmetric(horizontal: 4),
            padding: const EdgeInsets.symmetric(vertical: 14),
            decoration: BoxDecoration(
              color: Colors.white,
              borderRadius: BorderRadius.circular(14),
              boxShadow: [BoxShadow(color: Colors.black.withValues(alpha: 0.04), blurRadius: 8, offset: const Offset(0, 2))],
            ),
            child: Column(
              children: [
                Container(
                  width: 36,
                  height: 36,
                  decoration: BoxDecoration(color: a.bg, borderRadius: BorderRadius.circular(10)),
                  child: Icon(a.icon, color: a.color, size: 18),
                ),
                const SizedBox(height: 6),
                Text(a.label, style: const TextStyle(fontSize: 10, fontWeight: FontWeight.w600, color: EduColors.textSecondary), textAlign: TextAlign.center),
              ],
            ),
          ),
        ),
      )).toList(),
    );
  }

  Widget _buildNeedsGrading(List<Map<String, dynamic>> pending) {
    return _SectionCard(
      title: 'Needs Grading',
      trailing: pending.isNotEmpty
          ? Container(
              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
              decoration: BoxDecoration(color: const Color(0xFFFEE2E2), borderRadius: BorderRadius.circular(20)),
              child: Text('${pending.length}', style: const TextStyle(color: Color(0xFFEF4444), fontSize: 11, fontWeight: FontWeight.bold)),
            )
          : null,
      child: pending.isEmpty
          ? const Padding(
              padding: EdgeInsets.symmetric(vertical: 16),
              child: Column(
                children: [
                  Icon(Icons.check_circle_outline, color: Color(0xFF34D399), size: 28),
                  SizedBox(height: 6),
                  Text('All caught up! 🎉', style: TextStyle(color: EduColors.textMuted, fontSize: 13)),
                ],
              ),
            )
          : Column(
              children: pending.take(5).map((s) {
                final studentName = (s['student_name'] as String?)?.isNotEmpty == true
                    ? s['student_name'] as String
                    : '${(s['student'] as Map<String, dynamic>?)?['first_name'] ?? ''} ${(s['student'] as Map<String, dynamic>?)?['last_name'] ?? ''}'.trim();
                final assignmentId = s['assignment_id'] as int?;
                return ListTile(
                  dense: true,
                  leading: Container(
                    width: 32,
                    height: 32,
                    decoration: BoxDecoration(color: const Color(0xFFFFF7ED), borderRadius: BorderRadius.circular(8)),
                    child: const Icon(Icons.description_outlined, color: Color(0xFFF97316), size: 16),
                  ),
                  title: Text(studentName.isEmpty ? 'Student' : studentName, style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600)),
                  subtitle: Text(s['assignment_title'] ?? '', style: const TextStyle(fontSize: 11, color: EduColors.textMuted)),
                  trailing: const Icon(Icons.chevron_right, size: 16, color: EduColors.textMuted),
                  contentPadding: const EdgeInsets.symmetric(horizontal: 0),
                  onTap: assignmentId != null
                      ? () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => AssignmentDetailScreen(assignmentId: assignmentId)))
                      : null,
                );
              }).toList(),
            ),
    );
  }

  Widget _buildMyClasses(List<Map<String, dynamic>> classes) {
    return _SectionCard(
      title: 'My Classes',
      trailing: InkWell(
        onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ClassesListScreen())),
        child: const Text('Manage all →', style: TextStyle(color: EduColors.brand600, fontSize: 12, fontWeight: FontWeight.w600)),
      ),
      child: classes.isEmpty
          ? Padding(
              padding: const EdgeInsets.symmetric(vertical: 20),
              child: Column(
                children: [
                  const Icon(Icons.class_outlined, color: EduColors.textMuted, size: 32),
                  const SizedBox(height: 8),
                  const Text('No classes yet. Create your first!', style: TextStyle(color: EduColors.textMuted, fontSize: 13)),
                  const SizedBox(height: 10),
                  FilledButton.icon(
                    onPressed: () => showDialog(context: context, builder: (_) => const CreateClassDialog()),
                    icon: const Icon(Icons.add, size: 14),
                    label: const Text('Create Class'),
                    style: FilledButton.styleFrom(backgroundColor: EduColors.brand600, textStyle: const TextStyle(fontSize: 12)),
                  ),
                ],
              ),
            )
          : Column(
              children: classes.take(4).map((cls) {
                final colors = [EduColors.colorViolet, EduColors.colorBlue, EduColors.colorCyan, EduColors.colorGreen];
                final idx = (cls['id'] as int? ?? 0) % colors.length;
                return InkWell(
                  onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ClassesListScreen())),
                  borderRadius: BorderRadius.circular(12),
                  child: Container(
                    margin: const EdgeInsets.only(bottom: 10),
                    decoration: BoxDecoration(
                      border: Border.all(color: EduColors.border),
                      borderRadius: BorderRadius.circular(12),
                      color: Colors.white,
                    ),
                    child: Column(
                      children: [
                        Container(
                          height: 4,
                          decoration: BoxDecoration(
                            color: colors[idx],
                            borderRadius: const BorderRadius.vertical(top: Radius.circular(12)),
                          ),
                        ),
                        Padding(
                          padding: const EdgeInsets.all(12),
                          child: Row(
                            children: [
                              Expanded(
                                child: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    Text(cls['name'] ?? '', style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 14, color: EduColors.textPrimary)),
                                    const SizedBox(height: 2),
                                    Text(cls['grade']?['name'] ?? cls['subject'] ?? '', style: const TextStyle(fontSize: 11, color: EduColors.textMuted)),
                                    const SizedBox(height: 8),
                                    Row(
                                      children: [
                                        const Icon(Icons.people_outline, size: 12, color: EduColors.textMuted),
                                        const SizedBox(width: 3),
                                        Text('${cls['enrollments_count'] ?? cls['students_count'] ?? 0}', style: const TextStyle(fontSize: 11, color: EduColors.textMuted)),
                                        const SizedBox(width: 12),
                                        const Icon(Icons.menu_book_outlined, size: 12, color: EduColors.textMuted),
                                        const SizedBox(width: 3),
                                        Text('${cls['lessons_count'] ?? 0} lessons', style: const TextStyle(fontSize: 11, color: EduColors.textMuted)),
                                      ],
                                    ),
                                  ],
                                ),
                              ),
                              if (cls['join_code'] != null)
                                Container(
                                  padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
                                  decoration: BoxDecoration(color: EduColors.border, borderRadius: BorderRadius.circular(8)),
                                  child: Text(cls['join_code'] ?? '', style: const TextStyle(fontSize: 10, fontFamily: 'monospace', color: EduColors.textSecondary)),
                                ),
                              const SizedBox(width: 6),
                              const Icon(Icons.chevron_right, size: 16, color: EduColors.textMuted),
                            ],
                          ),
                        ),
                      ],
                    ),
                  ),
                );
              }).toList(),
            ),
    );
  }

  String _formatDate() {
    final now = DateTime.now();
    final days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
    final months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    return '${days[now.weekday - 1]}, ${months[now.month - 1]} ${now.day}, ${now.year}';
  }
}

class _StatCard {
  final String label, value;
  final IconData icon;
  final Color color, bg;
  const _StatCard({required this.label, required this.value, required this.icon, required this.color, required this.bg});
}

class _QuickAction {
  final String label;
  final IconData icon;
  final Color color, bg;
  final VoidCallback? onTap;
  const _QuickAction({required this.label, required this.icon, required this.color, required this.bg, this.onTap});
}

class _SectionCard extends StatelessWidget {
  final String title;
  final Widget? trailing;
  final Widget child;

  const _SectionCard({required this.title, this.trailing, required this.child});

  @override
  Widget build(BuildContext context) {
    final isDark = Theme.of(context).brightness == Brightness.dark;
    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: Theme.of(context).colorScheme.surface,
        borderRadius: BorderRadius.circular(22),
        border: Border.all(color: isDark ? const Color(0xFF2A3154) : const Color(0xFFEDE9FE)),
        boxShadow: [BoxShadow(color: AppColors.violet.withValues(alpha: 0.09), blurRadius: 24, offset: const Offset(0, 10))],
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Text(title, style: TextStyle(fontSize: 16, fontWeight: FontWeight.w800, color: Theme.of(context).textTheme.bodyMedium?.color)),
              const Spacer(),
              if (trailing != null) trailing!,
            ],
          ),
          const SizedBox(height: 12),
          child,
        ],
      ),
    );
  }
}

class _AssignmentRow extends StatelessWidget {
  final Map<String, dynamic> assignment;
  const _AssignmentRow({required this.assignment});

  @override
  Widget build(BuildContext context) {
    final due = assignment['due_date'] != null ? DateTime.tryParse(assignment['due_date']) : null;
    final now = DateTime.now();
    Color dueColor = EduColors.textMuted;
    if (due != null) {
      final diff = due.difference(now).inHours;
      if (diff < 24) {
        dueColor = EduColors.colorRed;
      } else if (diff < 72) {
        dueColor = const Color(0xFFF97316);
      }
    }

    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 5),
      child: Row(
        children: [
          Container(
            width: 32,
            height: 32,
            decoration: BoxDecoration(color: const Color(0xFFFFF7ED), borderRadius: BorderRadius.circular(8)),
            child: const Icon(Icons.description_outlined, color: Color(0xFFF97316), size: 16),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(assignment['title'] ?? '', style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: EduColors.textPrimary), overflow: TextOverflow.ellipsis),
                Text(assignment['class_name'] ?? '', style: const TextStyle(fontSize: 11, color: EduColors.textMuted)),
              ],
            ),
          ),
          if (due != null)
            Text(
              'Due ${_shortDate(due)}',
              style: TextStyle(fontSize: 11, fontWeight: FontWeight.w600, color: dueColor),
            ),
          const SizedBox(width: 4),
          const Icon(Icons.chevron_right, size: 16, color: EduColors.textMuted),
        ],
      ),
    );
  }

  String _shortDate(DateTime d) {
    final months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    return '${months[d.month - 1]} ${d.day}';
  }
}

class _LessonRow extends StatelessWidget {
  final Map<String, dynamic> lesson;
  const _LessonRow({required this.lesson});

  @override
  Widget build(BuildContext context) {
    final progress = (lesson['progress'] as num?)?.toDouble() ?? 0;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: Row(
        children: [
          Container(
            width: 36,
            height: 36,
            decoration: BoxDecoration(color: EduColors.brand100, borderRadius: BorderRadius.circular(10)),
            child: const Center(child: Text('📖', style: TextStyle(fontSize: 18))),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(lesson['title'] ?? '', style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: EduColors.textPrimary), overflow: TextOverflow.ellipsis),
                Text(lesson['class_name'] ?? '', style: const TextStyle(fontSize: 11, color: EduColors.textMuted)),
                const SizedBox(height: 4),
                Row(
                  children: [
                    Expanded(
                      child: ClipRRect(
                        borderRadius: BorderRadius.circular(4),
                        child: LinearProgressIndicator(
                          value: progress / 100,
                          backgroundColor: EduColors.border,
                          valueColor: const AlwaysStoppedAnimation<Color>(EduColors.brand600),
                          minHeight: 4,
                        ),
                      ),
                    ),
                    const SizedBox(width: 8),
                    Text('${progress.toInt()}%', style: const TextStyle(fontSize: 10, color: EduColors.textMuted)),
                  ],
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _DashboardSkeleton extends StatelessWidget {
  const _DashboardSkeleton();

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: EduColors.bg,
      body: SingleChildScrollView(
        padding: const EdgeInsets.all(16),
        child: Column(
          children: [
            Container(height: 140, decoration: BoxDecoration(gradient: EduColors.brandGradient, borderRadius: BorderRadius.circular(0))),
            const SizedBox(height: 16),
            GridView.count(
              crossAxisCount: 2,
              shrinkWrap: true,
              physics: const NeverScrollableScrollPhysics(),
              crossAxisSpacing: 12,
              mainAxisSpacing: 12,
              childAspectRatio: 1.5,
              children: List.generate(4, (_) => _shimmerBox(height: 80)),
            ),
            const SizedBox(height: 16),
            _shimmerBox(height: 80),
            const SizedBox(height: 16),
            _shimmerBox(height: 200),
          ],
        ),
      ),
    );
  }

  Widget _shimmerBox({double height = 60}) {
    return Container(
      height: height,
      decoration: BoxDecoration(
        color: Colors.grey.shade200,
        borderRadius: BorderRadius.circular(16),
      ),
    );
  }
}

class _ShortcutTile extends StatelessWidget {
  final IconData icon;
  final String label;
  final Gradient gradient;
  final VoidCallback onTap;
  const _ShortcutTile({required this.icon, required this.label, required this.gradient, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return InkWell(
      borderRadius: BorderRadius.circular(20),
      onTap: onTap,
      child: Container(
        padding: const EdgeInsets.symmetric(vertical: 14, horizontal: 6),
        decoration: BoxDecoration(
          color: theme.colorScheme.surface,
          borderRadius: BorderRadius.circular(20),
          border: Border.all(color: theme.brightness == Brightness.dark ? const Color(0xFF2A3154) : const Color(0xFFEDE9FE)),
          boxShadow: [BoxShadow(color: AppColors.violet.withValues(alpha: 0.08), blurRadius: 16, offset: const Offset(0, 6))],
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Container(
              width: 44,
              height: 44,
              decoration: BoxDecoration(gradient: gradient, borderRadius: BorderRadius.circular(15)),
              child: Icon(icon, color: Colors.white, size: 23),
            ),
            const SizedBox(height: 8),
            Text(
              label,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              textAlign: TextAlign.center,
              style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w700, color: theme.textTheme.bodyMedium?.color),
            ),
          ],
        ),
      ),
    );
  }
}

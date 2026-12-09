import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import '../../l10n/app_localizations.dart';
import 'dashboard_screen.dart';
import '../classes/classes_list_screen.dart';
import '../chat/conversations_screen.dart';
import '../ai/ai_screen.dart';
import '../settings/settings_screen.dart';
import '../admin/admin_home_screen.dart';
import '../study_rooms/study_rooms_screen.dart';
import '../grade_pack/grade_pack_screen.dart';
import '../../providers/auth_provider.dart';
import '../../widgets/offline_banner.dart';

class HomeScreen extends StatefulWidget {
  const HomeScreen({super.key});

  @override
  State<HomeScreen> createState() => _HomeScreenState();
}

class _HomeScreenState extends State<HomeScreen> {
  int _index = 0;
  int _dashboardVersion = 0;

  void _onDestinationSelected(int i) {
    setState(() {
      if (i == 0) _dashboardVersion++;
      _index = i;
    });
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context)!;
    final user = context.watch<AuthProvider>().currentUser;
    final role = user?.roleName ?? 'student';
    final isAdmin = role == 'school_admin' || role == 'super_admin' || role == 'admin';

    final screens = [
      DashboardScreen(key: ValueKey(_dashboardVersion)),
      const ClassesListScreen(),
      const StudyRoomsScreen(),
      const GradePackScreen(),
      const AiScreen(),
      const ConversationsScreen(),
      if (isAdmin) const AdminHomeScreen(),
      const SettingsScreen(),
    ];

    if (_index >= screens.length) _index = 0;

    final isDesktop = MediaQuery.sizeOf(context).width >= 900;

    if (isDesktop) {
      return Scaffold(
        backgroundColor: const Color(0xFF0F172A),
        body: Column(
          children: [
            const OfflineBanner(),
            Expanded(
              child: Row(
                children: [
                  NavigationRail(
                    extended: true,
                    selectedIndex: _index,
                    onDestinationSelected: _onDestinationSelected,
                    labelType: null,
                    minExtendedWidth: 238,
                    minWidth: 76,
                    backgroundColor: const Color(0xFF1E293B),
                    indicatorColor: const Color(0xFF7C3AED).withValues(alpha: 0.3),
                    unselectedIconTheme: const IconThemeData(color: Color(0xFF9CA3AF)),
                    selectedIconTheme: const IconThemeData(color: Color(0xFFA855F7)),
                    unselectedLabelTextStyle: const TextStyle(color: Color(0xFF9CA3AF), fontSize: 13),
                    selectedLabelTextStyle: const TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 13),
                    indicatorShape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                    leading: Padding(
                      padding: const EdgeInsets.fromLTRB(16, 24, 16, 28),
                      child: Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Container(
                            width: 48,
                            height: 48,
                            decoration: BoxDecoration(
                              gradient: const LinearGradient(colors: [Color(0xFF7C3AED), Color(0xFFA855F7)]),
                              borderRadius: BorderRadius.circular(16),
                              boxShadow: [BoxShadow(color: const Color(0xFF7C3AED).withValues(alpha: 0.3), blurRadius: 10)],
                            ),
                            child: const Center(child: Text('🎓', style: TextStyle(fontSize: 24))),
                          ),
                          const SizedBox(width: 12),
                          Text(l10n.appName, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 18, color: Colors.white)),
                        ],
                      ),
                    ),
                    destinations: [
                      NavigationRailDestination(
                        icon: const Icon(Icons.dashboard_outlined),
                        selectedIcon: const Icon(Icons.dashboard, color: Color(0xFF7C3AED)),
                        label: Text(l10n.home),
                      ),
                      NavigationRailDestination(
                        icon: const Icon(Icons.class_outlined),
                        selectedIcon: const Icon(Icons.class_, color: Color(0xFF7C3AED)),
                        label: Text(l10n.classes),
                      ),
                      NavigationRailDestination(
                        icon: const Icon(Icons.groups_2_outlined),
                        selectedIcon: const Icon(Icons.groups_2, color: Color(0xFF7C3AED)),
                        label: Text(l10n.study),
                      ),
                      NavigationRailDestination(
                        icon: const Icon(Icons.inventory_2_outlined),
                        selectedIcon: const Icon(Icons.inventory_2, color: Color(0xFF7C3AED)),
                        label: Text(l10n.packs),
                      ),
                      NavigationRailDestination(
                        icon: Container(
                          width: 32,
                          height: 32,
                          decoration: BoxDecoration(
                            gradient: const LinearGradient(colors: [Color(0xFF7C3AED), Color(0xFFA855F7)]),
                            borderRadius: BorderRadius.circular(10),
                          ),
                          child: const Center(child: Text('🤖', style: TextStyle(fontSize: 16))),
                        ),
                        label: Text(l10n.ai),
                      ),
                      NavigationRailDestination(
                        icon: const Icon(Icons.chat_bubble_outline),
                        selectedIcon: const Icon(Icons.chat_bubble, color: Color(0xFF7C3AED)),
                        label: Text(l10n.chat),
                      ),
                      if (isAdmin)
                        NavigationRailDestination(
                          icon: const Icon(Icons.admin_panel_settings_outlined),
                          selectedIcon: const Icon(Icons.admin_panel_settings, color: Color(0xFF7C3AED)),
                          label: Text(l10n.admin),
                        ),
                      NavigationRailDestination(
                        icon: const Icon(Icons.settings_outlined),
                        selectedIcon: const Icon(Icons.settings, color: Color(0xFF7C3AED)),
                        label: Text(l10n.settings),
                      ),
                    ],
                  ),
                  const VerticalDivider(thickness: 1, width: 1, color: Color(0xFFE5E7EB)),
                  Expanded(
                    child: Center(
                      child: ConstrainedBox(
                        constraints: const BoxConstraints(maxWidth: 1440),
                        child: IndexedStack(index: _index, children: screens),
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ],
        ),
      );
    }

    // Mobile NavigationBar is capped at 5 destinations: Home, Classes, AI, Chat, Settings
    final settingsScreenIndex = screens.length - 1;
    final mobileScreenIndices = [0, 1, 4, 5, settingsScreenIndex];
    final mobileSelectedIndex = mobileScreenIndices.indexOf(_index);
    final effectiveMobileIndex = mobileSelectedIndex >= 0 ? mobileSelectedIndex : 0;

    return Scaffold(
      body: Column(
        children: [
          const OfflineBanner(),
          Expanded(
            child: IndexedStack(index: _index, children: screens),
          ),
        ],
      ),
      bottomNavigationBar: NavigationBar(
        selectedIndex: effectiveMobileIndex,
        onDestinationSelected: (mIdx) => _onDestinationSelected(mobileScreenIndices[mIdx]),
        backgroundColor: Theme.of(context).colorScheme.surface,
        indicatorColor: const Color(0xFFEDE9FE),
        labelBehavior: NavigationDestinationLabelBehavior.alwaysShow,
        height: 70,
        destinations: [
          NavigationDestination(
            icon: const Icon(Icons.dashboard_outlined),
            selectedIcon: const Icon(Icons.dashboard, color: Color(0xFF7C3AED)),
            label: l10n.home,
          ),
          NavigationDestination(
            icon: const Icon(Icons.class_outlined),
            selectedIcon: const Icon(Icons.class_, color: Color(0xFF7C3AED)),
            label: l10n.classes,
          ),
          NavigationDestination(
            icon: Container(
              width: 34,
              height: 34,
              decoration: BoxDecoration(
                gradient: const LinearGradient(colors: [Color(0xFF7C3AED), Color(0xFFA855F7)]),
                borderRadius: BorderRadius.circular(10),
              ),
              child: const Center(child: Text('🤖', style: TextStyle(fontSize: 16))),
            ),
            selectedIcon: Container(
              width: 34,
              height: 34,
              decoration: BoxDecoration(
                gradient: const LinearGradient(colors: [Color(0xFF5B21B6), Color(0xFF7C3AED)]),
                borderRadius: BorderRadius.circular(10),
              ),
              child: const Center(child: Text('🤖', style: TextStyle(fontSize: 16))),
            ),
            label: l10n.ai,
          ),
          NavigationDestination(
            icon: const Icon(Icons.chat_bubble_outline),
            selectedIcon: const Icon(Icons.chat_bubble, color: Color(0xFF7C3AED)),
            label: l10n.chat,
          ),
          NavigationDestination(
            icon: const Icon(Icons.settings_outlined),
            selectedIcon: const Icon(Icons.settings, color: Color(0xFF7C3AED)),
            label: l10n.settings,
          ),
        ],
      ),
    );
  }
}

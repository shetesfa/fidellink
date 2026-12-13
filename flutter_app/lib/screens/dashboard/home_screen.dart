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
import '../books/book_reader_screen.dart';
import '../../providers/auth_provider.dart';
import '../../widgets/offline_banner.dart';
import '../../core/app_theme.dart';
import '../../widgets/app_widgets.dart';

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

  void _showMoreSheet(BuildContext context, List<_NavSpec> items) {
    showModalBottomSheet<void>(
      context: context,
      builder: (sheetContext) {
        final theme = Theme.of(sheetContext);
        return SafeArea(
          child: Padding(
            padding: const EdgeInsets.fromLTRB(20, 4, 20, 20),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('More', style: theme.textTheme.titleLarge?.copyWith(fontSize: 20)),
                const SizedBox(height: 14),
                Wrap(
                  spacing: 12,
                  runSpacing: 12,
                  children: [
                    for (final item in items)
                      InkWell(
                        borderRadius: BorderRadius.circular(20),
                        onTap: () {
                          Navigator.of(sheetContext).pop();
                          _onDestinationSelected(item.screenIndex);
                        },
                        child: Container(
                          width: 96,
                          padding: const EdgeInsets.symmetric(vertical: 16),
                          decoration: BoxDecoration(
                            color: item.screenIndex == _index
                                ? theme.colorScheme.primary.withValues(alpha: 0.14)
                                : theme.colorScheme.surface,
                            borderRadius: BorderRadius.circular(20),
                            border: Border.all(
                              color: item.screenIndex == _index
                                  ? theme.colorScheme.primary
                                  : theme.dividerTheme.color ?? Colors.black12,
                            ),
                          ),
                          child: Column(
                            children: [
                              Container(
                                width: 46,
                                height: 46,
                                decoration: BoxDecoration(
                                  gradient: AppGradients.brand,
                                  borderRadius: BorderRadius.circular(15),
                                ),
                                child: Icon(item.activeIcon, color: Colors.white, size: 24),
                              ),
                              const SizedBox(height: 8),
                              Text(
                                item.label,
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w700),
                              ),
                            ],
                          ),
                        ),
                      ),
                  ],
                ),
              ],
            ),
          ),
        );
      },
    );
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
      const BookReaderScreen(),
      const AiScreen(),
      const ConversationsScreen(),
      if (isAdmin) const AdminHomeScreen(),
      const SettingsScreen(),
    ];

    if (_index >= screens.length) _index = 0;

    final settingsScreenIndex = screens.length - 1;

    // Every destination of the app (screen index -> look).
    final allItems = <_NavSpec>[
      _NavSpec(0, Icons.space_dashboard_outlined, Icons.space_dashboard_rounded, l10n.home),
      _NavSpec(1, Icons.class_outlined, Icons.class_rounded, l10n.classes),
      _NavSpec(2, Icons.groups_2_outlined, Icons.groups_2_rounded, l10n.study),
      const _NavSpec(3, Icons.menu_book_outlined, Icons.menu_book_rounded, 'Books'),
      _NavSpec(4, Icons.auto_awesome_outlined, Icons.auto_awesome_rounded, l10n.ai, isAi: true),
      _NavSpec(5, Icons.chat_bubble_outline_rounded, Icons.chat_bubble_rounded, l10n.chat),
      if (isAdmin) _NavSpec(6, Icons.admin_panel_settings_outlined, Icons.admin_panel_settings_rounded, l10n.admin),
      _NavSpec(settingsScreenIndex, Icons.settings_outlined, Icons.settings_rounded, l10n.settings),
    ];

    final isDesktop = MediaQuery.sizeOf(context).width >= 900;

    if (isDesktop) {
      return Scaffold(
        backgroundColor: const Color(0xFF0B0F1E),
        body: Column(
          children: [
            const OfflineBanner(),
            Expanded(
              child: Row(
                children: [
                  _Sidebar(
                    items: allItems,
                    selected: _index,
                    onTap: _onDestinationSelected,
                    appName: l10n.appName,
                    userName: user?.fullName ?? 'User',
                    userRole: role,
                  ),
                  Expanded(
                    child: Container(
                      decoration: BoxDecoration(
                        color: Theme.of(context).scaffoldBackgroundColor,
                        borderRadius: const BorderRadius.only(
                          topLeft: Radius.circular(28),
                          bottomLeft: Radius.circular(28),
                        ),
                      ),
                      clipBehavior: Clip.antiAlias,
                      child: Center(
                        child: ConstrainedBox(
                          constraints: const BoxConstraints(maxWidth: 1440),
                          child: IndexedStack(index: _index, children: screens),
                        ),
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

    // Phone: five main destinations in a floating glass bar (AI in the middle).
    final moreItems = allItems.where((i) => i.screenIndex == 2 || i.screenIndex == 3 || i.screenIndex == 6 || i.screenIndex == settingsScreenIndex).toList();
    final mobileItems = <_NavSpec>[
      allItems[0],
      allItems[1],
      allItems[4],
      allItems[5],
      _NavSpec(-1, Icons.grid_view_rounded, Icons.grid_view_rounded, 'More', group: moreItems.map((e) => e.screenIndex).toList()),
    ];

    return Scaffold(
      body: Column(
        children: [
          const OfflineBanner(),
          Expanded(
            child: IndexedStack(index: _index, children: screens),
          ),
        ],
      ),
      bottomNavigationBar: _FloatingNavBar(
        items: mobileItems,
        selectedScreen: _index,
        onTap: (i) {
          if (i == -1) {
            _showMoreSheet(context, moreItems);
          } else {
            _onDestinationSelected(i);
          }
        },
      ),
    );
  }
}

class _NavSpec {
  final int screenIndex;
  final IconData icon;
  final IconData activeIcon;
  final String label;
  final bool isAi;
  /// Extra screens that should also highlight this button (used by "More").
  final List<int> group;
  const _NavSpec(this.screenIndex, this.icon, this.activeIcon, this.label, {this.isAi = false, this.group = const []});

  bool isSelected(int current) => screenIndex == current || group.contains(current);
}

/// Thin Ethiopian-flag accent (green, yellow, red).
class _TricolorBar extends StatelessWidget {
  final double height;
  const _TricolorBar({this.height = 4});

  @override
  Widget build(BuildContext context) {
    return SizedBox(
      height: height,
      child: const Row(
        children: [
          Expanded(child: ColoredBox(color: Color(0xFF078930), child: SizedBox.expand())),
          Expanded(child: ColoredBox(color: Color(0xFFFCDD09), child: SizedBox.expand())),
          Expanded(child: ColoredBox(color: Color(0xFFDA121A), child: SizedBox.expand())),
        ],
      ),
    );
  }
}

class _FloatingNavBar extends StatelessWidget {
  final List<_NavSpec> items;
  final int selectedScreen;
  final ValueChanged<int> onTap;
  const _FloatingNavBar({required this.items, required this.selectedScreen, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final isDark = theme.brightness == Brightness.dark;
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(14, 6, 14, 10),
        child: Container(
          height: 72,
          decoration: BoxDecoration(
            color: theme.colorScheme.surface.withValues(alpha: 0.97),
            borderRadius: BorderRadius.circular(30),
            border: Border.all(color: isDark ? const Color(0xFF2A3154) : const Color(0xFFEDE9FE)),
            boxShadow: [
              BoxShadow(
                color: AppColors.violet.withValues(alpha: 0.22),
                blurRadius: 30,
                offset: const Offset(0, 12),
              ),
            ],
          ),
          child: Row(
            children: [
              for (final item in items)
                Expanded(
                  child: _FloatingNavButton(
                    item: item,
                    selected: item.isSelected(selectedScreen),
                    onTap: () => onTap(item.screenIndex),
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }
}

class _FloatingNavButton extends StatelessWidget {
  final _NavSpec item;
  final bool selected;
  final VoidCallback onTap;
  const _FloatingNavButton({required this.item, required this.selected, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.textTheme.bodySmall?.color ?? Colors.grey;
    final primary = theme.colorScheme.primary;

    Widget iconBox;
    if (item.isAi) {
      iconBox = AnimatedContainer(
        duration: const Duration(milliseconds: 250),
        curve: Curves.easeOutCubic,
        width: selected ? 54 : 48,
        height: selected ? 38 : 34,
        decoration: BoxDecoration(
          gradient: AppGradients.brand,
          borderRadius: BorderRadius.circular(16),
          boxShadow: [
            BoxShadow(
              color: AppColors.violet.withValues(alpha: selected ? 0.5 : 0.3),
              blurRadius: selected ? 16 : 10,
              offset: const Offset(0, 5),
            ),
          ],
        ),
        child: const Icon(Icons.auto_awesome_rounded, color: Colors.white, size: 22),
      );
    } else {
      iconBox = AnimatedContainer(
        duration: const Duration(milliseconds: 250),
        curve: Curves.easeOutCubic,
        width: selected ? 54 : 40,
        height: 34,
        decoration: BoxDecoration(
          color: selected ? primary.withValues(alpha: 0.16) : Colors.transparent,
          borderRadius: BorderRadius.circular(16),
        ),
        child: Icon(
          selected ? item.activeIcon : item.icon,
          color: selected ? primary : muted,
          size: 23,
        ),
      );
    }

    return InkWell(
      borderRadius: BorderRadius.circular(24),
      onTap: onTap,
      child: Column(
        mainAxisAlignment: MainAxisAlignment.center,
        children: [
          iconBox,
          const SizedBox(height: 3),
          Text(
            item.label,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: TextStyle(
              fontSize: 10.5,
              fontWeight: selected ? FontWeight.w800 : FontWeight.w500,
              color: selected ? primary : muted,
            ),
          ),
        ],
      ),
    );
  }
}

class _Sidebar extends StatelessWidget {
  final List<_NavSpec> items;
  final int selected;
  final ValueChanged<int> onTap;
  final String appName;
  final String userName;
  final String userRole;
  const _Sidebar({
    required this.items,
    required this.selected,
    required this.onTap,
    required this.appName,
    required this.userName,
    required this.userRole,
  });

  @override
  Widget build(BuildContext context) {
    return Container(
      width: 268,
      decoration: const BoxDecoration(
        gradient: LinearGradient(
          begin: Alignment.topCenter,
          end: Alignment.bottomCenter,
          colors: [Color(0xFF1E1B4B), Color(0xFF0F1230), Color(0xFF0B0F1E)],
        ),
      ),
      child: Column(
        children: [
          const _TricolorBar(),
          Padding(
            padding: const EdgeInsets.fromLTRB(20, 24, 20, 22),
            child: Row(
              children: [
                const BrandBadge(size: 46),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        appName,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(color: Colors.white, fontSize: 19, fontWeight: FontWeight.w900),
                      ),
                      Text(
                        'Smart learning for Ethiopia',
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: TextStyle(color: Colors.white.withValues(alpha: 0.55), fontSize: 10.5),
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
          Expanded(
            child: ListView(
              padding: const EdgeInsets.symmetric(horizontal: 14),
              children: [
                for (final item in items)
                  _SidebarItem(
                    item: item,
                    selected: item.screenIndex == selected,
                    onTap: () => onTap(item.screenIndex),
                  ),
              ],
            ),
          ),
          Container(
            margin: const EdgeInsets.all(14),
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(
              color: Colors.white.withValues(alpha: 0.07),
              borderRadius: BorderRadius.circular(20),
              border: Border.all(color: Colors.white.withValues(alpha: 0.08)),
            ),
            child: Row(
              children: [
                GradientAvatar(label: userName, size: 42),
                const SizedBox(width: 10),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        userName,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w700, fontSize: 13.5),
                      ),
                      Text(
                        userRole.replaceAll('_', ' '),
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: TextStyle(color: Colors.white.withValues(alpha: 0.6), fontSize: 11),
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _SidebarItem extends StatelessWidget {
  final _NavSpec item;
  final bool selected;
  final VoidCallback onTap;
  const _SidebarItem({required this.item, required this.selected, required this.onTap});

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 6),
      child: AnimatedContainer(
        duration: const Duration(milliseconds: 220),
        curve: Curves.easeOutCubic,
        decoration: BoxDecoration(
          gradient: selected ? AppGradients.brand : null,
          borderRadius: BorderRadius.circular(16),
          boxShadow: selected
              ? [
                  BoxShadow(
                    color: AppColors.violet.withValues(alpha: 0.45),
                    blurRadius: 18,
                    offset: const Offset(0, 8),
                  ),
                ]
              : null,
        ),
        child: Material(
          color: Colors.transparent,
          borderRadius: BorderRadius.circular(16),
          child: InkWell(
            borderRadius: BorderRadius.circular(16),
            hoverColor: Colors.white.withValues(alpha: 0.06),
            onTap: onTap,
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 13),
              child: Row(
                children: [
                  Icon(
                    selected ? item.activeIcon : item.icon,
                    size: 22,
                    color: selected ? Colors.white : Colors.white.withValues(alpha: 0.62),
                  ),
                  const SizedBox(width: 14),
                  Expanded(
                    child: Text(
                      item.label,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(
                        fontSize: 14,
                        fontWeight: selected ? FontWeight.w800 : FontWeight.w500,
                        color: selected ? Colors.white : Colors.white.withValues(alpha: 0.7),
                      ),
                    ),
                  ),
                  if (item.isAi)
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 7, vertical: 2),
                      decoration: BoxDecoration(
                        color: selected ? Colors.white.withValues(alpha: 0.25) : AppColors.fuchsia.withValues(alpha: 0.35),
                        borderRadius: BorderRadius.circular(10),
                      ),
                      child: const Text(
                        'AI',
                        style: TextStyle(color: Colors.white, fontSize: 9.5, fontWeight: FontWeight.w900),
                      ),
                    ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

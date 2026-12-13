import 'package:flutter/material.dart';
import '../../l10n/app_localizations.dart';
import 'admin_users_screen.dart';
import 'admin_classes_screen.dart';
import 'admin_audit_log_screen.dart';
import 'admin_stats_screen.dart';
import '../../widgets/app_widgets.dart';
import '../../core/app_theme.dart';

class AdminHomeScreen extends StatelessWidget {
  const AdminHomeScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context)!;
    return Scaffold(
      appBar: gradientAppBar(title: Text(l10n.admin)),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Card(
            child: ListTile(
              leading: Container(
                width: 44,
                height: 44,
                decoration: BoxDecoration(gradient: AppGradients.brand, borderRadius: BorderRadius.circular(14)),
                child: const Icon(Icons.dashboard, color: Colors.white, size: 22),
              ),
              title: const Text('Dashboard Statistics'),
              subtitle: const Text('Overview of platform usage'),
              trailing: const Icon(Icons.chevron_right_rounded),
              onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const AdminStatsScreen())),
            ),
          ),
          Card(
            child: ListTile(
              leading: Container(
                width: 44,
                height: 44,
                decoration: BoxDecoration(gradient: AppGradients.ocean, borderRadius: BorderRadius.circular(14)),
                child: const Icon(Icons.people, color: Colors.white, size: 22),
              ),
              title: Text(l10n.userManagement),
              subtitle: const Text('Search, activate/deactivate, change roles'),
              trailing: const Icon(Icons.chevron_right_rounded),
              onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const AdminUsersScreen())),
            ),
          ),
          Card(
            child: ListTile(
              leading: Container(
                width: 44,
                height: 44,
                decoration: BoxDecoration(gradient: AppGradients.sunset, borderRadius: BorderRadius.circular(14)),
                child: const Icon(Icons.class_, color: Colors.white, size: 22),
              ),
              title: Text(l10n.classModeration),
              subtitle: const Text('View and deactivate classes'),
              trailing: const Icon(Icons.chevron_right_rounded),
              onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const AdminClassesScreen())),
            ),
          ),
          Card(
            child: ListTile(
              leading: Container(
                width: 44,
                height: 44,
                decoration: BoxDecoration(gradient: AppGradients.night, borderRadius: BorderRadius.circular(14)),
                child: const Icon(Icons.receipt_long, color: Colors.white, size: 22),
              ),
              title: Text(l10n.auditLog),
              subtitle: const Text('Every sensitive admin action, recorded'),
              trailing: const Icon(Icons.chevron_right_rounded),
              onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const AdminAuditLogScreen())),
            ),
          ),
        ],
      ),
    );
  }
}

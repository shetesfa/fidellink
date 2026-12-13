import 'package:flutter/material.dart';
import '../../core/api_client.dart';
import '../../widgets/app_widgets.dart';
import '../../core/app_theme.dart';

class NotificationsScreen extends StatefulWidget {
  const NotificationsScreen({super.key});

  @override
  State<NotificationsScreen> createState() => _NotificationsScreenState();
}

class _NotificationsScreenState extends State<NotificationsScreen> {
  final _api = ApiClient();
  List<dynamic> _notifications = [];
  bool _isLoading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() => _isLoading = true);
    final result = await _api.safeCall(() => _api.dio.get('/notifications'));
    if (result.success && result.data != null) {
      setState(() => _notifications = result.data!['data']['notifications']['data']);
    }
    setState(() => _isLoading = false);
  }

  Future<void> _markAllRead() async {
    await _api.safeCall(() => _api.dio.post('/notifications/read-all'));
    _load();
  }

  IconData _iconFor(String icon) {
    switch (icon) {
      case 'megaphone':
        return Icons.campaign;
      case 'clipboard':
        return Icons.assignment;
      case 'help-circle':
        return Icons.quiz;
      case 'check-circle':
        return Icons.check_circle;
      case 'video':
        return Icons.videocam;
      default:
        return Icons.notifications;
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: gradientAppBar(
        title: const Text('Notifications'),
        actions: [
          TextButton(
            style: TextButton.styleFrom(foregroundColor: Colors.white),
            onPressed: _markAllRead,
            child: const Text('Mark all read'),
          ),
        ],
      ),
      body: _isLoading
          ? const Center(child: CircularProgressIndicator())
          : RefreshIndicator(
              onRefresh: _load,
              child: _notifications.isEmpty
                  ? ListView(children: const [
                      SizedBox(
                        height: 420,
                        child: EmptyState(
                          icon: Icons.notifications_none_rounded,
                          message: 'No notifications yet.\nYou are all caught up!',
                        ),
                      ),
                    ])
                  : ListView.builder(
                      padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
                      itemCount: _notifications.length,
                      itemBuilder: (context, index) {
                        final n = _notifications[index];
                        final isRead = n['is_read'] == true;
                        final theme = Theme.of(context);
                        return Padding(
                          padding: const EdgeInsets.only(bottom: 10),
                          child: SoftCard(
                            radius: 20,
                            padding: const EdgeInsets.all(14),
                            onTap: () async {
                              await _api.safeCall(() => _api.dio.post('/notifications/${n['id']}/read'));
                              _load();
                            },
                            child: Row(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Container(
                                  width: 44,
                                  height: 44,
                                  decoration: BoxDecoration(
                                    gradient: isRead ? null : AppGradients.brand,
                                    color: isRead ? theme.colorScheme.primary.withValues(alpha: 0.1) : null,
                                    borderRadius: BorderRadius.circular(14),
                                  ),
                                  child: Icon(
                                    _iconFor(n['icon'] ?? 'bell'),
                                    color: isRead ? theme.textTheme.bodySmall?.color : Colors.white,
                                    size: 22,
                                  ),
                                ),
                                const SizedBox(width: 12),
                                Expanded(
                                  child: Column(
                                    crossAxisAlignment: CrossAxisAlignment.start,
                                    children: [
                                      Text(
                                        '${n['title']}',
                                        style: theme.textTheme.titleMedium?.copyWith(
                                          fontWeight: isRead ? FontWeight.w600 : FontWeight.w800,
                                          fontSize: 15,
                                        ),
                                      ),
                                      if ((n['body'] ?? '').toString().isNotEmpty) ...[
                                        const SizedBox(height: 3),
                                        Text('${n['body']}', style: theme.textTheme.bodySmall),
                                      ],
                                    ],
                                  ),
                                ),
                                if (!isRead)
                                  Container(
                                    margin: const EdgeInsets.only(top: 6, left: 8),
                                    width: 10,
                                    height: 10,
                                    decoration: const BoxDecoration(
                                      color: AppColors.rose,
                                      shape: BoxShape.circle,
                                    ),
                                  ),
                              ],
                            ),
                          ),
                        );
                      },
                    ),
            ),
    );
  }
}

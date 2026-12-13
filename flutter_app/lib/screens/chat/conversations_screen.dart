import 'package:flutter/material.dart';
import '../../core/api_client.dart';
import 'chat_screen.dart';
import 'create_group_dialog.dart';
import '../../core/app_theme.dart';
import '../../widgets/app_widgets.dart';

class ConversationsScreen extends StatefulWidget {
  const ConversationsScreen({super.key});

  @override
  State<ConversationsScreen> createState() => _ConversationsScreenState();
}

class _ConversationsScreenState extends State<ConversationsScreen> {
  final _api = ApiClient();
  List<dynamic> _conversations = [];
  bool _isLoading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() => _isLoading = true);
    final result = await _api.safeCall(() => _api.dio.get('/chat/conversations'));
    if (result.success && result.data != null) {
      final conversationsList = result.data!['conversations'] ?? result.data!['data']?['conversations'];
      if (conversationsList is List) {
        setState(() => _conversations = conversationsList);
      }
    }
    setState(() => _isLoading = false);
  }

  void _showJoinGroupDialog() {
    final codeController = TextEditingController();
    showDialog(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Join Group via Code'),
        content: TextField(
          controller: codeController,
          decoration: const InputDecoration(
            labelText: 'Group Join Code (e.g. GRP-XXXXXX)',
            border: OutlineInputBorder(),
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('Cancel')),
          ElevatedButton(
            onPressed: () async {
              if (codeController.text.trim().isNotEmpty) {
                final messenger = ScaffoldMessenger.of(context);
                final nav = Navigator.of(ctx);
                final result = await _api.safeCall(() => _api.dio.post('/chat/groups/join', data: {
                  'join_code': codeController.text.trim(),
                }));
                if (!mounted) return;
                nav.pop();
                messenger.showSnackBar(
                  SnackBar(content: Text(result.message)),
                );
                if (result.success) _load();
              }
            },
            child: const Text('Join Group'),
          ),
        ],
      ),
    );
  }

  void _showSearchUserDialog() {
    final queryController = TextEditingController();
    List<dynamic> searchResults = [];
    bool isSearching = false;

    showDialog(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (context, setDialogState) => AlertDialog(
          title: const Text('Search Users'),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(
                controller: queryController,
                decoration: InputDecoration(
                  labelText: 'Name or Username',
                  suffixIcon: IconButton(
                    icon: const Icon(Icons.search),
                    onPressed: () async {
                      if (queryController.text.trim().length >= 2) {
                        setDialogState(() => isSearching = true);
                        final result = await _api.safeCall(() => _api.dio.get('/search', queryParameters: {'query': queryController.text.trim()}));
                        if (result.success && result.data != null) {
                          setDialogState(() {
                            searchResults = result.data!['users'] ?? result.data!['data']?['users'] ?? [];
                          });
                        }
                        setDialogState(() => isSearching = false);
                      }
                    },
                  ),
                  border: const OutlineInputBorder(),
                ),
              ),
              const SizedBox(height: 12),
              if (isSearching) const CircularProgressIndicator(),
              if (!isSearching && searchResults.isNotEmpty)
                SizedBox(
                  height: 200,
                  width: double.maxFinite,
                  child: ListView.builder(
                    itemCount: searchResults.length,
                    itemBuilder: (context, index) {
                      final u = searchResults[index];
                      return ListTile(
                        leading: const CircleAvatar(child: Icon(Icons.person)),
                        title: Text('${u['first_name']} ${u['last_name']}'),
                        subtitle: Text(u['email'] ?? ''),
                        onTap: () {
                          Navigator.pop(ctx);
                          Navigator.of(context).push(
                            MaterialPageRoute(
                              builder: (_) => ChatScreen(
                                title: '${u['first_name']} ${u['last_name']}',
                                receiverId: u['id'],
                              ),
                            ),
                          ).then((_) => _load());
                        },
                      );
                    },
                  ),
                ),
            ],
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('Cancel')),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final directMessages = _conversations.where((c) => c['type'] == 'private').toList();
    final groupChats = _conversations.where((c) => c['type'] == 'group').toList();

    return DefaultTabController(
      length: 2,
      child: Scaffold(
        appBar: gradientAppBar(
          title: const Text('Messages & Groups'),
          actions: [
            IconButton(
              icon: const Icon(Icons.person_search_outlined),
              tooltip: 'Find Users',
              onPressed: _showSearchUserDialog,
            ),
            IconButton(
              icon: const Icon(Icons.vpn_key_outlined),
              tooltip: 'Join Group via Code',
              onPressed: _showJoinGroupDialog,
            ),
          ],
          bottom: gradientTabBar(
            tabs: const [
              Tab(icon: Icon(Icons.person_outline), text: 'Direct Messages'),
              Tab(icon: Icon(Icons.groups_outlined), text: 'Groups'),
            ],
          ),
        ),
        floatingActionButton: FloatingActionButton.extended(
          icon: const Icon(Icons.add_comment_outlined),
          label: const Text('New Chat / Group'),
          onPressed: () async {
            showModalBottomSheet(
              context: context,
              builder: (_) => SafeArea(
                child: Wrap(
                  children: [
                    ListTile(
                      leading: const Icon(Icons.person_add),
                      title: const Text('Search & Chat User'),
                      onTap: () {
                        Navigator.pop(context);
                        _showSearchUserDialog();
                      },
                    ),
                    ListTile(
                      leading: const Icon(Icons.group_add),
                      title: const Text('Create New Group'),
                      onTap: () async {
                        Navigator.pop(context);
                        final created = await showDialog<bool>(context: context, builder: (_) => const CreateGroupDialog());
                        if (created == true) _load();
                      },
                    ),
                    ListTile(
                      leading: const Icon(Icons.vpn_key),
                      title: const Text('Join Group via Code'),
                      onTap: () {
                        Navigator.pop(context);
                        _showJoinGroupDialog();
                      },
                    ),
                  ],
                ),
              ),
            );
          },
        ),
        body: _isLoading
            ? const Center(child: CircularProgressIndicator())
            : TabBarView(
                children: [
                  // Direct Messages Tab
                  RefreshIndicator(
                    onRefresh: _load,
                    child: directMessages.isEmpty
                        ? ListView(
                            children: [
                              SizedBox(
                                height: 420,
                                child: EmptyState(
                                  icon: Icons.chat_bubble_outline_rounded,
                                  message: 'No direct messages yet.\nSearch users to start chatting!',
                                  action: OutlinedButton.icon(
                                    onPressed: _showSearchUserDialog,
                                    icon: const Icon(Icons.person_search),
                                    label: const Text('Find People'),
                                  ),
                                ),
                              ),
                            ],
                          )
                        : ListView.builder(
                            padding: const EdgeInsets.fromLTRB(16, 12, 16, 96),
                            itemCount: directMessages.length,
                            itemBuilder: (context, index) {
                              final c = directMessages[index];
                              final name = '${c['user']['first_name']} ${c['user']['last_name']}';
                              final lastBody = c['last_message']?['body'] ?? '';
                              final unread = c['unread_count'] ?? 0;

                              return _ConversationTile(
                                name: name,
                                lastBody: '$lastBody',
                                unread: unread is int ? unread : int.tryParse('$unread') ?? 0,
                                isGroup: false,
                                onTap: () => Navigator.of(context)
                                    .push(MaterialPageRoute(
                                      builder: (_) => ChatScreen(
                                        title: name,
                                        receiverId: c['user']['id'],
                                      ),
                                    ))
                                    .then((_) => _load()),
                              );
                            },
                          ),
                  ),
                  // Group Chats Tab
                  RefreshIndicator(
                    onRefresh: _load,
                    child: groupChats.isEmpty
                        ? ListView(
                            children: [
                              SizedBox(
                                height: 420,
                                child: EmptyState(
                                  icon: Icons.groups_rounded,
                                  message: 'No group chats yet.\nJoin or create a group!',
                                  action: Wrap(
                                    spacing: 12,
                                    runSpacing: 8,
                                    alignment: WrapAlignment.center,
                                    children: [
                                      OutlinedButton.icon(
                                        onPressed: _showJoinGroupDialog,
                                        icon: const Icon(Icons.vpn_key),
                                        label: const Text('Join Code'),
                                      ),
                                      FilledButton.icon(
                                        onPressed: () async {
                                          final created = await showDialog<bool>(context: context, builder: (_) => const CreateGroupDialog());
                                          if (created == true) _load();
                                        },
                                        icon: const Icon(Icons.add),
                                        label: const Text('New Group'),
                                      ),
                                    ],
                                  ),
                                ),
                              ),
                            ],
                          )
                        : ListView.builder(
                            padding: const EdgeInsets.fromLTRB(16, 12, 16, 96),
                            itemCount: groupChats.length,
                            itemBuilder: (context, index) {
                              final c = groupChats[index];
                              final name = c['group']['name'];
                              final lastBody = c['last_message']?['body'] ?? '';
                              final unread = c['unread_count'] ?? 0;

                              return _ConversationTile(
                                name: '$name',
                                lastBody: '$lastBody',
                                unread: unread is int ? unread : int.tryParse('$unread') ?? 0,
                                isGroup: true,
                                onTap: () => Navigator.of(context)
                                    .push(MaterialPageRoute(
                                      builder: (_) => ChatScreen(
                                        title: name,
                                        groupId: c['group']['id'],
                                      ),
                                    ))
                                    .then((_) => _load()),
                              );
                            },
                          ),
                  ),
                ],
              ),
      ),
    );
  }
}

class _ConversationTile extends StatelessWidget {
  final String name;
  final String lastBody;
  final int unread;
  final bool isGroup;
  final VoidCallback onTap;
  const _ConversationTile({
    required this.name,
    required this.lastBody,
    required this.unread,
    required this.isGroup,
    required this.onTap,
  });

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: SoftCard(
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
        radius: 20,
        onTap: onTap,
        child: Row(
          children: [
            isGroup
                ? Container(
                    width: 50,
                    height: 50,
                    decoration: BoxDecoration(
                      gradient: AppGradients.ocean,
                      borderRadius: BorderRadius.circular(17),
                    ),
                    child: const Icon(Icons.groups_rounded, color: Colors.white),
                  )
                : GradientAvatar(label: name, size: 50),
            const SizedBox(width: 14),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    name,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: theme.textTheme.titleMedium?.copyWith(
                      fontWeight: unread > 0 ? FontWeight.w800 : FontWeight.w700,
                      fontSize: 15.5,
                    ),
                  ),
                  const SizedBox(height: 3),
                  Text(
                    lastBody.isEmpty ? 'No messages yet' : lastBody,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: theme.textTheme.bodySmall?.copyWith(
                      fontWeight: unread > 0 ? FontWeight.w600 : FontWeight.w400,
                    ),
                  ),
                ],
              ),
            ),
            if (unread > 0)
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 4),
                decoration: BoxDecoration(
                  gradient: AppGradients.brand,
                  borderRadius: BorderRadius.circular(20),
                ),
                child: Text(
                  '$unread',
                  style: const TextStyle(color: Colors.white, fontSize: 12, fontWeight: FontWeight.w800),
                ),
              ),
          ],
        ),
      ),
    );
  }
}

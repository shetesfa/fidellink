import 'package:dio/dio.dart';
import 'package:flutter/material.dart';

import '../../core/api_client.dart';

void showTextbookPage(BuildContext context, String url) {
  showDialog(
    context: context,
    builder: (ctx) => Dialog.fullscreen(
      child: Stack(children: [
        Positioned.fill(
          child: InteractiveViewer(
            maxScale: 5,
            child: Image.network(url, errorBuilder: (_, __, ___) => const Center(child: Text('ገፁ አልተጫነም።'))),
          ),
        ),
        SafeArea(child: CloseButton(onPressed: () => Navigator.pop(ctx))),
      ]),
    ),
  );
}

/// Higher grades are at the top, the roots (earlier grades) at the bottom.
/// Red: not understood yet. Orange: time to review. Green: holding.
class KnowledgeTreeScreen extends StatefulWidget {
  const KnowledgeTreeScreen({super.key});
  @override
  State<KnowledgeTreeScreen> createState() => _KnowledgeTreeScreenState();
}

class _KnowledgeTreeScreenState extends State<KnowledgeTreeScreen> {
  final _api = ApiClient();
  List<Map<String, dynamic>> _gaps = [];
  String? _error;
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Options get _slow => Options(receiveTimeout: const Duration(seconds: 150));

  Future<void> _load() async {
    final res = await _api.safeCall(() => _api.dio.get('/ai/textbook/learn/gaps'));
    if (!mounted) return;
    setState(() {
      _loading = false;
      if (res.success && res.data?['gaps'] is List) {
        _error = null;
        _gaps = (res.data!['gaps'] as List).map((e) => Map<String, dynamic>.from(e as Map)).toList();
      } else {
        _error = res.message.isNotEmpty ? res.message : 'ዛፉ አልተጫነም።';
      }
    });
  }

  Future<void> _review(Map<String, dynamic> gap) async {
    setState(() => _loading = true);
    final res = await _api.safeCall(
        () => _api.dio.post('/ai/textbook/learn/gaps/${gap['id']}/review', options: _slow));
    if (!mounted) return;
    setState(() => _loading = false);
    final data = res.data;
    if (!res.success || data == null || data['options'] is! List) {
      _say(res.message.isNotEmpty ? res.message : 'አልተሳካም።');
      return;
    }

    final options = (data['options'] as List).map((e) => e.toString()).toList();
    final choice = await showDialog<int>(
      context: context,
      builder: (ctx) => SimpleDialog(
        title: Text(data['question'].toString()),
        children: [
          for (var i = 0; i < options.length; i++)
            SimpleDialogOption(onPressed: () => Navigator.pop(ctx, i), child: Text(options[i])),
        ],
      ),
    );
    if (choice == null || !mounted) return;

    final answer = await _api.safeCall(
        () => _api.dio.post('/ai/textbook/learn/gaps/${gap['id']}/answer', data: {'choice': choice}));
    if (!mounted) return;
    if (answer.success && answer.data != null) {
      final ok = answer.data!['correct'] == true;
      _say('${ok ? 'ትክክል! 🌿' : 'አልተሳካም፤ ገፁን እንደገና አንብብ።'}\n${answer.data!['explanation'] ?? ''}');
    } else {
      _say(answer.message);
    }
    await _load();
  }

  void _say(String message) {
    showDialog(
      context: context,
      builder: (ctx) => AlertDialog(
        content: SingleChildScrollView(child: Text(message)),
        actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('እሺ'))],
      ),
    );
  }

  Widget _leaf(Map<String, dynamic> gap) {
    final status = gap['status'];
    final (color, icon, label) = switch (status) {
      'open' => (Colors.red, Icons.error_outline, 'አልገባኝም'),
      'due' => (Colors.orange, Icons.schedule, 'የክለሳ ጊዜ ደርሷል'),
      'mastered' => (Colors.green.shade800, Icons.verified, 'ተረድቻለሁ'),
      _ => (Colors.green, Icons.eco, 'በኋላ ይከለሳል'),
    };
    return Card(
      shape: RoundedRectangleBorder(
        side: BorderSide(color: color, width: 2),
        borderRadius: BorderRadius.circular(14),
      ),
      child: ListTile(
        leading: Icon(icon, color: color),
        title: Text('${gap['topic']}'),
        subtitle: Text('${gap['subject']} · $label'),
        trailing: gap['image_url'] == null
            ? null
            : IconButton(
                icon: const Icon(Icons.menu_book),
                tooltip: 'ገፁን ክፈት',
                onPressed: () => showTextbookPage(context, gap['image_url'].toString()),
              ),
        onTap: (status == 'open' || status == 'due') && !_loading ? () => _review(gap) : null,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final grades = _gaps.map((g) => g['grade'] as int).toSet().toList()..sort((a, b) => b - a);
    return Scaffold(
      appBar: AppBar(title: const Text('የእውቀት ዛፌ 🌳')),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            if (_loading) const LinearProgressIndicator(),
            if (_error != null) Text(_error!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
            if (!_loading && _error == null && _gaps.isEmpty)
              const Text('ዛፍህ ገና ባዶ ነው። ጥያቄ ፎቶ አንስተህ "ሥሩን ፈልግ" የሚለውን ተጫን።'),
            if (_gaps.isNotEmpty) const Text('ቀይ ወይም ብርቱካናማውን ነክተህ ራስህን ፈትን።'),
            for (final grade in grades)
              Container(
                // The trunk that joins the grades.
                decoration: const BoxDecoration(
                  border: Border(left: BorderSide(color: Color(0xFF8D6E63), width: 6)),
                ),
                padding: const EdgeInsets.fromLTRB(14, 12, 0, 4),
                child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                  Text('$gradeኛ ክፍል', style: Theme.of(context).textTheme.titleMedium),
                  for (final gap in _gaps.where((g) => g['grade'] == grade)) _leaf(gap),
                ]),
              ),
          ],
        ),
      ),
    );
  }
}

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_markdown/flutter_markdown.dart';

import '../../core/api_client.dart';
import 'knowledge_tree_screen.dart';

/// Walks down through the earlier ideas behind a question until it finds the weak one.
class RootCheckScreen extends StatefulWidget {
  final String sessionId;
  const RootCheckScreen({super.key, required this.sessionId});
  @override
  State<RootCheckScreen> createState() => _RootCheckScreenState();
}

class _RootCheckScreenState extends State<RootCheckScreen> {
  final _api = ApiClient();
  Map<String, dynamic>? _data;
  String? _error;
  bool _loading = false;

  @override
  void initState() {
    super.initState();
    _call('/ai/textbook/learn/root', {'session_id': widget.sessionId});
  }

  Future<void> _call(String path, Map<String, dynamic> body) async {
    setState(() {
      _loading = true;
      _error = null;
    });
    final res = await _api.safeCall(() => _api.dio.post(path,
        data: body, options: Options(receiveTimeout: const Duration(seconds: 150))));
    if (!mounted) return;
    setState(() {
      _loading = false;
      if (res.success && res.data != null) {
        _data = res.data;
      } else {
        _error = res.message.isNotEmpty ? res.message : 'አልተሳካም። እንደገና ሞክር።';
      }
    });
  }

  List<Widget> _question(Map<String, dynamic> d) {
    final options = (d['options'] as List).map((e) => e.toString()).toList();
    return [
      Text('${d['grade']}ኛ ክፍል · ${d['topic']}', style: Theme.of(context).textTheme.titleMedium),
      const SizedBox(height: 12),
      MarkdownBody(data: d['question'].toString()),
      const SizedBox(height: 12),
      for (var i = 0; i < options.length; i++)
        Padding(
          padding: const EdgeInsets.only(bottom: 8),
          child: OutlinedButton(
            onPressed: _loading
                ? null
                : () => _call('/ai/textbook/learn/root/answer', {'root_id': d['root_id'], 'choice': i}),
            child: Align(alignment: Alignment.centerLeft, child: Text(options[i])),
          ),
        ),
    ];
  }

  List<Widget> _result(Map<String, dynamic> d) {
    final gap = Map<String, dynamic>.from(d['gap'] as Map);
    final explanation = d['explanation']?.toString() ?? '';
    return [
      Text(
        d['found_below'] == true ? 'ሥሩ ተገኘ፦' : 'መሠረትህ ደህና ነው። ማጠንከር ያለብህ፦',
        style: Theme.of(context).textTheme.titleLarge,
      ),
      const SizedBox(height: 8),
      Text('${gap['grade']}ኛ ክፍል · ${gap['subject']} · ${gap['topic']}'),
      if (explanation.isNotEmpty) ...[const SizedBox(height: 12), MarkdownBody(data: explanation)],
      const SizedBox(height: 12),
      if (gap['image_url'] != null)
        OutlinedButton.icon(
          onPressed: () => showTextbookPage(context, gap['image_url'].toString()),
          icon: const Icon(Icons.menu_book),
          label: Text(gap['printed_page'] != null ? 'ገፅ ${gap['printed_page']} አንብብ' : 'ገፁን አንብብ'),
        )
      else
        const Text('ለዚህ ርዕስ የመፅሃፍ ገፅ አልተገኘም።'),
      const SizedBox(height: 8),
      FilledButton.icon(
        onPressed: () => Navigator.of(context).pushReplacement(
            MaterialPageRoute(builder: (_) => const KnowledgeTreeScreen())),
        icon: const Icon(Icons.park),
        label: const Text('የእውቀት ዛፌን አሳየኝ'),
      ),
    ];
  }

  @override
  Widget build(BuildContext context) {
    final d = _data;
    return Scaffold(
      appBar: AppBar(title: const Text('የስህተት ሥር ፍለጋ')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          if (d != null) ...(d['done'] == true ? _result(d) : _question(d)),
          if (_error != null)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: Text(_error!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
            ),
          if (_loading)
            const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
        ],
      ),
    );
  }
}

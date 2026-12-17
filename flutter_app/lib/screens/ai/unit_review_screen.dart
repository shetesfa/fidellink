import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_markdown/flutter_markdown.dart';

import '../../core/api_client.dart';

/// Full-unit review: the whole unit, part by part (about 6 book pages each).
/// Every part explains the main ideas, the book's examples step by step,
/// how to work the exercises, common mistakes and a short self-check.
class UnitReviewScreen extends StatefulWidget {
  final int grade;
  final String subject;
  final int unit;
  final String language;

  const UnitReviewScreen({
    super.key,
    required this.grade,
    required this.subject,
    required this.unit,
    this.language = 'am',
  });

  @override
  State<UnitReviewScreen> createState() => _UnitReviewScreenState();
}

class _UnitReviewScreenState extends State<UnitReviewScreen> {
  final _api = ApiClient();

  Map<String, dynamic>? _outline;
  final Map<int, String> _reviews = {};
  final Set<int> _finished = {};
  int? _current; // part number being read, null = the list of parts
  bool _loading = true;
  String? _error;

  bool get _am => widget.language == 'am';

  // The AI writes a long answer for 6 pages, so wait longer than usual.
  Options get _slow => Options(receiveTimeout: const Duration(seconds: 150));

  Map<String, dynamic> get _body => {
        'grade': widget.grade,
        'subject': widget.subject,
        'unit': widget.unit,
        'language': widget.language,
      };

  @override
  void initState() {
    super.initState();
    _loadOutline();
  }

  Future<void> _loadOutline() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    final res = await _api.safeCall(
      () => _api.dio.post('/ai/textbook/unit/outline', data: _body),
    );
    if (!mounted) return;
    if (res.success && res.data?['data'] is Map) {
      setState(() {
        _outline = Map<String, dynamic>.from(res.data!['data'] as Map);
        _loading = false;
      });
    } else {
      setState(() {
        _error = res.message.isNotEmpty
            ? res.message
            : (_am ? 'ምዕራፉን መክፈት አልተቻለም።' : 'Could not open the unit.');
        _loading = false;
      });
    }
  }

  Future<void> _openPart(int part) async {
    setState(() {
      _current = part;
      _error = null;
    });
    if (_reviews.containsKey(part)) return;

    setState(() => _loading = true);
    final res = await _api.safeCall(
      () => _api.dio.post(
        '/ai/textbook/unit/part',
        data: {..._body, 'part': part},
        options: _slow,
      ),
    );
    if (!mounted) return;
    final review = res.data?['data'] is Map ? (res.data!['data'] as Map)['review'] : null;
    if (res.success && review is String && review.isNotEmpty) {
      setState(() {
        _reviews[part] = review;
        _loading = false;
      });
    } else {
      setState(() {
        _error = res.message.isNotEmpty
            ? res.message
            : (_am ? 'ይህን ክፍል መክፈት አልተቻለም። እንደገና ሞክር።' : 'Could not open this part. Try again.');
        _loading = false;
      });
    }
  }

  int get _totalParts => (_outline?['total_parts'] as num?)?.toInt() ?? 0;

  String _pagesLabel(Map<dynamic, dynamic> pages) {
    final a = pages['from_label'];
    final b = pages['to_label'];
    return _am ? 'ገጽ $a–$b' : 'Pages $a–$b';
  }

  @override
  Widget build(BuildContext context) {
    final title = _am ? 'ምዕራፍ ${widget.unit} ክለሳ' : 'Unit ${widget.unit} review';
    return PopScope(
      canPop: _current == null,
      onPopInvokedWithResult: (didPop, _) {
        // From a part, the back button returns to the list of parts first.
        if (!didPop && _current != null) setState(() => _current = null);
      },
      child: Scaffold(
        appBar: AppBar(
          title: Text('$title · ${widget.subject}'),
          leading: _current == null
              ? null
              : IconButton(
                  icon: const Icon(Icons.arrow_back),
                  onPressed: () => setState(() => _current = null),
                ),
        ),
        body: SafeArea(child: _buildBody(context)),
      ),
    );
  }

  Widget _buildBody(BuildContext context) {
    if (_outline == null) {
      if (_loading) return const Center(child: CircularProgressIndicator());
      return _errorView(_loadOutline);
    }
    return _current == null ? _partsList(context) : _partView(context, _current!);
  }

  Widget _errorView(VoidCallback retry) {
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(24),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(_error ?? '', textAlign: TextAlign.center),
            const SizedBox(height: 16),
            FilledButton(onPressed: retry, child: Text(_am ? 'እንደገና ሞክር' : 'Try again')),
          ],
        ),
      ),
    );
  }

  Widget _partsList(BuildContext context) {
    final o = _outline!;
    final parts = (o['parts'] as List?) ?? const [];
    final pages = Map<dynamic, dynamic>.from(o['pages'] as Map);
    final title = (o['title'] as String?) ?? '';
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        Text(
          title.isNotEmpty ? title : (_am ? 'ምዕራፍ ${widget.unit}' : 'Unit ${widget.unit}'),
          style: Theme.of(context).textTheme.titleLarge,
        ),
        const SizedBox(height: 4),
        Text(
          _am
              ? '${_pagesLabel(pages)} · ${o['page_count']} ገጾች · $_totalParts ክፍሎች'
              : '${_pagesLabel(pages)} · ${o['page_count']} pages · $_totalParts parts',
        ),
        if (o['capped'] == true) ...[
          const SizedBox(height: 8),
          Text(
            _am
                ? 'ምዕራፉ በጣም ረጅም ስለሆነ የመጀመሪያዎቹ ገጾች ብቻ ተካተዋል።'
                : 'This unit is very long, so only its first pages are included.',
            style: const TextStyle(color: Colors.orange),
          ),
        ],
        const SizedBox(height: 8),
        Text(_am
            ? 'ክፍል በክፍል አንብብ። እያንዳንዱ ክፍል፦ ዋና ሃሳቦች፣ የመጽሐፉ ምሳሌዎች፣ ልምምዶች፣ የተለመዱ ስህተቶች እና የራስ ፈተና ይዟል።'
            : 'Read it part by part. Each part has the main ideas, the book\'s examples, the exercises, common mistakes and a self-check.'),
        const SizedBox(height: 16),
        for (final p in parts) _partCard(context, Map<String, dynamic>.from(p as Map)),
      ],
    );
  }

  Widget _partCard(BuildContext context, Map<String, dynamic> p) {
    final n = (p['part'] as num).toInt();
    final examples = (p['examples'] as List?)?.join(', ') ?? '';
    final exercises = (p['exercises'] as List?)?.join(', ') ?? '';
    final done = _finished.contains(n);
    final details = [
      if (examples.isNotEmpty) '${_am ? 'ምሳሌ' : 'Example'} $examples',
      if (exercises.isNotEmpty) '${_am ? 'ልምምድ' : 'Exercise'} $exercises',
    ].join(' · ');
    return Card(
      margin: const EdgeInsets.only(bottom: 10),
      child: ListTile(
        leading: CircleAvatar(
          backgroundColor: done ? Colors.green : null,
          child: done ? const Icon(Icons.check, color: Colors.white) : Text('$n'),
        ),
        title: Text(
          '${_am ? 'ክፍል' : 'Part'} $n · ${_pagesLabel(Map<dynamic, dynamic>.from(p['pages'] as Map))}',
        ),
        subtitle: details.isEmpty ? null : Text(details),
        trailing: _reviews.containsKey(n) ? const Icon(Icons.bookmark_added_outlined) : const Icon(Icons.chevron_right),
        onTap: () => _openPart(n),
      ),
    );
  }

  Widget _partView(BuildContext context, int part) {
    if (_loading) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const CircularProgressIndicator(),
              const SizedBox(height: 16),
              Text(
                _am ? 'ክፍል $part ያሉትን ሁሉንም ገጾች እያነበብኩ ነው… (እስከ 1 ደቂቃ ሊፈጅ ይችላል)' : 'Reading every page of part $part… (up to a minute)',
                textAlign: TextAlign.center,
              ),
            ],
          ),
        ),
      );
    }
    final review = _reviews[part];
    if (review == null) return _errorView(() => _openPart(part));

    final hasNext = part < _totalParts;
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        Text(
          _am ? 'ክፍል $part ከ$_totalParts' : 'Part $part of $_totalParts',
          style: Theme.of(context).textTheme.labelLarge,
        ),
        const SizedBox(height: 8),
        MarkdownBody(data: review, selectable: true),
        const SizedBox(height: 24),
        FilledButton.icon(
          icon: Icon(hasNext ? Icons.arrow_forward : Icons.check),
          label: Text(hasNext
              ? (_am ? 'ገብቶኛል፣ ቀጣይ ክፍል' : 'Got it, next part')
              : (_am ? 'ምዕራፉን ጨረስኩ' : 'Finish the unit')),
          onPressed: () {
            setState(() => _finished.add(part));
            if (hasNext) {
              _openPart(part + 1);
            } else {
              setState(() => _current = null);
            }
          },
        ),
        const SizedBox(height: 8),
        OutlinedButton(
          onPressed: () => setState(() => _current = null),
          child: Text(_am ? 'ወደ ክፍሎች ዝርዝር' : 'Back to the parts'),
        ),
      ],
    );
  }
}

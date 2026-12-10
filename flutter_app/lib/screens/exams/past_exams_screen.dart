import 'dart:async';
import 'dart:convert';
import 'package:flutter/material.dart';
import '../../core/api_client.dart';
import '../../core/local_database.dart';

class PastExamsScreen extends StatefulWidget {
  const PastExamsScreen({super.key});

  @override
  State<PastExamsScreen> createState() => _PastExamsScreenState();
}

class _PastExamsScreenState extends State<PastExamsScreen> {
  final _api = ApiClient();

  static const _downloadedIndexKey = 'fidellink_downloaded_exams_v1';

  int? _selectedGrade; // null = All, 6, 8, 12
  int? _selectedYear; // null = All, 2015..2018
  bool _downloadedOnly = false;
  bool _loading = true;
  String? _error;
  List<Map<String, dynamic>> _exams = [];

  Map<String, Map<String, dynamic>> _downloadedIndex = {};
  final Set<int> _downloadingIds = {};

  @override
  void initState() {
    super.initState();
    _init();
  }

  Future<void> _init() async {
    await _loadDownloadedIndex();
    await _loadExams();
  }

  String _storageKey(int id) => 'fidellink_exam_data_$id';

  Future<void> _loadDownloadedIndex() async {
    try {
      final raw = await LocalDatabase.getCache(_downloadedIndexKey);
      if (raw != null && raw.isNotEmpty) {
        final decoded = jsonDecode(raw);
        if (decoded is Map) {
          _downloadedIndex = decoded.map(
            (k, v) => MapEntry(k.toString(), Map<String, dynamic>.from(v as Map)),
          );
        }
      }
    } catch (_) {}
    if (mounted) setState(() {});
  }

  Future<void> _saveDownloadedIndex() async {
    await LocalDatabase.putCache(_downloadedIndexKey, jsonEncode(_downloadedIndex));
  }

  Future<void> _loadExams() async {
    setState(() {
      _loading = true;
      _error = null;
    });

    final res = await _api.safeCall(() => _api.dio.get(
          '/exams',
          queryParameters: {
            if (_selectedGrade != null) 'grade': _selectedGrade,
            if (_selectedYear != null) 'year': _selectedYear,
          },
        ));

    if (!mounted) return;
    if (res.success && res.data?['exams'] is List) {
      final list = (res.data!['exams'] as List)
          .map((e) => Map<String, dynamic>.from(e as Map))
          .toList();
      setState(() {
        _exams = list;
        _loading = false;
      });
    } else {
      setState(() {
        _loading = false;
        _exams = _downloadedIndex.values.toList();
        _error = _exams.isEmpty
            ? (res.message.isNotEmpty ? res.message : 'Failed to load exams.')
            : null;
      });
    }
  }

  Future<void> _downloadExam(Map<String, dynamic> exam) async {
    final id = (exam['id'] as num).toInt();
    if (_downloadingIds.contains(id)) return;
    setState(() => _downloadingIds.add(id));

    final res = await _api.safeCall(() => _api.dio.get('/exams/$id/download'));
    if (!mounted) return;

    if (res.success && res.data?['questions'] is List) {
      await LocalDatabase.putCache(_storageKey(id), jsonEncode(res.data));
      _downloadedIndex[id.toString()] = {
        ...exam,
        'downloaded_at': DateTime.now().toIso8601String(),
      };
      await _saveDownloadedIndex();
      if (!mounted) return;
      setState(() => _downloadingIds.remove(id));
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text('${exam['title']} downloaded. Ready for offline practice!'),
          backgroundColor: const Color(0xFF059669),
        ),
      );
    } else {
      setState(() => _downloadingIds.remove(id));
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(res.message.isNotEmpty ? res.message : 'Download failed.'),
          backgroundColor: Colors.red.shade700,
        ),
      );
    }
  }

  Future<void> _deleteExam(Map<String, dynamic> exam) async {
    final id = (exam['id'] as num).toInt();
    await LocalDatabase.putCache(_storageKey(id), '');
    _downloadedIndex.remove(id.toString());
    await _saveDownloadedIndex();
    if (!mounted) return;
    setState(() {});
  }

  Future<void> _startDownloadedExam(Map<String, dynamic> exam) async {
    final id = (exam['id'] as num).toInt();
    final raw = await LocalDatabase.getCache(_storageKey(id));
    if (raw == null || raw.isEmpty) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Please download this exam first.')),
      );
      return;
    }

    try {
      final decoded = jsonDecode(raw) as Map<String, dynamic>;
      final questions = (decoded['questions'] as List? ?? [])
          .map((e) => Map<String, dynamic>.from(e as Map))
          .toList();
      if (!mounted) return;
      Navigator.of(context).push(
        MaterialPageRoute(
          builder: (_) => _TakePastExamScreen(
            exam: exam,
            questions: questions,
          ),
        ),
      );
    } catch (_) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Could not open exam. Try re-downloading.')),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final displayed = _downloadedOnly
        ? _downloadedIndex.values.where((e) {
            if (_selectedGrade != null && (e['grade'] as num?)?.toInt() != _selectedGrade) return false;
            if (_selectedYear != null && (e['year_ec'] as num?)?.toInt() != _selectedYear) return false;
            return true;
          }).toList()
        : _exams;

    return Scaffold(
      appBar: AppBar(
        title: const Text('Past National & Model Exams'),
        backgroundColor: const Color(0xFF7C3AED),
        foregroundColor: Colors.white,
        actions: [
          FilterChip(
            label: Text(
              'Downloaded (${_downloadedIndex.length})',
              style: TextStyle(
                color: _downloadedOnly ? Colors.white : Colors.white70,
                fontSize: 12,
              ),
            ),
            selected: _downloadedOnly,
            selectedColor: const Color(0xFF059669),
            backgroundColor: Colors.white.withValues(alpha: 0.15),
            side: BorderSide.none,
            onSelected: (v) => setState(() => _downloadedOnly = v),
          ),
          IconButton(icon: const Icon(Icons.refresh), onPressed: _loadExams),
        ],
      ),
      body: Column(
        children: [
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
            color: Theme.of(context).colorScheme.surfaceContainerHighest.withValues(alpha: 0.4),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                SingleChildScrollView(
                  scrollDirection: Axis.horizontal,
                  child: Row(
                    children: [
                      for (final g in [null, 6, 8, 12])
                        Padding(
                          padding: const EdgeInsets.only(right: 6),
                          child: ChoiceChip(
                            label: Text(g == null ? 'All Grades' : 'Grade $g'),
                            selected: _selectedGrade == g,
                            onSelected: (_) {
                              setState(() => _selectedGrade = g);
                              _loadExams();
                            },
                          ),
                        ),
                    ],
                  ),
                ),
                const SizedBox(height: 6),
                SingleChildScrollView(
                  scrollDirection: Axis.horizontal,
                  child: Row(
                    children: [
                      for (final y in [null, 2015, 2016, 2017, 2018])
                        Padding(
                          padding: const EdgeInsets.only(right: 6),
                          child: FilterChip(
                            label: Text(y == null ? 'All Years' : '$y E.C.'),
                            selected: _selectedYear == y,
                            onSelected: (_) {
                              setState(() => _selectedYear = y);
                              _loadExams();
                            },
                          ),
                        ),
                    ],
                  ),
                ),
              ],
            ),
          ),
          Expanded(
            child: _loading
                ? const Center(child: CircularProgressIndicator())
                : _error != null
                    ? Center(
                        child: Column(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            Text(_error!),
                            const SizedBox(height: 8),
                            FilledButton(onPressed: _loadExams, child: const Text('Retry')),
                          ],
                        ),
                      )
                    : displayed.isEmpty
                        ? const Center(child: Text('No exams found for this filter.'))
                        : ListView.builder(
                            padding: const EdgeInsets.all(12),
                            itemCount: displayed.length,
                            itemBuilder: (_, i) {
                              final ex = displayed[i];
                              final id = (ex['id'] as num).toInt();
                              final isDownloaded = _downloadedIndex.containsKey(id.toString());
                              final isDownloading = _downloadingIds.contains(id);
                              final isReal = ex['exam_type'] == 'real';

                              return Card(
                                child: ListTile(
                                  leading: CircleAvatar(
                                    backgroundColor: isReal
                                        ? const Color(0xFF7C3AED).withValues(alpha: 0.15)
                                        : const Color(0xFF0891B2).withValues(alpha: 0.15),
                                    child: Text(
                                      'G${ex['grade']}',
                                      style: TextStyle(
                                        fontWeight: FontWeight.bold,
                                        color: isReal ? const Color(0xFF7C3AED) : const Color(0xFF0891B2),
                                        fontSize: 12,
                                      ),
                                    ),
                                  ),
                                  title: Text(
                                    (ex['title'] ?? '').toString(),
                                    style: const TextStyle(fontWeight: FontWeight.w600),
                                  ),
                                  subtitle: Text(
                                    '${ex['total_questions']} questions · ${ex['time_limit_minutes']} min'
                                    '${ex['has_answers'] == 1 ? ' · With Answer Key' : ''}'
                                    '${isDownloaded ? ' · Downloaded' : ''}',
                                  ),
                                  trailing: isDownloading
                                      ? const SizedBox(
                                          width: 24,
                                          height: 24,
                                          child: CircularProgressIndicator(strokeWidth: 2.5),
                                        )
                                      : isDownloaded
                                          ? Row(
                                              mainAxisSize: MainAxisSize.min,
                                              children: [
                                                FilledButton(
                                                  onPressed: () => _startDownloadedExam(ex),
                                                  child: const Text('Start'),
                                                ),
                                                IconButton(
                                                  icon: const Icon(Icons.delete_outline, color: Colors.red),
                                                  onPressed: () => _deleteExam(ex),
                                                ),
                                              ],
                                            )
                                          : OutlinedButton.icon(
                                              icon: const Icon(Icons.download_rounded, size: 18),
                                              label: const Text('Download'),
                                              onPressed: () => _downloadExam(ex),
                                            ),
                                  onTap: () {
                                    if (isDownloaded) {
                                      _startDownloadedExam(ex);
                                    } else if (!isDownloading) {
                                      _downloadExam(ex);
                                    }
                                  },
                                ),
                              );
                            },
                          ),
          ),
        ],
      ),
    );
  }
}

class _TakePastExamScreen extends StatefulWidget {
  final Map<String, dynamic> exam;
  final List<Map<String, dynamic>> questions;

  const _TakePastExamScreen({required this.exam, required this.questions});

  @override
  State<_TakePastExamScreen> createState() => _TakePastExamScreenState();
}

class _TakePastExamScreenState extends State<_TakePastExamScreen> {
  final Map<int, String> _answers = {};
  Timer? _timer;
  int _remainingSeconds = 0;
  bool _submitted = false;
  int _score = 0;
  int _gradable = 0;

  @override
  void initState() {
    super.initState();
    final mins = (widget.exam['time_limit_minutes'] as num?)?.toInt() ?? 120;
    _remainingSeconds = mins * 60;
    _timer = Timer.periodic(const Duration(seconds: 1), (_) {
      if (!mounted) return;
      if (_remainingSeconds > 0) {
        setState(() => _remainingSeconds--);
      } else {
        _submit();
      }
    });
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  void _submit() {
    if (_submitted) return;
    _timer?.cancel();

    var score = 0;
    var gradable = 0;
    for (final q in widget.questions) {
      final qNum = (q['question_number'] as num).toInt();
      final correct = q['correct_answer']?.toString().trim().toUpperCase();
      if (correct != null && correct.isNotEmpty) {
        gradable++;
        if (_answers[qNum]?.toUpperCase() == correct) {
          score++;
        }
      }
    }

    setState(() {
      _submitted = true;
      _score = score;
      _gradable = gradable;
    });
  }

  String _formatTime(int sec) {
    final m = sec ~/ 60;
    final s = sec % 60;
    return '${m.toString().padLeft(2, '0')}:${s.toString().padLeft(2, '0')}';
  }

  @override
  Widget build(BuildContext context) {
    final pct = _gradable > 0 ? ((_score / _gradable) * 100).round() : 0;

    return Scaffold(
      appBar: AppBar(
        title: Text(
          (widget.exam['title'] ?? 'Exam').toString(),
          style: const TextStyle(fontSize: 15),
        ),
        backgroundColor: const Color(0xFF7C3AED),
        foregroundColor: Colors.white,
        actions: [
          if (!_submitted)
            Center(
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 12),
                child: Text(
                  _formatTime(_remainingSeconds),
                  style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
                ),
              ),
            ),
        ],
      ),
      body: Column(
        children: [
          if (_submitted)
            Container(
              width: double.infinity,
              padding: const EdgeInsets.all(16),
              color: pct >= 50 ? const Color(0xFFD1FAE5) : const Color(0xFFFEE2E2),
              child: Column(
                children: [
                  Text(
                    _gradable > 0 ? 'Score: $_score / $_gradable ($pct%)' : 'Exam Completed',
                    style: TextStyle(
                      fontSize: 20,
                      fontWeight: FontWeight.bold,
                      color: pct >= 50 ? const Color(0xFF065F46) : const Color(0xFF991B1B),
                    ),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    'Answered ${_answers.length} of ${widget.questions.length} questions',
                    style: const TextStyle(fontSize: 13),
                  ),
                ],
              ),
            ),
          Expanded(
            child: ListView.builder(
              padding: const EdgeInsets.all(12),
              itemCount: widget.questions.length,
              itemBuilder: (_, i) {
                final q = widget.questions[i];
                final qNum = (q['question_number'] as num).toInt();
                final selected = _answers[qNum];
                final correct = q['correct_answer']?.toString().trim().toUpperCase();
                final explanation = q['explanation']?.toString().trim();

                return Card(
                  margin: const EdgeInsets.only(bottom: 12),
                  child: Padding(
                    padding: const EdgeInsets.all(14),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          '$qNum. ${q['question_text']}',
                          style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 15),
                        ),
                        const SizedBox(height: 10),
                        for (final entry in [
                          ('A', q['option_a']),
                          ('B', q['option_b']),
                          ('C', q['option_c']),
                          ('D', q['option_d']),
                        ])
                          if (entry.$2 != null && entry.$2.toString().trim().isNotEmpty)
                            _buildOptionTile(qNum, entry.$1, entry.$2.toString(), selected, correct),
                        if (_submitted && explanation != null && explanation.isNotEmpty) ...[
                          const SizedBox(height: 8),
                          Container(
                            width: double.infinity,
                            padding: const EdgeInsets.all(10),
                            decoration: BoxDecoration(
                              color: const Color(0xFFEDE9FE),
                              borderRadius: BorderRadius.circular(8),
                            ),
                            child: Text(
                              'Explanation: $explanation',
                              style: const TextStyle(fontSize: 13, color: Color(0xFF4C1D95)),
                            ),
                          ),
                        ],
                      ],
                    ),
                  ),
                );
              },
            ),
          ),
        ],
      ),
      bottomNavigationBar: _submitted
          ? null
          : SafeArea(
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: FilledButton(
                  style: FilledButton.styleFrom(
                    backgroundColor: const Color(0xFF7C3AED),
                    padding: const EdgeInsets.symmetric(vertical: 14),
                  ),
                  onPressed: _submit,
                  child: Text('Submit Exam (${_answers.length}/${widget.questions.length} answered)'),
                ),
              ),
            ),
    );
  }

  Widget _buildOptionTile(
    int qNum,
    String letter,
    String text,
    String? selected,
    String? correct,
  ) {
    final isSelected = selected == letter;
    Color? tileColor;
    if (_submitted && correct != null && correct.isNotEmpty) {
      if (letter == correct) {
        tileColor = const Color(0xFFD1FAE5);
      } else if (isSelected && letter != correct) {
        tileColor = const Color(0xFFFEE2E2);
      }
    } else if (isSelected) {
      tileColor = const Color(0xFFEDE9FE);
    }

    return Container(
      margin: const EdgeInsets.only(bottom: 6),
      decoration: BoxDecoration(
        color: tileColor,
        borderRadius: BorderRadius.circular(10),
        border: Border.all(
          color: isSelected ? const Color(0xFF7C3AED) : Colors.grey.shade300,
        ),
      ),
      child: InkWell(
        borderRadius: BorderRadius.circular(10),
        onTap: _submitted ? null : () => setState(() => _answers[qNum] = letter),
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
          child: Row(
            children: [
              CircleAvatar(
                radius: 13,
                backgroundColor: isSelected ? const Color(0xFF7C3AED) : Colors.grey.shade200,
                child: Text(
                  letter,
                  style: TextStyle(
                    fontSize: 12,
                    fontWeight: FontWeight.bold,
                    color: isSelected ? Colors.white : Colors.black87,
                  ),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(child: Text(text, style: const TextStyle(fontSize: 14))),
            ],
          ),
        ),
      ),
    );
  }
}

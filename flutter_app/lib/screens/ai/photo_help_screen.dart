import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_markdown/flutter_markdown.dart';
import 'package:image_picker/image_picker.dart';

import '../../core/api_client.dart';
import 'knowledge_tree_screen.dart';
import 'root_check_screen.dart';

/// Take a photo of a question, then climb the hint ladder:
/// hint -> textbook page -> similar example -> full solution.
class PhotoHelpScreen extends StatefulWidget {
  const PhotoHelpScreen({super.key});
  @override
  State<PhotoHelpScreen> createState() => _PhotoHelpScreenState();
}

class _PhotoHelpScreenState extends State<PhotoHelpScreen> {
  // Subjects follow the chosen grade: grades 1-6 learn in Amharic (names
  // shown in Amharic), grades 7-8 have General Science and Social Studies
  // (no Physics/Chemistry/Biology), grades 9-12 have them separately.
  // The list comes from the grade's books; this curriculum list is the
  // fallback until it loads.
  static const _subjectOrder = [
    'Amharic', 'Mathematics', 'English', 'General Science', 'Physics',
    'Chemistry', 'Biology', 'Social Studies', 'History', 'Geography',
    'Economics', 'Citizenship', 'Information Technology', 'Agriculture',
    'Arts', 'Career & Technical Education', 'Physical Education',
  ];

  static const _amharicSubjectLabels = {
    'Amharic': 'አማርኛ',
    'Mathematics': 'ሒሳብ',
    'English': 'እንግሊዝኛ',
    'General Science': 'አጠቃላይ ሳይንስ',
    'Physics': 'ፊዚክስ',
    'Chemistry': 'ኬሚስትሪ',
    'Biology': 'ባዮሎጂ',
    'Social Studies': 'ማህበራዊ ሳይንስ',
    'History': 'ታሪክ',
    'Geography': 'ጂኦግራፊ',
    'Economics': 'ኢኮኖሚክስ',
    'Citizenship': 'ዜግነት',
    'Information Technology': 'የመረጃ ቴክኖሎጂ',
    'Agriculture': 'ግብርና',
    'Arts': 'ስነ-ጥበብ',
    'Career & Technical Education': 'ሙያና ቴክኒክ',
    'Physical Education': 'ስፖርት',
  };

  static List<String> _fallbackSubjectsForGrade(int grade) {
    if (grade <= 6) {
      return const [
        'Amharic', 'Mathematics', 'English', 'General Science',
        'Citizenship', 'Arts', 'Physical Education',
      ];
    }
    if (grade <= 8) {
      return const [
        'Amharic', 'Mathematics', 'English', 'General Science',
        'Social Studies', 'Citizenship', 'Arts',
        'Career & Technical Education', 'Information Technology',
        'Physical Education',
      ];
    }
    return const [
      'Mathematics', 'Physics', 'Chemistry', 'Biology', 'English',
      'Amharic', 'History', 'Geography', 'Economics', 'Citizenship',
      'Information Technology', 'Agriculture', 'Physical Education',
    ];
  }

  final Map<int, List<String>> _gradeSubjects = {};

  List<String> get _subjects {
    final found = _gradeSubjects[_grade] ?? _fallbackSubjectsForGrade(_grade);
    final ordered = _subjectOrder.where(found.contains).toList();
    ordered.addAll(found.where((s) => !_subjectOrder.contains(s)));
    return ordered;
  }

  String _subjectLabel(String key) =>
      _grade <= 6 ? (_amharicSubjectLabels[key] ?? key) : key;

  void _fixSubject() {
    final subjects = _subjects;
    if (!subjects.contains(_subject)) {
      _subject = subjects.contains('Mathematics')
          ? 'Mathematics'
          : subjects.first;
    }
  }

  Future<void> _loadGradeSubjects() async {
    if (_gradeSubjects.containsKey(_grade)) return;
    final g = _grade;
    try {
      final res = await _api.safeCall(() => _api.dio.get(
            '/ai/textbook/books',
            queryParameters: {'grade': g},
          ));
      final dynamic data = res.data;
      final items = data is Map
          ? (data['data'] is List ? data['data'] as List : const [])
          : (data is List ? data : const []);
      final subjects = <String>[];
      for (final b in items) {
        if (b is Map && b['subject'] != null) {
          final s = b['subject'].toString().trim();
          if (s.isNotEmpty && !subjects.contains(s)) subjects.add(s);
        }
      }
      if (subjects.isNotEmpty && mounted) {
        setState(() {
          _gradeSubjects[g] = subjects;
          _fixSubject();
        });
      }
    } catch (_) {
      // Keep the curriculum fallback for this grade.
    }
  }
  static const _titles = ['ትንሽ ፍንጭ', 'የመፅሃፍ ገፅ', 'ተመሳሳይ ምሳሌ', 'ሙሉ መፍትሄ'];
  static const _nextLabels = ['መፅሃፉን አሳየኝ', 'ተመሳሳይ ምሳሌ አሳየኝ', 'ሙከራዬን ላክና መፍትሄ አሳይ'];

  final _api = ApiClient();
  final _picker = ImagePicker();
  final _attempt = TextEditingController();
  final List<Map<String, dynamic>> _steps = [];
  final List<Map<String, dynamic>> _questions = [];
  int _chosen = -1;

  int _grade = 9;
  String _subject = 'Mathematics';
  String? _sessionId;
  String _question = '';
  String? _error;
  bool _loading = false;
  bool _allowPop = false;

  // Exam track: Ministry 5-6, Ministry 7-8 or Matric 9-12.
  static const _trackNames = {
    'ministry_6': 'ሚኒስትሪ 5–6ኛ ክፍል',
    'ministry_8': 'ሚኒስትሪ 7–8ኛ ክፍል',
    'matric': 'ማትሪክ 9–12ኛ ክፍል',
  };
  String? _track;
  Map<String, dynamic>? _examMatch; // the same question in a past exam, if there is one
  bool _pagesBusy = false;

  @override
  void initState() {
    super.initState();
    _loadGradeSubjects();
    _loadTrack();
  }

  Future<void> _loadTrack() async {
    final res = await _api.safeCall(() => _api.dio.get('/exam-tracks/me'));
    if (!mounted || !res.success) return;
    final track = res.data?['data']?['track'];
    if (track is Map && track['key'] is String) {
      setState(() => _track = track['key'] as String);
    }
  }

  Future<void> _chooseTrack(String? key) async {
    if (key == null) return;
    setState(() => _track = key);
    await _api.safeCall(() => _api.dio.post('/exam-tracks/join', data: {'track': key}));
  }

  // Looks the question up in the real past exams (no AI, official answer key).
  Future<void> _loadExamMatch() async {
    if (_track == null || _question.trim().length < 8) return;
    final res = await _api.safeCall(() => _api.dio.post('/ai/textbook/exam-match',
        data: {'question': _question, 'track': _track, 'language': 'am'}));
    if (!mounted || !res.success) return;
    final matches = res.data?['data']?['matches'];
    setState(() {
      _examMatch = (matches is List && matches.isNotEmpty)
          ? Map<String, dynamic>.from(matches.first as Map)
          : null;
    });
  }

  // Up to 20 book pages from every grade of the track, grouped by grade.
  Future<void> _showTrackPages() async {
    if (_track == null || _question.trim().isEmpty) return;
    setState(() => _pagesBusy = true);
    final res = await _api.safeCall(() => _api.dio.post('/ai/textbook/track-pages',
        data: {'question': _question, 'track': _track, 'subject': _subject, 'limit': 20}));
    if (!mounted) return;
    setState(() => _pagesBusy = false);
    final groups = res.data?['data']?['by_grade'];
    if (!res.success || groups is! List) {
      setState(() => _error = res.message.isNotEmpty ? res.message : 'ገጾቹን ማግኘት አልተቻለም።');
      return;
    }
    showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      builder: (ctx) => DraggableScrollableSheet(
        expand: false,
        initialChildSize: 0.8,
        builder: (_, controller) => ListView(
          controller: controller,
          padding: const EdgeInsets.all(16),
          children: [
            Text('ተዛማጅ ገጾች — ${_trackNames[_track] ?? ''}',
                style: Theme.of(context).textTheme.titleMedium),
            for (final g in groups)
              if ((g['pages'] as List).isNotEmpty) ...[
                Padding(
                  padding: const EdgeInsets.only(top: 14, bottom: 4),
                  child: Text('${g['grade']}ኛ ክፍል', style: Theme.of(context).textTheme.titleSmall),
                ),
                for (final raw in (g['pages'] as List))
                  Builder(builder: (_) {
                    final p = Map<String, dynamic>.from(raw as Map);
                    final printed = p['printed_page_number'];
                    return ListTile(
                      dense: true,
                      leading: const Icon(Icons.menu_book),
                      title: Text('${p['subject']}${printed != null ? ' · ገፅ $printed' : ''}'),
                      subtitle: Text(p['snippet']?.toString() ?? '', maxLines: 2, overflow: TextOverflow.ellipsis),
                      onTap: () => _openPage(p),
                    );
                  }),
              ],
            if (groups.every((g) => (g['pages'] as List).isEmpty))
              const Padding(padding: EdgeInsets.only(top: 16), child: Text('ተዛማጅ ገጽ አልተገኘም።')),
          ],
        ),
      ),
    );
  }

  Widget _examMatchCard() {
    final m = _examMatch!;
    final real = m['exam_type'] == 'real';
    final answer = m['answer'];
    // The official answer is kept back until the student has climbed to the last step.
    final reveal = _steps.length >= 4 && answer is Map;
    return Card(
      margin: const EdgeInsets.only(top: 12),
      color: Theme.of(context).colorScheme.tertiaryContainer,
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text('🎯 ይህ ጥያቄ በቀድሞ ፈተና ላይ ነበር', style: Theme.of(context).textTheme.titleSmall),
          const SizedBox(height: 4),
          Text('${m['grade']}ኛ ክፍል ${m['subject']} · ${m['year_ec']} ዓ.ም · ጥያቄ ${m['question_number']} · '
              '${real ? 'እውነተኛ ፈተና' : 'ሞዴል ፈተና'} · ${m['similarity']}% ተመሳሳይ'),
          const SizedBox(height: 6),
          if (reveal) ...[
            Text('የመልስ ቁልፍ፦ ${answer['letter']}. ${answer['text']}',
                style: const TextStyle(fontWeight: FontWeight.w700)),
            if ((m['explanation'] ?? '').toString().isNotEmpty) Text(m['explanation'].toString()),
          ] else
            Text(answer is Map
                ? 'የመልስ ቁልፉ ከሙሉ መፍትሄ ደረጃ በኋላ ይታያል — መጀመሪያ ራስህ ሞክር።'
                : 'ለዚህ ጥያቄ የመልስ ቁልፍ የለም።'),
        ]),
      ),
    );
  }

  // Work worth keeping: a live session with steps, or a multi-question list.
  bool get _hasWork =>
      _sessionId != null && (_steps.isNotEmpty || _questions.length > 1);

  // Return to the question list, keeping the photo session, the list,
  // and the chosen grade/subject. The server restarts the ladder when
  // another question is picked (question_index resets step/said).
  void _backToQuestionList() {
    setState(() {
      _steps.clear();
      _chosen = -1;
      _question = '';
      _attempt.clear();
      _error = null;
    });
  }

  void _leave() {
    setState(() => _allowPop = true);
    Navigator.of(context).pop();
  }

  Future<void> _handleBack() async {
    if (_loading) return;
    // In a question's ladder: Back returns to the list instead of
    // discarding the photo, the list, and the grade selection.
    if (_questions.length > 1 && _chosen >= 0) {
      _backToQuestionList();
      return;
    }
    // Nothing to lose yet (e.g. still at the question list): just leave.
    if (_steps.isEmpty) {
      _leave();
      return;
    }
    // Single-question ladder: leaving loses the steps, so ask first.
    final leave = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('ወደኋላ ልትሄድ ነው?'),
        content: const Text('ብትሄድ የዚህ ጥያቄ ደረጃዎች ይጠፋሉ። ፎቶውን እንደገና መላክ ይኖርብሃል።'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('ቆይ')),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: const Text('ሂድ')),
        ],
      ),
    );
    if (leave == true && mounted) _leave();
  }

  @override
  void dispose() {
    _attempt.dispose();
    super.dispose();
  }

  // The server may try more than one AI model, so wait longer than usual.
  Options get _slow => Options(receiveTimeout: const Duration(seconds: 150));

  Future<void> _takePhoto(ImageSource source) async {
    XFile? photo;
    try {
      // Resizing keeps the upload small for slow connections.
      photo = await _picker.pickImage(source: source, maxWidth: 1600, imageQuality: 80);
    } catch (_) {
      if (mounted) setState(() => _error = 'ካሜራውን ወይም ፎቶዎቹን መክፈት አልተቻለም።');
      return;
    }
    if (photo == null || !mounted) return;

    setState(() {
      _loading = true;
      _error = null;
      _sessionId = null;
      _question = '';
      _steps.clear();
      _questions.clear();
      _chosen = -1;
      _attempt.clear();
      _examMatch = null;
    });

    final form = FormData.fromMap({
      'photo': MultipartFile.fromBytes(await photo.readAsBytes(), filename: photo.name),
      'grade': _grade,
      'subject': _subject,
      'language': 'am',
    });
    await _send(() => _api.dio.post('/ai/textbook/photo', data: form, options: _slow));
  }

  Future<void> _next() async {
    if (_steps.length == 3 && _attempt.text.trim().length < 3) {
      setState(() => _error = 'መጀመሪያ የራስህን ሙከራ ጻፍ።');
      return;
    }
    setState(() {
      _loading = true;
      _error = null;
    });
    await _send(() => _api.dio.post('/ai/textbook/photo/next',
        data: {'session_id': _sessionId, 'attempt': _attempt.text.trim()}, options: _slow));
  }

  Future<void> _chooseQuestion(int index) async {
    setState(() {
      _loading = true;
      _error = null;
      _chosen = index;
      _steps.clear();
      _attempt.clear();
    });
    await _send(() => _api.dio.post('/ai/textbook/photo/next',
        data: {'session_id': _sessionId, 'question_index': index}, options: _slow));
  }

  Future<void> _send(Future<Response> Function() call) async {
    final res = await _api.safeCall(call);
    if (!mounted) return;
    var firstStep = false;
    setState(() {
      _loading = false;
      final dynamic data = res.data;
      if (res.success && data != null && data['session_id'] != null) {
        _sessionId = data['session_id'] as String;
        _question = data['question']?.toString() ?? '';
        final qs = data['questions'];
        if (qs is List && qs.length > 1) {
          _questions
            ..clear()
            ..addAll(qs.map((q) => Map<String, dynamic>.from(q as Map)));
        }
        // needs_choice: the photo has several questions; wait for the student to pick one.
        if (data['needs_choice'] != true) {
          _steps.add(data);
          firstStep = _steps.length == 1;
        }
      } else {
        _error = res.message.isNotEmpty ? res.message : 'አልተሳካም። እንደገና ሞክር።';
      }
    });
    if (firstStep) {
      setState(() => _examMatch = null);
      _loadExamMatch();
    }
  }

  void _openPage(Map<String, dynamic> page) {
    showDialog(
      context: context,
      builder: (ctx) => Dialog.fullscreen(
        child: Stack(children: [
          Positioned.fill(
            child: InteractiveViewer(
              maxScale: 5,
              child: Image.network(
                page['image_url'].toString(),
                errorBuilder: (_, __, ___) => const Center(child: Text('ገፁ አልተጫነም።')),
              ),
            ),
          ),
          SafeArea(child: CloseButton(onPressed: () => Navigator.pop(ctx))),
        ]),
      ),
    );
  }

  Widget _stepCard(int i) {
    final step = _steps[i];
    final pages = (step['pages'] as List?) ?? [];
    return Card(
      margin: const EdgeInsets.only(top: 12),
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text('ደረጃ ${i + 1} · ${_titles[i]}', style: Theme.of(context).textTheme.titleMedium),
          const SizedBox(height: 8),
          MarkdownBody(data: step['response']?.toString() ?? '', selectable: true),
          // Pages are shown once, on the textbook step.
          if (i == 1)
            for (final raw in pages)
              Builder(builder: (_) {
                final p = Map<String, dynamic>.from(raw as Map);
                final printed = p['printed_page_number'];
                return Padding(
                  padding: const EdgeInsets.only(top: 8),
                  child: OutlinedButton.icon(
                    onPressed: () => _openPage(p),
                    icon: const Icon(Icons.menu_book),
                    label: Text('${p['subject']} G${p['grade']}'
                        '${printed != null ? ' · ገፅ $printed' : ''} ክፈት'),
                  ),
                );
              }),
        ]),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final canContinue = _sessionId != null && _steps.isNotEmpty && _steps.length < 4;
    return PopScope(
      canPop: !_hasWork || _allowPop,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) _handleBack();
      },
      child: Scaffold(
      appBar: AppBar(title: const Text('ፎቶ አንስተህ ጠይቅ'), actions: [
        IconButton(
          icon: const Icon(Icons.park),
          tooltip: 'የእውቀት ዛፌ',
          onPressed: () => Navigator.of(context)
              .push(MaterialPageRoute(builder: (_) => const KnowledgeTreeScreen())),
        ),
      ]),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Row(children: [
            DropdownButton<int>(
              value: _grade,
              items: [for (var g = 1; g <= 12; g++) DropdownMenuItem(value: g, child: Text('$gኛ ክፍል'))],
              onChanged: _loading
                  ? null
                  : (v) {
                      setState(() {
                        _grade = v!;
                        _fixSubject();
                      });
                      _loadGradeSubjects();
                    },
            ),
            const SizedBox(width: 16),
            Expanded(
              child: DropdownButton<String>(
                isExpanded: true,
                value: _subject,
                items: [for (final s in _subjects) DropdownMenuItem(value: s, child: Text(_subjectLabel(s)))],
                onChanged: _loading ? null : (v) => setState(() => _subject = v!),
              ),
            ),
          ]),
          DropdownButton<String>(
            isExpanded: true,
            value: _track,
            hint: const Text('የፈተና መንገድ ምረጥ (አማራጭ)'),
            items: [
              for (final e in _trackNames.entries) DropdownMenuItem(value: e.key, child: Text(e.value)),
            ],
            onChanged: _loading ? null : _chooseTrack,
          ),
          const SizedBox(height: 8),
          Wrap(spacing: 8, runSpacing: 8, children: [
            FilledButton.icon(
              onPressed: _loading ? null : () => _takePhoto(ImageSource.camera),
              icon: const Icon(Icons.photo_camera),
              label: const Text('ፎቶ አንሳ'),
            ),
            OutlinedButton.icon(
              onPressed: _loading ? null : () => _takePhoto(ImageSource.gallery),
              icon: const Icon(Icons.photo_library),
              label: const Text('ከስልክ ምረጥ'),
            ),
          ]),
          if (_questions.length > 1) ...[
            Padding(
              padding: const EdgeInsets.only(top: 16),
              child: Text('ፎቶው ውስጥ ${_questions.length} ጥያቄዎች አሉ። የምትፈልገውን ምረጥ፦',
                  style: Theme.of(context).textTheme.titleMedium),
            ),
            for (final q in _questions)
              Card(
                margin: const EdgeInsets.only(top: 8),
                color: _chosen == q['index']
                    ? Theme.of(context).colorScheme.primaryContainer
                    : null,
                child: ListTile(
                  leading: CircleAvatar(child: Text('${(q['index'] as int) + 1}')),
                  title: Text(q['question']?.toString() ?? '', maxLines: 3, overflow: TextOverflow.ellipsis),
                  trailing: const Icon(Icons.arrow_forward_ios, size: 16),
                  onTap: _loading ? null : () => _chooseQuestion(q['index'] as int),
                ),
              ),
          ],
          if (_question.isNotEmpty)
            Padding(
              padding: const EdgeInsets.only(top: 16),
              child: Text('የተነበበው ጥያቄ፦\n$_question'),
            ),
          if (_examMatch != null && _steps.isNotEmpty) _examMatchCard(),
          if (_track != null && _steps.isNotEmpty && !_loading)
            Padding(
              padding: const EdgeInsets.only(top: 8),
              child: OutlinedButton.icon(
                onPressed: _pagesBusy ? null : _showTrackPages,
                icon: _pagesBusy
                    ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2))
                    : const Icon(Icons.collections_bookmark),
                label: const Text('ተጨማሪ ገጾች ከሁሉም ክፍሎች'),
              ),
            ),
          for (var i = 0; i < _steps.length; i++) _stepCard(i),
          if (_error != null)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: Text(_error!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
            ),
          if (_loading)
            const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
          // Back to the question list without losing the photo session.
          if (_questions.length > 1 && _chosen >= 0 && !_loading)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: OutlinedButton.icon(
                onPressed: _backToQuestionList,
                icon: const Icon(Icons.list),
                label: const Text('ሌላ ጥያቄ ምረጥ'),
              ),
            ),
          // Root check needs a chosen question; hide it while the student is still picking one.
          if (_sessionId != null && _steps.isNotEmpty && !_loading)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: OutlinedButton.icon(
                onPressed: () => Navigator.of(context)
                    .push(MaterialPageRoute(builder: (_) => RootCheckScreen(sessionId: _sessionId!))),
                icon: const Icon(Icons.search),
                label: const Text('አልገባኝም፤ ሥሩን ፈልግ'),
              ),
            ),
          if (canContinue && !_loading) ...[
            if (_steps.length == 3)
              Padding(
                padding: const EdgeInsets.only(top: 12),
                child: TextField(
                  controller: _attempt,
                  minLines: 3,
                  maxLines: 8,
                  maxLength: 2000,
                  decoration: const InputDecoration(labelText: 'የኔ ሙከራ', border: OutlineInputBorder()),
                ),
              ),
            const SizedBox(height: 12),
            FilledButton(onPressed: _next, child: Text(_nextLabels[_steps.length - 1])),
          ],
        ],
      ),
      ),
    );
  }
}

import 'dart:math' as math;
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_markdown/flutter_markdown.dart';
import '../../core/api_client.dart';
import '../../core/api_config.dart';
import '../books/book_reader_screen.dart';
import 'photo_help_screen.dart';
import 'unit_review_screen.dart';

// Modern Gemini / ChatGPT-inspired dark palette
const _bg       = Color(0xFF0B0F1E);
const _surface  = Color(0xFF151A2E);
const _surface2 = Color(0xFF1D2340);
const _border   = Color(0xFF2A3154);
const _purple   = Color(0xFF7C3AED);
const _purpleL  = Color(0xFFA78BFA);
const _cyan     = Color(0xFF38BDF8);
const _brandGradient = LinearGradient(
  begin: Alignment.topLeft,
  end: Alignment.bottomRight,
  colors: [Color(0xFF4F46E5), Color(0xFF7C3AED), Color(0xFFC026D3)],
);
const _text1    = Color(0xFFF3F4F6);
const _text2    = Color(0xFF9CA3AF);

class AiScreen extends StatefulWidget {
  const AiScreen({super.key});
  @override
  State<AiScreen> createState() => _AiScreenState();
}

class _AiScreenState extends State<AiScreen> {
  final _api    = ApiClient();
  final _ctrl   = TextEditingController();
  final _scroll = ScrollController();
  final List<_Msg> _msgs = [];

  bool _loading = false;
  String _language = 'en';
  bool _textbookMode = true;
  bool _deepThink = false;

  final Set<int> _selectedGrades = {9};
  String _selectedSubject = 'All';
  String? _selectedModuleOrChapter;
  List<Map<String, dynamic>> _availableModulesOrChapters = [];
  bool _loadingModulesOrChapters = false;

  Map<String, dynamic>? _selectedPageForSplitView;
  bool _showSplitBookPanel = false;

  // Subject options follow the selected grade(s): the books that exist for
  // that grade (from /ai/textbook/books). Grades 1-6 learn in Amharic, so
  // their subject names show in Amharic. Grades 7-8 have General Science
  // and Social Studies (no Physics/Chemistry/Biology); grades 9-12 have
  // Physics, Chemistry and Biology separately.
  static const _subjectOrder = [
    'Amharic', 'Mathematics', 'English', 'General Science', 'Physics',
    'Chemistry', 'Biology', 'Social Studies', 'History', 'Geography',
    'Economics', 'Citizenship', 'Information Technology', 'Agriculture',
    'Arts', 'Career & Technical Education', 'Physical Education',
  ];

  static const _amharicSubjectLabels = {
    'All': 'ሁሉም',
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

  // Curriculum subjects per band, used until the books list loads (and if
  // the request fails), so the options are never wrong for the grade.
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

  List<String> get _schoolSubjectKeys {
    final found = <String>{};
    for (final g in _selectedGrades) {
      if (g > 12) continue;
      found.addAll(_gradeSubjects[g] ?? _fallbackSubjectsForGrade(g));
    }
    final ordered = _subjectOrder.where(found.contains).toList();
    ordered.addAll(found.where((s) => !_subjectOrder.contains(s)));
    return ordered;
  }

  bool get _useAmharicSubjectLabels =>
      _selectedGrades.isNotEmpty && _selectedGrades.every((g) => g <= 6);

  String _subjectLabel(String key) => _useAmharicSubjectLabels
      ? (_amharicSubjectLabels[key] ?? key)
      : key;

  Future<void> _loadGradeSubjects({StateSetter? sheetSetState}) async {
    final missing = _selectedGrades
        .where((g) => g <= 12 && !_gradeSubjects.containsKey(g))
        .toList();
    if (missing.isEmpty) return;
    for (final g in missing) {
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
        if (subjects.isNotEmpty) _gradeSubjects[g] = subjects;
      } catch (_) {
        // Keep the curriculum fallback for this grade.
      }
    }
    if (!mounted) return;
    setState(_resetSubjectIfInvalid);
    sheetSetState?.call(() {});
  }

  @override
  void initState() {
    super.initState();
    _loadGradeSubjects();
  }

  static const _collegeDepartments = <Map<String, String>>[
    {'key': 'All', 'label': 'All Depts'},
    {'key': 'Automotive_Technology', 'label': 'Automotive Tech'},
    {'key': 'Business', 'label': 'Business'},
    {'key': 'Electrical', 'label': 'Electrical'},
    {'key': 'Hotel&turism', 'label': 'Hotel & Tourism'},
    {'key': 'ICT', 'label': 'ICT'},
    {'key': 'Manufacturing', 'label': 'Manufacturing'},
    {'key': 'Textile&garment', 'label': 'Textile & Garment'},
  ];

  static const _starterPrompts = [
    _StarterPrompt(
      icon: Icons.menu_book_rounded,
      color: Color(0xFFF472B6),
      title: 'I did not understand a page',
      subtitle: 'Type the page number: see the real book page + explanation',
      prompt: 'I did not understand page ',
    ),
    _StarterPrompt(
      icon: Icons.lightbulb_outline_rounded,
      color: Color(0xFFFBBF24),
      title: 'Explain a concept',
      subtitle: 'Break down a difficult topic simply',
      prompt: 'Explain ',
    ),
    _StarterPrompt(
      icon: Icons.calculate_outlined,
      color: Color(0xFF38BDF8),
      title: 'Solve step-by-step',
      subtitle: 'Walk through a math or science problem',
      prompt: 'Solve step by step: ',
    ),
    _StarterPrompt(
      icon: Icons.summarize_outlined,
      color: Color(0xFFA78BFA),
      title: 'Summarize chapter',
      subtitle: 'Key points from your textbook unit',
      prompt: 'Summarize Unit 1 ',
    ),
    _StarterPrompt(
      icon: Icons.quiz_outlined,
      color: Color(0xFF34D399),
      title: 'Practice quiz',
      subtitle: 'Test yourself with 5 quick questions',
      prompt: 'Give me 5 practice questions on ',
    ),
  ];

  bool get _isCollegeSelected =>
      _selectedGrades.isNotEmpty && _selectedGrades.every((g) => g >= 13);

  String get _contextSummary {
    final grades = _selectedGrades.toList()..sort();
    String gradeLabel;
    if (grades.isEmpty) {
      gradeLabel = 'No Grade';
    } else if (_isCollegeSelected) {
      gradeLabel = grades.length == 5
          ? 'College L1–L5'
          : grades.map((g) => 'L${g - 12}').join(',');
    } else if (grades.length > 3) {
      gradeLabel = '${grades.length} Grades';
    } else {
      gradeLabel = grades.map((g) => g <= 12 ? 'G$g' : 'L${g - 12}').join(',');
    }

    String subjLabel = _selectedSubject == 'All'
        ? (_isCollegeSelected
            ? 'All Depts'
            : (_useAmharicSubjectLabels ? 'ሁሉም ትምህርቶች' : 'All Subjects'))
        : _subjectLabel(_selectedSubject.replaceAll('_', ' '));
    if (_selectedModuleOrChapter != null && _selectedModuleOrChapter!.isNotEmpty) {
      final shortMod = _selectedModuleOrChapter!.contains(' - ')
          ? _selectedModuleOrChapter!.split(' - ').last
          : _selectedModuleOrChapter!;
      subjLabel = shortMod.length > 18 ? '${shortMod.substring(0, 18)}…' : shortMod;
    }
    return '$gradeLabel · $subjLabel';
  }

  @override
  void dispose() {
    _ctrl.dispose();
    _scroll.dispose();
    super.dispose();
  }

  void _resetSubjectIfInvalid() {
    final validKeys = _isCollegeSelected
        ? _collegeDepartments.map((d) => d['key']!).toSet()
        : {'All', ..._schoolSubjectKeys};
    if (!validKeys.contains(_selectedSubject)) {
      _selectedSubject = 'All';
    }
    _selectedModuleOrChapter = null;
    _availableModulesOrChapters = [];
  }

  Future<void> _loadModulesOrChapters({StateSetter? sheetSetState}) async {
    if (_selectedSubject == 'All' || _selectedGrades.isEmpty) {
      setState(() {
        _availableModulesOrChapters = [];
        _selectedModuleOrChapter = null;
        _loadingModulesOrChapters = false;
      });
      sheetSetState?.call(() {});
      return;
    }

    setState(() => _loadingModulesOrChapters = true);
    sheetSetState?.call(() {});

    if (_isCollegeSelected) {
      final allBooks = <Map<String, dynamic>>[];
      for (final g in _selectedGrades) {
        final res = await _api.safeCall(() => _api.dio.get(
              '/ai/textbook/books',
              queryParameters: {'grade': g, 'department': _selectedSubject},
            ));
        if (res.success && res.data?['books'] is List) {
          for (final b in (res.data!['books'] as List)) {
            if (b is Map) allBooks.add(Map<String, dynamic>.from(b));
          }
        }
      }
      if (!mounted) return;
      setState(() {
        _availableModulesOrChapters = allBooks;
        _selectedModuleOrChapter = null;
        _loadingModulesOrChapters = false;
      });
      sheetSetState?.call(() {});
    } else {
      final firstGrade = _selectedGrades.first;
      final res = await _api.safeCall(() => _api.dio.get(
            '/ai/textbook/chapters/$firstGrade/${Uri.encodeComponent(_selectedSubject)}',
            queryParameters: {'subject': _selectedSubject},
          ));
      if (!mounted) return;
      final chapters = (res.success && res.data?['chapters'] is List)
          ? (res.data!['chapters'] as List)
              .map((e) => Map<String, dynamic>.from(e as Map))
              .toList()
          : <Map<String, dynamic>>[];
      setState(() {
        _availableModulesOrChapters = chapters;
        _selectedModuleOrChapter = null;
        _loadingModulesOrChapters = false;
      });
      sheetSetState?.call(() {});
    }
  }

  Future<void> _send([String? prefill]) async {
    final text = (prefill ?? _ctrl.text).trim();
    if (text.isEmpty || _loading) return;

    _ctrl.clear();
    setState(() {
      _msgs.add(_Msg(isAi: false, text: text));
      _loading = true;
    });
    _scrollDown();

    final effectiveQuestion = _deepThink
        ? 'Think step-by-step in depth, verify every detail, and give a thorough structured explanation:\n$text'
        : text;

    try {
      Map<String, dynamic> result;

      if (_textbookMode && _selectedGrades.isNotEmpty) {
        // The server only accepts non-empty messages of at most 8000 characters.
        final history = _msgs.length > 1
            ? _msgs
                .takeLast(10)
                .where((m) => m.text.trim().isNotEmpty)
                .map((m) => {
                      'role': m.isAi ? 'assistant' : 'user',
                      'content': m.text.length > 8000 ? m.text.substring(0, 8000) : m.text,
                    })
                .toList()
            : [];
        // Remember the book pages shown in the last answer, so "I did not understand this
        // part" / "quiz me on this page" keep working on the same pages.
        final lastAi = _msgs.lastWhere(
          (m) => m.isAi && m.pages.isNotEmpty,
          orElse: () => _Msg(isAi: true, text: ''),
        );
        final lastPages = lastAi.pages
            .take(4)
            .map((p) => {
                  'grade': p['grade'],
                  'subject': p['subject'],
                  'page_number': p['page_number'],
                })
            .toList();
        final activeSubject = (_isCollegeSelected && _selectedModuleOrChapter != null)
            ? _selectedModuleOrChapter!
            : _selectedSubject;

        final res = await _api.safeCall(() => _api.dio.post('/ai/textbook/query', data: {
          'question': text,
          'grades': _selectedGrades.toList(),
          'subjects': _selectedSubject == 'All' ? [] : [activeSubject],
          'language': _language,
          'deep_think': _deepThink,
          'history': history,
          'last_pages': lastPages,
        }));
        if (res.success && res.data != null) {
          result = res.data!;
        } else {
          result = await _generalAiCall(effectiveQuestion);
        }
      } else {
        result = await _generalAiCall(effectiveQuestion);
      }

      if (!mounted) return;
      final responseText = result['response'] as String? ??
          result['data']?['response'] as String? ??
          'Sorry, I could not generate a response.';
      final provider = result['provider'] as String? ??
          result['data']?['provider'] as String? ??
          'ፊደልሊንክ AI';
      final pages = (result['pages'] as List?)
              ?.map((e) => Map<String, dynamic>.from(e as Map))
              .toList() ??
          [];

      final actions = (result['suggested_actions'] as List?)
              ?.map((e) => e.toString())
              .toList() ??
          <String>[];

      final unitReview = result['unit_review'] is Map
          ? Map<String, dynamic>.from(result['unit_review'] as Map)
          : null;

      setState(() {
        _msgs.add(_Msg(
          isAi: true,
          text: responseText,
          provider: provider,
          pages: pages,
          actions: actions,
          unitReview: unitReview,
        ));
        _loading = false;
      });
      _scrollDown();
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _msgs.add(_Msg(
          isAi: true,
          text: 'Could not reach the AI service. Please check your connection and try again.',
          provider: 'Offline',
        ));
        _loading = false;
      });
      _scrollDown();
    }
  }

  Future<Map<String, dynamic>> _generalAiCall(String text) async {
    final contextList = _msgs.length > 1
        ? _msgs.takeLast(6).map((m) => {
            'role': m.isAi ? 'assistant' : 'user',
            'content': m.text,
          }).toList()
        : [];
    final res = await _api.safeCall(() => _api.dio.post('/ai/ask', data: {
      'prompt': text,
      'language': _language,
      'provider': 'auto',
      'context': contextList,
      'deep_think': _deepThink,
    }));
    return res.data ?? {'response': 'Could not reach AI service.'};
  }

  void _scrollDown() {
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (_scroll.hasClients) {
        _scroll.animateTo(
          _scroll.position.maxScrollExtent,
          duration: const Duration(milliseconds: 280),
          curve: Curves.easeOut,
        );
      }
    });
  }

  void _openContextSheet() {
    showModalBottomSheet(
      context: context,
      isScrollControlled: true,
      backgroundColor: _surface,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
      ),
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, sheetSetState) {
          final subjectItems = _isCollegeSelected
              ? _collegeDepartments
              : [
                  {'key': 'All', 'label': _subjectLabel('All')},
                  for (final s in _schoolSubjectKeys)
                    {'key': s, 'label': _subjectLabel(s)},
                ];

          return DraggableScrollableSheet(
            expand: false,
            initialChildSize: 0.72,
            minChildSize: 0.45,
            maxChildSize: 0.92,
            builder: (_, scrollCtrl) => Column(
              children: [
                Container(
                  margin: const EdgeInsets.only(top: 10, bottom: 6),
                  width: 40,
                  height: 4,
                  decoration: BoxDecoration(
                    color: _border,
                    borderRadius: BorderRadius.circular(2),
                  ),
                ),
                Padding(
                  padding: const EdgeInsets.fromLTRB(20, 6, 12, 10),
                  child: Row(
                    children: [
                      const Text(
                        'Study Context',
                        style: TextStyle(color: _text1, fontSize: 17, fontWeight: FontWeight.bold),
                      ),
                      const Spacer(),
                      TextButton(
                        onPressed: () => Navigator.pop(ctx),
                        child: const Text('Done', style: TextStyle(color: _purpleL, fontWeight: FontWeight.bold)),
                      ),
                    ],
                  ),
                ),
                const Divider(height: 1, color: _border),
                Expanded(
                  child: ListView(
                    controller: scrollCtrl,
                    padding: const EdgeInsets.all(16),
                    children: [
                      const Text('Quick Level Presets', style: TextStyle(color: _text2, fontSize: 12, fontWeight: FontWeight.w600)),
                      const SizedBox(height: 8),
                      Wrap(
                        spacing: 8,
                        runSpacing: 8,
                        children: [
                          for (final preset in [
                            ('Primary (1–6)', [1, 2, 3, 4, 5, 6]),
                            ('Ministry (7–8)', [7, 8]),
                            ('High School (9–12)', [9, 10, 11, 12]),
                            ('College (L1–L5)', [13, 14, 15, 16, 17]),
                          ])
                            ActionChip(
                              backgroundColor: _surface2,
                              side: const BorderSide(color: _border),
                              label: Text(preset.$1, style: const TextStyle(color: _text1, fontSize: 12)),
                              onPressed: () {
                                setState(() {
                                  _selectedGrades
                                    ..clear()
                                    ..addAll(preset.$2);
                                  _resetSubjectIfInvalid();
                                });
                                sheetSetState(() {});
                                _loadGradeSubjects(sheetSetState: sheetSetState);
                                _loadModulesOrChapters(sheetSetState: sheetSetState);
                              },
                            ),
                        ],
                      ),
                      const SizedBox(height: 16),
                      const Text('Grades & College Levels', style: TextStyle(color: _text2, fontSize: 12, fontWeight: FontWeight.w600)),
                      const SizedBox(height: 8),
                      Wrap(
                        spacing: 8,
                        runSpacing: 8,
                        children: List.generate(17, (i) {
                          final grade = i + 1;
                          final label = grade <= 12 ? 'G$grade' : 'L${grade - 12}';
                          final selected = _selectedGrades.contains(grade);
                          return ChoiceChip(
                            label: Text(label),
                            selected: selected,
                            selectedColor: _purple,
                            backgroundColor: _surface2,
                            side: BorderSide(color: selected ? _purple : _border),
                            labelStyle: TextStyle(
                              color: selected ? Colors.white : _text2,
                              fontWeight: FontWeight.w600,
                              fontSize: 12,
                            ),
                            onSelected: (_) {
                              setState(() {
                                if (selected) {
                                  _selectedGrades.remove(grade);
                                } else {
                                  _selectedGrades.add(grade);
                                }
                                _resetSubjectIfInvalid();
                              });
                              sheetSetState(() {});
                              _loadGradeSubjects(sheetSetState: sheetSetState);
                              _loadModulesOrChapters(sheetSetState: sheetSetState);
                            },
                          );
                        }),
                      ),
                      const SizedBox(height: 18),
                      Text(
                        _isCollegeSelected ? 'College Department' : 'Subject',
                        style: const TextStyle(color: _text2, fontSize: 12, fontWeight: FontWeight.w600),
                      ),
                      const SizedBox(height: 8),
                      Wrap(
                        spacing: 8,
                        runSpacing: 8,
                        children: subjectItems.map((item) {
                          final key = item['key']!;
                          final label = item['label']!;
                          final active = _selectedSubject == key;
                          return ChoiceChip(
                            label: Text(label),
                            selected: active,
                            selectedColor: _purple,
                            backgroundColor: _surface2,
                            side: BorderSide(color: active ? _purple : _border),
                            labelStyle: TextStyle(
                              color: active ? Colors.white : _text2,
                              fontWeight: FontWeight.w600,
                              fontSize: 12,
                            ),
                            onSelected: (_) {
                              setState(() => _selectedSubject = key);
                              sheetSetState(() {});
                              _loadGradeSubjects(sheetSetState: sheetSetState);
                              _loadModulesOrChapters(sheetSetState: sheetSetState);
                            },
                          );
                        }).toList(),
                      ),
                      if (_loadingModulesOrChapters) ...[
                        const SizedBox(height: 14),
                        const LinearProgressIndicator(minHeight: 2),
                      ] else if (_availableModulesOrChapters.isNotEmpty) ...[
                        const SizedBox(height: 18),
                        Text(
                          _isCollegeSelected ? 'Department Modules' : 'Textbook Chapters',
                          style: const TextStyle(color: _text2, fontSize: 12, fontWeight: FontWeight.w600),
                        ),
                        const SizedBox(height: 8),
                        Wrap(
                          spacing: 8,
                          runSpacing: 8,
                          children: [
                            ChoiceChip(
                              label: Text(_isCollegeSelected ? 'All Modules' : 'All Chapters'),
                              selected: _selectedModuleOrChapter == null,
                              selectedColor: _purpleL.withValues(alpha: 0.3),
                              backgroundColor: _surface2,
                              labelStyle: TextStyle(
                                color: _selectedModuleOrChapter == null ? Colors.white : _text2,
                                fontSize: 12,
                              ),
                              onSelected: (_) {
                                setState(() => _selectedModuleOrChapter = null);
                                sheetSetState(() {});
                              },
                            ),
                            ..._availableModulesOrChapters.map((item) {
                              final value = _isCollegeSelected
                                  ? (item['subject'] ?? '').toString()
                                  : (item['chapter'] ?? '').toString();
                              final label = _isCollegeSelected
                                  ? '${item['level_label'] ?? ''}: ${item['title'] ?? value}'
                                  : value;
                              final active = _selectedModuleOrChapter == value;
                              return ChoiceChip(
                                label: Text(label),
                                selected: active,
                                selectedColor: _purpleL.withValues(alpha: 0.3),
                                backgroundColor: _surface2,
                                labelStyle: TextStyle(
                                  color: active ? Colors.white : _text2,
                                  fontSize: 12,
                                ),
                                onSelected: (_) {
                                  setState(() => _selectedModuleOrChapter = value);
                                  if (!_isCollegeSelected && value.isNotEmpty) {
                                    _ctrl.text = 'Explain $value in $_selectedSubject: ';
                                  }
                                  sheetSetState(() {});
                                },
                              );
                            }),
                          ],
                        ),
                      ],
                    ],
                  ),
                ),
              ],
            ),
          );
        },
      ),
    );
  }

  void _showPageImage(Map<String, dynamic> page) {
    final isDesktop = MediaQuery.of(context).size.width >= 900;
    if (isDesktop) {
      setState(() {
        _selectedPageForSplitView = page;
        _showSplitBookPanel = true;
      });
      return;
    }

    final rawImgUrl = page['image_url'] as String?;
    final imgUrl = ApiConfig.resolveMediaUrl(rawImgUrl);
    if (imgUrl == null) return;

    showDialog(
      context: context,
      builder: (_) => Dialog(
        backgroundColor: _surface,
        insetPadding: const EdgeInsets.all(12),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
              child: Row(
                children: [
                  Expanded(
                    child: Text(
                      'Grade ${page['grade']} ${page['subject']} · Page ${page['printed_page_number'] ?? page['page_number']}',
                      style: const TextStyle(color: _text1, fontWeight: FontWeight.w600, fontSize: 13),
                    ),
                  ),
                  IconButton(
                    icon: const Icon(Icons.close, color: _text2),
                    onPressed: () => Navigator.pop(context),
                  ),
                ],
              ),
            ),
            const Divider(height: 1, color: _border),
            SizedBox(
              height: MediaQuery.of(context).size.height * 0.68,
              child: _PageImageViewer(
                imageUrl: imgUrl,
                cropTop: (page['crop_top'] as num?)?.toDouble(),
                cropBottom: (page['crop_bottom'] as num?)?.toDouble(),
                cropConfident: page['crop_confident'] == true,
              ),
            ),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final isDesktop = MediaQuery.of(context).size.width >= 900;

    final chatArea = Column(
      children: [
        Expanded(
          child: _msgs.isEmpty ? _buildEmptyWelcome() : _buildMessageList(),
        ),
        _buildInputComposer(),
      ],
    );

    return Scaffold(
      backgroundColor: _bg,
      appBar: _buildAppBar(),
      body: isDesktop && _showSplitBookPanel && _selectedPageForSplitView != null
          ? Row(
              children: [
                Expanded(flex: 5, child: chatArea),
                const VerticalDivider(width: 1, color: _border),
                Expanded(flex: 4, child: _buildSplitBookPanel()),
              ],
            )
          : Center(
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 820),
                child: chatArea,
              ),
            ),
    );
  }

  PreferredSizeWidget _buildAppBar() {
    return AppBar(
      backgroundColor: _bg,
      elevation: 0,
      surfaceTintColor: Colors.transparent,
      titleSpacing: 12,
      title: GestureDetector(
        onTap: _openContextSheet,
        child: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            Container(
              width: 32,
              height: 32,
              decoration: BoxDecoration(
                gradient: _brandGradient,
                borderRadius: BorderRadius.circular(11),
              ),
              child: const Icon(Icons.auto_awesome, color: Colors.white, size: 17),
            ),
            const SizedBox(width: 10),
            Flexible(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text('ፊደልሊንክ AI', style: TextStyle(color: _text1, fontSize: 15, fontWeight: FontWeight.w700)),
                      SizedBox(width: 4),
                      Icon(Icons.keyboard_arrow_down_rounded, color: _text2, size: 18),
                    ],
                  ),
                  Text(
                    _contextSummary,
                    style: const TextStyle(color: _purpleL, fontSize: 11, fontWeight: FontWeight.w500),
                    overflow: TextOverflow.ellipsis,
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
      actions: [
        IconButton(
          icon: const Icon(Icons.photo_camera_rounded, color: _text2, size: 21),
          tooltip: 'ፎቶ አንስተህ ጠይቅ',
          onPressed: () => Navigator.of(context).push(
            MaterialPageRoute(builder: (_) => const PhotoHelpScreen()),
          ),
        ),
        IconButton(
          icon: const Icon(Icons.menu_book_rounded, color: _text2, size: 21),
          tooltip: 'Textbook Library',
          onPressed: () => Navigator.of(context).push(
            MaterialPageRoute(
              builder: (_) => BookReaderScreen(
                initialGrade: _selectedGrades.isNotEmpty ? _selectedGrades.first : 9,
              ),
            ),
          ),
        ),
        PopupMenuButton<String>(
          onSelected: (v) => setState(() => _language = v),
          tooltip: 'Language',
          icon: Text(
            _language.toUpperCase(),
            style: const TextStyle(color: _text2, fontSize: 11, fontWeight: FontWeight.bold),
          ),
          itemBuilder: (_) => const [
            PopupMenuItem(value: 'en', child: Text('English')),
            PopupMenuItem(value: 'am', child: Text('አማርኛ (Amharic)')),
            PopupMenuItem(value: 'om', child: Text('Afaan Oromo')),
            PopupMenuItem(value: 'ti', child: Text('ትግርኛ (Tigrinya)')),
          ],
        ),
        if (_msgs.isNotEmpty)
          IconButton(
            icon: const Icon(Icons.add_comment_outlined, color: _text2, size: 20),
            tooltip: 'New chat',
            onPressed: () => setState(() {
              _msgs.clear();
              _showSplitBookPanel = false;
              _selectedPageForSplitView = null;
            }),
          ),
      ],
    );
  }

  Widget _buildEmptyWelcome() {
    final isWide = MediaQuery.sizeOf(context).width >= 600;
    return SingleChildScrollView(
      padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 24),
      child: Column(
        children: [
          const SizedBox(height: 24),
          Container(
            width: 60,
            height: 60,
            decoration: BoxDecoration(
              gradient: const LinearGradient(
                begin: Alignment.topLeft,
                end: Alignment.bottomRight,
                colors: [_purple, _cyan],
              ),
              borderRadius: BorderRadius.circular(20),
              boxShadow: [
                BoxShadow(
                  color: _purple.withValues(alpha: 0.35),
                  blurRadius: 24,
                  offset: const Offset(0, 8),
                ),
              ],
            ),
            child: const Icon(Icons.auto_awesome, color: Colors.white, size: 30),
          ),
          const SizedBox(height: 18),
          Text(
            _language == 'am' ? 'ሰላም! ዛሬ ምን እንማር?' : 'What can I help you learn?',
            textAlign: TextAlign.center,
            style: const TextStyle(
              color: _text1,
              fontSize: 24,
              fontWeight: FontWeight.w700,
              letterSpacing: -0.4,
            ),
          ),
          const SizedBox(height: 8),
          GestureDetector(
            onTap: _openContextSheet,
            child: Container(
              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 7),
              decoration: BoxDecoration(
                color: _surface2,
                borderRadius: BorderRadius.circular(20),
                border: Border.all(color: _border),
              ),
              child: Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Icon(_textbookMode ? Icons.menu_book_rounded : Icons.public_rounded, size: 14, color: _purpleL),
                  const SizedBox(width: 6),
                  Text(
                    '${_textbookMode ? 'Textbook Mode' : 'General AI'} · $_contextSummary',
                    style: const TextStyle(color: _text2, fontSize: 12, fontWeight: FontWeight.w500),
                  ),
                  const SizedBox(width: 4),
                  const Icon(Icons.tune_rounded, size: 14, color: _text2),
                ],
              ),
            ),
          ),
          const SizedBox(height: 28),
          GridView.builder(
            shrinkWrap: true,
            physics: const NeverScrollableScrollPhysics(),
            itemCount: _starterPrompts.length,
            gridDelegate: SliverGridDelegateWithFixedCrossAxisCount(
              crossAxisCount: isWide ? 2 : 1,
              mainAxisSpacing: 10,
              crossAxisSpacing: 10,
              mainAxisExtent: 74,
            ),
            itemBuilder: (_, i) {
              final item = _starterPrompts[i];
              return InkWell(
                borderRadius: BorderRadius.circular(16),
                onTap: () {
                  _ctrl.text = item.prompt;
                  _ctrl.selection = TextSelection.fromPosition(TextPosition(offset: _ctrl.text.length));
                },
                child: Container(
                  padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                  decoration: BoxDecoration(
                    color: _surface,
                    borderRadius: BorderRadius.circular(16),
                    border: Border.all(color: _border),
                  ),
                  child: Row(
                    children: [
                      Container(
                        width: 36,
                        height: 36,
                        decoration: BoxDecoration(
                          color: item.color.withValues(alpha: 0.14),
                          borderRadius: BorderRadius.circular(10),
                        ),
                        child: Icon(item.icon, color: item.color, size: 20),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(
                          mainAxisAlignment: MainAxisAlignment.center,
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(item.title, style: const TextStyle(color: _text1, fontSize: 13, fontWeight: FontWeight.w600)),
                            const SizedBox(height: 2),
                            Text(item.subtitle, style: const TextStyle(color: _text2, fontSize: 11), overflow: TextOverflow.ellipsis),
                          ],
                        ),
                      ),
                    ],
                  ),
                ),
              );
            },
          ),
        ],
      ),
    );
  }

  Widget _buildMessageList() {
    return ListView.builder(
      controller: _scroll,
      padding: const EdgeInsets.fromLTRB(16, 12, 16, 16),
      itemCount: _msgs.length + (_loading ? 1 : 0),
      itemBuilder: (_, i) {
        if (i == _msgs.length) return const _ThinkingRow();
        final m = _msgs[i];
        if (!m.isAi) {
          return Align(
            alignment: Alignment.centerRight,
            child: Container(
              margin: const EdgeInsets.only(bottom: 18, left: 48),
              padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
              decoration: BoxDecoration(
                gradient: _brandGradient,
                borderRadius: const BorderRadius.only(
                  topLeft: Radius.circular(22),
                  topRight: Radius.circular(22),
                  bottomLeft: Radius.circular(22),
                  bottomRight: Radius.circular(6),
                ),
                boxShadow: [
                  BoxShadow(
                    color: _purple.withValues(alpha: 0.35),
                    blurRadius: 16,
                    offset: const Offset(0, 6),
                  ),
                ],
              ),
              child: SelectableText(
                m.text,
                style: const TextStyle(color: Colors.white, fontSize: 14.5, height: 1.5, fontWeight: FontWeight.w500),
              ),
            ),
          );
        }

        return Padding(
          padding: const EdgeInsets.only(bottom: 22),
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Container(
                width: 28,
                height: 28,
                margin: const EdgeInsets.only(top: 2),
                decoration: BoxDecoration(
                  gradient: _brandGradient,
                  borderRadius: BorderRadius.circular(10),
                  boxShadow: [BoxShadow(color: _purple.withValues(alpha: 0.4), blurRadius: 10)],
                ),
                child: const Icon(Icons.auto_awesome, color: Colors.white, size: 15),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    if (m.provider != null)
                      Padding(
                        padding: const EdgeInsets.only(bottom: 4),
                        child: Text(
                          m.provider!,
                          style: const TextStyle(color: _purpleL, fontSize: 11, fontWeight: FontWeight.w600),
                        ),
                      ),
                    ..._buildAiResponseSegments(m),
                    if (m.pages.isNotEmpty) ...[
                      const SizedBox(height: 12),
                      const Text(
                        'BOOK PAGES USED · tap to zoom',
                        style: TextStyle(color: _text2, fontSize: 10.5, fontWeight: FontWeight.w800, letterSpacing: 0.8),
                      ),
                      const SizedBox(height: 8),
                      SizedBox(
                        height: 150,
                        child: ListView.separated(
                          scrollDirection: Axis.horizontal,
                          itemCount: m.pages.length,
                          separatorBuilder: (_, __) => const SizedBox(width: 10),
                          itemBuilder: (_, idx) {
                            final p = m.pages[idx];
                            final pg = p['printed_page_number'] ?? p['page_number'];
                            final g = (p['grade'] as num?)?.toInt() ?? 0;
                            final gLabel = g >= 13 ? 'L${g - 12}' : 'G$g';
                            return InkWell(
                              borderRadius: BorderRadius.circular(14),
                              onTap: () => _showPageImage(p),
                              child: Container(
                                width: 108,
                                clipBehavior: Clip.antiAlias,
                                decoration: BoxDecoration(
                                  color: _surface2,
                                  borderRadius: BorderRadius.circular(14),
                                  border: Border.all(color: _border),
                                ),
                                child: Stack(
                                  fit: StackFit.expand,
                                  children: [
                                    if (p['image_url'] != null)
                                      Image.network(
                                        p['image_url'].toString(),
                                        fit: BoxFit.cover,
                                        alignment: Alignment.topCenter,
                                        cacheWidth: 260,
                                        errorBuilder: (_, __, ___) => const Center(
                                          child: Icon(Icons.menu_book_rounded, color: _purpleL),
                                        ),
                                        loadingBuilder: (_, child, progress) => progress == null
                                            ? child
                                            : const Center(
                                                child: SizedBox(
                                                  width: 20,
                                                  height: 20,
                                                  child: CircularProgressIndicator(strokeWidth: 2, color: _purpleL),
                                                ),
                                              ),
                                      ),
                                    Positioned(
                                      left: 0,
                                      right: 0,
                                      bottom: 0,
                                      child: Container(
                                        padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 5),
                                        decoration: BoxDecoration(
                                          gradient: LinearGradient(
                                            begin: Alignment.topCenter,
                                            end: Alignment.bottomCenter,
                                            colors: [Colors.transparent, Colors.black.withValues(alpha: 0.85)],
                                          ),
                                        ),
                                        child: Text(
                                          '$gLabel ${p['subject']} · Pg $pg',
                                          maxLines: 1,
                                          overflow: TextOverflow.ellipsis,
                                          style: const TextStyle(color: Colors.white, fontSize: 10, fontWeight: FontWeight.w700),
                                        ),
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                            );
                          },
                        ),
                      ),
                    ],
                    if (m.unitReview != null) ...[
                      const SizedBox(height: 10),
                      FilledButton.icon(
                        icon: const Icon(Icons.menu_book),
                        label: Text(_language == 'am' ? 'ክለሳውን ጀምር' : 'Start the review'),
                        onPressed: () => Navigator.push(
                          context,
                          MaterialPageRoute(
                            builder: (_) => UnitReviewScreen(
                              grade: (m.unitReview!['grade'] as num).toInt(),
                              subject: m.unitReview!['subject'].toString(),
                              unit: (m.unitReview!['unit'] as num).toInt(),
                              language: _language,
                            ),
                          ),
                        ),
                      ),
                    ],
                    if (i == _msgs.length - 1 && m.actions.isNotEmpty && !_loading) ...[
                      const SizedBox(height: 10),
                      Wrap(
                        spacing: 8,
                        runSpacing: 8,
                        children: m.actions.map((a) => InkWell(
                              borderRadius: BorderRadius.circular(20),
                              onTap: () => _send(a),
                              child: Container(
                                padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 7),
                                decoration: BoxDecoration(
                                  color: _purple.withValues(alpha: 0.14),
                                  borderRadius: BorderRadius.circular(20),
                                  border: Border.all(color: _purple.withValues(alpha: 0.45)),
                                ),
                                child: Text(a, style: const TextStyle(color: _purpleL, fontSize: 12, fontWeight: FontWeight.w700)),
                              ),
                            )).toList(),
                      ),
                    ],
                    const SizedBox(height: 8),
                    Row(
                      children: [
                        _CopyButton(text: m.text),
                        const SizedBox(width: 8),
                        if (i > 0 && !_msgs[i - 1].isAi && !_loading)
                          InkWell(
                            borderRadius: BorderRadius.circular(8),
                            onTap: () => _send(_msgs[i - 1].text),
                            child: Container(
                              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
                              decoration: BoxDecoration(
                                color: _surface2,
                                borderRadius: BorderRadius.circular(8),
                                border: Border.all(color: _border),
                              ),
                              child: const Row(
                                mainAxisSize: MainAxisSize.min,
                                children: [
                                  Icon(Icons.refresh_rounded, size: 13, color: _text2),
                                  SizedBox(width: 4),
                                  Text('Retry', style: TextStyle(fontSize: 11, color: _text2, fontWeight: FontWeight.w600)),
                                ],
                              ),
                            ),
                          ),
                      ],
                    ),
                  ],
                ),
              ),
            ],
          ),
        );
      },
    );
  }

  Widget _buildInputComposer() {
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(14, 6, 14, 12),
        child: Container(
          decoration: BoxDecoration(
            color: _surface,
            borderRadius: BorderRadius.circular(28),
            border: Border.all(color: _purple.withValues(alpha: 0.35), width: 1.2),
            boxShadow: [
              BoxShadow(
                color: _purple.withValues(alpha: 0.22),
                blurRadius: 28,
                offset: const Offset(0, 8),
              ),
            ],
          ),
          padding: const EdgeInsets.fromLTRB(14, 8, 8, 8),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Row(
                children: [
                  Expanded(
                    child: TextField(
                      controller: _ctrl,
                      style: const TextStyle(color: _text1, fontSize: 14.5),
                      minLines: 1,
                      maxLines: 5,
                      textInputAction: TextInputAction.send,
                      onSubmitted: (_) => _send(),
                      decoration: InputDecoration(
                        hintText: _language == 'am'
                            ? 'ለፊደልሊንክ AI ጥያቄዎን ይጻፉ...'
                            : 'Ask FidelLink AI anything...',
                        hintStyle: const TextStyle(color: _text2, fontSize: 14),
                        border: InputBorder.none,
                        isDense: true,
                        contentPadding: const EdgeInsets.symmetric(vertical: 6),
                      ),
                    ),
                  ),
                  const SizedBox(width: 8),
                  GestureDetector(
                    onTap: _loading ? null : () => _send(),
                    child: AnimatedContainer(
                      duration: const Duration(milliseconds: 180),
                      width: 38,
                      height: 38,
                      decoration: BoxDecoration(
                        gradient: _loading
                            ? const LinearGradient(colors: [_surface2, _surface2])
                            : _brandGradient,
                        shape: BoxShape.circle,
                      ),
                      child: Icon(
                        _loading ? Icons.hourglass_top_rounded : Icons.arrow_upward_rounded,
                        color: Colors.white,
                        size: 20,
                      ),
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 6),
              Row(
                children: [
                  _ComposerToggleChip(
                    icon: _textbookMode ? Icons.menu_book_rounded : Icons.public_rounded,
                    label: _textbookMode ? 'Textbook' : 'General',
                    active: _textbookMode,
                    onTap: () => setState(() => _textbookMode = !_textbookMode),
                  ),
                  const SizedBox(width: 6),
                  _ComposerToggleChip(
                    icon: Icons.psychology_rounded,
                    label: 'Deep Think',
                    active: _deepThink,
                    onTap: () => setState(() => _deepThink = !_deepThink),
                  ),
                  const Spacer(),
                  GestureDetector(
                    onTap: _openContextSheet,
                    child: Text(
                      _contextSummary,
                      style: const TextStyle(color: _text2, fontSize: 11),
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _buildSplitBookPanel() {
    final page = _selectedPageForSplitView!;
    final imageUrl = ApiConfig.resolveMediaUrl(page['image_url']?.toString());
    return Container(
      color: _surface,
      child: Column(
        children: [
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
            decoration: const BoxDecoration(
              color: _surface2,
              border: Border(bottom: BorderSide(color: _border)),
            ),
            child: Row(
              children: [
                const Icon(Icons.menu_book_rounded, color: _purpleL, size: 18),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    'Grade ${page['grade']} ${page['subject']} · Page ${page['printed_page_number'] ?? page['page_number']}',
                    style: const TextStyle(color: _text1, fontSize: 13, fontWeight: FontWeight.w600),
                  ),
                ),
                IconButton(
                  icon: const Icon(Icons.close, color: _text2, size: 18),
                  onPressed: () => setState(() => _showSplitBookPanel = false),
                ),
              ],
            ),
          ),
          Expanded(
            child: imageUrl != null
                ? _PageImageViewer(
                    imageUrl: imageUrl,
                    cropTop: (page['crop_top'] as num?)?.toDouble(),
                    cropBottom: (page['crop_bottom'] as num?)?.toDouble(),
                    cropConfident: page['crop_confident'] == true,
                  )
                : SingleChildScrollView(
                    padding: const EdgeInsets.all(16),
                    child: SelectableText(
                      (page['preview'] ?? 'No preview available.').toString(),
                      style: const TextStyle(color: _text1, fontSize: 14, height: 1.6),
                    ),
                  ),
          ),
        ],
      ),
    );
  }
}

class _ComposerToggleChip extends StatelessWidget {
  final IconData icon;
  final String label;
  final bool active;
  final VoidCallback onTap;

  const _ComposerToggleChip({
    required this.icon,
    required this.label,
    required this.active,
    required this.onTap,
  });

  @override
  Widget build(BuildContext context) {
    return GestureDetector(
      onTap: onTap,
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
        decoration: BoxDecoration(
          color: active ? _purple.withValues(alpha: 0.22) : _surface2,
          borderRadius: BorderRadius.circular(14),
          border: Border.all(color: active ? _purpleL : _border),
        ),
        child: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(icon, size: 13, color: active ? _purpleL : _text2),
            const SizedBox(width: 5),
            Text(
              label,
              style: TextStyle(
                color: active ? _text1 : _text2,
                fontSize: 11,
                fontWeight: FontWeight.w600,
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _ThinkingRow extends StatefulWidget {
  const _ThinkingRow();

  @override
  State<_ThinkingRow> createState() => _ThinkingRowState();
}

class _ThinkingRowState extends State<_ThinkingRow>
    with SingleTickerProviderStateMixin {
  late final AnimationController _anim;

  @override
  void initState() {
    super.initState();
    _anim = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 900),
    )..repeat(reverse: true);
  }

  @override
  void dispose() {
    _anim.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 18),
      child: Row(
        children: [
          FadeTransition(
            opacity: Tween<double>(begin: 0.4, end: 1.0).animate(_anim),
            child: Container(
              width: 28,
              height: 28,
              decoration: BoxDecoration(
                gradient: const LinearGradient(colors: [_purple, _cyan]),
                borderRadius: BorderRadius.circular(9),
              ),
              child: const Icon(Icons.auto_awesome, color: Colors.white, size: 15),
            ),
          ),
          const SizedBox(width: 12),
          const Text(
            'Thinking...',
            style: TextStyle(color: _text2, fontSize: 13.5, fontStyle: FontStyle.italic),
          ),
        ],
      ),
    );
  }
}

class _StarterPrompt {
  final IconData icon;
  final Color color;
  final String title;
  final String subtitle;
  final String prompt;

  const _StarterPrompt({
    required this.icon,
    required this.color,
    required this.title,
    required this.subtitle,
    required this.prompt,
  });
}

class _Msg {
  final bool isAi;
  final String text;
  final String? provider;
  final List<Map<String, dynamic>> pages;
  final List<String> actions;
  final Map<String, dynamic>? unitReview; // {grade, subject, unit, total_parts}: offer the full-unit review

  _Msg({required this.isAi, required this.text, this.provider, this.pages = const [], this.actions = const [], this.unitReview});
}

extension on Iterable<_Msg> {
  Iterable<_Msg> takeLast(int n) {
    final list = toList();
    return list.length <= n ? list : list.sublist(list.length - n);
  }
}

class _CopyButton extends StatefulWidget {
  final String text;
  const _CopyButton({required this.text});

  @override
  State<_CopyButton> createState() => _CopyButtonState();
}

class _CopyButtonState extends State<_CopyButton> {
  bool _copied = false;

  Future<void> _copy() async {
    try {
      await Clipboard.setData(ClipboardData(text: widget.text));
      if (!mounted) return;
      setState(() => _copied = true);
      Future.delayed(const Duration(seconds: 2), () {
        if (mounted) setState(() => _copied = false);
      });
    } catch (_) {}
  }

  @override
  Widget build(BuildContext context) {
    return InkWell(
      onTap: _copy,
      borderRadius: BorderRadius.circular(8),
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
        decoration: BoxDecoration(
          color: _copied ? const Color(0xFF064E3B) : _surface2,
          borderRadius: BorderRadius.circular(8),
          border: Border.all(color: _copied ? const Color(0xFF10B981) : _border),
        ),
        child: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(
              _copied ? Icons.check_rounded : Icons.copy_rounded,
              size: 13,
              color: _copied ? const Color(0xFF34D399) : _text2,
            ),
            const SizedBox(width: 4),
            Text(
              _copied ? 'Copied' : 'Copy',
              style: TextStyle(
                fontSize: 11,
                fontWeight: FontWeight.w600,
                color: _copied ? const Color(0xFF34D399) : _text2,
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _PageImageViewer extends StatefulWidget {
  final String imageUrl;
  final double? cropTop;
  final double? cropBottom;
  final bool cropConfident;
  const _PageImageViewer({
    required this.imageUrl,
    this.cropTop,
    this.cropBottom,
    this.cropConfident = false,
  });

  @override
  State<_PageImageViewer> createState() => _PageImageViewerState();
}

class _PageImageViewerState extends State<_PageImageViewer> {
  final TransformationController _controller = TransformationController();
  TapDownDetails? _doubleTapDetails;
  ImageStream? _stream;
  ImageStreamListener? _listener;
  Size? _imgSize;
  Size? _viewport;
  bool _failed = false;
  bool _focused = false;
  bool _initialApplied = false;

  bool get _hasRegion =>
      widget.cropConfident &&
      widget.cropTop != null &&
      widget.cropBottom != null &&
      (widget.cropBottom! - widget.cropTop!) < 0.95;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_stream == null) _resolveImage();
  }

  int _attempt = 0;

  void _resolveImage() {
    // Slow networks often fail the first load; retry a few times with a
    // cache-busting URL before giving up.
    final url = _attempt == 0
        ? widget.imageUrl
        : '${widget.imageUrl}${widget.imageUrl.contains('?') ? '&' : '?'}r=$_attempt';
    final stream = NetworkImage(url).resolve(createLocalImageConfiguration(context));
    final listener = ImageStreamListener(
      (info, _) {
        if (!mounted) return;
        setState(() => _imgSize = Size(info.image.width.toDouble(), info.image.height.toDouble()));
      },
      onError: (e, st) {
        if (!mounted) return;
        if (_attempt < 3) {
          _attempt++;
          Future.delayed(const Duration(seconds: 2), () {
            if (mounted) _resolveImage();
          });
        } else {
          setState(() => _failed = true);
        }
      },
    );
    stream.addListener(listener);
    _stream = stream;
    _listener = listener;
  }

  void _retry() {
    setState(() {
      _failed = false;
      _attempt = 0;
      _imgSize = null;
    });
    _resolveImage();
  }

  @override
  void dispose() {
    if (_listener != null) _stream?.removeListener(_listener!);
    _controller.dispose();
    super.dispose();
  }

  /// Matrix that zooms so the estimated answer region fills the viewport.
  Matrix4 _regionMatrix(Size vp, Size img) {
    final base = math.min(vp.width / img.width, vp.height / img.height);
    final h = img.height * base;
    final oy = (vp.height - h) / 2;
    final top = widget.cropTop!.clamp(0.0, 1.0).toDouble();
    final bottom = widget.cropBottom!.clamp(0.0, 1.0).toDouble();
    final y0 = oy + top * h;
    final y1 = oy + bottom * h;
    final regionH = (y1 - y0).clamp(40.0, vp.height).toDouble();
    final z = (vp.height / regionH).clamp(1.0, 3.0).toDouble();
    final tx = vp.width / 2 * (1 - z);
    final ty = (-z * (y0 - 8)).clamp(vp.height * (1 - z), 0.0).toDouble();
    return Matrix4.diagonal3Values(z, z, 1.0)..setTranslationRaw(tx, ty, 0);
  }

  void _toggleFocus() {
    if (_viewport == null || _imgSize == null) return;
    setState(() {
      if (_focused) {
        _controller.value = Matrix4.identity();
        _focused = false;
      } else {
        _controller.value = _regionMatrix(_viewport!, _imgSize!);
        _focused = true;
      }
    });
  }

  void _setScale(double newScale, Offset focalPoint) {
    final clamped = newScale.clamp(1.0, 5.0).toDouble();
    final oldScale = _controller.value.getMaxScaleOnAxis();
    final t = _controller.value.getTranslation();
    final childX = (focalPoint.dx - t.x) / oldScale;
    final childY = (focalPoint.dy - t.y) / oldScale;
    _controller.value = Matrix4.diagonal3Values(clamped, clamped, 1.0)
      ..setTranslationRaw(
        focalPoint.dx - childX * clamped,
        focalPoint.dy - childY * clamped,
        0,
      );
  }

  void _handleDoubleTap() {
    if (_doubleTapDetails == null) return;
    final current = _controller.value.getMaxScaleOnAxis();
    if (current > 1.2) {
      _controller.value = Matrix4.identity();
      setState(() => _focused = false);
    } else {
      _setScale(2.5, _doubleTapDetails!.localPosition);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (_failed) {
      return Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Text('Page image could not load.', style: TextStyle(color: _text2)),
            const SizedBox(height: 10),
            OutlinedButton.icon(
              onPressed: _retry,
              icon: const Icon(Icons.refresh_rounded, size: 18),
              label: const Text('Try again'),
            ),
          ],
        ),
      );
    }
    if (_imgSize == null) {
      return const Center(child: CircularProgressIndicator(color: _purpleL));
    }

    return LayoutBuilder(
      builder: (context, c) {
        final vp = Size(
          c.maxWidth.isFinite ? c.maxWidth : MediaQuery.sizeOf(context).width,
          c.maxHeight.isFinite ? c.maxHeight : MediaQuery.sizeOf(context).height * 0.6,
        );
        _viewport = vp;

        // First time only: jump straight to the part of the page with the answer.
        if (!_initialApplied) {
          _initialApplied = true;
          if (_hasRegion) {
            WidgetsBinding.instance.addPostFrameCallback((_) {
              if (!mounted) return;
              _controller.value = _regionMatrix(vp, _imgSize!);
              setState(() => _focused = true);
            });
          }
        }

        return Stack(
          children: [
            GestureDetector(
              onDoubleTapDown: (d) => _doubleTapDetails = d,
              onDoubleTap: _handleDoubleTap,
              child: InteractiveViewer(
                transformationController: _controller,
                minScale: 1.0,
                maxScale: 6.0,
                child: SizedBox(
                  width: vp.width,
                  height: vp.height,
                  child: Image(
                    image: NetworkImage(widget.imageUrl),
                    fit: BoxFit.contain,
                    errorBuilder: (_, __, ___) => const Center(
                      child: Text('Page image not available.', style: TextStyle(color: _text2)),
                    ),
                  ),
                ),
              ),
            ),
            if (_hasRegion)
              Positioned(
                top: 10,
                right: 10,
                child: Material(
                  color: Colors.black.withValues(alpha: 0.6),
                  borderRadius: BorderRadius.circular(20),
                  child: InkWell(
                    borderRadius: BorderRadius.circular(20),
                    onTap: _toggleFocus,
                    child: Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 7),
                      child: Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Icon(
                            _focused ? Icons.fit_screen_rounded : Icons.center_focus_strong_rounded,
                            size: 16,
                            color: Colors.white,
                          ),
                          const SizedBox(width: 6),
                          Text(
                            _focused ? 'Full page' : 'Zoom to answer',
                            style: const TextStyle(color: Colors.white, fontSize: 12, fontWeight: FontWeight.w600),
                          ),
                        ],
                      ),
                    ),
                  ),
                ),
              ),
          ],
        );
      },
    );
  }
}

extension on _AiScreenState {
  MarkdownStyleSheet _aiMarkdownStyle() => MarkdownStyleSheet(
        p: const TextStyle(color: _text1, fontSize: 15.5, height: 1.7),
        pPadding: const EdgeInsets.only(bottom: 4),
        h3Padding: const EdgeInsets.only(top: 14, bottom: 4),
        listIndent: 22,
        h1: const TextStyle(color: _text1, fontSize: 19, fontWeight: FontWeight.bold),
        h2: const TextStyle(color: _purpleL, fontSize: 16.5, fontWeight: FontWeight.bold),
        h3: const TextStyle(color: _cyan, fontSize: 16, fontWeight: FontWeight.w700),
        strong: const TextStyle(color: Colors.white, fontWeight: FontWeight.w700),
        listBullet: const TextStyle(color: _purpleL),
        code: const TextStyle(
          color: _cyan,
          backgroundColor: Color(0xFF0F172A),
          fontSize: 13,
        ),
        codeblockDecoration: BoxDecoration(
          color: const Color(0xFF0F172A),
          borderRadius: BorderRadius.circular(10),
          border: Border.all(color: _border),
        ),
        blockquoteDecoration: const BoxDecoration(
          color: _surface,
          border: Border(left: BorderSide(color: _purpleL, width: 3)),
        ),
      );

  List<Widget> _buildAiResponseSegments(_Msg m) {
    final tagRe = RegExp(r'\[\[SOURCE:(\d+)\]\]');
    final matches = tagRe.allMatches(m.text).toList();
    final style = _aiMarkdownStyle();

    if (matches.isEmpty || m.pages.isEmpty) {
      final cleanText = m.text.replaceAll(tagRe, '').trim();
      final widgets = <Widget>[
        MarkdownBody(data: cleanText, selectable: true, styleSheet: style),
      ];
      // Show up to 3 focused cropped cards even if inline tags were omitted
      final imgPages = m.pages.where((p) => p['has_image'] == true && p['image_url'] != null).take(3).toList();
      for (final p in imgPages) {
        widgets.add(const SizedBox(height: 10));
        widgets.add(_InlineSourceImageCard(
          page: p,
          onOpenFullscreen: () => _showPageImage(p),
        ));
      }
      return widgets;
    }

    final widgets = <Widget>[];
    int cursor = 0;
    for (final match in matches) {
      final chunk = m.text.substring(cursor, match.start).trim();
      if (chunk.isNotEmpty) {
        widgets.add(MarkdownBody(data: chunk, selectable: true, styleSheet: style));
      }
      final srcIdx = (int.tryParse(match.group(1) ?? '') ?? 0) - 1;
      if (srcIdx >= 0 && srcIdx < m.pages.length) {
        final p = m.pages[srcIdx];
        if (p['has_image'] == true && p['image_url'] != null) {
          widgets.add(const SizedBox(height: 8));
          widgets.add(_InlineSourceImageCard(
            page: p,
            onOpenFullscreen: () => _showPageImage(p),
          ));
          widgets.add(const SizedBox(height: 8));
        }
      }
      cursor = match.end;
    }
    final tail = m.text.substring(cursor).trim();
    if (tail.isNotEmpty) {
      widgets.add(MarkdownBody(data: tail, selectable: true, styleSheet: style));
    }
    return widgets;
  }
}

class _InlineSourceImageCard extends StatefulWidget {
  final Map<String, dynamic> page;
  final VoidCallback onOpenFullscreen;

  const _InlineSourceImageCard({
    required this.page,
    required this.onOpenFullscreen,
  });

  @override
  State<_InlineSourceImageCard> createState() => _InlineSourceImageCardState();
}

class _InlineSourceImageCardState extends State<_InlineSourceImageCard> {
  late bool _showFullPage = widget.page['show_full'] == true;

  @override
  Widget build(BuildContext context) {
    final g = (widget.page['grade'] as num?)?.toInt() ?? 0;
    final gLabel = g >= 13 ? 'College L${g - 12}' : 'Grade $g';
    final subject = (widget.page['subject'] ?? '').toString();
    final pg = widget.page['printed_page_number'] ?? widget.page['page_number'];
    final rawUrl = widget.page['image_url'] as String? ?? '';
    final url = ApiConfig.resolveMediaUrl(rawUrl) ?? rawUrl;

    final confident = widget.page['crop_confident'] == true;
    final cropTop = ((widget.page['crop_top'] as num?)?.toDouble() ?? 0.0).clamp(0.0, 0.85).toDouble();
    final cropBottom = ((widget.page['crop_bottom'] as num?)?.toDouble() ?? 1.0).clamp(cropTop + 0.20, 1.0).toDouble();
    final sliceHeight = (cropBottom - cropTop).clamp(0.25, 1.0).toDouble();
    // Map [cropTop, cropBottom] vertically into Align(-1..+1)
    final denom = 1.0 - sliceHeight;
    final alignY = !confident
        ? -1.0
        : (denom <= 0.001 ? 0.0 : (-1.0 + 2.0 * (cropTop / denom)).clamp(-1.0, 1.0).toDouble());

    return Container(
      decoration: BoxDecoration(
        color: _surface2,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: _purple.withValues(alpha: 0.4)),
      ),
      clipBehavior: Clip.antiAlias,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 7),
            color: _surface,
            child: Row(
              children: [
                const Icon(Icons.crop_free_rounded, size: 15, color: _purpleL),
                const SizedBox(width: 6),
                Expanded(
                  child: Text(
                    '$gLabel · $subject · Pg $pg',
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(color: _text1, fontSize: 11.5, fontWeight: FontWeight.w600),
                  ),
                ),
                InkWell(
                  onTap: () => setState(() => _showFullPage = !_showFullPage),
                  borderRadius: BorderRadius.circular(8),
                  child: Container(
                    padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                    decoration: BoxDecoration(
                      color: _showFullPage ? _cyan.withValues(alpha: 0.16) : _purple.withValues(alpha: 0.20),
                      borderRadius: BorderRadius.circular(8),
                    ),
                    child: Text(
                      _showFullPage ? 'Focused' : 'Full Page',
                      style: TextStyle(
                        color: _showFullPage ? _cyan : _purpleL,
                        fontSize: 10.5,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                  ),
                ),
                const SizedBox(width: 4),
                InkWell(
                  onTap: widget.onOpenFullscreen,
                  borderRadius: BorderRadius.circular(8),
                  child: const Padding(
                    padding: EdgeInsets.all(4),
                    child: Icon(Icons.fullscreen_rounded, size: 17, color: _text2),
                  ),
                ),
              ],
            ),
          ),
          GestureDetector(
            onTap: widget.onOpenFullscreen,
            child: Container(
              color: Colors.white,
              constraints: _showFullPage
                  ? const BoxConstraints(maxHeight: 420)
                  : (confident ? null : const BoxConstraints(maxHeight: 300)),
              child: _showFullPage
                  ? Image.network(
                      url,
                      fit: BoxFit.contain,
                      errorBuilder: (_, __, ___) => const Padding(
                        padding: EdgeInsets.all(16),
                        child: Text('Image unavailable', style: TextStyle(color: _text2)),
                      ),
                    )
                  : ClipRect(
                      child: Align(
                        alignment: Alignment(0.0, alignY),
                        heightFactor: confident ? sliceHeight : 1.0,
                        child: Image.network(
                          url,
                          width: double.infinity,
                          fit: BoxFit.fitWidth,
                          loadingBuilder: (_, child, progress) => progress == null
                              ? child
                              : const SizedBox(
                                  height: 120,
                                  child: Center(child: CircularProgressIndicator(color: _purpleL, strokeWidth: 2.5)),
                                ),
                          errorBuilder: (_, __, ___) => const Padding(
                            padding: EdgeInsets.all(16),
                            child: Text('Image unavailable', style: TextStyle(color: _text2)),
                          ),
                        ),
                      ),
                    ),
            ),
          ),
        ],
      ),
    );
  }
}

import 'package:flutter/material.dart';
import '../../core/api_client.dart';
import '../../core/api_config.dart';

class BookReaderScreen extends StatefulWidget {
  final int? initialGrade;
  final String? initialSubject;
  final int? initialPage;

  const BookReaderScreen({
    super.key,
    this.initialGrade,
    this.initialSubject,
    this.initialPage,
  });

  @override
  State<BookReaderScreen> createState() => _BookReaderScreenState();
}

class _BookReaderScreenState extends State<BookReaderScreen> {
  final _api = ApiClient();

  static const _collegeDepartments = <Map<String, String>>[
    {'key': 'All', 'label': 'All Departments'},
    {'key': 'Automotive_Technology', 'label': 'Automotive Technology'},
    {'key': 'Business', 'label': 'Business'},
    {'key': 'Electrical', 'label': 'Electrical'},
    {'key': 'Hotel&turism', 'label': 'Hotel & Tourism'},
    {'key': 'ICT', 'label': 'ICT'},
    {'key': 'Manufacturing', 'label': 'Manufacturing'},
    {'key': 'Textile&garment', 'label': 'Textile & Garment'},
  ];

  int _selectedGrade = 9;
  String _selectedDepartment = 'All';
  bool _loadingBooks = false;
  List<Map<String, dynamic>> _books = [];
  String? _booksError;

  // Active reading state
  Map<String, dynamic>? _activeBook;
  Map<String, dynamic>? _activePage;
  List<Map<String, dynamic>> _chapters = [];
  bool _loadingPage = false;
  bool _showTextView = false;

  @override
  void initState() {
    super.initState();
    if (widget.initialGrade != null) {
      _selectedGrade = widget.initialGrade!;
    }
    if (widget.initialSubject != null && widget.initialGrade != null) {
      _openBook({
        'grade': widget.initialGrade!,
        'subject': widget.initialSubject!,
        'title': widget.initialSubject!,
        'first_page': widget.initialPage ?? 1,
      }, startPage: widget.initialPage ?? 1);
    } else {
      _loadBooks();
    }
  }

  bool get _isCollege => _selectedGrade >= 13;

  Future<void> _loadBooks() async {
    setState(() {
      _loadingBooks = true;
      _booksError = null;
    });

    final res = await _api.safeCall(() => _api.dio.get(
          '/ai/textbook/books',
          queryParameters: {
            'grade': _selectedGrade,
            if (_isCollege && _selectedDepartment != 'All')
              'department': _selectedDepartment,
          },
        ));

    if (!mounted) return;
    if (res.success && res.data != null) {
      final raw = res.data!['books'];
      final list = raw is List
          ? raw.map((e) => Map<String, dynamic>.from(e as Map)).toList()
          : <Map<String, dynamic>>[];
      setState(() {
        _books = list;
        _loadingBooks = false;
      });
    } else {
      setState(() {
        _loadingBooks = false;
        _booksError = res.message.isNotEmpty ? res.message : 'Failed to load books.';
      });
    }
  }

  Future<void> _openBook(Map<String, dynamic> book, {int? startPage}) async {
    setState(() {
      _activeBook = book;
      _activePage = null;
      _chapters = [];
    });
    final page = startPage ?? (book['first_page'] as num?)?.toInt() ?? 1;
    await Future.wait([
      _loadPage(page),
      _loadChapters(),
    ]);
  }

  Future<void> _loadPage(int pageNumber) async {
    if (_activeBook == null) return;
    setState(() => _loadingPage = true);

    final grade = (_activeBook!['grade'] as num).toInt();
    final subject = _activeBook!['subject'] as String;

    final res = await _api.safeCall(() => _api.dio.get(
          '/ai/textbook/page',
          queryParameters: {
            'grade': grade,
            'subject': subject,
            'page': pageNumber,
          },
        ));

    if (!mounted) return;
    setState(() {
      _loadingPage = false;
      if (res.success && res.data?['page'] is Map) {
        _activePage = Map<String, dynamic>.from(res.data!['page'] as Map);
      }
    });
  }

  Future<void> _loadChapters() async {
    if (_activeBook == null) return;
    final grade = (_activeBook!['grade'] as num).toInt();
    final subject = _activeBook!['subject'] as String;
    final res = await _api.safeCall(() => _api.dio.get(
          '/ai/textbook/chapters/$grade/${Uri.encodeComponent(subject)}',
          queryParameters: {'subject': subject},
        ));
    if (!mounted) return;
    if (res.success && res.data?['chapters'] is List) {
      setState(() {
        _chapters = (res.data!['chapters'] as List)
            .map((e) => Map<String, dynamic>.from(e as Map))
            .toList();
      });
    }
  }

  void _showJumpToPageDialog() {
    if (_activePage == null) return;
    final minP = (_activePage!['min_page'] as num?)?.toInt() ?? 1;
    final maxP = (_activePage!['max_page'] as num?)?.toInt() ?? 999;
    final ctrl = TextEditingController(text: '${_activePage!['page_number']}');

    showDialog(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Go to Page'),
        content: TextField(
          controller: ctrl,
          keyboardType: TextInputType.number,
          autofocus: true,
          decoration: InputDecoration(
            labelText: 'Page ($minP - $maxP)',
            border: const OutlineInputBorder(),
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('Cancel')),
          FilledButton(
            onPressed: () {
              final target = int.tryParse(ctrl.text.trim());
              Navigator.pop(ctx);
              if (target != null && target >= minP && target <= maxP) {
                _loadPage(target);
              }
            },
            child: const Text('Go'),
          ),
        ],
      ),
    ).then((_) => ctrl.dispose());
  }

  void _showChaptersSheet() {
    showModalBottomSheet(
      context: context,
      builder: (ctx) => SafeArea(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Padding(
              padding: EdgeInsets.all(16),
              child: Text('Chapters / Units', style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold)),
            ),
            const Divider(height: 1),
            if (_chapters.isEmpty)
              const Padding(
                padding: EdgeInsets.all(24),
                child: Text('No chapter markers found for this book.'),
              )
            else
              Flexible(
                child: ListView.builder(
                  shrinkWrap: true,
                  itemCount: _chapters.length,
                  itemBuilder: (_, i) {
                    final ch = _chapters[i];
                    final title = (ch['chapter'] ?? ch['subject'] ?? 'Section').toString();
                    final firstPage = (ch['first_page'] as num?)?.toInt() ?? 1;
                    return ListTile(
                      leading: const Icon(Icons.bookmark_outline, color: Color(0xFF7C3AED)),
                      title: Text(title),
                      trailing: Text('Pg $firstPage', style: const TextStyle(color: Colors.grey)),
                      onTap: () {
                        Navigator.pop(ctx);
                        _loadPage(firstPage);
                      },
                    );
                  },
                ),
              ),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    if (_activeBook != null) {
      return _buildReaderView();
    }
    return _buildLibraryView();
  }

  Widget _buildLibraryView() {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Textbook Library'),
        backgroundColor: const Color(0xFF7C3AED),
        foregroundColor: Colors.white,
        actions: [
          IconButton(icon: const Icon(Icons.refresh), onPressed: _loadBooks),
        ],
      ),
      body: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          // Grade / College Level selector
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
            color: Theme.of(context).colorScheme.surfaceContainerHighest.withValues(alpha: 0.4),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                SingleChildScrollView(
                  scrollDirection: Axis.horizontal,
                  child: Row(
                    children: List.generate(16, (i) {
                      final g = i + 1;
                      final label = g <= 12 ? 'Grade $g' : 'College L${g - 12}';
                      final selected = _selectedGrade == g;
                      return Padding(
                        padding: const EdgeInsets.only(right: 6),
                        child: ChoiceChip(
                          label: Text(label),
                          selected: selected,
                          onSelected: (_) {
                            setState(() {
                              _selectedGrade = g;
                              if (g < 13) _selectedDepartment = 'All';
                            });
                            _loadBooks();
                          },
                        ),
                      );
                    }),
                  ),
                ),
                if (_isCollege) ...[
                  const SizedBox(height: 8),
                  SingleChildScrollView(
                    scrollDirection: Axis.horizontal,
                    child: Row(
                      children: _collegeDepartments.map((dept) {
                        final selected = _selectedDepartment == dept['key'];
                        return Padding(
                          padding: const EdgeInsets.only(right: 6),
                          child: FilterChip(
                            label: Text(dept['label']!),
                            selected: selected,
                            onSelected: (_) {
                              setState(() => _selectedDepartment = dept['key']!);
                              _loadBooks();
                            },
                          ),
                        );
                      }).toList(),
                    ),
                  ),
                ],
              ],
            ),
          ),
          Expanded(
            child: _loadingBooks
                ? const Center(child: CircularProgressIndicator())
                : _booksError != null
                    ? Center(
                        child: Column(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            Text(_booksError!),
                            const SizedBox(height: 8),
                            FilledButton(onPressed: _loadBooks, child: const Text('Retry')),
                          ],
                        ),
                      )
                    : _books.isEmpty
                        ? const Center(child: Text('No textbooks found for this selection.'))
                        : ListView.builder(
                            padding: const EdgeInsets.all(12),
                            itemCount: _books.length,
                            itemBuilder: (_, i) {
                              final b = _books[i];
                              final dept = b['department'] as String?;
                              return Card(
                                child: ListTile(
                                  leading: CircleAvatar(
                                    backgroundColor: const Color(0xFF7C3AED).withValues(alpha: 0.15),
                                    child: const Icon(Icons.menu_book, color: Color(0xFF7C3AED)),
                                  ),
                                  title: Text(
                                    (b['title'] ?? b['subject']).toString(),
                                    style: const TextStyle(fontWeight: FontWeight.w600),
                                  ),
                                  subtitle: Text(
                                    '${b['level_label']}${dept != null ? ' · ${dept.replaceAll('_', ' ')}' : ''} · ${b['total_pages']} pages',
                                  ),
                                  trailing: const Icon(Icons.chevron_right),
                                  onTap: () => _openBook(b),
                                ),
                              );
                            },
                          ),
          ),
        ],
      ),
    );
  }

  Widget _buildReaderView() {
    final title = (_activeBook?['title'] ?? _activeBook?['subject'] ?? 'Book').toString();
    final page = _activePage;
    final imageUrl = page != null ? ApiConfig.resolveMediaUrl(page['image_url']?.toString()) : null;
    final prevPage = (page?['prev_page'] as num?)?.toInt();
    final nextPage = (page?['next_page'] as num?)?.toInt();
    final isWide = MediaQuery.sizeOf(context).width >= 900;

    return Scaffold(
      appBar: AppBar(
        leading: IconButton(
          icon: const Icon(Icons.arrow_back),
          onPressed: () {
            if (widget.initialSubject != null) {
              Navigator.of(context).pop();
            } else {
              setState(() {
                _activeBook = null;
                _activePage = null;
              });
            }
          },
        ),
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(title, style: const TextStyle(fontSize: 15, fontWeight: FontWeight.bold), overflow: TextOverflow.ellipsis),
            if (page?['chapter'] != null)
              Text(page!['chapter'].toString(), style: const TextStyle(fontSize: 11, color: Colors.white70)),
          ],
        ),
        backgroundColor: const Color(0xFF7C3AED),
        foregroundColor: Colors.white,
        actions: [
          IconButton(
            icon: Icon(_showTextView ? Icons.image_outlined : Icons.article_outlined),
            tooltip: _showTextView ? 'Show Page Image' : 'Show Extracted Text',
            onPressed: () => setState(() => _showTextView = !_showTextView),
          ),
          IconButton(
            icon: const Icon(Icons.list_alt),
            tooltip: 'Chapters',
            onPressed: _showChaptersSheet,
          ),
        ],
      ),
      body: _loadingPage
          ? const Center(child: CircularProgressIndicator())
          : page == null
              ? const Center(child: Text('Could not load this page.'))
              : isWide
                  ? Row(
                      children: [
                        Expanded(flex: 3, child: _buildImagePane(imageUrl)),
                        const VerticalDivider(width: 1),
                        Expanded(flex: 2, child: _buildTextPane(page)),
                      ],
                    )
                  : (_showTextView ? _buildTextPane(page) : _buildImagePane(imageUrl)),
      bottomNavigationBar: page == null
          ? null
          : SafeArea(
              child: Container(
                padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                decoration: BoxDecoration(
                  color: Theme.of(context).colorScheme.surface,
                  border: Border(top: BorderSide(color: Colors.grey.shade300)),
                ),
                child: Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    OutlinedButton.icon(
                      onPressed: prevPage != null ? () => _loadPage(prevPage) : null,
                      icon: const Icon(Icons.chevron_left),
                      label: const Text('Prev'),
                    ),
                    TextButton(
                      onPressed: _showJumpToPageDialog,
                      child: Text(
                        'Page ${page['printed_page_number'] ?? page['page_number']} / ${page['max_page'] ?? page['total_pages']}',
                        style: const TextStyle(fontWeight: FontWeight.bold),
                      ),
                    ),
                    FilledButton.icon(
                      onPressed: nextPage != null ? () => _loadPage(nextPage) : null,
                      icon: const Icon(Icons.chevron_right),
                      label: const Text('Next'),
                    ),
                  ],
                ),
              ),
            ),
    );
  }

  Widget _buildImagePane(String? imageUrl) {
    if (imageUrl == null) {
      return const Center(child: Text('No page image available.'));
    }
    return InteractiveViewer(
      minScale: 0.8,
      maxScale: 4.0,
      child: Center(
        child: Image.network(
          imageUrl,
          fit: BoxFit.contain,
          loadingBuilder: (_, child, progress) {
            if (progress == null) return child;
            return const Center(child: CircularProgressIndicator());
          },
          errorBuilder: (_, __, ___) => const Center(
            child: Padding(
              padding: EdgeInsets.all(24),
              child: Text('Could not load page image. Switch to text view from the top bar.'),
            ),
          ),
        ),
      ),
    );
  }

  Widget _buildTextPane(Map<String, dynamic> page) {
    final content = (page['content'] ?? '').toString().trim();
    return SingleChildScrollView(
      padding: const EdgeInsets.all(16),
      child: SelectableText(
        content.isNotEmpty ? content : 'No extracted text on this page.',
        style: const TextStyle(fontSize: 15, height: 1.6),
      ),
    );
  }
}

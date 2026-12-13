import 'dart:convert';
import 'package:flutter/material.dart';
import '../../core/api_client.dart';
import '../../core/api_config.dart';
import '../../core/local_database.dart';
import '../../widgets/app_widgets.dart';
import '../../core/app_theme.dart';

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

  static const _downloadedIndexKey = 'fidellink_downloaded_books_v1';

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
  bool _downloadedOnly = false;
  bool _loadingBooks = false;
  List<Map<String, dynamic>> _books = [];
  String? _booksError;

  // Local downloaded books tracking
  Map<String, Map<String, dynamic>> _downloadedIndex = {};
  final Set<String> _downloadingKeys = {};

  // Active reading state (reads from downloaded local book)
  Map<String, dynamic>? _activeBook;
  List<Map<String, dynamic>> _activeBookPages = [];
  int _activePageIndex = 0;
  List<Map<String, dynamic>> _chapters = [];
  bool _showTextView = false;

  @override
  void initState() {
    super.initState();
    if (widget.initialGrade != null) {
      _selectedGrade = widget.initialGrade!;
    }
    _init();
  }

  Future<void> _init() async {
    await _loadDownloadedIndex();
    if (widget.initialSubject != null && widget.initialGrade != null) {
      final key = _bookKey(widget.initialGrade!, widget.initialSubject!);
      if (_downloadedIndex.containsKey(key)) {
        await _openDownloadedBook(_downloadedIndex[key]!, startPage: widget.initialPage);
        return;
      }
    }
    await _loadBooks();
  }

  String _bookKey(int grade, String subject) => '${grade}__$subject';

  String _bookStorageKey(int grade, String subject) =>
      'fidellink_book_data_${grade}_${subject.hashCode}';

  bool get _isCollege => _selectedGrade >= 13;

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
      // Offline fallback: show downloaded books if server is unreachable
      setState(() {
        _loadingBooks = false;
        _books = _downloadedIndex.values.toList();
        _booksError = _books.isEmpty
            ? (res.message.isNotEmpty ? res.message : 'Failed to load books.')
            : null;
      });
    }
  }

  Future<void> _downloadBook(Map<String, dynamic> book) async {
    final grade = (book['grade'] as num).toInt();
    final subject = book['subject'].toString();
    final key = _bookKey(grade, subject);

    if (_downloadingKeys.contains(key)) return;
    setState(() => _downloadingKeys.add(key));

    final res = await _api.safeCall(() => _api.dio.get(
          '/ai/textbook/download',
          queryParameters: {'grade': grade, 'subject': subject},
        ));

    if (!mounted) return;
    if (res.success && res.data?['book'] is Map) {
      final bookData = Map<String, dynamic>.from(res.data!['book'] as Map);
      final pages = (bookData['pages'] as List? ?? [])
          .map((e) => Map<String, dynamic>.from(e as Map))
          .toList();

      await LocalDatabase.putCache(_bookStorageKey(grade, subject), jsonEncode(pages));
      _downloadedIndex[key] = {
        ...book,
        'total_pages': pages.length,
        'downloaded_at': DateTime.now().toIso8601String(),
      };
      await _saveDownloadedIndex();

      if (!mounted) return;
      setState(() => _downloadingKeys.remove(key));
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text('${book['title'] ?? subject} downloaded (${pages.length} pages). Ready to read!'),
          backgroundColor: const Color(0xFF059669),
        ),
      );
    } else {
      setState(() => _downloadingKeys.remove(key));
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(res.message.isNotEmpty ? res.message : 'Download failed.'),
          backgroundColor: Colors.red.shade700,
        ),
      );
    }
  }

  Future<void> _deleteDownloadedBook(Map<String, dynamic> book) async {
    final grade = (book['grade'] as num).toInt();
    final subject = book['subject'].toString();
    final key = _bookKey(grade, subject);

    await LocalDatabase.putCache(_bookStorageKey(grade, subject), '');
    _downloadedIndex.remove(key);
    await _saveDownloadedIndex();
    if (!mounted) return;
    setState(() {});
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text('Removed ${book['title'] ?? subject} from device.')),
    );
  }

  Future<void> _openDownloadedBook(Map<String, dynamic> book, {int? startPage}) async {
    final grade = (book['grade'] as num).toInt();
    final subject = book['subject'].toString();
    final raw = await LocalDatabase.getCache(_bookStorageKey(grade, subject));

    if (raw == null || raw.isEmpty) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Please download this book first before reading.')),
      );
      return;
    }

    try {
      final decoded = jsonDecode(raw);
      if (decoded is! List || decoded.isEmpty) return;
      final pages = decoded.map((e) => Map<String, dynamic>.from(e as Map)).toList();

      // Build chapters list from downloaded pages
      final seenChapters = <String>{};
      final chapters = <Map<String, dynamic>>[];
      for (var i = 0; i < pages.length; i++) {
        final ch = pages[i]['chapter']?.toString().trim();
        if (ch != null && ch.isNotEmpty && !seenChapters.contains(ch)) {
          seenChapters.add(ch);
          chapters.add({
            'chapter': ch,
            'page_index': i,
            'page_number': pages[i]['page_number'] ?? (i + 1),
          });
        }
      }

      var initialIdx = 0;
      if (startPage != null) {
        final found = pages.indexWhere((p) => (p['page_number'] as num?)?.toInt() == startPage);
        if (found >= 0) initialIdx = found;
      }

      if (!mounted) return;
      setState(() {
        _activeBook = book;
        _activeBookPages = pages;
        _activePageIndex = initialIdx;
        _chapters = chapters;
      });
    } catch (_) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Could not open downloaded book. Try re-downloading.')),
      );
    }
  }

  void _showJumpToPageDialog() {
    if (_activeBookPages.isEmpty) return;
    final currentPageNo = _activeBookPages[_activePageIndex]['page_number'] ?? (_activePageIndex + 1);
    final ctrl = TextEditingController(text: '$currentPageNo');

    showDialog(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Go to Page'),
        content: TextField(
          controller: ctrl,
          keyboardType: TextInputType.number,
          autofocus: true,
          decoration: InputDecoration(
            labelText: 'Page (1 - ${_activeBookPages.length})',
            border: const OutlineInputBorder(),
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('Cancel')),
          FilledButton(
            onPressed: () {
              final target = int.tryParse(ctrl.text.trim());
              Navigator.pop(ctx);
              if (target != null) {
                final idx = _activeBookPages.indexWhere(
                  (p) => (p['page_number'] as num?)?.toInt() == target,
                );
                if (idx >= 0) {
                  setState(() => _activePageIndex = idx);
                } else if (target >= 1 && target <= _activeBookPages.length) {
                  setState(() => _activePageIndex = target - 1);
                }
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
                    final title = (ch['chapter'] ?? 'Section').toString();
                    final pageIdx = (ch['page_index'] as num?)?.toInt() ?? 0;
                    final pageNo = (ch['page_number'] as num?)?.toInt() ?? (pageIdx + 1);
                    return ListTile(
                      leading: const Icon(Icons.bookmark_outline, color: Color(0xFF7C3AED)),
                      title: Text(title),
                      trailing: Text('Pg $pageNo', style: const TextStyle(color: Colors.grey)),
                      onTap: () {
                        Navigator.pop(ctx);
                        setState(() => _activePageIndex = pageIdx);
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
    final displayedBooks = _downloadedOnly
        ? _downloadedIndex.values.toList()
        : _books;

    return Scaffold(
      appBar: gradientAppBar(
        title: const Text('Textbook Library'),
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
          IconButton(icon: const Icon(Icons.refresh), onPressed: _loadBooks),
        ],
      ),
      body: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          if (!_downloadedOnly)
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
              color: Theme.of(context).colorScheme.surfaceContainerHighest.withValues(alpha: 0.4),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  SingleChildScrollView(
                    scrollDirection: Axis.horizontal,
                    child: Row(
                      children: List.generate(17, (i) {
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
                    : displayedBooks.isEmpty
                        ? EmptyState(
                            icon: Icons.menu_book_rounded,
                            message: _downloadedOnly
                                ? 'No downloaded books yet.\nDownload any book to read it offline.'
                                : 'No textbooks found for this selection.',
                          )
                        : ListView.builder(
                            padding: const EdgeInsets.all(12),
                            itemCount: displayedBooks.length,
                            itemBuilder: (_, i) {
                              final b = displayedBooks[i];
                              final grade = (b['grade'] as num).toInt();
                              final subject = b['subject'].toString();
                              final key = _bookKey(grade, subject);
                              final isDownloaded = _downloadedIndex.containsKey(key);
                              final isDownloading = _downloadingKeys.contains(key);
                              final dept = b['department'] as String?;
                              final dlMb = (b['download_mb'] as num?)?.toStringAsFixed(1);
                              final sizeLabel = dlMb != null ? ' · $dlMb MB' : '';

                              return Card(
                                child: ListTile(
                                  leading: Container(
                                    width: 46,
                                    height: 46,
                                    decoration: BoxDecoration(
                                      gradient: isDownloaded ? AppGradients.ocean : AppGradients.brand,
                                      borderRadius: BorderRadius.circular(15),
                                    ),
                                    child: Icon(
                                      isDownloaded ? Icons.offline_pin_rounded : Icons.menu_book_rounded,
                                      color: Colors.white,
                                      size: 24,
                                    ),
                                  ),
                                  title: Text(
                                    (b['title'] ?? subject).toString(),
                                    style: const TextStyle(fontWeight: FontWeight.w600),
                                  ),
                                  subtitle: Text(
                                    '${b['level_label'] ?? (grade >= 13 ? 'College L${grade - 12}' : 'Grade $grade')}'
                                    '${dept != null ? ' · ${dept.replaceAll('_', ' ')}' : ''}'
                                    ' · ${b['total_pages']} pages$sizeLabel'
                                    '${isDownloaded ? ' · Downloaded' : ' · Tap Download to read'}',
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
                                                  onPressed: () => _openDownloadedBook(b),
                                                  child: const Text('Read'),
                                                ),
                                                IconButton(
                                                  icon: const Icon(Icons.delete_outline, color: Colors.red),
                                                  tooltip: 'Remove download',
                                                  onPressed: () => _deleteDownloadedBook(b),
                                                ),
                                              ],
                                            )
                                          : OutlinedButton.icon(
                                              icon: const Icon(Icons.download_rounded, size: 18),
                                              label: Text(dlMb != null ? 'Download ($dlMb MB)' : 'Download'),
                                              onPressed: () => _downloadBook(b),
                                            ),
                                  onTap: () {
                                    if (isDownloaded) {
                                      _openDownloadedBook(b);
                                    } else if (!isDownloading) {
                                      _downloadBook(b);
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

  Widget _buildReaderView() {
    final title = (_activeBook?['title'] ?? _activeBook?['subject'] ?? 'Book').toString();
    final page = _activeBookPages.isNotEmpty ? _activeBookPages[_activePageIndex] : null;
    final imageUrl = page != null ? ApiConfig.resolveMediaUrl(page['image_url']?.toString()) : null;
    final hasPrev = _activePageIndex > 0;
    final hasNext = _activePageIndex < _activeBookPages.length - 1;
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
                _activeBookPages = [];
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
      body: page == null
          ? const Center(child: Text('No pages in this book.'))
          : isWide
              ? Row(
                  children: [
                    Expanded(flex: 3, child: _buildImagePane(imageUrl, page)),
                    const VerticalDivider(width: 1),
                    Expanded(flex: 2, child: _buildTextPane(page)),
                  ],
                )
              : (_showTextView ? _buildTextPane(page) : _buildImagePane(imageUrl, page)),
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
                      onPressed: hasPrev ? () => setState(() => _activePageIndex--) : null,
                      icon: const Icon(Icons.chevron_left),
                      label: const Text('Prev'),
                    ),
                    TextButton(
                      onPressed: _showJumpToPageDialog,
                      child: Text(
                        'Page ${page['printed_page_number'] ?? page['page_number']} / ${_activeBookPages.length}',
                        style: const TextStyle(fontWeight: FontWeight.bold),
                      ),
                    ),
                    FilledButton.icon(
                      onPressed: hasNext ? () => setState(() => _activePageIndex++) : null,
                      icon: const Icon(Icons.chevron_right),
                      label: const Text('Next'),
                    ),
                  ],
                ),
              ),
            ),
    );
  }

  Widget _buildImagePane(String? imageUrl, Map<String, dynamic> page) {
    if (imageUrl == null) {
      return _buildTextPane(page);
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
          errorBuilder: (_, __, ___) => Column(
            children: [
              Container(
                width: double.infinity,
                padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                color: Colors.amber.withValues(alpha: 0.14),
                child: Row(
                  children: [
                    const Icon(Icons.image_not_supported_outlined, size: 16, color: Colors.amber),
                    const SizedBox(width: 8),
                    const Expanded(
                      child: Text(
                        'Page image could not be loaded — showing extracted text.',
                        style: TextStyle(fontSize: 12),
                      ),
                    ),
                    TextButton(
                      onPressed: () => setState(() {}),
                      child: const Text('Retry'),
                    ),
                  ],
                ),
              ),
              Expanded(child: _buildTextPane(page)),
            ],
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

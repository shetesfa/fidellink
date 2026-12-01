import 'package:intl/intl.dart';

class EthiopianDate {
  final int year;
  final int month; // 1..13
  final int day; // 1..30 (or 1..6 for Pagume)

  const EthiopianDate(this.year, this.month, this.day);

  static const List<String> monthNamesAmharic = [
    'መስከረም',
    'ጥቅምት',
    'ኅዳር',
    'ታኅሣሥ',
    'ጥር',
    'የካቲት',
    'መጋቢት',
    'ሚያዝያ',
    'ግንቦት',
    'ሰኔ',
    'ሐምሌ',
    'ነሐሴ',
    'ጳጉሜን',
  ];

  String get monthName => monthNamesAmharic[(month - 1).clamp(0, 12)];

  String format() => '$monthName $day, $year ዓ.ም';
}

class AppDateFormatter {
  AppDateFormatter._();

  /// Converts a Gregorian [DateTime] to an [EthiopianDate] using JDN.
  static EthiopianDate toEthiopian(DateTime date) {
    final g = date.toLocal();
    final a = (14 - g.month) ~/ 12;
    final y = g.year + 4800 - a;
    final m = g.month + 12 * a - 3;
    final jdn = g.day +
        ((153 * m + 2) ~/ 5) +
        365 * y +
        (y ~/ 4) -
        (y ~/ 100) +
        (y ~/ 400) -
        32045;

    const ethiopianEpoch = 1723856;
    final r = (jdn - ethiopianEpoch) % 1461;
    final n = (r % 365) + 365 * (r ~/ 1460);

    final ethYear = 4 * ((jdn - ethiopianEpoch) ~/ 1461) + (r ~/ 365) - (r ~/ 1460);
    final ethMonth = (n ~/ 30) + 1;
    final ethDay = (n % 30) + 1;

    return EthiopianDate(ethYear, ethMonth, ethDay);
  }

  static String format(
    DateTime date, {
    required bool useEthiopian,
    bool includeTime = false,
  }) {
    final local = date.toLocal();
    final timePart = includeTime ? ' • ${DateFormat('hh:mm a').format(local)}' : '';
    if (useEthiopian) {
      return '${toEthiopian(local).format()}$timePart';
    }
    return '${DateFormat('MMM d, yyyy').format(local)}$timePart';
  }

  static String formatIso(
    String? isoString, {
    required bool useEthiopian,
    bool includeTime = false,
  }) {
    if (isoString == null || isoString.trim().isEmpty) return '';
    final parsed = DateTime.tryParse(isoString);
    if (parsed == null) return isoString;
    return format(parsed, useEthiopian: useEthiopian, includeTime: includeTime);
  }
}

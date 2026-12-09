String safeInitial(dynamic value, [String fallback = '?']) {
  final s = (value ?? '').toString().trim();
  if (s.isEmpty) return fallback;
  return s.substring(0, 1).toUpperCase();
}

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:file_picker/file_picker.dart';
import '../../core/string_helpers.dart';
import '../../l10n/app_localizations.dart';
import '../../providers/auth_provider.dart';
import '../../providers/settings_provider.dart';
import '../../models/user.dart';
import '../auth/login_screen.dart';
import '../portfolio/portfolio_screen.dart';
import '../alarms/alarm_screen.dart';
import '../../core/app_theme.dart';
import '../../widgets/app_widgets.dart';


class SettingsScreen extends StatefulWidget {
  const SettingsScreen({super.key});

  @override
  State<SettingsScreen> createState() => _SettingsScreenState();
}

class _SettingsScreenState extends State<SettingsScreen> {
  bool _isUploadingPhoto = false;

  Future<void> _changePhoto(BuildContext context) async {
    final messenger = ScaffoldMessenger.of(context);
    final auth = context.read<AuthProvider>();

    // FilePicker supports Windows, macOS, Linux, web, and mobile. ImagePicker
    // does not provide a gallery implementation on desktop platforms.
    final picked = await FilePicker.platform.pickFiles(type: FileType.image, withData: kIsWeb);
    final pickedFile = picked?.files.single;
    if (pickedFile == null || (pickedFile.bytes == null && (pickedFile.path == null || pickedFile.path!.isEmpty))) return;

    if (!mounted) return;
    setState(() => _isUploadingPhoto = true);

    final result = await auth.updateProfileDetails(
      firstName: auth.currentUser?.firstName ?? '',
      lastName: auth.currentUser?.lastName ?? '',
      username: auth.currentUser?.username,
      filePath: pickedFile.path,
      fileBytes: pickedFile.bytes,
      fileName: pickedFile.name,
    );

    if (!mounted) return;
    setState(() => _isUploadingPhoto = false);

    if (result.success) {
      messenger.showSnackBar(
        const SnackBar(content: Text('Profile photo updated successfully!')),
      );
    } else {
      messenger.showSnackBar(
        SnackBar(content: Text(result.message.isNotEmpty ? result.message : 'Failed to update photo.')),
      );
    }
  }

  void _showEditProfileDialog(BuildContext context, AppUser? user) {
    final firstNameController = TextEditingController(text: user?.firstName ?? '');
    final lastNameController = TextEditingController(text: user?.lastName ?? '');
    final usernameController = TextEditingController(text: user?.username ?? '');
    String? selectedPhotoPath;
    Uint8List? selectedPhotoBytes;
    String? selectedPhotoName;

    showDialog(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (context, setState) => AlertDialog(
          title: const Text('Edit Profile'),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                TextField(
                  controller: firstNameController,
                  decoration: const InputDecoration(labelText: 'First Name', border: OutlineInputBorder()),
                ),
                const SizedBox(height: 12),
                TextField(
                  controller: lastNameController,
                  decoration: const InputDecoration(labelText: 'Last Name', border: OutlineInputBorder()),
                ),
                const SizedBox(height: 12),
                TextField(
                  controller: usernameController,
                  decoration: const InputDecoration(
                    labelText: 'Username (for search)',
                    hintText: 'e.g. @tesfa123',
                    prefixText: '@',
                    border: OutlineInputBorder(),
                  ),
                ),
                const SizedBox(height: 12),
                OutlinedButton.icon(
                  icon: const Icon(Icons.photo_camera),
                  label: Text((selectedPhotoPath != null || selectedPhotoBytes != null) ? 'Photo Selected' : 'Choose Profile Photo'),
                  onPressed: () async {
                    final res = await FilePicker.platform.pickFiles(type: FileType.image, withData: kIsWeb);
                    final file = res?.files.single;
                    if (file != null && (file.bytes != null || file.path != null)) {
                      setState(() {
                        selectedPhotoPath = file.path;
                        selectedPhotoBytes = file.bytes;
                        selectedPhotoName = file.name;
                      });
                    }
                  },
                ),
              ],
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx),
              child: const Text('Cancel'),
            ),
            ElevatedButton(
              onPressed: () async {
                if (firstNameController.text.trim().isNotEmpty) {
                  final auth = context.read<AuthProvider>();
                  final result = await auth.updateProfileDetails(
                    firstName: firstNameController.text.trim(),
                    lastName: lastNameController.text.trim(),
                    username: usernameController.text.trim(),
                    filePath: selectedPhotoPath,
                    fileBytes: selectedPhotoBytes,
                    fileName: selectedPhotoName,
                  );
                  if (!ctx.mounted) return;
                  Navigator.pop(ctx);
                  ScaffoldMessenger.of(context).showSnackBar(
                    SnackBar(content: Text(result.success ? 'Profile updated successfully!' : result.message)),
                  );
                }
              },
              child: const Text('Save'),
            ),
          ],
        ),
      ),
    );
  }

  String _langName(String code) {
    const names = {
      'en': '🇬🇧 English',
      'am': '🇪🇹 አማርኛ (Amharic)',
      'om': '🇪🇹 Afaan Oromoo',
      'ti': '🇪🇹 ትግርኛ (Tigrinya)',
      'so': '🇸🇴 Soomaali',
      'ar': '🇸🇦 العربية',
      'fr': '🇫🇷 Français',
    };
    return names[code] ?? 'English';
  }

  void _showLanguagePicker(BuildContext context, SettingsProvider settings) {
    const langs = [
      ('en', '🇬🇧 English'),
      ('am', '🇪🇹 አማርኛ (Amharic)'),
      ('om', '🇪🇹 Afaan Oromoo'),
      ('ti', '🇪🇹 ትግርኛ (Tigrinya)'),
      ('so', '🇸🇴 Soomaali'),
      ('ar', '🇸🇦 العربية'),
      ('fr', '🇫🇷 Français'),
    ];
    showDialog(
      context: context,
      builder: (dialogCtx) => SimpleDialog(
        title: const Text('Select Language / ቋንቋ ምረጥ'),
        children: langs.map((lang) {
          final isSelected = settings.language == lang.$1;
          return SimpleDialogOption(
            onPressed: () {
              dialogCtx.read<SettingsProvider>().changeLanguage(lang.$1);
              Navigator.pop(dialogCtx);
            },
            child: Row(
              children: [
                Icon(isSelected ? Icons.radio_button_checked : Icons.radio_button_unchecked,
                    size: 18, color: isSelected ? const Color(0xFF7C3AED) : Colors.grey),
                const SizedBox(width: 12),
                Text(lang.$2, style: TextStyle(fontWeight: isSelected ? FontWeight.bold : FontWeight.normal)),
              ],
            ),
          );
        }).toList(),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final settings = context.watch<SettingsProvider>();
    final auth = context.watch<AuthProvider>();
    final user = auth.currentUser;
    final theme = Theme.of(context);
    final l10n = AppLocalizations.of(context)!;

    return Scaffold(
      extendBodyBehindAppBar: true,
      appBar: AppBar(title: const Text('Settings & Profile')),
      body: GradientBackground(
        child: SafeArea(
          child: ListView(
            padding: const EdgeInsets.fromLTRB(16, 8, 16, 32),
            children: [
              // ---------- Profile hero ----------
              FadeSlideIn(
                child: Container(
                  padding: const EdgeInsets.all(20),
                  decoration: BoxDecoration(
                    gradient: AppGradients.brand,
                    borderRadius: BorderRadius.circular(28),
                    boxShadow: [
                      BoxShadow(
                        color: AppColors.violet.withValues(alpha: 0.4),
                        blurRadius: 30,
                        offset: const Offset(0, 14),
                      ),
                    ],
                  ),
                  child: Row(
                    children: [
                      GestureDetector(
                        onTap: _isUploadingPhoto ? null : () => _changePhoto(context),
                        child: Stack(
                          children: [
                            Container(
                              padding: const EdgeInsets.all(3),
                              decoration: const BoxDecoration(color: Colors.white, shape: BoxShape.circle),
                              child: CircleAvatar(
                                radius: 34,
                                backgroundColor: AppColors.violet.withValues(alpha: 0.15),
                                child: user?.fullProfilePhotoUrl != null
                                    ? ClipOval(
                                        child: Image.network(
                                          user!.fullProfilePhotoUrl!,
                                          width: 68,
                                          height: 68,
                                          fit: BoxFit.cover,
                                          errorBuilder: (_, __, ___) => Text(
                                            safeInitial(user.firstName, 'U'),
                                            style: const TextStyle(fontSize: 26, fontWeight: FontWeight.bold, color: AppColors.violetDark),
                                          ),
                                          loadingBuilder: (_, child, progress) => progress == null
                                              ? child
                                              : const SizedBox(width: 24, height: 24, child: CircularProgressIndicator(strokeWidth: 2)),
                                        ),
                                      )
                                    : Text(
                                        safeInitial(user?.firstName, 'U'),
                                        style: const TextStyle(fontSize: 26, fontWeight: FontWeight.bold, color: AppColors.violetDark),
                                      ),
                              ),
                            ),
                            if (_isUploadingPhoto)
                              const Positioned.fill(
                                child: CircularProgressIndicator(strokeWidth: 3, color: Colors.white),
                              )
                            else
                              Positioned(
                                bottom: 0,
                                right: 0,
                                child: Container(
                                  padding: const EdgeInsets.all(5),
                                  decoration: BoxDecoration(
                                    color: Colors.white,
                                    shape: BoxShape.circle,
                                    boxShadow: [BoxShadow(color: Colors.black.withValues(alpha: 0.2), blurRadius: 6)],
                                  ),
                                  child: const Icon(Icons.camera_alt_rounded, size: 14, color: AppColors.violet),
                                ),
                              ),
                          ],
                        ),
                      ),
                      const SizedBox(width: 16),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              user?.fullName ?? 'User Profile',
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                              style: const TextStyle(color: Colors.white, fontSize: 20, fontWeight: FontWeight.w800),
                            ),
                            const SizedBox(height: 2),
                            Text(
                              user?.email ?? '',
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                              style: TextStyle(color: Colors.white.withValues(alpha: 0.85), fontSize: 13),
                            ),
                            if (user?.username != null && user!.username!.isNotEmpty)
                              Text(
                                '@${user.username}',
                                style: TextStyle(color: Colors.white.withValues(alpha: 0.95), fontSize: 13, fontWeight: FontWeight.w700),
                              ),
                            const SizedBox(height: 8),
                            Container(
                              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                              decoration: BoxDecoration(
                                color: Colors.white.withValues(alpha: 0.22),
                                borderRadius: BorderRadius.circular(20),
                              ),
                              child: Text(
                                (user?.roleName ?? 'Student').toUpperCase(),
                                style: const TextStyle(color: Colors.white, fontSize: 10.5, fontWeight: FontWeight.w800, letterSpacing: 0.6),
                              ),
                            ),
                          ],
                        ),
                      ),
                      IconButton(
                        icon: const Icon(Icons.edit_rounded, color: Colors.white),
                        tooltip: 'Edit Name',
                        onPressed: () => _showEditProfileDialog(context, user),
                      ),
                    ],
                  ),
                ),
              ),
              const SizedBox(height: 22),

              // ---------- Shortcuts ----------
              const _GroupLabel('Shortcuts'),
              FadeSlideIn(
                index: 1,
                child: SoftCard(
                  padding: EdgeInsets.zero,
                  child: Column(
                    children: [
                      _SettingTile(
                        gradient: AppGradients.brand,
                        icon: Icons.workspace_premium_rounded,
                        title: 'My Portfolio',
                        subtitle: 'Achievements, badges & stats',
                        onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const PortfolioScreen())),
                      ),
                      const Divider(indent: 72),
                      _SettingTile(
                        gradient: AppGradients.sunset,
                        icon: Icons.alarm_rounded,
                        title: 'Alarms & Reminders / ማንቂያ',
                        subtitle: 'Study, assignment & class reminders',
                        onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const AlarmScreen())),
                      ),
                    ],
                  ),
                ),
              ),
              const SizedBox(height: 22),

              // ---------- Preferences ----------
              const _GroupLabel('App Preferences'),
              FadeSlideIn(
                index: 2,
                child: SoftCard(
                  padding: EdgeInsets.zero,
                  child: Column(
                    children: [
                      SwitchListTile(
                        title: Text(l10n.darkMode, style: const TextStyle(fontWeight: FontWeight.w600)),
                        secondary: const _IconBadge(gradient: AppGradients.night, icon: Icons.dark_mode_rounded),
                        value: settings.darkMode,
                        onChanged: (v) => context.read<SettingsProvider>().toggleDarkMode(v),
                      ),
                      const Divider(indent: 72),
                      SwitchListTile(
                        title: Text(l10n.ethiopianCalendar, style: const TextStyle(fontWeight: FontWeight.w600)),
                        subtitle: Text(settings.useEthiopianCalendar ? 'ዓ.ም (Ethiopian)' : 'Gregorian (EC/GC)'),
                        secondary: const _IconBadge(gradient: AppGradients.ocean, icon: Icons.calendar_month_rounded),
                        value: settings.useEthiopianCalendar,
                        onChanged: (v) => context.read<SettingsProvider>().toggleEthiopianCalendar(v),
                      ),
                      const Divider(indent: 72),
                      _SettingTile(
                        gradient: AppGradients.brand,
                        icon: Icons.language_rounded,
                        title: l10n.language,
                        subtitle: _langName(settings.language),
                        onTap: () => _showLanguagePicker(context, settings),
                      ),
                    ],
                  ),
                ),
              ),
              const SizedBox(height: 22),

              // ---------- Logout ----------
              FadeSlideIn(
                index: 3,
                child: OutlinedButton.icon(
                  style: OutlinedButton.styleFrom(
                    foregroundColor: AppColors.rose,
                    side: BorderSide(color: AppColors.rose.withValues(alpha: 0.5), width: 1.5),
                  ),
                  icon: const Icon(Icons.logout_rounded),
                  label: Text(l10n.logout, style: const TextStyle(fontWeight: FontWeight.w800)),
                  onPressed: () async {
                    await context.read<AuthProvider>().logout();
                    if (context.mounted) {
                      Navigator.of(context).pushAndRemoveUntil(
                        MaterialPageRoute(builder: (_) => const LoginScreen()),
                        (route) => false,
                      );
                    }
                  },
                ),
              ),
              const SizedBox(height: 8),
              Center(
                child: Text('ፊደልሊንክ', style: theme.textTheme.bodySmall),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _GroupLabel extends StatelessWidget {
  final String text;
  const _GroupLabel(this.text);

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(left: 6, bottom: 8),
      child: Text(
        text.toUpperCase(),
        style: Theme.of(context).textTheme.bodySmall?.copyWith(
              fontWeight: FontWeight.w800,
              letterSpacing: 1.1,
              fontSize: 12,
            ),
      ),
    );
  }
}

class _IconBadge extends StatelessWidget {
  final Gradient gradient;
  final IconData icon;
  const _IconBadge({required this.gradient, required this.icon});

  @override
  Widget build(BuildContext context) {
    return Container(
      width: 40,
      height: 40,
      decoration: BoxDecoration(gradient: gradient, borderRadius: BorderRadius.circular(13)),
      child: Icon(icon, color: Colors.white, size: 21),
    );
  }
}

class _SettingTile extends StatelessWidget {
  final Gradient gradient;
  final IconData icon;
  final String title;
  final String subtitle;
  final VoidCallback onTap;
  const _SettingTile({
    required this.gradient,
    required this.icon,
    required this.title,
    required this.subtitle,
    required this.onTap,
  });

  @override
  Widget build(BuildContext context) {
    return ListTile(
      contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 6),
      leading: _IconBadge(gradient: gradient, icon: icon),
      title: Text(title, style: const TextStyle(fontWeight: FontWeight.w600)),
      subtitle: Text(subtitle),
      trailing: const Icon(Icons.chevron_right_rounded),
      onTap: onTap,
    );
  }
}

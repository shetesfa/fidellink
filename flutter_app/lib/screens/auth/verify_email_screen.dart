import 'package:flutter/material.dart';
import '../../widgets/app_widgets.dart';
import 'package:provider/provider.dart';
import '../../providers/auth_provider.dart';
import 'role_picker_screen.dart';

class VerifyEmailScreen extends StatefulWidget {
  final String email;
  final String? debugOtp;
  const VerifyEmailScreen({super.key, required this.email, this.debugOtp});

  @override
  State<VerifyEmailScreen> createState() => _VerifyEmailScreenState();
}

class _VerifyEmailScreenState extends State<VerifyEmailScreen> {
  final _otpController = TextEditingController();
  bool _isLoading = false;
  bool _isResending = false;
  String? _errorMessage;

  @override
  void initState() {
    super.initState();
  }

  @override
  void dispose() {
    _otpController.dispose();
    super.dispose();
  }

  Future<void> _resendCode() async {
    setState(() { _isResending = true; _errorMessage = null; });
    final result = await context.read<AuthProvider>().resendVerificationOtp(widget.email);
    if (!mounted) return;
    setState(() {
      _isResending = false;
      _errorMessage = result.success ? null : result.message;
    });
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(result.message)));
  }

  Future<void> _handleVerify() async {
    final otp = _otpController.text.trim();
    if (otp.length != 6) {
      setState(() => _errorMessage = 'Please enter the 6-digit verification code.');
      return;
    }

    setState(() {
      _isLoading = true;
      _errorMessage = null;
    });

    final auth = context.read<AuthProvider>();
    final result = await auth.verifyEmail(widget.email, otp);

    if (!mounted) return;

    if (result.success) {
      // Show role picker after registration verification
      Navigator.of(context).pushAndRemoveUntil(
        MaterialPageRoute(builder: (_) => const RolePickerScreen()),
        (route) => false,
      );
    } else {
      setState(() {
        _isLoading = false;
        _errorMessage = result.message;
      });
    }
    // On success, AuthProvider's status change automatically navigates
    // the app to the home screen via the listener in main.dart.
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      extendBodyBehindAppBar: true,
      appBar: AppBar(),
      body: GradientBackground(
        child: SafeArea(
          child: AuthLayout(
            title: 'Verify your email',
            subtitle: 'We sent a 6-digit code to ${widget.email}. Enter it below to activate your account.',
            icon: Icons.mark_email_unread_rounded,
            children: [
              TextField(
                controller: _otpController,
                keyboardType: TextInputType.number,
                maxLength: 6,
                textAlign: TextAlign.center,
                style: const TextStyle(fontSize: 28, letterSpacing: 10, fontWeight: FontWeight.w800),
                decoration: const InputDecoration(counterText: '', hintText: '------'),
              ),
              const SizedBox(height: 8),
              if (_errorMessage != null) StatusBanner(message: _errorMessage!),
              GradientButton(
                onPressed: _isLoading ? null : _handleVerify,
                loading: _isLoading,
                child: const Text('Verify'),
              ),
              const SizedBox(height: 8),
              TextButton(
                onPressed: _isResending ? null : _resendCode,
                child: Text(_isResending ? 'Sending code...' : 'Resend code'),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

import 'package:flutter/material.dart';
import '../../widgets/app_widgets.dart';
import 'package:provider/provider.dart';
import '../../providers/auth_provider.dart';
import '../dashboard/home_screen.dart';

class OtpLoginScreen extends StatefulWidget {
  const OtpLoginScreen({super.key});

  @override
  State<OtpLoginScreen> createState() => _OtpLoginScreenState();
}

class _OtpLoginScreenState extends State<OtpLoginScreen> {
  final _emailController = TextEditingController();
  final _otpController = TextEditingController();
  bool _codeSent = false;
  bool _isLoading = false;
  String? _message;
  bool _isSuccess = false;

  Future<void> _sendCode() async {
    final email = _emailController.text.trim();
    if (email.isEmpty || !email.contains('@')) {
      setState(() {
        _message = 'Please enter a valid email address';
        _isSuccess = false;
      });
      return;
    }

    setState(() {
      _isLoading = true;
      _message = null;
    });

    final auth = context.read<AuthProvider>();
    final result = await auth.sendLoginOtp(email);
    if (!mounted) return;
    setState(() {
      _isLoading = false;
      _message = result.message;
      _isSuccess = result.success;
      if (result.success) _codeSent = true;
    });
  }

  Future<void> _verifyCode() async {
    final otp = _otpController.text.trim();
    if (otp.length < 4) {
      setState(() {
        _message = 'Please enter the full verification code';
        _isSuccess = false;
      });
      return;
    }

    setState(() {
      _isLoading = true;
      _message = null;
    });

    final auth = context.read<AuthProvider>();
    final result = await auth.verifyLoginOtp(_emailController.text.trim(), otp);
    if (!mounted) return;

    setState(() => _isLoading = false);

    if (result.success) {
      // Navigate explicitly to HomeScreen. The old code did
      // popUntil(isFirst) trusting the root router to switch to HomeScreen
      // once AuthProvider became authenticated — but live (Dec 1, 2026)
      // the verify succeeded and the token WAS saved (a reload showed the
      // dashboard) while the user was still bounced back to the login
      // screen. pushAndRemoveUntil mirrors the working VerifyEmailScreen
      // pattern and does not depend on the root-router switch.
      Navigator.of(context).pushAndRemoveUntil(
        MaterialPageRoute(builder: (_) => const HomeScreen()),
        (route) => false,
      );
    } else {
      setState(() {
        _isSuccess = false;
        _message = result.message;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      extendBodyBehindAppBar: true,
      appBar: AppBar(),
      body: GradientBackground(
        child: SafeArea(
          child: AuthLayout(
            title: _codeSent ? 'Enter verification code' : 'Passwordless login',
            subtitle: _codeSent
                ? 'We sent a 6-digit code to ${_emailController.text.trim()}'
                : 'Enter your registered email and we will send you a one-time login code.',
            icon: _codeSent ? Icons.mark_email_read_rounded : Icons.mark_email_unread_rounded,
            children: [
              TextField(
                controller: _emailController,
                enabled: !_codeSent,
                keyboardType: TextInputType.emailAddress,
                decoration: const InputDecoration(labelText: 'Email Address', prefixIcon: Icon(Icons.email_outlined)),
              ),
              if (_codeSent) ...[
                const SizedBox(height: 18),
                TextField(
                  controller: _otpController,
                  keyboardType: TextInputType.number,
                  maxLength: 6,
                  textAlign: TextAlign.center,
                  style: const TextStyle(fontSize: 26, letterSpacing: 10, fontWeight: FontWeight.w800),
                  decoration: const InputDecoration(
                    labelText: '6-digit code',
                    counterText: '',
                  ),
                ),
              ],
              const SizedBox(height: 20),
              if (_message != null) StatusBanner(message: _message!, isError: !_isSuccess),
              GradientButton(
                onPressed: _isLoading ? null : (_codeSent ? _verifyCode : _sendCode),
                loading: _isLoading,
                child: Text(_codeSent ? 'Verify & Continue' : 'Send one-time code'),
              ),
              if (_codeSent) ...[
                const SizedBox(height: 10),
                TextButton(
                  onPressed: _isLoading
                      ? null
                      : () {
                          setState(() {
                            _codeSent = false;
                            _otpController.clear();
                            _message = null;
                          });
                        },
                  child: const Text('Change email or resend'),
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }
}

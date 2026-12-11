import 'package:flutter/material.dart';
import '../../widgets/app_widgets.dart';
import 'package:provider/provider.dart';
import '../../providers/auth_provider.dart';

class ForgotPasswordScreen extends StatefulWidget {
  const ForgotPasswordScreen({super.key});

  @override
  State<ForgotPasswordScreen> createState() => _ForgotPasswordScreenState();
}

class _ForgotPasswordScreenState extends State<ForgotPasswordScreen> {
  final _emailController = TextEditingController();
  final _tokenController = TextEditingController();
  final _passwordController = TextEditingController();
  bool _codeSent = false;
  bool _isLoading = false;
  bool _isError = false;
  String? _message;

  @override
  void dispose() {
    _emailController.dispose();
    _tokenController.dispose();
    _passwordController.dispose();
    super.dispose();
  }

  Future<void> _sendCode() async {
    final email = _emailController.text.trim();
    if (email.isEmpty || !email.contains('@')) {
      setState(() {
        _isError = true;
        _message = 'Please enter a valid email address.';
      });
      return;
    }
    setState(() {
      _isLoading = true;
      _isError = false;
      _message = null;
    });
    final result = await context.read<AuthProvider>().forgotPassword(email);
    if (!mounted) return;
    setState(() {
      _isLoading = false;
      _isError = !result.success;
      _message = result.message;
      if (result.success) _codeSent = true;
    });
  }

  Future<void> _reset() async {
    final token = _tokenController.text.trim();
    final password = _passwordController.text;
    if (token.isEmpty) {
      setState(() {
        _isError = true;
        _message = 'Please enter the reset code sent to your email.';
      });
      return;
    }
    if (password.length < 8) {
      setState(() {
        _isError = true;
        _message = 'New password must be at least 8 characters.';
      });
      return;
    }
    setState(() {
      _isLoading = true;
      _isError = false;
      _message = null;
    });
    final result = await context.read<AuthProvider>().resetPassword(
          _emailController.text.trim(),
          token,
          password,
        );
    if (!mounted) return;
    setState(() {
      _isLoading = false;
      _isError = !result.success;
      _message = result.message;
    });
    if (result.success) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(result.message.isNotEmpty ? result.message : 'Password reset successfully. Please log in.')),
      );
      Navigator.of(context).pop();
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      extendBodyBehindAppBar: true,
      appBar: AppBar(title: const Text('Reset password')),
      body: GradientBackground(child: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              TextField(
                controller: _emailController,
                enabled: !_codeSent,
                keyboardType: TextInputType.emailAddress,
                decoration: const InputDecoration(labelText: 'Email', border: OutlineInputBorder()),
              ),
              if (_codeSent) ...[
                const SizedBox(height: 16),
                TextField(
                  controller: _tokenController,
                  decoration: const InputDecoration(labelText: 'Reset code from email', border: OutlineInputBorder()),
                ),
                const SizedBox(height: 16),
                TextField(
                  controller: _passwordController,
                  obscureText: true,
                  decoration: const InputDecoration(labelText: 'New password', border: OutlineInputBorder()),
                ),
              ],
              if (_message != null) ...[
                const SizedBox(height: 8),
                Text(
                  _message!,
                  style: TextStyle(color: _isError ? Colors.red : Colors.green),
                ),
              ],
              const SizedBox(height: 16),
              FilledButton(
                onPressed: _isLoading ? null : (_codeSent ? _reset : _sendCode),
                child: _isLoading
                    ? const SizedBox(height: 20, width: 20, child: CircularProgressIndicator(strokeWidth: 2))
                    : Text(_codeSent ? 'Reset password' : 'Send reset code'),
              ),
            ],
          ),
        ),
      )),
    );
  }
}

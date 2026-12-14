<?php

namespace App\Providers;

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoApiTransport;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Brevo HTTPS mail (MAIL_MAILER=brevo). Gmail SMTP is blocked from
        // Render Free (connection timeout on ports 587 and 465), and both
        // Resend (needs a verified domain) and Postmark (needs a
        // private-domain work email for sign-up) are unavailable, so OTP
        // mail goes over the Brevo API instead. Free plan: 300/day.
        // Requires symfony/brevo-mailer (installed at build time, see
        // Dockerfile) and BREVO_API_KEY in the Render dashboard.
        Mail::extend('brevo', function (array $config) {
            return new BrevoApiTransport($config['key'] ?? env('BREVO_API_KEY'));
        });
    }
}

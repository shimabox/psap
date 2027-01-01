<?php

declare(strict_types=1);

namespace Fixture\Exposed\Wiring\Signup;

use Fixture\Exposed\Wiring\Mail\LogMailer;
use Fixture\Exposed\Wiring\Mail\Mailer;
use Fixture\Exposed\Wiring\Mail\SmtpMailer;
use Illuminate\Support\ServiceProvider;

final class MailServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Mailer::class, SmtpMailer::class);
        $this->app->bind('mailer.log', LogMailer::class);
    }
}

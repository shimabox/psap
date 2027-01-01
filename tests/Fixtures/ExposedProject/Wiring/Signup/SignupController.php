<?php

declare(strict_types=1);

namespace Fixture\Exposed\Wiring\Signup;

use Fixture\Exposed\Wiring\Mail\Mailer;

final class SignupController
{
    public function __construct(private readonly Mailer $mailer)
    {
    }
}

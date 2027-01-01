<?php

declare(strict_types=1);

namespace Fixture\Exposed\Concrete\Page;

use Fixture\Exposed\Concrete\Style\Stylesheet;

final class Page
{
    public function __construct(public readonly Stylesheet $stylesheet)
    {
    }
}

<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Metrics;

use PHPUnit\Framework\TestCase;
use Psap\Component\Component;
use Psap\Metrics\ComponentMetrics;
use Psap\Metrics\Zone;

final class ComponentMetricsTest extends TestCase
{
    public function testHasNoExposedTypesByDefault(): void
    {
        $metrics = new ComponentMetrics(new Component('App\\Domain', []), 1, 1, 0.5, 0.0, 0.5, Zone::None);

        self::assertSame(0, $metrics->exposedTypeCount);
        self::assertNull($metrics->exposedAbstractness);
        self::assertNull($metrics->exposedDistance);
        self::assertNull($metrics->exposedZone);
    }
}

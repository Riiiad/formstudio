<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Rzt\Formstudio\Formstudio;

final class BasicTest extends TestCase
{
    public function testExtensionBootstrap(): void
    {
        self::assertTrue(class_exists(Formstudio::class));
    }
}

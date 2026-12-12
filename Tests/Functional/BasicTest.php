<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional;

use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class BasicTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'formstudio',
    ];

    public function testExtensionLoads(): void
    {
        self::assertTrue(true);
    }
}

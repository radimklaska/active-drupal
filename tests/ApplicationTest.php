<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests;

use ActiveDrupal\Application;
use PHPUnit\Framework\TestCase;

final class ApplicationTest extends TestCase
{
    public function testApplicationHasNameAndVersion(): void
    {
        $application = new Application();

        self::assertSame('active-drupal', $application->getName());
        self::assertSame(Application::VERSION, $application->getVersion());
    }
}

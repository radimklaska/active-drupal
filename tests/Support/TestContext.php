<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests\Support;

use ActiveDrupal\Config\ProjectConfig;
use ActiveDrupal\Context;
use ActiveDrupal\Drupal\Database;
use ActiveDrupal\Host\DatabasePool;
use ActiveDrupal\Drupal\Dr;
use ActiveDrupal\Host\Shell;
use ActiveDrupal\Service\SmokeTest;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A context whose database and smoke test are test doubles.
 */
final class TestContext extends Context
{
    public function __construct(
        string $projectDir,
        OutputInterface $output,
        string $home,
        public readonly FakeDatabase $fakeDatabase,
        public readonly FakeSmoke $fakeSmokeTest,
        private readonly string $storage,
        ?string $projectRoot = null,
    ) {
        parent::__construct($projectDir, $output, $home, $projectRoot);
    }

    private ?InterceptingShell $interceptingShell = null;

    public function shell(): Shell
    {
        return $this->interceptingShell ??= new InterceptingShell($this->output, $this->storage);
    }

    public function database(string $env): Database
    {
        return $this->fakeDatabase;
    }

    public function smokeTest(): SmokeTest
    {
        return $this->fakeSmokeTest;
    }

    public function databasePool(): DatabasePool
    {
        // Tests never wait long for a lock that is held on purpose.
        return new DatabasePool($this->layout(), 1);
    }

    public function dr(ProjectConfig $config): Dr
    {
        // The fake "dr" is a PHP script: run it with the PHP that runs the tests.
        return new Dr($this->shell(), PHP_BINARY, null, dirname(__DIR__) . '/fixtures/fake-install.php');
    }
}

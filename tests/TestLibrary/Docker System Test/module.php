<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Docker System/module.php';

/**
 * Testklasse zu DockerSystem: Die Stubs benötigen getTime() für Timer, sonst unverändert.
 */
class DockerSystemTest extends DockerSystem
{
    protected function getTime(): int
    {
        return time();
    }
}

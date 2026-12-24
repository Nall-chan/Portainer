<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Docker Container/module.php';

/**
 * Testklasse zu DockerContainer: Die Stubs benötigen getTime() für Timer, sonst unverändert.
 */
class DockerContainerTest extends DockerContainer
{
    protected function getTime(): int
    {
        return time();
    }
}

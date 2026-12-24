<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Portainer IO/module.php';

/**
 * Testklasse zu PortainerIO: Die Stubs benötigen getTime() für Timer, sonst unverändert.
 */
class PortainerIOTest extends PortainerIO
{
    protected function getTime(): int
    {
        return time();
    }
}

<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Portainer Stack/module.php';

/**
 * Testklasse zu PortainerStack: Die Stubs benötigen getTime() für Timer, sonst unverändert.
 */
class PortainerStackTest extends PortainerStack
{
    protected function getTime(): int
    {
        return time();
    }
}

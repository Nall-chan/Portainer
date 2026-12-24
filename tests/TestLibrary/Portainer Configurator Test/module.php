<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Portainer Configurator/module.php';

/**
 * Testklasse zu PortainerConfigurator: Die Stubs benötigen getTime() für Timer, sonst unverändert.
 */
class PortainerConfiguratorTest extends PortainerConfigurator
{
    protected function getTime(): int
    {
        return time();
    }
}

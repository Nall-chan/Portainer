<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';

use PHPUnit\Framework\TestCase;

/**
 * Zustand der Replikation; die Test-Stubs kennen diese Funktionen nicht.
 */
class ReplicationState
{
    public static bool $Active = false;
    public static int $Mode = 1;
    public static bool $Failover = false;
}

if (!function_exists('IPS_IsReplicationActive')) {
    function IPS_IsReplicationActive(): bool
    {
        return ReplicationState::$Active;
    }
    function IPS_GetReplicationMode(): int
    {
        return ReplicationState::$Mode;
    }
    function IPS_IsReplicationFailoverActive(): bool
    {
        return ReplicationState::$Failover;
    }
}

/**
 * Prüft, dass der Portainer IO auf dem Slave einer Replikation im StandBy nichts sendet und nichts speichert.
 */
class ReplicationTest extends TestCase
{
    private const Standby = 106;
    private const MasterToken = 'token-of-master';

    private int $IO;

    protected function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/TestLibrary/library.json');
        parent::setUp();
        $this->SetReplication(true);
        $this->IO = IPS_CreateInstance(\Portainer\GUID::IO);
        // Port 1 ist geschlossen, eine Anfrage scheitert dort sofort und ohne fremden Host
        IPS_SetConfiguration($this->IO, json_encode([
            \Portainer\IO\Property::Open     => true,
            \Portainer\IO\Property::Host     => 'http://127.0.0.1:1',
            \Portainer\IO\Property::Username => 'user',
            \Portainer\IO\Property::Password => 'secret',
            \Portainer\IO\Property::Timeout  => 1
        ]));
        $this->Call('WriteAttributeString', \Portainer\IO\Attribute::Token, self::MasterToken);
    }

    protected function tearDown(): void
    {
        $this->SetReplication(false);
        parent::tearDown();
    }

    public function testStandbyPromoteDemote(): void
    {
        $this->assertSame([0, ''], $this->Measure(fn () => IPS_ApplyChanges($this->IO)));
        $this->assertSame(self::Standby, $this->InstanceStatus());
        $this->assertSame(self::MasterToken, $this->Token(), 'Das Token des Masters bleibt stehen');
        $this->assertSame(0, $this->Call('GetTimerInterval', \Portainer\IO\Timer::UpdateToken));

        // Befördern: Symcon ruft ApplyChanges auf, die IO meldet sich an (hier nicht erreichbar)
        $this->SetReplication(true, true);
        $this->assertSame(1, $this->Measure(fn () => IPS_ApplyChanges($this->IO))[0]);
        $this->assertSame(PortainerIO::IS_NotReachable, $this->InstanceStatus());

        // Zurückstufen
        $this->SetReplication(true);
        $this->assertSame([0, ''], $this->Measure(fn () => IPS_ApplyChanges($this->IO)));
        $this->assertSame(self::Standby, $this->InstanceStatus());
    }

    public function testClosedStaysInactive(): void
    {
        IPS_SetProperty($this->IO, \Portainer\IO\Property::Open, false);
        IPS_ApplyChanges($this->IO);
        $this->assertSame(IS_INACTIVE, $this->InstanceStatus());
    }

    public function testParallelReplicationIsNoStandby(): void
    {
        ReplicationState::$Mode = 0;
        $this->assertSame(1, $this->Measure(fn () => IPS_ApplyChanges($this->IO))[0]);
        $this->assertNotSame(self::Standby, $this->InstanceStatus());
    }

    /**
     * Die Prüfung gilt auch, solange ApplyChanges nach dem Zurückstufen noch nicht gelaufen ist.
     */
    public function testNoRequestWithoutApplyChanges(): void
    {
        $this->Call('__set', 'Host', 'http://127.0.0.1:1');
        $this->Call('SetStatus', IS_ACTIVE);

        // Der Timer endet ohne Meldung
        $this->assertSame([0, ''], $this->Measure(fn () => IPS_RequestAction($this->IO, \Portainer\IO\Action::UpdateToken, 0)));

        // Anfragen der Kind-Instanzen werden abgelehnt
        $Request = json_encode([\Portainer\ForwardData::Uri => '/endpoints', \Portainer\ForwardData::Method => \Portainer\Api\HTTP::GET]);
        $Result = '';
        [$Requests, $Output] = $this->Measure(function () use ($Request, &$Result): void
        {
            $Result = IPS\InstanceManager::getInstanceInterface($this->IO)->ForwardData($Request);
        });
        $this->assertSame(0, $Requests);
        $this->assertStringContainsString('standby', strtolower($Output));
        $this->assertFalse(unserialize($Result));

        $this->assertSame(IS_ACTIVE, $this->InstanceStatus());
        $this->assertSame(self::MasterToken, $this->Token());
    }

    /**
     * Endet eine laufende Anmeldung erst nach dem Schließen bzw. Zurückstufen, bleiben Status und Token unverändert.
     */
    public function testLateLoginDoesNotChangeStandby(): void
    {
        IPS_ApplyChanges($this->IO);
        $this->assertFalse($this->Call('Login'));
        $this->assertSame(self::Standby, $this->InstanceStatus());
        $this->assertSame(self::MasterToken, $this->Token());
    }

    public function testFormAndLocaleKnowStandby(): void
    {
        $Form = json_decode((string) file_get_contents(__DIR__ . '/../Portainer IO/form.json'), true);
        $Captions = array_column($Form['status'], 'caption', 'code');
        $this->assertArrayHasKey(self::Standby, $Captions);
        $Locale = json_decode((string) file_get_contents(__DIR__ . '/../Portainer IO/locale.json'), true)['translations']['de'];
        $this->assertArrayHasKey($Captions[self::Standby], $Locale);
        $this->assertArrayHasKey('The instance is in standby of a replication.', $Locale);
        $this->assertStringNotContainsString('IS_STANDBY', (string) file_get_contents(__DIR__ . '/../Portainer IO/module.php'), 'Kernel-Konstante nicht in jeder Version vorhanden');
    }

    /**
     * Führt den Aufruf aus und liefert die Anzahl der Anfragen (je Anfrage ein Debug-Eintrag) und die Ausgabe.
     *
     * @return array{0: int, 1: string}
     */
    private function Measure(callable $Call): array
    {
        $Count = fn (): int => count(array_filter(
            array_column(IPS\DebugServer::getDebugMessages($this->IO), 'Message'),
            fn (string $Message): bool => str_starts_with($Message, 'RequestURL:')
        ));
        $Before = $Count();
        // $_IPS ist nur in Symcon ein Superglobal, die Warnungen dazu gehören nicht zum Test
        set_error_handler(fn (int $Type, string $Text): bool => str_contains($Text, '$_IPS') || str_contains($Text, 'array offset on null'));
        ob_start();
        try {
            $Call();
        } finally {
            $Output = (string) ob_get_clean();
            restore_error_handler();
        }
        return [$Count() - $Before, $Output];
    }

    private function SetReplication(bool $Active, bool $Failover = false): void
    {
        ReplicationState::$Active = $Active;
        ReplicationState::$Mode = 1;
        ReplicationState::$Failover = $Failover;
    }

    private function InstanceStatus(): int
    {
        return IPS_GetInstance($this->IO)['InstanceStatus'];
    }

    private function Token(): string
    {
        return $this->Call('ReadAttributeString', \Portainer\IO\Attribute::Token);
    }

    private function Call(string $Method, mixed ...$Arguments): mixed
    {
        $Interface = IPS\InstanceManager::getInstanceInterface($this->IO);
        $Class = method_exists(PortainerIO::class, $Method) ? PortainerIO::class : $Interface;
        return (new ReflectionMethod($Class, $Method))->invoke($Interface, ...$Arguments);
    }
}

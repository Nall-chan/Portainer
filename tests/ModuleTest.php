<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';

use PHPUnit\Framework\TestCase;

/**
 * Testet die Module als Instanzen mit den Symcon-Stubs.
 * Die Test-Library (tests/TestLibrary) leitet die Module unverändert ab und ergänzt nur getTime() für die Timer der Stubs.
 * Die Kind-Instanzen hängen an einem Test-IO, der Anfragen aufzeichnet und ohne Netzwerk beantwortet.
 */
class ModuleTest extends TestCase
{
    private const TestIO = '{2A9E4B7C-5D31-4F8A-B6C2-7E1D9A3F4B20}';
    private const Host = 'https://portainer.example:9443';

    /** @var string[] Vom Modul per echo gemeldete Fehler, je Zeile ein Eintrag */
    private array $Errors = [];

    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/TestLibrary/library.json');
        parent::setUp();
        PortainerTestIO::$Requests = [];
        PortainerTestIO::$Response = [];
        $this->Errors = [];
        // Die Module melden Fehler per echo, Symcon gibt sie an den Aufrufer weiter: hier mitlesen
        ob_start(function (string $Output): string
        {
            foreach (explode(PHP_EOL, $Output) as $Line) {
                if ($Line !== '') {
                    $this->Errors[] = $Line;
                }
            }
            return '';
        }, 1);
    }

    public function tearDown(): void
    {
        ob_end_clean();
        parent::tearDown();
    }

    /**
     * Die Regeln verlangen Fehlermeldungen per echo, nicht per trigger_error (zusätzliches „Notice: … on line N“ im Log).
     */
    public function testNoTriggerErrorInCode(): void
    {
        $Files = array_merge(glob(__DIR__ . '/../libs/*.php'), glob(__DIR__ . '/../*/module.php'));
        $this->assertCount(6, $Files);
        foreach ($Files as $File) {
            $this->assertDoesNotMatchRegularExpression('/\b(trigger_error|set_error_handler)\s*\(/', (string) file_get_contents($File), $File);
        }
    }

    /**
     * Meldet der IO einen Fehler, liefert SendDataToParent false statt eines Strings (B-LIB-6).
     */
    public function testSendToIOWithoutResponse(): void
    {
        foreach ([false, '', 'kein serialisierter Text', serialize(false)] as $Raw) {
            $Sender = new class($Raw) {
                use \Portainer\SendToIO;

                public function __construct(private mixed $Raw)
                {
                }

                public function Send(): array
                {
                    return $this->SendToIO('/endpoints');
                }

                protected function SendDataToParent(string $Data): mixed
                {
                    return $this->Raw;
                }

                protected function SendDebug(string $Message, mixed $Data, int $Format): bool
                {
                    return true;
                }
            };
            $this->assertSame(
                [\Portainer\IOResponse::HttpCode => 0, \Portainer\IOResponse::Result => false, \Portainer\IOResponse::Error => ''],
                $Sender->Send(),
                var_export($Raw, true)
            );
        }
    }

    public function testIOShowsHostInSummary(): void
    {
        $IO = $this->CreatePortainerIO(self::Host . '/ ');
        $this->assertSame(self::Host, IPS_GetObject($IO)['ObjectSummary']);
        $this->assertSame(IS_INACTIVE, IPS_GetInstance($IO)['InstanceStatus']);
    }

    public function testConfiguratorShowsHostOfIOInSummary(): void
    {
        $IO = $this->CreatePortainerIO(self::Host);
        $Configurator = IPS_CreateInstance(\Portainer\GUID::Configurator);
        $this->assertSame('', IPS_GetObject($Configurator)['ObjectSummary']);
        IPS_ConnectInstance($Configurator, $IO);
        IPS_ApplyChanges($Configurator);
        $this->assertSame(self::Host, IPS_GetObject($Configurator)['ObjectSummary']);

        // Geänderter Host des IO
        IPS_SetProperty($IO, \Portainer\IO\Property::Host, 'http://other.example:9000/');
        IPS_ApplyChanges($IO);
        $Intf = IPS\InstanceManager::getInstanceInterface($Configurator);
        $Intf->MessageSink(time(), $IO, IM_CHANGESETTINGS, []);
        $this->assertSame('http://other.example:9000', IPS_GetObject($Configurator)['ObjectSummary']);

        // Getrennt vom IO
        IPS_DisconnectInstance($Configurator);
        $Intf->MessageSink(time(), $Configurator, FM_DISCONNECT, []);
        $this->assertSame('', IPS_GetObject($Configurator)['ObjectSummary']);
    }

    public function testIOTimeoutIsAnExpertSetting(): void
    {
        $IO = $this->CreatePortainerIO(self::Host);
        $this->assertSame(5, IPS_GetProperty($IO, \Portainer\IO\Property::Timeout));
        $Form = json_decode(IPS_GetConfigurationForm($IO), true);
        $Panels = array_values(array_filter($Form['elements'], fn ($Element) => ($Element['type'] === 'ExpansionPanel') && ($Element['caption'] === 'Expert settings')));
        $this->assertCount(1, $Panels);
        $this->assertContains(\Portainer\IO\Property::Timeout, array_column($Panels[0]['items'], 'name'));
    }

    /**
     * ApplyChanges und der Statuswechsel des IO fragen nicht ab, sonst fragen alle Instanzen gleichzeitig an.
     */
    public function testNoRequestOnApplyChangesAndIOChange(): void
    {
        PortainerTestIO::$Response = $this->Response(200, ['Name' => 'test']);
        $Container = $this->CreateContainer();
        $this->assertSame([], PortainerTestIO::$Requests);
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($Container)['InstanceStatus']);
        IPS_RequestAction($Container, 'IOChangeState', IS_ACTIVE);
        $this->assertSame([], PortainerTestIO::$Requests);

        // Der Timer fragt ab
        IPS_RequestAction($Container, \Portainer\Action::UpdateState, 0);
        $this->assertCount(1, PortainerTestIO::$Requests);
        $this->assertSame('/endpoints/2/docker/containers/test/json', PortainerTestIO::$Requests[0][\Portainer\ForwardData::Uri]);
        $this->assertSame([], $this->Errors);
    }

    /**
     * Fehler zyklischer Abfragen werden bei jedem Auftreten gemeldet, nicht nur beim Statuswechsel.
     */
    public function testCyclicErrorIsReportedEveryTime(): void
    {
        PortainerTestIO::$Response = $this->Response(404, false, 'HTTP error 404: No such container');
        $Container = $this->CreateContainer();
        for ($i = 1; $i <= 3; $i++) {
            IPS_RequestAction($Container, \Portainer\Action::UpdateState, 0);
            $this->assertSame(\Portainer\DeviceStatus::NotFound, IPS_GetInstance($Container)['InstanceStatus']);
            $this->assertCount($i, $this->Errors);
        }
        $this->assertSame('HTTP error 404: No such container', $this->Errors[2]);

        PortainerTestIO::$Response = $this->Response(500, false, 'HTTP error 500: Internal Server Error');
        IPS_RequestAction($Container, \Portainer\Action::UpdateState, 0);
        $this->assertSame(\Portainer\DeviceStatus::RequestFailed, IPS_GetInstance($Container)['InstanceStatus']);
        $this->assertCount(4, $this->Errors);

        // Fehler der Verbindung meldet der IO selbst, die Kind-Instanz meldet nichts dazu
        PortainerTestIO::$Response = $this->Response(0, false);
        IPS_RequestAction($Container, \Portainer\Action::UpdateState, 0);
        $this->assertCount(4, $this->Errors);

        // Nach einem erfolgreichen Abruf ist die Instanz wieder aktiv
        PortainerTestIO::$Response = $this->Response(200, ['Name' => 'test']);
        IPS_RequestAction($Container, \Portainer\Action::UpdateState, 0);
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($Container)['InstanceStatus']);
        $this->assertCount(4, $this->Errors);
    }

    /**
     * Die Zeitüberschreitung bestimmt der IO (Timeout 0), nur lange Aktionen geben einen Mindestwert vor.
     */
    public function testTimeoutIsLeftToIO(): void
    {
        PortainerTestIO::$Response = $this->Response(200, ['Name' => 'test']);
        $Container = $this->CreateContainer();
        IPS_RequestAction($Container, \Portainer\Action::UpdateState, 0);
        $this->assertSame(0, PortainerTestIO::$Requests[0][\Portainer\ForwardData::Timeout]);

        $IO = IPS_GetInstance($Container)['ConnectionID'];
        $Stack = IPS_CreateInstance(\Portainer\GUID::Stack);
        IPS_ConnectInstance($Stack, $IO);
        IPS_SetConfiguration($Stack, json_encode([\Portainer\Stack\Property::EnvironmentId => 2, \Portainer\Stack\Property::StackId => 12]));
        IPS_ApplyChanges($Stack);
        PortainerTestIO::$Requests = [];
        PortainerTestIO::$Response = $this->Response(200, true);
        $this->assertTrue(PORTAINER_StopStack($Stack));
        $this->assertSame(10000, PortainerTestIO::$Requests[0][\Portainer\ForwardData::Timeout]);
    }

    /**
     * Legt einen geschlossenen Portainer IO an (keine Anfrage an das Netzwerk).
     */
    private function CreatePortainerIO(string $Host): int
    {
        $IO = IPS_CreateInstance(\Portainer\GUID::IO);
        IPS_SetConfiguration($IO, json_encode([\Portainer\IO\Property::Open => false, \Portainer\IO\Property::Host => $Host]));
        IPS_ApplyChanges($IO);
        return $IO;
    }

    /**
     * Legt einen konfigurierten Docker Container am Test-IO an.
     */
    private function CreateContainer(): int
    {
        $IO = IPS_CreateInstance(self::TestIO);
        $Container = IPS_CreateInstance(\Portainer\GUID::Container);
        IPS_ConnectInstance($Container, $IO);
        IPS_SetConfiguration($Container, json_encode([
            \Docker\Container\Property::EnvironmentId => 2,
            \Docker\Container\Property::ContainerName => 'test'
        ]));
        IPS_ApplyChanges($Container);
        return $Container;
    }

    private function Response(int $HttpCode, mixed $Result, string $Error = ''): array
    {
        return [\Portainer\IOResponse::HttpCode => $HttpCode, \Portainer\IOResponse::Result => $Result, \Portainer\IOResponse::Error => $Error];
    }
}

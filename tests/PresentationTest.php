<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../libs/PortainerLib.php';
require_once __DIR__ . '/PresentationSchema.php';

/**
 * Prüft die Variablendefinitionen gegen die Darstellungen von Symcon
 * und die Übersetzungen von Variablen und Formularen.
 *
 * tests/presentations.json enthält die Parameter der Darstellungen laut SDK-Doku mit Typ je Parameter und Feld,
 * geprüft wird über PresentationSchema (Namen, Vollständigkeit der Listenfelder und Typen).
 */
class PresentationTest extends TestCase
{
    private const Modules = ['Docker Container', 'Docker System', 'Portainer Configurator', 'Portainer IO', 'Portainer Stack'];

    public static function VariableConfigProvider(): array
    {
        return [
            'Docker System'    => [\Docker\System\Variables::$Config],
            'Docker Container' => [\Docker\Container\Variables::$Config],
            'Portainer Stack'  => [\Portainer\Stack\Variables::$Config]
        ];
    }

    public static function ModuleProvider(): array
    {
        $Modules = [];
        foreach (self::Modules as $Module) {
            $Modules[$Module] = [$Module];
        }
        return $Modules;
    }

    /**
     * @dataProvider VariableConfigProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('VariableConfigProvider')]
    public function testPresentationParameters(array $Config): void
    {
        $this->assertNotEmpty($Config);
        foreach ($this->GetVariableDefinitions($Config) as $Ident => $Definition) {
            $Presentation = $Definition[\Portainer\IPSPresentation];
            if (count($Presentation) === 0) {
                continue;
            }
            $this->assertArrayHasKey('PRESENTATION', $Presentation, $Ident . ': PRESENTATION fehlt');
            PresentationSchema::Check($this, (string) $Ident, $Definition[\Portainer\IPSVarType], $Presentation);
            // So wie die Darstellung an MaintainVariable geht (Listen als JSON-Text)
            PresentationSchema::Check($this, (string) $Ident, $Definition[\Portainer\IPSVarType], \Portainer\Presentation::TranslatePresentation($Presentation));
        }
    }

    /**
     * Die Darstellung an den Kernel darf keine PHP-Referenzen enthalten: Symcon 9.1 meldet sonst
     * `Cannot auto-convert value for parameter PresentationOptional (Type is not supported)`.
     * Die Stubs lösen Referenzen auf, deshalb hier über debug_zval_dump prüfen.
     *
     * @dataProvider VariableConfigProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('VariableConfigProvider')]
    public function testTranslatedPresentationHasNoReferences(array $Config): void
    {
        $this->assertNotEmpty($Config);
        foreach ($this->GetVariableDefinitions($Config) as $Ident => $Definition) {
            $Presentation = \Portainer\Presentation::TranslatePresentation($Definition[\Portainer\IPSPresentation]);
            ob_start();
            debug_zval_dump($Presentation);
            $Dump = (string) ob_get_clean();
            $this->assertStringNotContainsString('reference', $Dump, (string) $Ident);
            foreach (['OPTIONS', 'INTERVALS'] as $List) {
                if (isset($Presentation[$List])) {
                    $this->assertIsString($Presentation[$List], $Ident . ' ' . $List);
                }
            }
        }
    }

    /**
     * Kernel-Konstanten der Darstellungen und Vorlagen fehlen in älteren Symcon-Versionen (Fatal Error beim Zugriff),
     * der Code nutzt deshalb eigene Konstanten (\Portainer\PresentationGuid). Die Stubs definieren alle Konstanten.
     */
    public function testNoKernelPresentationConstantsInCode(): void
    {
        $Files = array_merge(glob(__DIR__ . '/../libs/*.php'), glob(__DIR__ . '/../*/module.php'));
        $this->assertCount(6, $Files);
        foreach ($Files as $File) {
            $Code = implode('', array_map(
                fn ($Token) => is_array($Token) ? (in_array($Token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $Token[1]) : $Token,
                token_get_all((string) file_get_contents($File))
            ));
            $this->assertDoesNotMatchRegularExpression('/VARIABLE_(PRESENTATION|TEMPLATE)_/', $Code, $File);
        }
    }

    /**
     * Die eigenen GUIDs müssen den Kernel-Konstanten entsprechen.
     */
    public function testPresentationGuidsMatchKernelConstants(): void
    {
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_PRESENTATION, \Portainer\PresentationGuid::ValuePresentation);
        $this->assertSame(VARIABLE_PRESENTATION_DATE_TIME, \Portainer\PresentationGuid::DateTime);
        $this->assertSame(VARIABLE_PRESENTATION_ENUMERATION, \Portainer\PresentationGuid::Enumeration);
    }

    /**
     * @dataProvider VariableConfigProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('VariableConfigProvider')]
    public function testIntervalsDoNotOverlap(array $Config): void
    {
        $this->assertNotEmpty($Config);
        foreach ($this->GetVariableDefinitions($Config) as $Ident => $Definition) {
            $Intervals = $Definition[\Portainer\IPSPresentation]['INTERVALS'] ?? [];
            for ($i = 1; $i < count($Intervals); $i++) {
                $this->assertGreaterThan(
                    $Intervals[$i - 1]['IntervalMaxValue'],
                    $Intervals[$i]['IntervalMinValue'],
                    $Ident . ': Intervall ' . $i . ' überlappt mit dem vorherigen'
                );
            }
        }
    }

    /**
     * @dataProvider VariableConfigProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('VariableConfigProvider')]
    public function testVariableTextsAreTranslated(array $Config): void
    {
        $Translations = $this->GetTranslations(__DIR__ . '/../libs/locale.json');
        foreach ($this->GetVariableDefinitions($Config) as $Ident => $Definition) {
            foreach ($this->GetVariableTexts($Definition) as $Text) {
                $this->assertArrayHasKey($Text, $Translations, $Ident . ': Text "' . $Text . '" fehlt in libs/locale.json');
            }
        }
    }

    /**
     * @dataProvider ModuleProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ModuleProvider')]
    public function testFormIsTranslated(string $Module): void
    {
        $Form = json_decode(file_get_contents(__DIR__ . '/../' . $Module . '/form.json'), true, 512, JSON_THROW_ON_ERROR);
        $Translations = $this->GetTranslations(__DIR__ . '/../' . $Module . '/locale.json');
        foreach ($this->GetFormTexts($Form) as $Text) {
            $this->assertArrayHasKey($Text, $Translations, $Module . ': Text "' . $Text . '" fehlt in locale.json');
        }
    }

    /**
     * Liefert alle Variablendefinitionen mit ihrem Ident.
     */
    private function GetVariableDefinitions(array $Config, string $Prefix = ''): array
    {
        $Definitions = [];
        foreach ($Config as $Key => $Definition) {
            if (!isset($Definition[\Portainer\IPSVarType])) {
                $Definitions += $this->GetVariableDefinitions($Definition, $Key);
                continue;
            }
            $Definitions[$Prefix !== '' ? $Prefix . '_' . $Key : $Key] = $Definition;
        }
        return $Definitions;
    }

    /**
     * Liefert die Texte einer Variable, die übersetzt werden.
     */
    private function GetVariableTexts(array $Definition): array
    {
        $Texts = [$Definition[\Portainer\IPSVarName]];
        $Presentation = $Definition[\Portainer\IPSPresentation];
        foreach (['PREFIX', 'SUFFIX'] as $Key) {
            if (($Presentation[$Key] ?? '') !== '') {
                $Texts[] = $Presentation[$Key];
            }
        }
        foreach ($Presentation['OPTIONS'] ?? [] as $Option) {
            $Texts[] = $Option['Caption'];
        }
        foreach ($Presentation['INTERVALS'] ?? [] as $Interval) {
            foreach (['Constant', 'Prefix', 'Suffix'] as $Key) {
                if (($Interval[$Key . 'Active'] ?? false) && ($Interval[$Key . 'Value'] !== '')) {
                    $Texts[] = $Interval[$Key . 'Value'];
                }
            }
        }
        return $Texts;
    }

    /**
     * Sammelt alle Beschriftungen eines Formulars.
     */
    private function GetFormTexts(array $Form): array
    {
        $Texts = [];
        array_walk_recursive($Form, function ($Value, $Key) use (&$Texts)
        {
            if (in_array($Key, ['caption', 'suffix'], true) && is_string($Value) && ($Value !== '')) {
                $Texts[] = $Value;
            }
        });
        return array_unique($Texts);
    }

    private function GetTranslations(string $File): array
    {
        return json_decode(file_get_contents($File), true, 512, JSON_THROW_ON_ERROR)['translations']['de'];
    }

}

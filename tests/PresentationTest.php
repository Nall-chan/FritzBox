<?php

declare(strict_types=1);

use FritzBox\Presentation;
use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/../libs/FritzBoxConstants.php';
include_once __DIR__ . '/../libs/FritzBoxPresentations.php';

/**
 * Prüft die Darstellungen der Statusvariablen (libs/FritzBoxPresentations.php)
 * gegen die Parameterlisten aus IPS_GetPresentations (tests/presentations.json).
 */
class PresentationTest extends TestCase
{
    private static array $Presentations = [];

    public static function setUpBeforeClass(): void
    {
        $Data = json_decode(file_get_contents(__DIR__ . '/presentations.json'), true);
        foreach ($Data['presentations'] as $Presentation) {
            self::$Presentations[$Presentation['id']] = $Presentation;
        }
    }

    public function testNoProfilesRegistered(): void
    {
        foreach ($this->sourceFiles() as $File) {
            $this->assertDoesNotMatchRegularExpression('/->(Register|Unregister)Profile\w*\(|IPS_CreateVariableProfile\(/', file_get_contents($File), $File);
        }
    }

    public function testAllUsedPresentationsAreKnown(): void
    {
        $Usages = $this->usages();
        $this->assertNotEmpty($Usages);
        foreach ($Usages as [$Module, $Name]) {
            $this->assertContains($Name, Presentation::Known(), $Module . ' uses unknown presentation ' . $Name);
        }
    }

    /**
     * Die Module nennen nur Konstanten der Klasse Presentation, keine Profilnamen.
     */
    public function testNoProfileNamesInModules(): void
    {
        foreach ($this->sourceFiles() as $File) {
            $this->assertDoesNotMatchRegularExpression('/\'(~[A-Z]|FB\.)[\w.]+\'/', file_get_contents($File), $File);
        }
    }

    public function testUnknownPresentationThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Presentation::Get('~Switch', 0, false, fn ($Text) => $Text);
    }

    /**
     * Automatische Einheiten: Bereiche lückenlos, und das Suffix der Darstellung bleibt die Einheit des
     * gespeicherten Wertes (das klassische WebFront rechnet nicht um).
     */
    public function testScales(): void
    {
        $Cases = [
            [Presentation::BitRateKbit, 1, ' kbit/s', 1], [Presentation::BitRateMbit, 2, ' Mbit/s', 0],
            [Presentation::DataMB, 2, ' MB', 0], [Presentation::DataGB, 2, ' GB', 0], [Presentation::Energy, 2, ' Wh', 0]
        ];
        foreach ($Cases as [$Name, $Type, $Suffix, $Gap]) {
            $Result = Presentation::Get($Name, $Type, false, fn ($Text) => $Text);
            $this->assertSame($Suffix, $Result['SUFFIX'], $Name);
            $this->assertTrue($Result['INTERVALS_ACTIVE'], $Name);
            $Intervals = json_decode($Result['INTERVALS'], true);
            $this->assertSame(0, $Intervals[0]['IntervalMinValue'], $Name);
            for ($i = 1; $i < count($Intervals); $i++) {
                $this->assertEquals($Intervals[$i - 1]['IntervalMaxValue'] + $Gap, $Intervals[$i]['IntervalMinValue'], $Name);
            }
            foreach ($Intervals as $Interval) {
                $this->assertSame($Interval['ConversionFactor'] == 1, $Interval['SuffixValue'] === $Suffix, $Name);
            }
        }
    }

    public function testParametersMatchPresentation(): void
    {
        foreach ($this->usages() as [$Module, $Name, $Type, $Action]) {
            $Result = Presentation::Get($Name, $Type, $Action, fn ($Text) => $Text);
            $this->assertIsArray($Result, $Name);
            $Context = $Module . ' ' . $Name . ' (type ' . $Type . ')';
            $this->assertArrayHasKey($Result['PRESENTATION'], self::$Presentations, $Context);
            $Definition = self::$Presentations[$Result['PRESENTATION']];
            if (count($Definition['variableType']) > 0) {
                $this->assertContains($Type, $Definition['variableType'], $Context . ': presentation not allowed for type');
            }
            $Allowed = $Definition['parameters'];
            foreach ($Definition['groups'] ?? [] as $Types => $GroupParameters) {
                if (in_array($Type, array_map('intval', explode(',', (string) $Types)), true)) {
                    $Allowed = array_merge($Allowed, $GroupParameters);
                }
            }
            foreach ($Result as $Parameter => $Value) {
                if ($Parameter === 'PRESENTATION') {
                    continue;
                }
                $this->assertArrayHasKey($Parameter, $Allowed, $Context . ': unknown parameter ' . $Parameter);
                $this->assertValueType($Allowed[$Parameter]['type'], $Type, $Value, $Context . ' ' . $Parameter);
                if (isset($Allowed[$Parameter]['parameters'])) {
                    $List = json_decode($Value, true);
                    $this->assertIsArray($List, $Context . ' ' . $Parameter);
                    foreach ($List as $Entry) {
                        foreach ($Entry as $Key => $EntryValue) {
                            $this->assertArrayHasKey($Key, $Allowed[$Parameter]['parameters'], $Context . ': unknown ' . $Parameter . ' key ' . $Key);
                            $this->assertValueType($Allowed[$Parameter]['parameters'][$Key], $Type, $EntryValue, $Context . ' ' . $Parameter . '.' . $Key);
                        }
                    }
                }
            }
        }
    }

    public function testCaptionsAreTranslated(): void
    {
        $Missing = [];
        foreach ($this->usages() as [$Module, $Name]) {
            $Captions = Presentation::Captions($Name);
            if (count($Captions) === 0) {
                continue;
            }
            $Locale = json_decode(file_get_contents(dirname(__DIR__) . '/' . $Module . '/locale.json'), true)['translations']['de'] ?? [];
            foreach ($Captions as $Caption) {
                if (!array_key_exists($Caption, $Locale)) {
                    $Missing[$Module . ': "' . $Caption . '" (' . $Name . ')'] = true;
                }
            }
        }
        $this->assertSame([], array_keys($Missing), 'Captions not translated');
    }

    private function assertValueType(int|string $Expected, int $VarType, mixed $Value, string $Context): void
    {
        if ($Expected === 'variableType') {
            $Expected = $VarType;
        }
        switch ($Expected) {
            case 0:
                $this->assertIsBool($Value, $Context);
                break;
            case 1:
                $this->assertIsInt($Value, $Context);
                break;
            case 2:
                $this->assertTrue(is_int($Value) || is_float($Value), $Context);
                break;
            case 3:
                $this->assertIsString($Value, $Context);
                break;
        }
    }

    /**
     * @return string[]
     */
    private function sourceFiles(): array
    {
        return array_merge(glob(dirname(__DIR__) . '/*/module.php'), [dirname(__DIR__) . '/libs/FritzBoxBase.php']);
    }

    /**
     * Verwendete Darstellungen je Modul: [Modulordner, Darstellung, Variablentyp, Aktion].
     *
     * @return array<int, array{0: string, 1: string, 2: int, 3: bool}>
     */
    private function usages(): array
    {
        $Types = ['BOOLEAN' => 0, 'INTEGER' => 1, 'FLOAT' => 2, 'STRING' => 3];
        $Presentation = '(\\\\FritzBox\\\\Presentation::\w+)';
        $Patterns = [
            // setIPSVariable(ident, name, value, VARIABLETYPE_X, Presentation::X[, action
            '/setIPSVariable\(.*VARIABLETYPE_(\w+), ' . $Presentation . '(?:, (true|false))?/',
            // GetPresentation(Presentation::X, VARIABLETYPE_X[, true
            '/GetPresentation\(' . $Presentation . ', VARIABLETYPE_(\w+)(?:, (true|false))?/',
            // SetDeviceInfoVariable(enabled, info, ident, name, value, VARIABLETYPE_X, Presentation::X
            '/SetDeviceInfoVariable\(.*VARIABLETYPE_(\w+), ' . $Presentation . '/'
        ];
        $Result = [];
        foreach (glob(dirname(__DIR__) . '/*/module.php') as $File) {
            $Module = basename(dirname($File));
            foreach (file($File) as $Line) {
                foreach ($Patterns as $Index => $Pattern) {
                    if (!preg_match($Pattern, $Line, $M)) {
                        continue;
                    }
                    if ($Index === 1) {
                        [$Name, $Type, $Action] = [$M[1], $M[2], $M[3] ?? 'false'];
                    } else {
                        [$Type, $Name, $Action] = [$M[1], $M[2], $M[3] ?? 'false'];
                    }
                    $Name = constant(ltrim($Name, '\\'));
                    $Result[] = [$Module, $Name, $Types[$Type], $Action === 'true'];
                }
            }
        }
        return $Result;
    }
}

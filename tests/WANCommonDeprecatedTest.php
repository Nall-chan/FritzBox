<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';

use PHPUnit\Framework\TestCase;

/**
 * Prüft den Abkündigungshinweis im Formular der FritzBox WAN Common Interface.
 */
class WANCommonDeprecatedTest extends TestCase
{
    private const WANCommon = '{FD564AAF-E00A-4CF8-A60D-7F60B4CDFC1B}';
    private const IO = '{6FF9A05D-4E49-4371-23F1-7F58283FB1D9}';

    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        parent::setUp();
    }

    public function testHintIsFirstElementAndTranslated(): void
    {
        $Form = json_decode(IPS_GetConfigurationForm(IPS_CreateInstance(self::WANCommon)), true);
        $Hint = $Form['elements'][0];
        $this->assertSame('Label', $Hint['type']);
        $this->assertTrue($Hint['bold']);
        $this->assertSame(0xFF0000, $Hint['color']);

        $Locale = json_decode(file_get_contents(__DIR__ . '/../FritzBox WAN Common Interface/locale.json'), true);
        $this->assertArrayHasKey($Hint['caption'], $Locale['translations']['de']);
        $this->assertStringContainsString('abgekündigt', $Locale['translations']['de'][$Hint['caption']]);
    }

    /**
     * Ohne IGD2 der FritzBox fehlt nur dieser Eintrag der Auswahl, unabhängig von der Position des Feldes.
     */
    public function testIGD2OptionIsRemovedWithoutSupport(): void
    {
        $IO = IPS_CreateInstance(self::IO);
        $Iid = IPS_CreateInstance(self::WANCommon);
        IPS\InstanceManager::setStatus($IO, IS_ACTIVE);
        IPS_ConnectInstance($Iid, $IO);
        IPS\InstanceManager::getInstanceInterface($Iid)->MessageSink(time(), $Iid, FM_CONNECT, [$IO]);
        IPS\InstanceManager::setStatus($Iid, IS_ACTIVE);

        $Form = json_decode(IPS_GetConfigurationForm($Iid), true);
        $Index = array_values(array_filter($Form['elements'], static fn (array $Element): bool => $Element['name'] == 'Index'))[0];
        $this->assertSame([-1, 0], array_column($Index['options'], 'value'));
    }
}

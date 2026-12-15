<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Prüft die Zusammenfassung der Konfiguratoren (Host der verbundenen FritzBox IO).
 */
class ConfiguratorSummaryTest extends TestCase
{
    private const IO = '{6FF9A05D-4E49-4371-23F1-7F58283FB1D9}';

    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        parent::setUp();
    }

    public static function configurators(): array
    {
        $Result = [];
        foreach (['FritzBox Configurator', 'FritzBox Homeautomation Configurator'] as $Name) {
            $Result[$Name] = [json_decode(file_get_contents(__DIR__ . '/../' . $Name . '/module.json'), true)['id']];
        }
        return $Result;
    }

    #[DataProvider('configurators')]
    public function testSummaryFollowsParent(string $ModuleID): void
    {
        $Iid = IPS_CreateInstance($ModuleID);
        $this->assertSame('', $this->summary($Iid));

        $First = $this->createIO('http://192.0.2.1');
        $Second = $this->createIO('https://fritz.example:49443');
        IPS_ConnectInstance($Iid, $First);
        $this->sink($Iid, $Iid, FM_CONNECT);
        $this->assertSame('192.0.2.1', $this->summary($Iid));

        // Geänderter Host der verbundenen IO
        $this->setHost($First, 'http://192.0.2.2');
        $this->sink($Iid, $First, IM_CHANGESETTINGS);
        $this->assertSame('192.0.2.2', $this->summary($Iid));

        // IO erst nach dem Konfigurator erstellt (Neuladen der Library): Statuswechsel holt den Host nach
        $this->setHost($First, 'http://192.0.2.3');
        $this->sink($Iid, $First, IM_CHANGESTATUS);
        $this->assertSame('192.0.2.3', $this->summary($Iid));

        // Andere IO
        IPS_DisconnectInstance($Iid);
        $this->sink($Iid, $Iid, FM_DISCONNECT);
        $this->assertSame('', $this->summary($Iid));
        IPS_ConnectInstance($Iid, $Second);
        $this->sink($Iid, $Iid, FM_CONNECT);
        $this->assertSame('fritz.example', $this->summary($Iid));
    }

    #[DataProvider('configurators')]
    public function testSummaryEmptyWithoutHost(string $ModuleID): void
    {
        $Iid = IPS_CreateInstance($ModuleID);
        IPS_ConnectInstance($Iid, $this->createIO('http://'));
        IPS_ApplyChanges($Iid);
        $this->assertSame('', $this->summary($Iid));
    }

    private function createIO(string $Host): int
    {
        $Iid = IPS_CreateInstance(self::IO);
        $this->setHost($Iid, $Host);
        return $Iid;
    }

    /**
     * Die IO bleibt geschlossen, damit der Test nicht auf das Netzwerk zugreift.
     */
    private function setHost(int $Iid, string $Host): void
    {
        IPS_SetConfiguration($Iid, json_encode(['Open' => false, 'Host' => $Host]));
        IPS_ApplyChanges($Iid);
    }

    private function sink(int $Iid, int $SenderID, int $Message): void
    {
        IPS\InstanceManager::getInstanceInterface($Iid)->MessageSink(0, $SenderID, $Message, [0]);
    }

    private function summary(int $Iid): string
    {
        return IPS_GetObject($Iid)['ObjectSummary'];
    }
}

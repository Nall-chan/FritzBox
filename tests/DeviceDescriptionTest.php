<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/../libs/FritzBoxModule.php';

class DeviceDescriptionTest extends TestCase
{
    private const Layer3 = 'urn:dslforum-org:service:Layer3Forwarding:1';

    public function testServiceFound(): void
    {
        $Xml = '<root><device><serviceList><service><serviceType>urn:dslforum-org:service:DeviceInfo:1</serviceType></service>'
            . '<service><serviceType>' . self::Layer3 . '</serviceType><SCPDURL>/layer3forwardingSCPD.xml</SCPDURL></service></serviceList></device></root>';
        $this->assertTrue(\FritzBox\DeviceDescription::HasService($Xml, self::Layer3));
    }

    public function testServiceMissing(): void
    {
        // Repeater ohne Layer3Forwarding; der Name darf nicht an anderer Stelle (z.B. in einer URL) genügen.
        $Xml = '<root><device><serviceList><service><serviceType>urn:dslforum-org:service:DeviceInfo:1</serviceType>'
            . '<controlURL>/upnp/control/layer3forwarding</controlURL></service></serviceList></device></root>';
        $this->assertFalse(\FritzBox\DeviceDescription::HasService($Xml, self::Layer3));
        $this->assertFalse(\FritzBox\DeviceDescription::HasService('', self::Layer3));
    }

    /**
     * Die IO fragt die Verbindungsart nur ab, wenn das Gerät den Dienst hat.
     */
    public function testIOChecksServiceBeforeCall(): void
    {
        $Source = file_get_contents(__DIR__ . '/../FritzBox IO/module.php');
        $Check = strpos($Source, 'DeviceDescription::HasService');
        $Call = strpos($Source, "'GetDefaultConnectionService'");
        $this->assertNotFalse($Check);
        $this->assertNotFalse($Call);
        $this->assertLessThan($Call, $Check);
    }
}

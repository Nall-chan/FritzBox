<?php

declare(strict_types=1);
eval('declare(strict_types=1);namespace FritzBoxIO {?>' . file_get_contents(__DIR__ . '/../libs/helper/AttributeArrayHelper.php') . '}');
eval('declare(strict_types=1);namespace FritzBoxIO {?>' . file_get_contents(__DIR__ . '/../libs/helper/BufferHelper.php') . '}');
eval('declare(strict_types=1);namespace FritzBoxIO {?>' . file_get_contents(__DIR__ . '/../libs/helper/DebugHelper.php') . '}');
eval('declare(strict_types=1);namespace FritzBoxIO {?>' . file_get_contents(__DIR__ . '/../libs/helper/SemaphoreHelper.php') . '}');
require_once __DIR__ . '/../libs/FritzBoxModule.php';
/**
 * @property string $Url
 * @property string $Username
 * @property bool $ForceLoadXML
 * @method void RegisterAttributeArray(string $name, mixed $Value, int $Size = 0)
 * @method mixed ReadAttributeArray(string $name)
 * @method void WriteAttributeArray(string $name, mixed $value)
 * @method bool SendDebug(string $Message, mixed $Data, int $Format)
 */
class FritzBoxIO extends IPSModuleStrict
{
    use \FritzBoxIO\AttributeArrayHelper;
    use \FritzBoxIO\BufferHelper;
    use \FritzBoxIO\DebugHelper;
    use \FritzBoxIO\Semaphore;

    public const isConnected = IS_ACTIVE;
    public const isInActive = IS_INACTIVE;
    public const isDisconnected = IS_EBASE + 1;
    public const isUnauthorized = IS_EBASE + 2;
    public const isNotReachable = IS_EBASE + 3;
    public const isServicenotValid = IS_EBASE + 4;
    public const isPasswordMissing = IS_EBASE + 5;
    public const isURLnotValid = IS_EBASE + 6;

    private static $http_error =
        [
            418 => ['Could not connect to host, maybe i am a teapot?', self::isDisconnected],
            412 => ['Precondition Failed!', self::isConnected],
            404 => ['Service not Found', self::isServicenotValid],
            401 => ['Unauthorized', self::isUnauthorized],
            500 => ['UPnPError', self::isDisconnected]
        ];

    public function Create(): void
    {
        //Never delete this line!
        parent::Create();

        $this->RegisterPropertyBoolean(\FritzBox\IO\Property::Open, true);
        $this->RegisterPropertyString(\FritzBox\IO\Property::Host, 'http://');
        $this->RegisterPropertyString(\FritzBox\IO\Property::Username, '');
        $this->RegisterPropertyString(\FritzBox\IO\Property::Password, '');

        $this->RegisterAttributeArray(\FritzBox\IO\Attribute::PhoneBooks, []);
        $this->RegisterAttributeArray(\FritzBox\IO\Attribute::PhoneDevices, []);
        $this->RegisterAttributeArray(\FritzBox\IO\Attribute::AreaCodes, []);
        $this->RegisterAttributeBoolean(\FritzBox\IO\Attribute::UsePPP, false);
        $this->RegisterAttributeBoolean(\FritzBox\IO\Attribute::HasIGD2, false);
        $this->RegisterAttributeBoolean(\FritzBox\IO\Attribute::HasTel, false);
        $this->RegisterAttributeInteger(\FritzBox\IO\Attribute::NoOfWlan, 0);
        // Bis 1.00 hatte die IO einen eigenen WebHook für Ereignisse (dauerhaft in der WebHook Control); die IO braucht keinen mehr
        $this->UnregisterHook(\FritzBox\IO\Hook::LegacyName . $this->InstanceID);
        $this->Url = '';
        $this->Username = '';
        //$this->RequireParent("{6179ED6A-FC31-413C-BB8E-1204150CF376}");
        if (IPS_GetKernelRunlevel() == KR_READY) {
            $this->ForceLoadXML = true;
            if (!$this->IsCallMonitorSocketOpen()) {
                $this->RegisterMessage($this->InstanceID, FM_CHILDADDED);
            }
            $this->CreateTempDir();
        } else {
            $this->RegisterMessage(0, IPS_KERNELMESSAGE);
            $this->ForceLoadXML = false;
        }
    }

    public function Destroy(): void
    {
        if (!IPS_InstanceExists($this->InstanceID)) {
            @array_map('unlink', glob(IPS_GetKErnelDir() . 'FritzBoxTemp/' . $this->InstanceID . '/*.*'));
            @rmdir(IPS_GetKErnelDir() . 'FritzBoxTemp/' . $this->InstanceID);
        }
        //Never delete this line!
        parent::Destroy();
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        switch ($Message) {
            case IPS_KERNELMESSAGE:
                if ($Data[0] == KR_READY) {
                    IPS_RequestAction($this->InstanceID, \FritzBox\IO\Action::KernelReady, true);
                }
                break;
            case FM_CHILDADDED:
                // Nur für den Anrufmonitor: stellt den Client Socket bereit, Details und Edge-Cases siehe CreateCallMonitorCS()
                if (IPS_GetInstance($Data[0])['ModuleInfo']['ModuleID'] == key(\FritzBox\Services::$Data['callmonitor'])) {
                    $this->CreateCallMonitorCS();
                }
                break;
        }
    }

    public function GetConfigurationForParent(): string
    {
        $Host = parse_url($this->ReadPropertyString(\FritzBox\IO\Property::Host), PHP_URL_HOST);
        return json_encode([\FritzBox\ClientSocket\Property::Host => ($Host ? $Host : ''), \FritzBox\ClientSocket\Property::Port => 1012]);
    }

    /**
     * Bietet den Client Socket nur an, wenn ein Anrufmonitor an der IO hängt und der
     * Anrufmonitor-Port (1012) der FritzBox erreichbar ist.
     * Sonst ein leeres Objekt: Eine leere Liste `moduleIDs` lässt den Instanz-Assistenten mit
     * „Bitte wählen Sie eine existierende oder neue Schnittstelle aus“ hängen, erst '{}' überspringt
     * die Auswahl der Schnittstelle.
     *
     * @return string JSON mit den kompatiblen Parent-Modulen
     */
    public function GetCompatibleParents(): string
    {
        if (!$this->HasCallMonitorChild() || !$this->checkCallMonitorPort()) {
            return '{}';
        }
        return json_encode(['type' => 'connect', 'moduleIDs' => [\FritzBox\GUID::ClientSocket]]);
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($Ident == \FritzBox\IO\Action::KernelReady) {
            $this->KernelReady();
            return;
        }
    }

    public function ApplyChanges(): void
    {
        //Never delete this line!
        parent::ApplyChanges();
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        $this->InitConnection();
    }

    public function ForwardData(string $JSONString): string
    {
        $data = json_decode($JSONString, true);
        switch ($data['Function']) {
            case \FritzBox\IOFunction::Subscribe:
                $ret = $this->Subscribe($data['EventSubURL'], $data['SID'], $data['Callback'] ?? '');
                break;
            case \FritzBox\IOFunction::Unsubscribe:
                $ret = $this->Unsubscribe($data['EventSubURL'], $data['SID']);
                break;
            case \FritzBox\IOFunction::IsPPP:
                $ret = $this->ReadAttributeBoolean(\FritzBox\IO\Attribute::UsePPP);
                break;
            case \FritzBox\IOFunction::HasIGD2:
                $ret = $this->ReadAttributeBoolean(\FritzBox\IO\Attribute::HasIGD2);
                break;
            case \FritzBox\IOFunction::HasTel:
                $ret = $this->ReadAttributeBoolean(\FritzBox\IO\Attribute::HasTel);
                break;
            case \FritzBox\IOFunction::CallMonitorOpen:
                $ret = $this->checkCallMonitorPort();
                break;
            case \FritzBox\IOFunction::GetMaxWLANs:
                $ret = $this->ReadAttributeInteger(\FritzBox\IO\Attribute::NoOfWlan);
                break;
            case \FritzBox\IOFunction::RefreshHostList:
                $data['DataID'] = \FritzBox\GUID::RefreshHostListRequest;
                $result = $this->SendDataToChildren(json_encode($data));
                $ret = in_array('OK', $result, true);
                if ($ret) {
                    $data['DataID'] = \FritzBox\GUID::NewHostListEvent;
                    $data['Function'] = \FritzBox\IOFunction::NewHostListEvent;
                    $this->SendDataToChildren(json_encode($data));
                }
                break;
            case \FritzBox\IOFunction::NewHostListEvent:
                $data['DataID'] = \FritzBox\GUID::NewHostListEvent;
                $this->SendDataToChildren(json_encode($data));
                $ret = true;
                break;
            case \FritzBox\IOFunction::LoadAndGetData:
                $ret = $this->LoadAndGetData($data['Uri']);
                break;
            case \FritzBox\IOFunction::LoadAndSaveFile:
                $ret = $this->LoadAndSaveFile($data['Uri'], $data['Filename']);
                break;
            case \FritzBox\IOFunction::LoadWebData:
                $ret = $this->LoadWebData($data['Uri']);
                break;
            case \FritzBox\IOFunction::GetFile:
                $ret = $this->GetFile($data['Filename']);
                break;
            case \FritzBox\IOFunction::GetAreaCodes:
                $ret = $this->ReadAttributeArray(\FritzBox\IO\Attribute::AreaCodes);
                break;
            case \FritzBox\IOFunction::SetPhonebooks:
                $this->WriteAttributeArray(\FritzBox\IO\Attribute::PhoneBooks, $data['Files']);
                $ret = true;
                break;
            case \FritzBox\IOFunction::GetPhonebooks:
                $ret = $this->ReadAttributeArray(\FritzBox\IO\Attribute::PhoneBooks);
                break;
            case \FritzBox\IOFunction::SetPhoneDevices:
                $this->WriteAttributeArray(\FritzBox\IO\Attribute::PhoneDevices, $data['Devices']);
                $ret = true;
                break;
            case \FritzBox\IOFunction::GetPhoneDevice:
                $Devices = $this->ReadAttributeArray(\FritzBox\IO\Attribute::PhoneDevices);
                if (array_key_exists($data['DeviceID'], $Devices)) {
                    $ret = $Devices[$data['DeviceID']];
                } else {
                    $ret = '';
                }
                break;
            case \FritzBox\IOFunction::GetPhoneDevices:
                $ret = $this->ReadAttributeArray(\FritzBox\IO\Attribute::PhoneDevices);
                break;
            default:
                $ret = $this->CallSoapAction($HttpCode, $data['ServiceTyp'], $data['ControlUrl'], $data['Function'], $data['Parameter']);
                break;
        }
        return \FritzBox\IOResult::Encode($ret);
    }

    public function ReceiveData(string $JSONString): string
    {
        $data = json_decode($JSONString);
        $data->DataID = \FritzBox\GUID::CallMonitorEvent;
        $this->SendDebug('Forward', json_encode($data), 0);
        $this->SendDataToChildren(json_encode($data));
        return '';
    }

    public function GetConfigurationForm(): string
    {
        $Form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        if ($this->GetStatus() == IS_CREATING) {
            return json_encode($Form);
        }
        if ($this->ReadPropertyString(\FritzBox\IO\Property::Username) == '') {
            $Form['elements'][2]['visible'] = true;
        }
        $this->SendDebug('FORM', json_encode($Form), 0);
        $this->SendDebug('FORM', json_last_error_msg(), 0);
        return json_encode($Form);
    }

    public function Reboot(): bool
    {
        $result = $this->CallSoapAction(
            $HttpCode,
            'urn:dslforum-org:service:DeviceConfig:1',
            '/upnp/control/deviceconfig',
            'Reboot'
        );
        if (is_a($result, 'SoapFault')) {
            return false;
        }
        return true;
    }

    protected function SetStatus(int $Status): bool
    {
        if ($this->GetStatus() != $Status) {
            return parent::SetStatus($Status);
        }
        return true;
    }

    protected function InitConnection()
    {
        $OldUrl = $this->Url;
        //$this->SetStatus(IS_INACTIVE);
        if ($this->CheckHost()) {
            $this->SetSummary($this->Url);
            if ($this->ReadPropertyString(\FritzBox\IO\Property::Password) == '') {
                $this->SetStatus(self::isPasswordMissing);
                return;
            }
            if (($this->Url != $OldUrl) || ($this->ForceLoadXML)) {
                if ($this->LoadXMLs()) {
                    $this->ForceLoadXML = false;
                } else {
                    $this->ShowLastError(self::$http_error[418][0]);
                    $this->SetStatus(self::isNotReachable);
                    return;
                }
            }
            if ($this->ReadPropertyString(\FritzBox\IO\Property::Username) == '') {
                $this->Username = $this->GetLastUser();
            } else {
                $this->Username = $this->ReadPropertyString(\FritzBox\IO\Property::Username);
            }
            if (!$this->getWANConnectionTyp($HttpCode)) {
                $this->SetStatus(self::$http_error[$HttpCode][1]);
                $this->ShowLastError(self::$http_error[$HttpCode][0]);
                return;
            }
            if ($this->ReadAttributeBoolean(\FritzBox\IO\Attribute::HasTel)) {
                $this->getAreaCodes();
                $this->checkCallMonitorPort();
            }
            $this->SetStatus(self::isConnected);
        } else {
            $this->Url = '';
            $this->SetSummary('');
        }
    }

    private function CreateTempDir()
    {
        if (!is_dir(IPS_GetKErnelDir() . 'FritzBoxTemp')) {
            @mkdir(IPS_GetKErnelDir() . 'FritzBoxTemp');
        }
        if (!is_dir(IPS_GetKErnelDir() . 'FritzBoxTemp/' . $this->InstanceID)) {
            @mkdir(IPS_GetKErnelDir() . 'FritzBoxTemp/' . $this->InstanceID);
        }
    }

    /**
     * Stellt den Client Socket (Port 1012) bereit, wenn ein Anrufmonitor an diese IO gehängt wird.
     *
     * Aufruf über FM_CHILDADDED. Die Nachricht ist nur registriert, solange kein geöffneter
     * Client Socket vorhanden ist (ApplyChanges/KernelReady), und wird hier wieder abgemeldet.
     *
     * Edge-Cases, die die Konsole nicht abdeckt:
     * - IO ohne Parent: Die IO wurde ohne Anrufmonitor oder bei nicht erreichbarem Port 1012
     *   angelegt; GetCompatibleParents() lieferte dann '{}', es gibt also keinen Socket.
     *   Wird danach ein Anrufmonitor angelegt oder umgehängt, fragt die Konsole nicht nach
     *   der übergeordneten Instanz der IO (erst beim nächsten Übernehmen der IO).
     *   Deshalb wird der Client Socket hier angelegt und verbunden (Ersatz für RequireParent,
     *   das es in IPSModuleStrict nicht gibt). Live geprüft 2026-11-27.
     * - IO mit geschlossenem Client Socket: Die Discovery legt den Socket geschlossen an
     *   (ohne Anrufmonitor wird Port 1012 nicht gebraucht). Er wird hier konfiguriert und geöffnet.
     *
     * Nichts zu tun: Port 1012 nicht erreichbar (Anrufmonitor in der FritzBox aus),
     * Socket bereits geöffnet oder ein fremdes Modul als Parent (siehe IsCallMonitorSocketOpen()).
     */
    private function CreateCallMonitorCS()
    {
        if (!$this->checkCallMonitorPort()) {
            return;
        }
        $this->UnregisterMessage($this->InstanceID, FM_CHILDADDED);
        $ParentId = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($ParentId == 0) {
            // Edge-Case IO ohne Parent (siehe oben): Client Socket anlegen und verbinden
            $ParentId = IPS_CreateInstance(\FritzBox\GUID::ClientSocket);
            IPS_ConnectInstance($this->InstanceID, $ParentId);
            $this->SendDebug('CallMonitor', 'Client Socket created: ' . $ParentId, 0);
        } elseif ($this->IsCallMonitorSocketOpen()) {
            return;
        }
        // Neu angelegten oder geschlossenen Client Socket (Edge-Case Discovery) für den Anrufmonitor konfigurieren und öffnen
        if (($ParentId > 1) && (IPS_GetInstance($ParentId)['ModuleInfo']['ModuleID'] == \FritzBox\GUID::ClientSocket)) {
            $Host = parse_url($this->ReadPropertyString(\FritzBox\IO\Property::Host), PHP_URL_HOST);
            IPS_SetProperty($ParentId, \FritzBox\ClientSocket\Property::Host, ($Host ? $Host : ''));
            IPS_SetProperty($ParentId, \FritzBox\ClientSocket\Property::Port, 1012);
            IPS_SetProperty($ParentId, \FritzBox\ClientSocket\Property::Open, ($Host ? true : false));
            @IPS_ApplyChanges($ParentId);
        }
    }

    private function LoadAndGetData(string $Uri)
    {
        $Url = parse_url($Uri);
        if (isset($Url['scheme'])) {
            $Url['query'] = isset($Url['query']) ? '?' . $Url['query'] : '';
            $Url = $this->Url . $Url['path'] . $Url['query'];
        } else {
            $Url = $this->Url . $Uri;
        }
        // Fehler (z.B. Timeout bei langsamer FritzBox) nicht als Warnung durchreichen, der Aufrufer wertet false aus
        $Data = @Sys_GetURLContentEx($Url, ['Timeout' => 15000, 'VerifyHost' => false, 'VerifyPeer' => false]);
        if ($Data === false) {
            $this->SendDebug('Error on load file', \FritzBox\DebugMask::Url($Url), 0);
            $Error = error_get_last();
            if ($Error !== null) {
                $this->SendDebug('Error on load file', \FritzBox\DebugMask::Url($Error['message']), 0);
            }
            return false;
        }
        $this->SendDebug('Load File: ' . \FritzBox\DebugMask::Url($Url), $Data, 0);
        return $Data;
    }

    /**
     * Lädt eine Datei vom Webserver der FritzBox: Schema und Host wie konfiguriert, aber Standardport (80/443),
     * denn der TR-064-Port (49000/49443) liefert z.B. die DVB-C Senderlisten nicht.
     *
     * @param string $Uri Pfad auf der FritzBox (beginnt mit /).
     *
     * @return string|false
     */
    private function LoadWebData(string $Uri): string|false
    {
        $Scheme = parse_url($this->Url, PHP_URL_SCHEME);
        $Host = parse_url($this->Url, PHP_URL_HOST);
        if (!is_string($Scheme) || !is_string($Host) || !str_starts_with($Uri, '/')) {
            return false;
        }
        $Url = $Scheme . '://' . $Host . $Uri;
        $Data = @Sys_GetURLContentEx($Url, ['Timeout' => 15000, 'VerifyHost' => false, 'VerifyPeer' => false]);
        if ($Data === false) {
            $this->SendDebug('Error on load web file', \FritzBox\DebugMask::Url($Url), 0);
            return false;
        }
        $this->SendDebug('Load web file: ' . \FritzBox\DebugMask::Url($Url), strlen($Data) . ' bytes', 0);
        return $Data;
    }

    private function LoadAndSaveFile(string $Uri, string $Filename)
    {
        $Data = $this->LoadAndGetData($Uri);
        if (!$Data) {
            return false;
        }
        if (strpos($Filename, 'Phonebook_') === 0) {
            try {
                $xml = new \simpleXMLElement(trim($Data));
            } catch (\Throwable $th) {
                $this->SendDebug('XML decode error', $Data, 0);
                $this->SendDebug('XML decode trace', $th->getTrace(), 0);
                $this->LogMessage($th->getMessage(), KL_ERROR);
                return false;
            }
            $Numbers = $xml->xpath('//number');
            foreach ($Numbers as &$Number) {
                $Number[0] = preg_replace('/[^0-9+*]+/i', '', (string) $Number[0]);
            }
            $Data = $xml->asXML();
        }
        $this->SetMediaObjectData($Filename, $Data);
        return true;
    }

    private function SetMediaObjectData(string $Ident, string $Data)
    {
        $Ident = preg_replace('/[^a-z0-9_]+/i', '_', $Ident);
        $this->SendDebug('Set MediaObject', $Ident, 0);
        $MediaID = @IPS_GetObjectIDByIdent($Ident, $this->InstanceID);
        if ($MediaID === false) {
            $MediaID = IPS_CreateMedia(MEDIATYPE_DOCUMENT);
            IPS_SetParent($MediaID, $this->InstanceID);
            IPS_SetIdent($MediaID, $Ident);
            IPS_SetName($MediaID, $Ident);
            IPS_SetMediaCached($MediaID, true);
            $filename = 'media' . DIRECTORY_SEPARATOR . 'FRITZBOX_' . $MediaID . '.xml';
            IPS_SetMediaFile($MediaID, $filename, false);
            $this->SendDebug('Create Media', $filename, 0);
        }
        IPS_SetMediaContent($MediaID, base64_encode($Data));
    }

    private function GetMediaObjectID(string $Ident): int
    {
        $Ident = preg_replace('/[^a-z0-9_]+/i', '_', $Ident);
        $MediaID = @IPS_GetObjectIDByIdent($Ident, $this->InstanceID);
        if ($MediaID === false) {
            $this->SendDebug('MediaObject not Found', $Ident, 0);
            return 0;
        }
        $this->SendDebug('Get MediaObject(' . $MediaID . ')', $Ident, 0);
        return $MediaID;
    }

    private function GetFile(string $Filename): int
    {
        $this->SendDebug('Get File: ', $Filename, 0);
        return $this->GetMediaObjectID($Filename);
    }

    private function LoadXmls()
    {
        $this->CreateTempDir();
        @array_map('unlink', glob(IPS_GetKErnelDir() . 'FritzBoxTemp/' . $this->InstanceID . '/*.xml'));
        $Url = $this->Url;
        $Xmls = ['tr64desc.xml', 'igd2desc.xml', 'igddesc.xml'];
        $Result = false;
        $this->WriteAttributeBoolean(\FritzBox\IO\Attribute::HasTel, false);
        $this->WriteAttributeBoolean(\FritzBox\IO\Attribute::HasIGD2, false);
        foreach ($Xmls as $Xml) {
            $XMLData = @Sys_GetURLContentEx($Url . '/' . $Xml, ['Timeout' => 3000, 'VerifyHost' => false, 'VerifyPeer' => false]);
            if ($XMLData === false) {
                $this->SendDebug('XML not found', $Xml, 0);
                continue;
            }

            $this->SendDebug('Load XML: ' . $Xml, $XMLData, 0);
            file_put_contents(IPS_GetKErnelDir() . 'FritzBoxTemp/' . $this->InstanceID . '/' . $Xml, $XMLData);
            if (stripos($XMLData, 'WLANConfiguration') > 0) {
                for ($i = 5; $i != 0; $i--) {
                    if (stripos($XMLData, 'WLANConfiguration:' . $i) > 0) {
                        break;
                    }
                }
                $this->SendDebug('No of WLANs', $i, 0);
                $this->WriteAttributeInteger(\FritzBox\IO\Attribute::NoOfWlan, $i);
            }
            //Nur bei Bedarf laden?
            try {
                $SCPD_Data = new \simpleXMLElement(trim($XMLData));
            } catch (\Throwable $th) {
                $this->SendDebug('XML decode error', $SCPD_Data, 0);
                $this->SendDebug('XML decode trace', $th->getTrace(), 0);
                $this->LogMessage($th->getMessage(), KL_ERROR);
                continue;
            }
            $Services = [];
            // service mit xpath suchen !
            $SCPD_Data->registerXPathNamespace('fritzbox', $SCPD_Data->getNameSpaces(false)['']);
            $SCPDURLs = $SCPD_Data->xpath('//fritzbox:SCPDURL');
            foreach ($SCPDURLs as $SCPDURL) {
                $XMLSCPDData = @Sys_GetURLContentEx($Url . (string) $SCPDURL, ['Timeout' => 3000, 'VerifyHost' => false, 'VerifyPeer' => false]);
                $SCPD = substr((string) $SCPDURL, 1);
                if ($XMLSCPDData === false) {
                    $this->SendDebug('SCPD not found', $SCPD, 0);
                    continue;
                }
                if ($SCPDURL == '/x_contactSCPD.xml') {
                    $this->WriteAttributeBoolean(\FritzBox\IO\Attribute::HasTel, true);
                }
                $this->SendDebug('Load SCPD: ' . $SCPD, $XMLSCPDData, 0);
                file_put_contents(IPS_GetKErnelDir() . 'FritzBoxTemp/' . $this->InstanceID . '/' . $SCPD, $XMLSCPDData);
            }
            if ($Xml == 'igd2desc.xml') {
                $this->SendDebug('Use IGD2', 'true', 0);
                $this->WriteAttributeBoolean(\FritzBox\IO\Attribute::HasIGD2, true);
                break;
            }
            $Result = true;
        }
        return $Result;
    }

    /**
     * Eigene Adresse, unter der die FritzBox Symcon erreicht (lokale Adresse der Verbindung zur FritzBox, IPv6 bevorzugt).
     *
     * @return string|false IP (IPv6 in eckigen Klammern) oder false, wenn sie nicht ermittelt werden kann.
     */
    private function GetLocalAddress(): string|false
    {
        $Host = parse_url($this->Url);
        if (!isset($Host['host'], $Host['port'])) {
            return false;
        }
        foreach ([AF_INET6, AF_INET] as $Family) {
            $sock = @socket_create($Family, SOCK_STREAM, SOL_TCP);
            if ($sock === false) {
                continue;
            }
            @socket_connect($sock, $Host['host'], $Host['port']);
            $ip = '';
            $result = @socket_getsockname($sock, $ip);
            @socket_close($sock);
            if (($result == false) || ($ip == '') || ($ip == '0.0.0.0') || (strpos($ip, '::') === 0)) {
                continue;
            }
            return ($Family == AF_INET6) ? '[' . $ip . ']' : $ip;
        }
        return false;
    }
    private function KernelReady(): void
    {
        $this->UnregisterMessage(0, IPS_KERNELMESSAGE);
        if (!$this->IsCallMonitorSocketOpen()) {
            $this->RegisterMessage($this->InstanceID, FM_CHILDADDED);
        }
        $this->ForceLoadXML = true;
        $this->InitConnection();
    }

    private function ShowLastError(string $ErrorMessage, string $ErrorTitle = 'Error')
    {
        usleep((500) * 1000);
        $this->UpdateFormField('ErrorTitle', 'caption', $this->Translate($ErrorTitle));
        $this->UpdateFormField('ErrorText', 'caption', $this->Translate($ErrorMessage));
        $this->UpdateFormField('ErrorPopup', 'visible', true);
    }

    private function CheckHost(): bool
    {
        if (!$this->ReadPropertyBoolean(\FritzBox\IO\Property::Open)) {
            $this->SetStatus(self::isInActive);
            return false;
        }
        $URL = $this->ReadPropertyString(\FritzBox\IO\Property::Host);
        if ($URL == 'http://') {
            $this->SetStatus(self::isURLnotValid);
            return false;
        }
        $Scheme = parse_url($URL, PHP_URL_SCHEME);
        if ($Scheme == null) {
            $Scheme = 'http';
        }
        $Host = parse_url($URL, PHP_URL_HOST);
        if ($Host == null) {
            $this->SetStatus(self::isURLnotValid);
            return false;
        }
        $Port = parse_url($URL, PHP_URL_PORT);
        if ($Port == null) {
            $Port = ($Scheme == 'https') ? 49443 : 49000;
        }
        $this->Url = $Scheme . '://' . $Host . ':' . $Port;
        return true;
    }

    private function GetLastUser()
    {
        $result = $this->CallSoapAction(
            $HttpCode,
            'urn:dslforum-org:service:LANConfigSecurity:1',
            '/upnp/control/lanconfigsecurity',
            'X_AVM-DE_GetUserList'
        );
        if (is_a($result, 'SoapFault')) {
            return '';
        }
        try {
            $xml = new \simpleXMLElement(trim($result));
        } catch (\Throwable $th) {
            $this->SendDebug('XML decode error', $result, 0);
            $this->SendDebug('XML decode trace', $th->getTrace(), 0);
            $this->LogMessage($th->getMessage(), KL_ERROR);
            return '';
        }
        $Xpath = $xml->xpath('/List/Username[@last_user="1"]');
        if (count($Xpath) > 0) {
            return (string) $Xpath[0];
        }
        return '';
    }

    /**
     * Ermittelt die Art der WAN-Verbindung (PPP oder IP).
     * Geräte ohne den Dienst Layer3Forwarding (z.B. manche Repeater) werden nicht abgefragt.
     *
     * @param mixed $HttpCode HTTP-Code der Abfrage
     *
     * @return bool false, wenn die Abfrage fehlgeschlagen ist.
     */
    private function getWANConnectionTyp(&$HttpCode): bool
    {
        $ServiceType = 'urn:dslforum-org:service:Layer3Forwarding:1';
        $Description = @file_get_contents(IPS_GetKernelDir() . 'FritzBoxTemp/' . $this->InstanceID . '/tr64desc.xml');
        // Ohne lesbare Beschreibung wird wie bisher abgefragt.
        if (($Description !== false) && !\FritzBox\DeviceDescription::HasService($Description, $ServiceType)) {
            $this->SendDebug('Service not available', $ServiceType, 0);
            $this->WriteAttributeBoolean(\FritzBox\IO\Attribute::UsePPP, false);
            return true;
        }
        $result = $this->CallSoapAction(
            $HttpCode,
            'urn:dslforum-org:service:Layer3Forwarding:1',
            '/upnp/control/layer3forwarding',
            'GetDefaultConnectionService'
        );
        if (is_a($result, 'SoapFault')) {
            return false;
        }
        $this->WriteAttributeBoolean(\FritzBox\IO\Attribute::UsePPP, strpos($result, 'WANIPConnection') === false);
        $this->setIPSVariable(\FritzBox\IO\Variables::ConnectionType, 'Connection Type', (string) $result, VARIABLETYPE_STRING);
        return true;
    }

    private function getAreaCodes()
    {
        $Area = $this->CallSoapAction(
            $HttpCode,
            'urn:dslforum-org:service:X_VoIP:1',
            '/upnp/control/x_voip',
            'X_AVM-DE_GetVoIPCommonAreaCode'
        );
        if (is_a($Area, 'SoapFault')) {
            return false;
        }
        $Country = $this->CallSoapAction(
            $HttpCode,
            'urn:dslforum-org:service:X_VoIP:1',
            '/upnp/control/x_voip',
            'X_AVM-DE_GetVoIPCommonCountryCode'
        );
        if (is_a($Country, 'SoapFault')) {
            return false;
        }
        $Areas = [
            'OKZ'       => $Area['NewX_AVM-DE_OKZ'],
            'OKZPrefix' => $Area['NewX_AVM-DE_OKZPrefix'],
            'LKZ'       => $Country['NewX_AVM-DE_LKZ'],
            'LKZPrefix' => $Country['NewX_AVM-DE_LKZPrefix']
        ];
        $this->WriteAttributeArray(\FritzBox\IO\Attribute::AreaCodes, $Areas);
        return true;
    }

    /**
     * Prüft, ob ein geöffneter Client Socket für den Anrufmonitor als Parent vorhanden ist.
     *
     * @return bool
     */
    private function IsCallMonitorSocketOpen(): bool
    {
        $ParentId = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($ParentId < 10000) {
            return false;
        }
        if (IPS_GetInstance($ParentId)['ModuleInfo']['ModuleID'] != \FritzBox\GUID::ClientSocket) {
            return true; // fremder Parent, nicht anfassen
        }
        return (bool) IPS_GetProperty($ParentId, \FritzBox\ClientSocket\Property::Open);
    }

    /**
     * Prüft, ob an dieser IO eine Anrufmonitor-Instanz hängt (nur sie benötigt den Client Socket).
     *
     * @return bool
     */
    private function HasCallMonitorChild(): bool
    {
        foreach (IPS_GetInstanceListByModuleID(key(\FritzBox\Services::$Data['callmonitor'])) as $InstanceID) {
            if (IPS_GetInstance($InstanceID)['ConnectionID'] == $this->InstanceID) {
                return true;
            }
        }
        return false;
    }

    private function checkCallMonitorPort()
    {
        $Host = parse_url($this->Url, PHP_URL_HOST);
        if (!$Host) {
            return false;
        }
        $CallMon = @fsockopen($Host, 1012, $errno, $errstr, 0.5);

        if (is_resource($CallMon)) {
            fclose($CallMon);
            return true;
        }
        return false;
    }

    private function setIPSVariable(string $ident, string $name, $value, $type)
    {
        $this->MaintainVariable($ident, $this->Translate($name), $type, '', 0, true);
        $this->SetValue($ident, $value);
    }

    # Parameter und Result  eines Dienste aus der FritzBox lesen
    /*
           private function getFunctionVars($SCPDURL)
            {
                $xmlDesc = @simplexml_load_file($this->Url . '/' . $SCPDURL);
                if ($xmlDesc === false) {
                    $this->SendDebug('Error load SCPD', $this->Url . '/' . $SCPDURL, 0);
                    return false;
                }
                $xmlDesc->registerXPathNamespace('fritzbox', $xmlDesc->getNameSpaces(false)['']);
                $xmlFunctionList = $xmlDesc->xpath('//fritzbox:actionList/fritzbox:action');
                $FunctionList = [];
                foreach ($xmlFunctionList as $xmlFunction) {
                    $FunctionList[(string) $xmlFunction->name]['Parameter'] = [];
                    $FunctionList[(string) $xmlFunction->name]['Result'] = [];
                    $xmlParameterList = $xmlDesc->xpath("//fritzbox:actionList/fritzbox:action[fritzbox:name='" . (string) $xmlFunction->name . "']/fritzbox:argumentList/fritzbox:argument[fritzbox:direction='in']");
                    foreach ($xmlParameterList as $xmlParameter) {
                        $xmlStateVariable = $xmlDesc->xpath("//fritzbox:stateVariable[fritzbox:name='" . (string) $xmlParameter->relatedStateVariable . "']");
                        $FunctionList[(string) $xmlFunction->name]['Parameter'][(string) $xmlParameter->name] = (string) $xmlStateVariable[0]->dataType;
                    }
                    $xmlResultList = $xmlDesc->xpath("//fritzbox:actionList/fritzbox:action[fritzbox:name='" . (string) $xmlFunction->name . "']/fritzbox:argumentList/fritzbox:argument[fritzbox:direction='out']");
                    foreach ($xmlResultList as $xmlResult) {
                        $xmlStateVariable = $xmlDesc->xpath("//fritzbox:stateVariable[fritzbox:name='" . (string) $xmlResult->relatedStateVariable . "']");
                        $FunctionList[(string) $xmlFunction->name]['Result'][(string) $xmlResult->name] = (string) $xmlStateVariable[0]->dataType;
                    }
                }
                $this->SendDebug('FunctionList', $FunctionList, 0);

                return $FunctionList;
            }
     */
    private function CallSoapAction(&$HttpCode, $serviceTyp, $controlURL, $function, $params = [], $retry = true)
    {
        $this->SendDebug('URL', $this->Url . $controlURL, 0);
        $this->SendDebug('Service', $serviceTyp, 0);
        $this->SendDebug('Action', $function, 0);
        $Options = [
            'uri'                    => $serviceTyp,
            'location'               => $this->Url . $controlURL,
            'noroot'                 => true,
            'trace'                  => true,
            'exceptions'             => true,
            'soap_version'           => SOAP_1_1,
            'connection_timeout'     => 10,
            'default_socket_timeout' => 10,
            'keep_alive'             => true,
            'login'                  => $this->Username,
            'password'               => $this->ReadPropertyString(\FritzBox\IO\Property::Password),
            'authentication'         => SOAP_AUTHENTICATION_DIGEST,
            'compression'            => SOAP_COMPRESSION_ACCEPT | SOAP_COMPRESSION_GZIP,
            'stream_context'         => stream_context_create(
                [
                    'ssl'  => [
                        'verify_peer'       => false,
                        'verify_peer_name'  => false,
                        'allow_self_signed' => true
                    ],
                    'http' => [
                        'protocol_version' => 1.1,
                        'timeout'          => 10
                    ]
                ]
            )
        ];
        $client = new SoapClient(null, $Options);
        try {
            if (count($params) == 0) {
                $Result = $client->{$function}();
            } else {
                $SoapParams = [];
                foreach ($params as $Name => $Value) {
                    $SoapParams[] = new SoapParam($Value, $Name);
                }
                $Result = $client->__soapCall($function, $SoapParams);
            }
            $Response = $client->__getLastResponse();
            $this->SendDebug('Soap Request Header', \FritzBox\DebugMask::Headers($client->__getLastRequestHeaders()), 0);
            $this->SendDebug('Soap Request', \FritzBox\DebugMask::Xml($client->__getLastRequest()), 0);
            $ResponseHeaders = $client->__getLastResponseHeaders();
            $this->SendDebug('Soap Response Headers', $ResponseHeaders, 0);
            $this->SendDebug('Soap Response', \FritzBox\DebugMask::Xml($Response), 0);
            if ($ResponseHeaders == null) {
                $HttpCode = 418;
            } else {
                $HttpCode = (int) explode(' ', explode("\r\n", $ResponseHeaders)[0])[1];
            }
            $this->SendDebug('Soap Response Code', $HttpCode, 0);
        } catch (\SoapFault $e) {
            $Response = $client->__getLastResponse();
            $this->SendDebug('Soap Request Headers', \FritzBox\DebugMask::Headers($client->__getLastRequestHeaders()), 0);
            $this->SendDebug('Soap Request', \FritzBox\DebugMask::Xml($client->__getLastRequest()), 0);
            $ResponseHeaders = $client->__getLastResponseHeaders();
            $this->SendDebug('Soap Response Error Header', $ResponseHeaders, 0);
            $this->SendDebug('Soap Response Error', \FritzBox\DebugMask::Xml($Response), 0);
            if (property_exists($e, 'detail')) {
                $Details = $e->detail;
                $Detail = $e->faultstring . '(' . $e->faultcode . ')';
                $this->SendDebug($Detail, $Details, 0);
            } else {
                $this->SendDebug('Error', $e, 0);
            }
            if ($ResponseHeaders == null) {
                $HttpCode = 418;
            } else {
                $HttpCode = (int) explode(' ', explode("\r\n", $ResponseHeaders)[0])[1];
            }
            $this->SendDebug('Soap Response Code (' . $HttpCode . ')', $e->faultstring, 0);
            if ($retry) {
                usleep(100000);
                $this->SendDebug('RETRY', '', 0);
                return $this->CallSoapAction($HttpCode, $serviceTyp, $controlURL, $function, $params, false);
            }
            if ($HttpCode == 418) {
                $this->SetStatus(self::$http_error[418][1]);
            }
            return $e;
        }
        $this->SendDebug('Result', \FritzBox\DebugMask::Result((string) $function, $Result), 0);
        return $Result;
    }

    /**
     * Sendet ein SUBSCRIBE (neu mit CALLBACK oder Verlängerung mit SID) an die FritzBox.
     * Fehler nur per SendDebug, ob Echtzeitereignisse fehlen, meldet der Abonnent.
     *
     * @param string $Uri Event-URL des Dienstes.
     * @param string $SID SID zum Verlängern, leer für ein neues Abo.
     * @param string $Callback Pfad des WebHooks des Abonnenten (z.B. /hook/FritzBoxWANIP12345).
     *
     * @return array|false ['SID' => string, 'TIMEOUT' => int] oder false.
     */
    private function Subscribe(string $Uri, string $SID, string $Callback): array|false
    {
        if ($SID == '') {
            $ip = $this->GetLocalAddress();
            if (($ip === false) || ($Callback == '')) {
                $this->SendDebug('Subscribe', 'Local address unknown', 0);
                return false;
            }
            $Header = 'CALLBACK: <http://' . $ip . ':' . \FritzBox\IO\Hook::Port . $Callback . ">\r\n" .
                        "NT: upnp:event\r\n";
        } else {
            $Header = 'SID: ' . $SID . "\r\n";
        }
        $content = 'SUBSCRIBE ' . $Uri . " HTTP/1.1\r\n" .
                      'HOST: ' . parse_url($this->Url, PHP_URL_HOST) . ':' . parse_url($this->Url, PHP_URL_PORT) . "\r\n" .
                      $Header .
                      'USER-AGENT: PHP/' . PHP_VERSION . ' UPnP/2.0 Symcon/' . IPS_GetKernelVersion() . "\r\n" .
                      "TIMEOUT: Second-3600\r\n" .
                      "Connection: Close\r\n" .
                      "Content-Length: 0\r\n\r\n";
        $headers = $this->SendEventRequest('SUBSCRIBE', $Uri, $content);
        if ($headers === false) {
            return false;
        }
        if (!array_key_exists('SID', $headers)) {
            $this->SendDebug('Error on subscribe (no SID)', $headers[0], 0);
            return false;
        }
        $Timeout = isset($headers['TIMEOUT']) ? (int) substr($headers['TIMEOUT'], strpos($headers['TIMEOUT'], '-') + 1) : 1800;
        return ['SID' => $headers['SID'], 'TIMEOUT' => $Timeout];
    }

    private function Unsubscribe(string $Uri, string $SID): bool
    {
        $content = 'UNSUBSCRIBE ' . $Uri . " HTTP/1.1\r\n" .
                      'HOST: ' . parse_url($this->Url, PHP_URL_HOST) . ':' . parse_url($this->Url, PHP_URL_PORT) . "\r\n" .
                      'SID: ' . $SID . "\r\n" .
                      'USER-AGENT: PHP/' . PHP_VERSION . ' UPnP/2.0 Symcon/' . IPS_GetKernelVersion() . "\r\n" .
                      "Connection: Close\r\n" .
                      "Content-Length: 0\r\n\r\n";
        return $this->SendEventRequest('UNSUBSCRIBE', $Uri, $content) !== false;
    }

    /**
     * Sendet eine GENA-Anfrage (SUBSCRIBE/UNSUBSCRIBE) und liefert die Header der Antwort bei „200 OK“.
     *
     * @return array|false Header (Schlüssel in Großbuchstaben, [0] = Statuszeile) oder false.
     */
    private function SendEventRequest(string $Method, string $Uri, string $Content): array|false
    {
        $this->SendDebug('Send ' . $Method, $Content, 0);
        if ($this->Url == '') {
            return false;
        }
        $stream = stream_context_create(
            [
                'ssl'  => [
                    'verify_peer'       => false,
                    'verify_peer_name'  => false,
                    'allow_self_signed' => true
                ]
            ]
        );
        $Prefix = (parse_url($this->Url, PHP_URL_SCHEME) == 'https') ? 'ssl://' : 'tcp://';
        $fp = @stream_socket_client($Prefix . parse_url($this->Url, PHP_URL_HOST) . ':' . parse_url($this->Url, PHP_URL_PORT), $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $stream);
        if (!$fp) {
            $this->SendDebug('Could not connect to eventSubURL', $Uri, 0);
            return false;
        }
        for ($fwrite = 0, $written = 0, $max = strlen($Content); $written < $max; $written += $fwrite) {
            $fwrite = @fwrite($fp, substr($Content, $written));
            if ($fwrite === false) {
                $this->SendDebug('Error on write to eventSubURL', $Uri, 0);
                @fclose($fp);
                return false;
            }
        }
        $ret = stream_get_contents($fp);
        fclose($fp);
        $headers = $this->http_parse_headers((string) $ret);
        if (!isset($headers[0]) || ($headers[0] != 'HTTP/1.1 200 OK')) {
            $this->SendDebug('Error on ' . $Method, $headers[0] ?? $ret, 0);
            return false;
        }
        $this->SendDebug($Method . ' successfully', $Uri, 0);
        return $headers;
    }
    private function http_parse_headers($raw_headers)
    {
        $headers = [];
        $key = '';

        foreach (explode("\n", $raw_headers) as $i => $h) {
            $h = explode(':', $h, 2);

            if (isset($h[1])) {
                if (!isset($headers[$h[0]])) {
                    $headers[$h[0]] = trim($h[1]);
                } elseif (is_array($headers[$h[0]])) {
                    $headers[$h[0]] = array_merge($headers[$h[0]], [trim($h[1])]);
                } else {
                    $headers[$h[0]] = array_merge([$headers[$h[0]]], [trim($h[1])]);
                }

                $key = $h[0];
            } else {
                if (substr($h[0], 0, 1) == "\t") {
                    $headers[$key] .= "\r\n\t" . trim($h[0]);
                } elseif (!$key) {
                    $headers[0] = trim($h[0]);
                }
            }
        }
        $headers = array_change_key_case($headers, CASE_UPPER);
        return $headers;
    }
}

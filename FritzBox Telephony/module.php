<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/FritzBoxBase.php';
require_once __DIR__ . '/../libs/FritzBoxTelHelper.php';
require_once __DIR__ . '/../libs/FritzBoxTable.php';
require_once __DIR__ . '/../libs/FritzBoxTile.php';

/**
 * Telefonie: Telefonbücher, Anrufliste, Rufumleitungen, Rufsperren und Wählhilfe.
 * Die Instanz-Kachel (HTML-SDK) zeigt die Anrufliste (unabhängig von der HTML-Box), Rückruf über die Wählhilfe
 * sowie die Schalter der Rufumleitungen und Rufsperren, sofern als Variable angelegt.
 *
 * @property array $TileCalls Anrufliste für die Kachel (letzter Abruf)
 * @property int $DialStarted Zeitpunkt des letzten Wählvorgangs der Wählhilfe (0 = keiner aktiv)
 */
class FritzBoxTelephony extends FritzBoxModulBase
{
    use \FritzBoxModul\HTMLTable;
    use \FritzBoxModul\TelHelper;
    use \FritzBoxModul\Tile;

    public const Call_Incoming = 1;
    public const Call_Missed = 2;
    public const Call_Outgoing = 3;
    //const Call_Tam_New=4;
    //const Call_Tam_Old = 5;
    //const Call_Tam_Deleted = 6;
    public const Call_Fax = 7;
    public const Call_Active_Incoming = 9;
    public const Call_Rejected_Incoming = 10;
    public const Call_Active_Outgoing = 11;
    public const FoundMarker = 20;
    /** Index von X_VoIP in $ServiceTypeArray */
    private const VoIPIndex = 1;
    /** Sekunden, die „Wählvorgang abbrechen“ nach dem Wählen bedienbar bleibt (Annahme: Klingeldauer der FritzBox). */
    private const DialTimeoutSeconds = 60;
    /** Höchstzahl der Anrufe in der Kachel. */
    private const TileMaxCalls = 100;

    protected static $ControlUrlArray = [
        '/upnp/control/x_contact',
        '/upnp/control/x_voip'
    ];
    protected static $ServiceTypeArray = [
        'urn:dslforum-org:service:X_AVM-DE_OnTel:1',
        'urn:dslforum-org:service:X_VoIP:1'
    ];

    protected static $SecondEventGUID = \FritzBox\GUID::CallMonitorEvent;
    protected static $DefaultIndex = 0;

    public function Create(): void
    {
        //Never delete this line!
        parent::Create();
        $this->TileCalls = [];
        $this->DialStarted = 0;

        $this->RegisterPropertyInteger(\FritzBox\Telephony\Property::RefreshIntervalPhonebook, 60);
        $this->RegisterPropertyInteger(\FritzBox\Telephony\Property::RefreshIntervalDeflectionList, 60);
        $this->RegisterPropertyInteger(\FritzBox\Telephony\Property::RefreshIntervalCallLog, 10);
        $this->RegisterPropertyBoolean(\FritzBox\Telephony\Property::CallLogAsVariable, true);
        $this->RegisterPropertyBoolean(\FritzBox\Telephony\Property::DeflectionAsVariable, false);
        $this->RegisterPropertyBoolean(\FritzBox\Telephony\Property::CallBarringAsVariable, false);
        $this->RegisterPropertyBoolean(\FritzBox\Telephony\Property::TileDialHelp, true);
        $this->RegisterTimer(\FritzBox\Telephony\Timer::RefreshPhonebook, 0, 'IPS_RequestAction(' . $this->InstanceID . ',"' . \FritzBox\Telephony\Action::RefreshPhonebook . '",true);');
        $this->RegisterTimer(\FritzBox\Telephony\Timer::RefreshCallLog, 0, 'IPS_RequestAction(' . $this->InstanceID . ',"' . \FritzBox\Telephony\Action::RefreshCallLog . '",true);');
        $this->RegisterTimer(\FritzBox\Telephony\Timer::DialTimeout, 0, 'IPS_RequestAction(' . $this->InstanceID . ',"' . \FritzBox\Telephony\Action::DialTimeout . '",true);');
        $this->RegisterTimer(\FritzBox\Telephony\Timer::RefreshDeflectionList, 0, 'IPS_RequestAction(' . $this->InstanceID . ',"' . \FritzBox\Telephony\Action::RefreshDeflectionList . '",true);');
        $Style = $this->GenerateHTMLStyleProperty();
        $this->RegisterPropertyBoolean(\FritzBox\Telephony\Property::UseRelativDate, true);
        $this->RegisterPropertyString(\FritzBox\Table\Property::Table, json_encode($Style['Table']));
        $this->RegisterPropertyString(\FritzBox\Table\Property::Columns, json_encode($Style['Columns']));
        $this->RegisterPropertyString(\FritzBox\Table\Property::Rows, json_encode($Style['Rows']));
        $this->RegisterPropertyString(\FritzBox\Telephony\Property::Icons, json_encode($Style['Icons']));

        $this->RegisterPropertyInteger(\FritzBox\TelHelper\Property::ReverseSearchInstanceID, 1);
        $this->RegisterPropertyInteger(\FritzBox\TelHelper\Property::CustomSearchScriptID, 1);

        $this->RegisterPropertyInteger(\FritzBox\Telephony\Property::LoadListType, 2);
        $this->RegisterPropertyInteger(\FritzBox\Telephony\Property::LastEntries, 20);

        $this->RegisterPropertyInteger(\FritzBox\TelHelper\Property::MaxNameSize, 30);
        $this->RegisterPropertyString(\FritzBox\Telephony\Property::SearchMarker, '{ICON}');
        $this->RegisterPropertyString(\FritzBox\TelHelper\Property::UnknownNumberName, $this->Translate('(unknown)'));
        $this->RegisterPropertyBoolean(\FritzBox\Telephony\Property::NotShowWarning, false);
        //todo
        // NR Filter (Liste?, add über auswahl der Nr + Name?)
        // Nr für Fax (kann das abgefragt werden?)
        // AB  / TAM?!?! über Auswahl TAM Instanz -> SelectInstance
        // Filter / Gesprächstypen (Liste)
    }

    public function Destroy(): void
    {
        //Never delete this line!
        parent::Destroy();
    }

    public function ApplyChanges(): void
    {
        $this->TileCalls = [];
        $this->DialStarted = 0;
        //Never delete this line!
        parent::ApplyChanges();
        $this->SetTimerInterval(\FritzBox\Telephony\Timer::DialTimeout, 0);
        $this->RegisterTile();
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        $this->RefreshPhonebook();
        $this->SetTimerInterval(\FritzBox\Telephony\Timer::RefreshPhonebook, $this->ReadPropertyInteger(\FritzBox\Telephony\Property::RefreshIntervalPhonebook) * 60000);

        if ($this->ReadPropertyBoolean(\FritzBox\Telephony\Property::CallLogAsVariable)) {
            $this->RegisterVariableString(\FritzBox\Telephony\Variables::CallLog, $this->Translate('Call log'), $this->GetPresentation(\FritzBox\Presentation::HTMLBox, VARIABLETYPE_STRING), -1);
        } else {
            $this->UnregisterVariable(\FritzBox\Telephony\Variables::CallLog);
        }
        // Die Anrufliste wird auch ohne HTML-Box geladen, die Kachel zeigt sie (Laden abschaltbar über LoadListType)
        if ($this->ReadPropertyInteger(\FritzBox\Telephony\Property::LoadListType) != -1) {
            $this->RefreshCallLog();
            $this->SetNewCallLogRefreshTimer();
        } else {
            $this->SetTimerInterval(\FritzBox\Telephony\Timer::RefreshCallLog, 0);
        }

        $this->RefreshDeflectionList();
        if ($this->ReadPropertyBoolean(\FritzBox\Telephony\Property::DeflectionAsVariable) || $this->ReadPropertyBoolean(\FritzBox\Telephony\Property::CallBarringAsVariable)) {
            $this->SetTimerInterval(\FritzBox\Telephony\Timer::RefreshDeflectionList, $this->ReadPropertyInteger(\FritzBox\Telephony\Property::RefreshIntervalDeflectionList) * 60000);
        } else {
            $this->SetTimerInterval(\FritzBox\Telephony\Timer::RefreshDeflectionList, 0);
        }

        //todo
        /*$this->GetDECTHandsetList();
        $this->GetDECTHandsetInfo(1);
        $this->GetDECTHandsetInfo(2);*/
        //$this->GetNumberOfDeflections();
        // GetDeflection
        //$this->GetDeflections();
        // SetDeflectionEnable
        //$this->RegisterHook('/hook/FritzBoxCallLog' . $this->InstanceID);
    }

    public function GetConfigurationForm(): string
    {
        $Form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        if ($this->GetStatus() == IS_CREATING) {
            return json_encode($Form);
        }
        if (!$this->isCIRSModuleInstalled()) {
            if (!$this->ReadPropertyBoolean(\FritzBox\Telephony\Property::NotShowWarning)) {
                $Form['elements'][4]['visible'] = true;
                if ($this->StoreAvailable()) {
                    $Form['elements'][4]['popup']['items'][2]['visible'] = false;
                } else {
                    $Form['elements'][4]['popup']['buttons'] = [
                        [
                            'caption'=> 'Module-Store not available',
                            'enabled'=> false
                        ]
                    ];
                }
            }
        }
        if (!$this->ReadPropertyBoolean(\FritzBox\Telephony\Property::CallLogAsVariable)) {
            $Form['elements'][3]['items'][0]['items'][0]['enabled'] = false;
            $Form['elements'][3]['items'][0]['items'][1]['enabled'] = false;
            $Form['elements'][3]['items'][1]['items'][0]['enabled'] = false;
            $Form['elements'][3]['items'][1]['items'][1]['enabled'] = false;
            $Form['elements'][3]['items'][2]['enabled'] = false;
            $Form['elements'][3]['items'][3]['enabled'] = false;
        }
        // Die Anrufliste lädt auch ohne HTML-Box (Kachel), Intervall und Laden bleiben daher immer einstellbar
        if ($this->ParentID && $this->IsCallMonitorActive()) {
            $Form['elements'][0]['items'][0]['items'][2]['enabled'] = false;
            $Form['elements'][0]['items'][0]['items'][3] = [
                'type'   => 'Label',
                'width'  => '300px',
                'caption'=> 'Call log is automatically reloaded'
            ];
        }
        if (IPS_ScriptExists($this->ReadPropertyInteger(\FritzBox\TelHelper\Property::CustomSearchScriptID))) {
            $Form['elements'][0]['items'][1]['expanded'] = false;
            $Form['elements'][0]['items'][1]['items'][0]['items'][0]['enabled'] = false;
            $Form['elements'][0]['items'][1]['items'][0]['items'][1]['enabled'] = false;
            $Form['elements'][0]['items'][1]['items'][1]['items'][0]['enabled'] = false;
            $Form['elements'][0]['items'][1]['items'][1]['items'][1]['enabled'] = false;
        }
        if (IPS_InstanceExists($this->ReadPropertyInteger(\FritzBox\TelHelper\Property::ReverseSearchInstanceID))) {
            $Form['elements'][1]['items'][1]['enabled'] = false;
        }
        // Anzahl Tage/Einträge nur bei „letzte Tage“ bzw. „Anzahl Einträge“, Beschriftung passend zur Auswahl
        $this->SetFormElement($Form['elements'], \FritzBox\Telephony\Property::LastEntries, $this->LastEntriesField($this->ReadPropertyInteger(\FritzBox\Telephony\Property::LoadListType)));
        $this->SendDebug('FORM', json_encode($Form), 0);
        $this->SendDebug('FORM', json_last_error_msg(), 0);
        return json_encode($Form);
    }

    public function GetCallLog(): mixed
    {
        $result = $this->Send('GetCallList');
        if ($result === false) {
            return false;
        }
        return $result;
    }

    public function GetPhonebookList(): mixed
    {
        $result = $this->Send(__FUNCTION__);
        if ($result === false) {
            return false;
        }
        return $result;
    }

    public function GetPhonebook(int $PhonebookID): mixed
    {
        $result = $this->Send(
            __FUNCTION__,
            [
                'NewPhonebookID'=> $PhonebookID
            ]
        );
        if ($result === false) {
            return false;
        }
        return $result;
    }

    public function GetPhonebookEntry(int $PhonebookID, int $PhonebookEntryID): mixed
    {
        $result = $this->Send(
            __FUNCTION__,
            [
                'NewPhonebookID'     => $PhonebookID,
                'NewPhonebookEntryID'=> $PhonebookEntryID
            ]
        );
        if ($result === false) {
            return false;
        }
        return $result;
    }

    public function GetPhonebookEntryUID(int $PhonebookID, int $PhonebookEntryUniqueID): mixed
    {
        $result = $this->Send(
            __FUNCTION__,
            [
                'NewPhonebookID'           => $PhonebookID,
                'NewPhonebookEntryUniqueID'=> $PhonebookEntryUniqueID
            ]
        );
        if ($result === false) {
            return false;
        }
        return $result;
    }

    public function GetPhonebooks(): mixed
    {
        $Files = $this->GetPhoneBookFiles();
        $Result = [];
        foreach ($Files as $File) {
            $XMLData = $this->GetFile($File);
            try {
                $Result[substr($File, 10)] = new \simpleXMLElement(trim($XMLData));
            } catch (\Throwable $th) {
                $this->SendDebug('XML decode error', $XMLData, 0);
                $this->SendDebug('XML decode trace', $th->getTrace(), 0);
                $this->LogMessage($th->getMessage(), KL_ERROR);
            }
        }
        return $Result;
    }

    public function GetPhonebookEntrysByNumber(string $Number): mixed
    {
        $Files = $this->GetPhoneBookFiles();
        foreach ($Files as $File) {
            $XMLData = $this->GetFile($File);
            if ($XMLData === false) {
                $this->SendDebug('XML not found', $File, 0);
                continue;
            }
            try {
                $XMLPhoneBook = new \simpleXMLElement(trim($XMLData));
            } catch (\Throwable $th) {
                $this->SendDebug('XML decode error', $XMLData, 0);
                $this->SendDebug('XML decode trace', $th->getTrace(), 0);
                $this->LogMessage($th->getMessage(), KL_ERROR);
                continue;
            }
            $Contacts = $XMLPhoneBook->xpath("//contact[telephony/number ='" . $Number . "']");
            if (count($Contacts) > 0) {
                $Results = [];
                foreach ($Contacts as $Contact) {
                    $Results[] = $this->xmlToArray($Contact);
                }
                return $Results;
            }
        }
        return false;
    }

    public function SearchNameByNumber(string $Number, string $AreaCode): mixed
    {
        $Name = $this->GetNameByNumber($Number, $AreaCode);
        if ($Name === false) {
            $UnknownName = '(' . $Number . ')';
            $Name = $this->DoReverseSearch($Number, '', $UnknownName, 256);
        }
        return $Name;
    }

    public function GetDECTHandsetList(): mixed
    {
        $result = $this->Send(__FUNCTION__);
        if ($result === false) {
            return false;
        }
        return $result;
    }

    public function GetDECTHandsetInfo(int $DectID): mixed
    {
        $result = $this->Send(
            __FUNCTION__,
            [
                'NewDectID'=> $DectID
            ]
        );
        if ($result === false) {
            return false;
        }
        return $result;
    }

    public function GetNumberOfDeflections(): int|false
    {
        $result = $this->Send(__FUNCTION__);
        if ($result === false) {
            return false;
        }
        return (int) $result;
    }

    public function GetDeflections(): mixed
    {
        $result = $this->Send(__FUNCTION__);
        if ($result === false) {
            return false;
        }
        return $result;
    }

    public function GetDeflection(int $DeflectionId): mixed
    {
        $result = $this->Send(
            __FUNCTION__,
            [
                'NewDeflectionId'=> $DeflectionId
            ]
        );
        if ($result === false) {
            return false;
        }
        return $result;
    }

    public function SetDeflectionEnable(int $DeflectionId, bool $Enable): bool
    {
        $result = $this->Send(
            __FUNCTION__,
            [
                'NewDeflectionId' => $DeflectionId,
                'NewEnable'       => (int) $Enable
            ]
        );
        if ($result === false) {
            return false;
        }
        $result = $this->GetDeflection($DeflectionId);
        if ($result === false) {
            return false;
        }
        if ($this->ReadPropertyBoolean(\FritzBox\Telephony\Property::DeflectionAsVariable)) {
            $Ident = $this->ConvertIdent('D_' . $result['NewType'] . '_' . $result['NewNumber'] . '_' . $result['NewMode'] . '_' . $result['NewDeflectionToNumber']);
            $this->SetValue($Ident, (int) $result['NewEnable'] === 1);
        }
        return true;
    }

    public function GetCallBarringList(): mixed
    {
        $result = $this->Send(__FUNCTION__);
        if ($result === false) {
            return false;
        }
        return $this->LoadAndGetData($result);
    }

    public function GetCallBarringEntry(int $PhonebookEntryID): mixed
    {
        $result = $this->Send(
            __FUNCTION__,
            [
                'NewPhonebookEntryID'=> $PhonebookEntryID
            ]
        );
        if ($result === false) {
            return false;
        }
        return $result;
    }

    public function GetCallBarringEntryByNum(string $Number): mixed
    {
        $result = $this->Send(
            __FUNCTION__,
            [
                'NewNumber'=> $Number
            ]
        );
        if ($result === false) {
            return false;
        }
        return $result;
    }

    public function SetCallBarringEntry(string $PhonebookEntryData): mixed
    {
        $result = $this->Send(
            __FUNCTION__,
            [
                'NewPhonebookEntryData'=> $PhonebookEntryData
            ]
        );
        if ($result === false) {
            return false;
        }
        return $result;
    }

    /**
     * Löscht eine Rufsperre über ihre eindeutige ID.
     *
     * @param int $PhonebookEntryUniqueID Eindeutige ID des Eintrags (uniqueid aus der Rufsperrliste)
     *
     * @return bool
     */
    public function DeleteCallBarringEntryUID(int $PhonebookEntryUniqueID): bool
    {
        $result = $this->Send(
            __FUNCTION__,
            [
                'NewPhonebookEntryUniqueID'=> $PhonebookEntryUniqueID
            ]
        );
        return $result !== false;
    }

    /**
     * Liefert die Liste aller Rufnummern der FritzBox (XML).
     *
     * @return string|false
     */
    public function GetNumbers(): mixed
    {
        return $this->SendEx('X_AVM-DE_GetNumbers', self::VoIPIndex);
    }

    /**
     * Liefert den Anmeldestatus eines Internet-Telefonie-Kontos.
     *
     * @param int $VoIPAccountIndex Index des Kontos, beginnend bei 0
     *
     * @return string|false disabled|not registered|registered|connected|unknown
     */
    public function GetVoIPStatus(int $VoIPAccountIndex): mixed
    {
        if ($VoIPAccountIndex < 0) {
            $this->ReportError($this->Translate('Invalid index.'));
            return false;
        }
        return $this->SendEx('X_AVM-DE_GetVoIPStatus', self::VoIPIndex, [
            'NewVoIPAccountIndex'=> $VoIPAccountIndex
        ]);
    }

    /**
     * Liefert den Namen des Telefons, über das die Wählhilfe wählt.
     *
     * @return string|false Leer, wenn die Wählhilfe nicht eingerichtet ist
     */
    public function GetDialConfig(): mixed
    {
        return $this->SendEx('X_AVM-DE_DialGetConfig', self::VoIPIndex);
    }

    /**
     * Liefert den Namen eines Telefonanschlusses, der für die Wählhilfe gewählt werden kann.
     *
     * @param int $PhonePortIndex Index des Anschlusses, beginnend bei 1
     *
     * @return string|false Name des Telefons
     */
    public function GetPhonePort(int $PhonePortIndex): mixed
    {
        if ($PhonePortIndex < 1) {
            $this->ReportError($this->Translate('Invalid index.'));
            return false;
        }
        return $this->SendEx('X_AVM-DE_GetPhonePort', self::VoIPIndex, [
            'NewIndex'=> $PhonePortIndex
        ]);
    }

    /**
     * Wählhilfe: Die FritzBox baut zuerst die abgehende Verbindung zur Rufnummer auf.
     * Steht die Verbindung, klingelt das in der FritzBox für die Wählhilfe eingestellte Telefon.
     *
     * @param string $PhoneNumber Rufnummer (Ziffern, *, #, +)
     *
     * @return bool
     */
    public function DialNumber(string $PhoneNumber): bool
    {
        if (!preg_match('/^[0-9*#+]+$/', $PhoneNumber)) {
            $this->ReportError($this->Translate('Invalid phone number.'));
            return false;
        }
        $result = $this->SendEx('X_AVM-DE_DialNumber', self::VoIPIndex, [
            'NewX_AVM-DE_PhoneNumber'=> $PhoneNumber
        ]);
        if ($result === false) {
            return false;
        }
        // Kachel: „Wählvorgang abbrechen“ bedienbar, bis abgebrochen oder DialTimeoutSeconds abgelaufen sind
        $this->DialStarted = time();
        $this->SetTimerInterval(\FritzBox\Telephony\Timer::DialTimeout, self::DialTimeoutSeconds * 1000);
        $this->PushTile();
        return true;
    }

    /**
     * Wählhilfe: Beendet den über DialNumber gestarteten Wählvorgang.
     *
     * @return bool
     */
    public function DialHangup(): bool
    {
        $result = $this->SendEx('X_AVM-DE_DialHangup', self::VoIPIndex);
        if ($result === false) {
            return false;
        }
        $this->EndDial();
        return true;
    }

    /**
     * Liefert die Anzahl der Weckrufe.
     *
     * @return int|false
     */
    public function GetNumberOfAlarmClocks(): int|false
    {
        $result = $this->SendEx('X_AVM-DE_GetNumberOfAlarmClocks', self::VoIPIndex);
        if ($result === false) {
            return false;
        }
        return (int) $result;
    }

    /**
     * Liefert die Einstellungen eines Weckrufs.
     *
     * @param int $Index Index des Weckrufs, beginnend bei 0
     *
     * @return array|false
     */
    public function GetAlarmClock(int $Index): mixed
    {
        if ($Index < 0) {
            $this->ReportError($this->Translate('Invalid index.'));
            return false;
        }
        return $this->SendEx('X_AVM-DE_GetAlarmClock', self::VoIPIndex, [
            'NewIndex'=> $Index
        ]);
    }

    /**
     * Aktiviert oder deaktiviert einen Weckruf.
     *
     * @param int  $Index  Index des Weckrufs, beginnend bei 0
     * @param bool $Enable true = Weckruf aktivieren
     *
     * @return bool
     */
    public function SetAlarmClockEnable(int $Index, bool $Enable): bool
    {
        if ($Index < 0) {
            $this->ReportError($this->Translate('Invalid index.'));
            return false;
        }
        $result = $this->SendEx('X_AVM-DE_SetAlarmClockEnable', self::VoIPIndex, [
            'NewIndex'                    => $Index,
            'NewX_AVM-DE_AlarmClockEnable'=> (int) $Enable
        ]);
        return $result !== false;
    }

    public function ReceiveData(string $JSONString): string
    {
        $data = json_decode($JSONString, true);
        unset($data['DataID']);
        $this->SendDebug('ReceiveCallMonitorData', $data, 0);
        // IPSModuleStrict: Daten des Client Sockets kommen HEX-kodiert
        $CallEvent = explode(';', hex2bin($data['Buffer']));
        switch ($CallEvent[1] ?? '') {
            case 'CONNECT': // Verbunden
            case 'DISCONNECT': // Getrennt
                IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ',"' . \FritzBox\Telephony\Action::RefreshCallLog . '",true);');
                break;
        }
        return '';
    }

    protected function ProcessRequestAction(string $Ident, mixed $Value): mixed
    {
        if (parent::ProcessRequestAction($Ident, $Value)) {
            return true;
        }
        if ($this->ProcessTileAction($Ident, $Value)) {
            return true;
        }
        switch ($Ident) {
            case \FritzBox\Tile\Action::Dial:
                if (!$this->ReadPropertyBoolean(\FritzBox\Telephony\Property::TileDialHelp)) {
                    trigger_error($this->Translate('The dialing help is disabled in the tile.'), E_USER_NOTICE);
                    return false;
                }
                // Voraussetzung: Wählhilfe in der FritzBox eingerichtet; sonst Hinweis in der Kachel
                $Config = $this->GetDialConfig();
                if (($Config === false) || ($Config == '') || ($Config == 'unconfigured')) {
                    $this->PushTileNotice($this->Translate('The dialing help is not set up in the FritzBox.'));
                    return true;
                }
                return $this->DialNumber((string) $Value);
            case \FritzBox\Tile\Action::Hangup:
                if (!$this->ReadPropertyBoolean(\FritzBox\Telephony\Property::TileDialHelp)) {
                    trigger_error($this->Translate('The dialing help is disabled in the tile.'), E_USER_NOTICE);
                    return false;
                }
                return $this->DialHangup();
            case \FritzBox\Telephony\Action::RefreshPhonebook:
                return $this->RefreshPhonebook();
            case \FritzBox\Telephony\Action::RefreshCallLog:
                $this->SetNewCallLogRefreshTimer();
                return $this->RefreshCallLog();
            case \FritzBox\Telephony\Action::RefreshDeflectionList:
                return $this->RefreshDeflectionList();
            case \FritzBox\Telephony\Action::DialTimeout:
                $this->EndDial();
                return true;
            case \FritzBox\Telephony\Action::LoadListType:
                foreach ($this->LastEntriesField((int) $Value) as $Parameter => $FieldValue) {
                    $this->UpdateFormField(\FritzBox\Telephony\Property::LastEntries, $Parameter, $FieldValue);
                }
                return true;
            case \FritzBox\Telephony\Action::PreviewIcon:
                $Data = unserialize($Value);
                $ImageData = @getimagesize('data://text/plain;base64,' . $Data['Icon']);
                if ($ImageData === false) {
                    $this->UpdateFormField('IconName', 'caption', 'No valid image');
                    $this->UpdateFormField('IconPreview', 'visible', true);
                    return true;
                }
                $this->UpdateFormField('IconName', 'caption', $Data['DisplayName']);
                $this->UpdateFormField('IconImage', 'image', 'data://' . $ImageData['mime'] . ';base64,' . $Data['Icon']);
                $this->UpdateFormField('IconPreview', 'visible', true);
                return true;
            case \FritzBox\Telephony\Action::ReverseSearchInstanceID:
                if (IPS_InstanceExists((int) $Value)) {
                    $this->UpdateFormField('CustomSearchScriptID', 'enabled', false);
                } else {
                    $this->UpdateFormField('CustomSearchScriptID', 'enabled', true);
                }
                return true;
            case \FritzBox\Telephony\Action::CustomSearchScriptID:
                if (IPS_ScriptExists((int) $Value)) {
                    $this->UpdateFormField('MaxNameSize', 'enabled', false);
                    $this->UpdateFormField('ReverseSearchInstanceID', 'enabled', false);
                    $this->UpdateFormField('SearchMarker', 'enabled', false);
                    $this->UpdateFormField('UnknownNumberName', 'enabled', false);
                } else {
                    $this->UpdateFormField('MaxNameSize', 'enabled', true);
                    $this->UpdateFormField('ReverseSearchInstanceID', 'enabled', true);
                    $this->UpdateFormField('SearchMarker', 'enabled', true);
                    $this->UpdateFormField('UnknownNumberName', 'enabled', true);
                }
                return true;
            case \FritzBox\Telephony\Action::CallLogAsVariable:
                $this->UpdateFormField('Icons', 'enabled', $Value);
                $this->UpdateFormField('ShowImage', 'enabled', $Value);
                $this->UpdateFormField('Table', 'enabled', $Value);
                $this->UpdateFormField('UseRelativDate', 'enabled', $Value);
                $this->UpdateFormField('Columns', 'enabled', $Value);
                $this->UpdateFormField('Rows', 'enabled', $Value);
                $this->UpdateFormField('HTMLExpansionPanel', 'expanded', $Value);
                return true;
            case \FritzBox\Telephony\Action::InstallCIRSModule:
                $this->UpdateFormField('ReversSearchPopup', 'visible', false);
                $this->UpdateFormField('WaitPopup', 'visible', true);
                $this->InstallCIRSModule();
                $this->ReloadForm();
                return true;
        }

        if (substr($Ident, 0, 2) == 'D_') {
            $Result = $this->RefreshDeflectionList($Ident, $Value);
            $this->PushTile();
            return $Result;
        }

        trigger_error($this->Translate('Invalid Ident.'), E_USER_NOTICE);
        return false;
    }

    /**
     * Verarbeitet Daten aus dem Webhook.
     *
     * @global array $_GET
     */
    protected function ProcessHookData(): void
    {
        $this->SendDebug('Server', $_SERVER['HOOK'], 0);
        if ($_SERVER['SCRIPT_NAME'] == '/hook/FritzBoxCallLog' . $this->InstanceID . '/tooltip.js') {
            $this->ServeFile(__DIR__ . '/../libs/wz_tooltip.js');
            return;
        }
        $this->SendDebug('GET', $_GET, 0);
        $this->SendDebug('Server', $_SERVER['HOOK'], 0);
        $this->SendDebug('Request', $_REQUEST, 0);
        $this->SendDebug('Files', $_FILES, 0);
        return;
        /*
        //Todo
        if ((!isset($_GET['Type'])) || (!isset($_GET['Secret']))) {
            echo $this->Translate('Bad Request');

            return;
        }

        $CalcSecret = base64_encode(sha1($this->WebHookSecret . '0' . (string) $_GET['ID'], true));
        if ($CalcSecret != rawurldecode($_GET['Secret'])) {
            echo $this->Translate('Access denied');
            return;
        }
        if ($_GET['Type'] != 'Index') {
            echo $this->Translate('Bad Request');

            return;
        }

        if ($this->SelectInfoListItem((int) $_GET['ID'])) {
            echo 'OK';
        }*/
    }

    /**
     * Daten der Kachel: Anrufliste, Rufumleitungen (D_…) und Rufsperren (C_…), sofern als Variable angelegt.
     */
    protected function GetTileData(): array
    {
        $Deflections = [];
        $Barrings = [];
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $ChildID) {
            if (!IPS_VariableExists($ChildID)) {
                continue;
            }
            $Ident = IPS_GetObject($ChildID)['ObjectIdent'];
            if (str_starts_with($Ident, 'D_')) {
                $Deflections[] = $this->TileVariable($Ident);
            } elseif (str_starts_with($Ident, 'C_')) {
                $Barrings[] = $this->TileVariable($Ident);
            }
        }
        return [
            'calls'       => $this->TileCalls,
            // Rückruf und Wählvorgang abbrechen (Wählhilfe) in der Kachel anbieten
            'dial'        => $this->ReadPropertyBoolean(\FritzBox\Telephony\Property::TileDialHelp),
            // Wählvorgang läuft: „Wählvorgang abbrechen“ bedienbar
            'dialing'     => $this->DialStarted > 0,
            'deflections' => $Deflections,
            'barrings'    => $Barrings
        ];
    }

    protected function GetTileTextKeys(): array
    {
        return [
            'Call log', 'Missed calls', 'today', 'yesterday', 'No calls', 'Call back', 'Cancel dialing', 'Call deflections', 'Call barring',
            'Incoming', 'Missed', 'Outgoing', 'Fax', 'Rejected', 'Active', 'Found by reverse search', 'via', 'Call back %s?'
        ];
    }

    /**
     * Beendet die Anzeige „Wählvorgang läuft“ in der Kachel.
     */
    private function EndDial(): void
    {
        $this->SetTimerInterval(\FritzBox\Telephony\Timer::DialTimeout, 0);
        if ($this->DialStarted > 0) {
            $this->DialStarted = 0;
            $this->PushTile();
        }
    }

    /**
     * Eigenschaften des Feldes LastEntries passend zu LoadListType: nur bei 1 (Tage) und 2 (Einträge) bedienbar.
     *
     * @param int $LoadListType -1 = nicht laden, 0 = vollständig, 1 = letzte Tage, 2 = Anzahl Einträge
     */
    private function LastEntriesField(int $LoadListType): array
    {
        return match ($LoadListType) {
            1       => ['enabled' => true, 'caption' => 'Number of days', 'suffix' => 'days'],
            2       => ['enabled' => true, 'caption' => 'Number of entries', 'suffix' => 'entries'],
            default => ['enabled' => false, 'caption' => 'number of last days or entries', 'suffix' => 'days / entries']
        };
    }

    /**
     * Setzt Parameter eines Formularelements anhand seines Namens (auch in verschachtelten Layouts).
     */
    private function SetFormElement(array &$Elements, string $Name, array $Values): bool
    {
        foreach ($Elements as &$Element) {
            if (($Element['name'] ?? '') === $Name) {
                $Element = array_merge($Element, $Values);
                return true;
            }
            if (isset($Element['items']) && $this->SetFormElement($Element['items'], $Name, $Values)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Prüft, ob der Anrufmonitor (Client Socket der IO) aktiv ist.
     * Dann wird die Anrufliste bei Gesprächsende automatisch neu geladen.
     *
     * @return bool
     */
    private function IsCallMonitorActive(): bool
    {
        if ($this->ParentID < 10000) {
            return false;
        }
        $CallMonitorSocket = IPS_GetInstance($this->ParentID)['ConnectionID'];
        if ($CallMonitorSocket < 10000) {
            return false;
        }
        return IPS_GetInstance($CallMonitorSocket)['InstanceStatus'] == IS_ACTIVE;
    }

    private function SetNewCallLogRefreshTimer()
    {
        $Interval = $this->ReadPropertyInteger(\FritzBox\Telephony\Property::RefreshIntervalCallLog) * 60000;
        if ($this->IsCallMonitorActive()) {
            $now = gmdate('U', time());
            $tomorrow = gmdate('U', strtotime('tomorrow'));
            $Interval = (($tomorrow - $now) + 10) * 1000;
        }
        $this->SendDebug('NewCallLogRefreshTimer', $Interval, 0);
        $this->SetTimerInterval(\FritzBox\Telephony\Timer::RefreshCallLog, $Interval);
    }

    private function RefreshCallLog()
    {
        $this->SendDebug('RefreshCallLog', 'start', 0);
        $result = $this->GetCallLog();
        if (!$result) {
            return false;
        }
        $entries = $this->ReadPropertyInteger(\FritzBox\Telephony\Property::LastEntries);
        switch ($this->ReadPropertyInteger(\FritzBox\Telephony\Property::LoadListType)) {
            case -1:
                return true;
            case 1:
                $result .= '&days=' . $entries;
                break;
            case 2:
                $result .= '&max=' . $entries;
                break;
        }
        $XMLData = $this->LoadAndGetData($result);
        if ($XMLData === false) {
            return false;
        }
        try {
            $Calls = \FritzBox\CallLog::Parse($XMLData);
        } catch (\Throwable $th) {
            $this->SendDebug('XML decode error', $XMLData, 0);
            $this->SendDebug('XML decode trace', $th->getTrace(), 0);
            $this->LogMessage($th->getMessage(), KL_ERROR);
            return false;
        }
        $PhoneDevices = $this->GetPhoneDevices();
        $Data = [];

        $MaxNameSize = $this->ReadPropertyInteger(\FritzBox\TelHelper\Property::MaxNameSize);
        $UnknownName = $this->ReadPropertyString(\FritzBox\TelHelper\Property::UnknownNumberName);
        $SearchMarker = $this->ReadPropertyString(\FritzBox\Telephony\Property::SearchMarker);
        $this->SendDebug('count(Call)', count($Calls), 0);
        $TileCalls = [];
        foreach ($Calls as $i => $Call) {
            $Data[$i]['Name'] = $Call['Name'];
            $Data[$i]['Caller'] = $Call['Caller'];
            $Data[$i]['Called'] = $Call['Called'];
            $Data[$i]['Number'] = $Call['Number'];
            if (($Call['Type'] != self::Call_Outgoing) && ($Call['Caller'] == '')) {
                $Data[$i]['Name'] = $UnknownName;
            } elseif ($Data[$i]['Name'] == '') {
                $Data[$i]['Name'] = $this->DoReverseSearch($Call['Number'], $SearchMarker, $UnknownName, $MaxNameSize);
            } else {
                $Data[$i]['Name'] = \FritzBox\Phonebook::TruncateName($Data[$i]['Name'], $MaxNameSize);
            }
            // Kachel: Name ohne Markierung der Rückwärtssuche, Treffer als Kennzeichen
            $TileCalls[] = [
                'type'     => ($Call['Port'] == \FritzBox\CallLog::PortFax) ? self::Call_Fax : (int) $Call['Type'],
                'name'     => trim(str_replace('{ICON}', '', $Data[$i]['Name'])),
                'found'    => str_contains($Data[$i]['Name'], '{ICON}'),
                'number'   => $Call['Number'],
                'called'   => ($Call['Type'] == self::Call_Outgoing) ? $Call['Caller'] : $Call['Called'],
                'date'     => $Call['Date'],
                'duration' => ($Call['Port'] == \FritzBox\CallLog::PortFax) ? '' : $Call['Duration'],
                'device'   => $Call['Device']
            ];
            $Data[$i]['Name'] = str_replace('{ICON}', '<div class="Icon' . $this->InstanceID . self::FoundMarker . '"></div>', $Data[$i]['Name']);
            $Data[$i]['Fax'] = '';
            // Fax-Anruf (Port 5 laut AVM)
            if ($Call['Port'] == \FritzBox\CallLog::PortFax) {
                $Data[$i]['Type'] = self::Call_Fax;
                // Die Dauer ist bei Fax immer 0:01, daher nicht angezeigt.
            } else {
                $Data[$i]['Type'] = $Call['Type'];
                $Data[$i]['Duration'] = $Call['Duration'];
            }
            $Data[$i]['Icon'] = '<div class="Icon' . $this->InstanceID . $Data[$i]['Type'] . '"></div>';
            $Time = $Call['Date'];
            if ($this->ReadPropertyBoolean(\FritzBox\Telephony\Property::UseRelativDate)) {
                $TimeParts = explode(' ', $Time);
                list($day, $mon, $year) = explode('.', $TimeParts[0]);
                $TimeStamp = strtotime("$year-$mon-$day");
                if ($TimeStamp == strtotime('today')) {
                    $Time = $this->Translate('today') . ' ' . $TimeParts[1];
                } elseif ($TimeStamp == strtotime('yesterday')) {
                    $Time = $this->Translate('yesterday') . ' ' . $TimeParts[1];
                }
            }
            $Data[$i]['Date'] = $Time;
            $this->SendDebug('Date', $Call['Date'], 0);
            $Data[$i]['Device'] = $Call['Device'];
            $PhoneDevices[$Call['Port']] = $Call['Device'];
        }
        $this->SetPhoneDevices($PhoneDevices);
        $this->TileCalls = array_slice($TileCalls, 0, self::TileMaxCalls);
        $this->PushTile();
        if (!$this->ReadPropertyBoolean(\FritzBox\Telephony\Property::CallLogAsVariable)) {
            $this->SendDebug('RefreshCallLog', 'done (tile only)', 0);
            return true;
        }
        $Config_Icons = json_decode($this->ReadPropertyString(\FritzBox\Telephony\Property::Icons), true);
        $Icon_CSS = '<div id="scoped-content"><style type="text/css" scoped>' . "\r\n";
        foreach ($Config_Icons as $Config_Icon) {
            $ImageData = @getimagesize('data://text/plain;base64,' . $Config_Icon['icon']);
            if ($ImageData === false) {
                continue;
            }
            if ($Config_Icon['type'] == self::FoundMarker) {
                $width = $ImageData[0] . 'px';
            } else {
                $width = '100%';
            }
            $Icon_CSS .= '.Icon' . $this->InstanceID . $Config_Icon['type'] . ' {width:' . $width . ';height:' . $ImageData[1] . 'px;background:url(' . 'data://' . $ImageData['mime'] . ';base64,' . $Config_Icon['icon'] . ') no-repeat ' . $Config_Icon['align'] . ' center;' . $Config_Icon['style'] . '}' . "\r\n";
        }
        $Icon_CSS .= '</style>';
        //$JS ='<script type="text/javascript" src="hook/CallLog'.$this->InstanceID.'/tooltips.js"></script>';
        $JS = '';
        $HTML = $this->GetTable($Data) . '</div>';
        $this->SetValue(\FritzBox\Telephony\Variables::CallLog, $Icon_CSS . $JS . $HTML);
        $this->SendDebug('RefreshCallLog', 'done', 0);
        return true;
    }

    private function RefreshPhonebook()
    {
        $result = $this->GetPhonebookList();
        if ($result === false) {
            return false;
        }
        $PhonebookIDs = explode(',', $result);
        $LoadedFiles = [];
        foreach ($PhonebookIDs as $PhonebookID) {
            $PhonebookData = $this->GetPhonebook((int) $PhonebookID);
            if ($PhonebookData === false) {
                continue;
            }
            $FileName = 'Phonebook_' . $PhonebookData['NewPhonebookName'];
            if (!$this->LoadAndSaveFile($PhonebookData['NewPhonebookURL'], $FileName)) {
                continue;
            }
            $LoadedFiles[] = $FileName;
        }
        // $LoadedFiles im IO ablegen, damit andere es lesen können.
        $this->SetPhonebookFiles($LoadedFiles);
        return true;
    }

    private function RefreshDeflectionList($ActionIdent = null, $ActionValue = false)
    {
        if (!$this->ReadPropertyBoolean(\FritzBox\Telephony\Property::DeflectionAsVariable) && !$this->ReadPropertyBoolean(\FritzBox\Telephony\Property::CallBarringAsVariable) && is_null($ActionIdent)) {
            return false;
        }
        if (is_null($ActionIdent)) {
            $Result = true;
        } else {
            $Result = false;
        }
        $Deflections = $this->GetDeflections();
        if ($Deflections === false) {
            return false;
        }
        $PhoneBooks = $this->GetPhoneBookFiles();
        try {
            $DeflectionList = new \simpleXMLElement(trim($Deflections));
        } catch (\Throwable $th) {
            $this->SendDebug('XML decode error', $Deflections, 0);
            $this->SendDebug('XML decode trace', $th->getTrace(), 0);
            $this->LogMessage($th->getMessage(), KL_ERROR);
            return false;
        }

        $CallBarringItems = $DeflectionList->xpath("//Item[Mode='eNoSignal' and DeflectionToNumber='']");
        foreach ($CallBarringItems as $Index => $CallBarringItem) {
            $this->SendDebug('CallBarring:' . $Index, (array) $CallBarringItem, 0);
            $Ident = $this->ConvertIdent('C_' . $CallBarringItem->Type . '_' . $CallBarringItem->Number . '_' . $CallBarringItem->Mode . '_' . $CallBarringItem->PhonebookID);
            $this->SendDebug('CallBarringIdent:' . $Index, $Ident, 0);
            $Value = (int) $CallBarringItem->Enable === 1;
            if (!$this->ReadPropertyBoolean(\FritzBox\Telephony\Property::CallBarringAsVariable)) {
                continue;
            }
            if (@$this->GetIDForIdent($Ident)) {
                $this->SetValue($Ident, $Value);
                continue;
            }
            switch ($CallBarringItem->Type) {
                case 'fromAll':
                    $Name = $this->Translate('Block all incoming calls');
                    break;
                case 'fromAnonymous':
                    $Name = $this->Translate('Block anonymous incoming calls');
                    break;
                case 'fromNotVIP':
                    $Name = $this->Translate('Block incoming call not from a VIP');
                    break;
                case 'fromNumber':
                    if (((string) $CallBarringItem->Number) == '#') {
                        $Name = $this->Translate('Block anonymous incoming calls');
                    } elseif (((string) $CallBarringItem->Number)[0] == '#') {
                        // führende # bei eigenen Nummern!

                        $CallBarringNumberName = $this->DoPhonebookSearch(substr((string) $CallBarringItem->Number, 1), 50);
                        if ($CallBarringNumberName == '') {
                            $CallBarringNumberName = substr((string) $CallBarringItem->Number, 1);
                        }
                        $Name = sprintf($this->Translate('Block anonymous incoming calls on %s'), $CallBarringNumberName);
                    } else {
                        $CallBarringNumberName = $this->DoPhonebookSearch((string) $CallBarringItem->Number, 50);
                        if ($CallBarringNumberName == '') {
                            $CallBarringNumberName = (string) $CallBarringItem->Number;
                        }
                        $Name = sprintf($this->Translate('Block incoming call from %s'), $CallBarringNumberName);
                    }
                    break;
                case 'fromPB':
                    $Name = $this->Translate('Block incoming call from phone book:');
                    if (array_key_exists((int) $CallBarringItem->PhonebookID, $PhoneBooks)) {
                        $Name .= ' ' . substr($PhoneBooks[(int) $CallBarringItem->PhonebookID], 10);
                    } else {
                        $Name .= ' ' . $CallBarringItem->PhonebookID;
                    }
                    break;
                case 'fromVIP':
                    $Name = $this->Translate('Block incoming calls from a VIP number') . ' ' . $CallBarringItem->Number;
                    break;
                default:
                    $Name = 'Block ' . $CallBarringItem->Type . ' ' . $CallBarringItem->Number;
                    break;
            }
            $this->SendDebug('CallBarringName:' . $Index, $Name, 0);
            $this->setIPSVariable($Ident, $Name, $Value, VARIABLETYPE_BOOLEAN, \FritzBox\Presentation::OnOff);
        }

        $DeflectionItems = $DeflectionList->xpath("//Item[DeflectionToNumber !='']");
        foreach ($DeflectionItems as $Index => $DeflectionItem) {
            $this->SendDebug('Deflection:' . $Index, (array) $DeflectionItem, 0);
            $Ident = $this->ConvertIdent('D_' . $DeflectionItem->Type . '_' . $DeflectionItem->Number . '_' . $DeflectionItem->Mode . '_' . $DeflectionItem->DeflectionToNumber);
            $this->SendDebug('DeflectionIdent:' . $Index, $Ident, 0);
            $Value = (int) $DeflectionItem->Enable === 1;
            if ($ActionIdent == $Ident) {
                if ($this->SetDeflectionEnable((int) $DeflectionItem->DeflectionId, $ActionValue)) {
                    $Result = true;
                    $Value = $ActionValue;
                }
            }
            if (!$this->ReadPropertyBoolean(\FritzBox\Telephony\Property::DeflectionAsVariable)) {
                continue;
            }
            if (@$this->GetIDForIdent($Ident)) {
                $this->SetValue($Ident, $Value);
                continue;
            }
            $DeviceName = $this->DoPhonebookSearch('**' . (string) $DeflectionItem->DeflectionToNumber, 50);
            if ($DeviceName == '') {
                $DeviceName = $this->DoPhonebookSearch((string) $DeflectionItem->DeflectionToNumber, 50);
            }
            if ($DeviceName == '') {
                $DeviceName = (string) $DeflectionItem->DeflectionToNumber;
            }
            switch ($DeflectionItem->Type) {
                case 'fromAll':
                    $Name = sprintf($this->Translate('Deflect all incoming calls to %s'), $DeviceName);
                    break;
                case 'fromAnonymous':
                    $Name = $this->Translate('Deflect anonymous incoming calls to') . ' ' . $DeviceName;
                    break;
                case 'fromNotVIP':
                    $Name = $this->Translate('Deflect incoming call not from a VIP to') . ' ' . $DeviceName;
                    break;
                case 'fromNumber':
                    if (((string) $DeflectionItem->Number) == '#') {
                        $Name = sprintf($this->Translate('Deflect all incoming calls from unknown numbers to %s'), $DeviceName);
                    } elseif (((string) $DeflectionItem->Number)[0] == '#') {
                        // führende # bei eigenen Nummern!
                        $DeflectionNumberName = $this->DoPhonebookSearch(substr((string) $DeflectionItem->Number, 1), 50);
                        if ($DeflectionNumberName == '') {
                            $DeflectionNumberName = substr((string) $DeflectionItem->Number, 1);
                        }
                        $Name = sprintf($this->Translate('Deflect incoming calls from unknown numbers on %s to %s'), $DeflectionNumberName, $DeviceName);
                    } else {
                        $DeflectionNumberName = $this->DoPhonebookSearch((string) $DeflectionItem->Number, 50);
                        if ($DeflectionNumberName == '') {
                            $DeflectionNumberName = (string) $DeflectionItem->Number;
                        }
                        $Name = sprintf($this->Translate('Deflect incoming call from %s to %s'), $DeflectionNumberName, $DeviceName);
                    }
                    break;
                case 'fromPB':
                    $PhonebookName = (string) $DeflectionItem->PhonebookID;
                    if (array_key_exists((int) $DeflectionItem->PhonebookID, $PhoneBooks)) {
                        $PhonebookName = substr($PhoneBooks[(int) $DeflectionItem->PhonebookID], 10);
                    }
                    $Name = sprintf($this->Translate('Deflect incoming call from phone book (%s) to %s'), $PhonebookName, $DeviceName);

                    break;
                case 'fromVIP':
                    $Name = $this->Translate('Deflect incoming calls from a VIP number to') . ' ' . $DeviceName;
                    break;
                case 'toMSN':
                case 'toPOTS':
                case 'toVoIP':
                    // todo: auch # vor $DeflectionItem->Number?
                    $Name = sprintf(
                        $this->Translate('Deflect incoming calls on %s %s to %s'),
                        (string) $DeflectionItem->Number,
                        $this->Translate($this->ConvertDeflectMode((string) $DeflectionItem->Mode)),
                        $DeviceName
                    );
                    break;
                default:
                    $Name = 'Deflect ' . $DeflectionItem->Type . ' ' . $DeflectionItem->Number . ' to ' . $DeviceName;
                    break;
            }
            $this->SendDebug('DeflectionName:' . $Index, $Name, 0);
            $this->setIPSVariable($Ident, $Name, $Value, VARIABLETYPE_BOOLEAN, \FritzBox\Presentation::OnOff, true);
        }
        return $Result;
    }

    private function ConvertDeflectMode(string $Mode): string
    {
        switch ($Mode) {
            case 'eBusy':
                return 'when busy';
            case 'eParallelCall':
                return 'parallel';
            case 'eLongDelayed':
                return 'after long delay';
            case 'eShortDelayed':
                return 'after short delay';
            case 'eImmediately':
                return 'immediately';
        }
        return '';
    }

    private function SetPhonebookFiles(array $Files)
    {
        if (!$this->HasActiveParent()) {
            return false;
        }
        $this->SendDebug('Function', 'SetPhonebookFiles', 0);
        $this->SendDebug('Files', $Files, 0);
        $this->SendDataToParent(json_encode(
            [
                'DataID'     => \FritzBox\GUID::SendToFritzBoxIO,
                'Function'   => \FritzBox\IOFunction::SetPhonebooks,
                'Files'      => $Files
            ]
        ));
    }

    private function GenerateHTMLStyleProperty()
    {
        $NewTableConfig = [
            [
                'tag'   => '<table>',
                'style' => 'margin:0 auto; font-size:0.8em; float:center;'
            ],
            [
                'tag'   => '<thead>',
                'style' => ''
            ],
            [
                'tag'   => '<tbody>',
                'style' => ''
            ]
        ];
        $NewColumnsConfig = [
            [
                'index'   => 0,
                'key'     => 'Icon',
                'name'    => '',
                'show'    => true,
                'width'   => 35,
                'hrcolor' => -1,
                'hralign' => 'left',
                'hrstyle' => '',
                'tdalign' => 'left',
                'tdstyle' => ''

            ],           [
                'index'   => 1,
                'key'     => 'Type',
                'name'    => $this->Translate('Type'),
                'show'    => false,
                'width'   => 35,
                'hrcolor' => -1,
                'hralign' => 'left',
                'hrstyle' => '',
                'tdalign' => 'left',
                'tdstyle' => ''

            ],
            [
                'index'   => 2,
                'key'     => 'Date',
                'name'    => $this->Translate('Time'),
                'show'    => true,
                'width'   => 110,
                'hrcolor' => -1,
                'hralign' => 'left',
                'hrstyle' => '',
                'tdalign' => 'left',
                'tdstyle' => ''
            ],
            [
                'index'   => 3,
                'key'     => 'Name',
                'name'    => $this->Translate('Name'),
                'show'    => true,
                'width'   => 200,
                'hrcolor' => -1,
                'hralign' => 'left',
                'hrstyle' => '',
                'tdalign' => 'left',
                'tdstyle' => ''
            ],
            [
                'index'   => 4,
                'key'     => 'Caller',
                'name'    => $this->Translate('Caller'),
                'show'    => false,
                'width'   => 150,
                'hrcolor' => -1,
                'hralign' => 'left',
                'hrstyle' => '',
                'tdalign' => 'left',
                'tdstyle' => ''
            ],
            [
                'index'   => 5,
                'key'     => 'Called',
                'name'    => $this->Translate('Called'),
                'show'    => false,
                'width'   => 150,
                'hrcolor' => -1,
                'hralign' => 'left',
                'hrstyle' => '',
                'tdalign' => 'left',
                'tdstyle' => ''
            ],
            [
                'index'   => 6,
                'key'     => 'Number',
                'name'    => $this->Translate('Number'),
                'show'    => true,
                'width'   => 150,
                'hrcolor' => -1,
                'hralign' => 'left',
                'hrstyle' => '',
                'tdalign' => 'left',
                'tdstyle' => ''
            ],
            [
                'index'   => 7,
                'key'     => 'Device',
                'name'    => $this->Translate('Device'),
                'show'    => true,
                'width'   => 150,
                'hrcolor' => -1,
                'hralign' => 'left',
                'hrstyle' => '',
                'tdalign' => 'left',
                'tdstyle' => ''
            ],

            [
                'index'   => 8,
                'key'     => 'Duration',
                'name'    => $this->Translate('Duration'),
                'show'    => true,
                'width'   => 80,
                'hrcolor' => -1,
                'hralign' => 'left',
                'hrstyle' => '',
                'tdalign' => 'left',
                'tdstyle' => ''
            ]/*,
            [
                'index' => 9,
                'key'   => 'Action',
                'name'  => $this->Translate('Fax / TAM'),
                'show'  => false,
                'width' => 50,
                'hrcolor' => 0xffffff,
                'hralign' => 'left',
                'hrstyle' => '',
                'tdalign' => 'left',
                'tdstyle' => ''
            ]*/
        ];
        $NewRowsConfig = [
            [
                'row'     => 'odd',
                'name'    => $this->Translate('odd'),
                'bgcolor' => -1,
                'color'   => -1,
                'style'   => ''
            ],
            [
                'row'     => 'even',
                'name'    => $this->Translate('even'),
                'bgcolor' => -1,
                'color'   => -1,
                'style'   => ''
            ]
        ];
        $NewIcons = [
            [
                'type'          => self::Call_Incoming,
                'DisplayName'   => $this->Translate('Incoming'),
                'icon'          => base64_encode(file_get_contents(__DIR__ . '/../imgs/callin.png')),
                'align'         => 'center',
                'style'         => ''
            ],
            [
                'type'          => self::Call_Missed,
                'DisplayName'   => $this->Translate('Missed call'),
                'icon'          => base64_encode(file_get_contents(__DIR__ . '/../imgs/callinfailed.png')),
                'align'         => 'center',
                'style'         => ''
            ],
            [
                'type'          => self::Call_Outgoing,
                'DisplayName'   => $this->Translate('Outgoing'),
                'icon'          => base64_encode(file_get_contents(__DIR__ . '/../imgs/callout.png')),
                'align'         => 'center',
                'style'         => ''
            ],
            /*[
                'type'          => self::Call_Tam_New,
                'DisplayName'   => $this->Translate('New message'),
                'icon'          => base64_encode(file_get_contents(__DIR__.'/../imgs/msgnew.png')),
                'align'         => 'center',
                'style'         => ''
            ],
            [
                'type'          => self::Call_Tam_Old,
                'DisplayName'   => $this->Translate('Old message'),
                'icon'          => base64_encode(file_get_contents(__DIR__.'/../imgs/msgold.png')),
                'align'         => 'center',
                'style'         => ''
            ],
            [
                'type'          => self::Call_Tam_Deleted,
                'DisplayName'   => $this->Translate('Deleted message'),
                'icon'          => base64_encode(file_get_contents(__DIR__.'/../imgs/delete.png')),
                'align'         => 'center',
                'style'         =>''
            ],*/
            [
                'type'          => self::Call_Active_Incoming,
                'DisplayName'   => $this->Translate('Incoming (active)'),
                'icon'          => base64_encode(file_get_contents(__DIR__ . '/../imgs/callin.png')),
                'align'         => 'center',
                'style'         => ''
            ],
            [
                'type'          => self::Call_Rejected_Incoming,
                'DisplayName'   => $this->Translate('Rejected call'),
                'icon'          => base64_encode(file_get_contents(__DIR__ . '/../imgs/callinfailed.png')),
                'align'         => 'center',
                'style'         => ''
            ],
            [
                'type'          => self::Call_Active_Outgoing,
                'DisplayName'   => $this->Translate('Outgoing (active)'),
                'icon'          => base64_encode(file_get_contents(__DIR__ . '/../imgs/callout.png')),
                'align'         => 'center',
                'style'         => ''
            ],
            [
                'type'          => self::Call_Fax,
                'DisplayName'   => $this->Translate('Fax'),
                'icon'          => base64_encode(file_get_contents(__DIR__ . '/../imgs/msgfax.png')),
                'align'         => 'center',
                'style'         => ''
            ],
            [
                'type'          => self::FoundMarker,
                'DisplayName'   => $this->Translate('{ICON} for reverse search'),
                'icon'          => '',
                'align'         => 'left',
                'style'         => 'display:inline-block;'
            ]
        ];
        return ['Table' => $NewTableConfig, 'Columns' => $NewColumnsConfig, 'Rows' => $NewRowsConfig, 'Icons'=> $NewIcons];
    }

    private function isCIRSModuleInstalled(): bool
    {
        return IPS_LibraryExists(\FritzBox\GUID::CIRS);
    }
    private function StoreAvailable(): bool
    {
        $Id = IPS_GetInstanceListByModuleID(\FritzBox\GUID::Store)[0];
        return SC_GetLastConfirmedStoreConditions($Id) == 3;
    }
    private function InstallCIRSModule()
    {
        $Id = IPS_GetInstanceListByModuleID(\FritzBox\GUID::Store)[0];
        $Context = stream_context_create(\FritzBox\Store::$Opts);
        $Version = urlencode('{"version":"6.4","date":' . time() . '}');
        $Bundles = json_decode(file_get_contents('https://api.symcon.de/store/modules?language=de&search=' . urlencode('Rückwärtssuche') . '&compatibility=' . $Version, false, $Context), true);
        $Bundles = array_values(array_filter($Bundles, function ($item)
        {
            return $item['bundle'] == \FritzBox\Store::BundleId;
        }));
        $Module = [];
        foreach ($Bundles as $Channel) {
            $Module[$Channel['channel']] = $Channel;
        }
        if (array_key_exists('beta', $Module)) {
            $Install = $Module['beta'];
        } else {
            $Install = $Module['stable'];
        }
        return SC_InstallModule($Id, $Install['bundle'], 1, $Install['release']);
    }
}

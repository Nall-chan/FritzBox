<?php

declare(strict_types=1);

/**
 * Darstellungen (Presentations) der Statusvariablen.
 * Die Module wählen eine Darstellung über die Konstanten (z.B. Presentation::BitRateKbit), Presentation::Get
 * liefert dazu die Parameter.
 * Ohne Abhängigkeit von Symcon, geprüft in tests/PresentationTest.php gegen tests/presentations.json.
 */

namespace FritzBox;

class Presentation
{
    // Auswahl der Darstellung für Get()
    public const OnOff = 'OnOff';
    public const HTMLBox = 'HTMLBox';
    public const TextBox = 'TextBox';
    public const Timestamp = 'Timestamp';
    public const Date = 'Date';
    public const BitRateKbit = 'BitRateKbit';
    public const BitRateMbit = 'BitRateMbit';
    public const LinkSpeed = 'LinkSpeed';
    public const KByteRate = 'KByteRate';
    public const DataMB = 'DataMB';
    public const DataGB = 'DataGB';
    public const Decibel = 'Decibel';
    public const SignalLevel = 'SignalLevel';
    public const OpticalLevel = 'OpticalLevel';
    public const Percent = 'Percent';
    public const Load = 'Load';
    public const Temperature = 'Temperature';
    public const Power = 'Power';
    public const Energy = 'Energy';
    public const ActiveInactive = 'ActiveInactive';
    public const StartStop = 'StartStop';
    public const DynDNSState = 'DynDNSState';
    public const UpdateState = 'UpdateState';
    public const BuildType = 'BuildType';
    public const AutoUpdateMode = 'AutoUpdateMode';
    public const UpdateSuccessful = 'UpdateSuccessful';
    public const AHAPresent = 'AHAPresent';
    public const AHAValid = 'AHAValid';
    public const AHAMode = 'AHAMode';
    public const AHAState = 'AHAState';
    public const AHAVentilState = 'AHAVentilState';
    public const AvmAccessType = 'AvmAccessType';
    public const PhysicalLinkStatus = 'PhysicalLinkStatus';
    public const AccessType = 'AccessType';
    public const Connect = 'Connect';
    public const ConnectionStatus = 'ConnectionStatus';

    /**
     * Eigene Profile bis 0.95. Werden gelöscht, sobald keine Variable sie mehr nutzt.
     */
    public const LegacyProfiles = [
        'FB.kBit', 'FB.dB', 'FB.dBm', 'FB.dBm.Float', 'FB.Intensity', 'FB.Speed', 'FB.MByte', 'FB.kbs', 'FB.MBits',
        'FB.ActiveInactive', 'FB.StartStop', 'FB.DynDnyState', 'FB.UpdateState', 'FB.BuildType', 'FB.AutoUpdateMode',
        'FB.UpdateSuccessful', 'FB.AHA.Present', 'FB.AHA.Valid', 'FB.AHA.Mode', 'FB.AHA.State', 'FB.AHA.VentilState',
        'FB.AvmAccessType', 'FB.AccessType', 'FB.Connect', 'FB.ConnectionStatus',
        // bis ca. 0.76 von WAN Common Interface und WAN DSL Link genutzt
        'FB.LinkState'
    ];

    // GUIDs der Darstellungen (IPS_GetPresentations)
    private const GUIDValuePresentation = '{3319437D-7CDE-699D-750A-3C6A3841FA75}';
    private const GUIDEnumeration = '{52D9E126-D7D2-2CBB-5E62-4CF7BA7C5D82}';
    private const GUIDSwitch = '{60AE6B26-B3E2-BDB1-A3A1-BE232940664B}';
    private const GUIDDateTime = '{497C4845-27FA-6E4F-AE37-5D951D3BDBF9}';
    private const GUIDWebContent = '{9DE1D610-5106-97FB-714D-1AADEDF8377A}';

    /**
     * Zahlenwerte: Darstellung => [Suffix, Nachkommastellen, Min, Max]. Min = Max = null: ohne Bereich.
     * Das Suffix ist immer die Einheit des gespeicherten Wertes, das klassische WebFront kennt nur dieses.
     */
    private const Values = [
        self::BitRateKbit  => [' kbit/s', 0, null, null],
        self::BitRateMbit  => [' Mbit/s', 2, null, null],
        self::LinkSpeed    => [' Mbit/s', 0, null, null],
        self::KByteRate    => [' kB/s', 2, null, null],
        self::DataMB       => [' MB', 2, null, null],
        self::DataGB       => [' GB', 2, null, null],
        self::Decibel      => [' dB', 1, null, null],
        self::SignalLevel  => [' dBm', 0, null, null],
        self::OpticalLevel => [' dBm', 2, null, null],
        self::Percent      => [' %', 0, 0, 100],
        self::Load         => [' %', 2, 0, 100],
        self::Temperature  => [' °C', 1, null, null],
        self::Power        => [' W', 1, null, null],
        self::Energy       => [' Wh', 2, null, null],
    ];

    /**
     * Automatische Einheiten: Darstellung => Liste [von, bis, Teiler, Suffix, Nachkommastellen].
     * Der gespeicherte Wert bleibt unverändert, nur die Anzeige wird umgerechnet. Werte außerhalb der
     * Bereiche (z.B. negative) zeigt Symcon mit dem Suffix aus Values.
     */
    private const Scales = [
        self::BitRateKbit => [
            [0, 999, 1, ' kbit/s', 0], [1000, 999999, 1000, ' Mbit/s', 2], [1000000, 2147483647, 1000000, ' Gbit/s', 2]
        ],
        self::BitRateMbit => [
            [0, 1, 0.001, ' kbit/s', 0], [1, 1000, 1, ' Mbit/s', 2], [1000, 1000000000, 1000, ' Gbit/s', 2]
        ],
        self::DataMB => [
            [0, 1024, 1, ' MB', 2], [1024, 1048576, 1024, ' GB', 2], [1048576, 1000000000000, 1048576, ' TB', 2]
        ],
        self::DataGB => [
            [0, 1, 1 / 1024, ' MB', 0], [1, 1024, 1, ' GB', 2], [1024, 1000000000, 1024, ' TB', 2]
        ],
        self::Energy => [
            [0, 1000, 1, ' Wh', 2], [1000, 1000000000000, 1000, ' kWh', 2]
        ],
    ];

    /**
     * Aufzählungen: Darstellung => Liste [Wert, Beschriftung (englisch, wird übersetzt), Farbe oder -1].
     */
    private const Options = [
        self::ActiveInactive => [['active', 'active', -1], ['inactive', 'inactive', -1]],
        self::StartStop      => [['start', 'Start', -1], ['stop', 'Stop', -1]],
        self::DynDNSState    => [
            ['offline', 'offline', -1], ['checking', 'checking', -1], ['updating', 'updating', -1], ['updated', 'updated', -1],
            ['verifying', 'verifying', -1], ['complete', 'complete', -1], ['new-address', 'new address', -1], ['new address', 'new address', -1],
            ['account-disabled', 'account disabled', -1], ['internet-not-connected', 'internet not connected', -1], ['undefined', 'undefined', -1]
        ],
        self::UpdateState => [
            ['Started', 'Started', -1], ['Stopped', 'Stopped', -1], ['Error', 'Error', -1], ['NoUpdate', 'No Update Available', -1],
            ['UpdateAvailable', 'Update Available', -1], ['Unknown', 'Unknown', -1]
        ],
        self::BuildType => [
            ['Release', 'Release', -1], ['Intern', 'Intern', -1], ['Work', 'Work', -1], ['Personal', 'Personal', -1], ['Modified', 'Modified', -1],
            ['Inhaus', 'Inhaus', -1], ['Labor_Beta', 'Labor (Beta)', -1], ['Labor_RC', 'Labor (RC)', -1], ['Labor_DSL', 'Labor (DSL)', -1],
            ['Labor_Phone', 'Labor (Phone)', -1], ['Labor', 'Labor', -1], ['Labor_Test', 'Labor (Test)', -1], ['Labor_Plus', 'Labor (Plus)', -1]
        ],
        // FRITZ!OS 8.25 kennt nur noch all/important/notify, ältere Versionen auch off
        self::AutoUpdateMode   => [['off', 'Off', -1], ['all', 'All', -1], ['important', 'Important', -1], ['notify', 'Notify only', -1]],
        self::UpdateSuccessful => [['unknown', 'Unknown', -1], ['failed', 'Failed', -1], ['succeeded', 'Succeeded', -1]],
        self::AHAPresent       => [['DISCONNECTED', 'disconnected', -1], ['REGISTRERED', 'registrered', -1], ['CONNECTED', 'connected', -1], ['UNKNOWN', 'unknown', -1]],
        self::AHAValid         => [['INVALID', 'invalid', -1], ['VALID', 'valid', -1], ['UNDEFINED', 'undefined', -1]],
        self::AHAMode          => [['AUTO', 'automatic', -1], ['MANUAL', 'manual', -1], ['UNDEFINED', 'undefined', -1]],
        self::AHAState         => [['OFF', 'off', -1], ['ON', 'on', -1], ['TOGGLE', 'toggle', -1]],
        self::AHAVentilState   => [['CLOSED', 'closed', -1], ['OPEN', 'open', -1], ['TEMP', 'temp controlled', -1]],
        self::AvmAccessType    => [
            ['DSL', 'DSL', -1], ['ATA', 'ATA', -1], ['USB-Tethering', 'USB-Tethering', -1], ['Cable', 'Cable', -1], ['LTE', 'LTE', -1],
            ['Serial', 'Serial', -1], ['WLAN', 'WLAN', -1], ['ISDN', 'ISDN', -1], ['IP-Client', 'IP-Client', -1], ['Fiber', 'Fiber', -1], ['Other', 'Other', -1]
        ],
        // GetCommonLinkProperties `NewPhysicalLinkStatus` (Werte laut AVM)
        self::PhysicalLinkStatus => [
            ['Up', 'Up', 0x00ff00], ['Down', 'Down', 0xff0000], ['Initializing', 'Initializing', -1], ['Unavailable', 'Unavailable', -1]
        ],
        self::AccessType => [
            ['DSL', 'DSL', -1], ['Ethernet', 'Ethernet', -1], ['X_AVM-DE_Fiber', 'Fiber', -1], ['X_AVM-DE_UMTS', 'UMTS', -1],
            ['X_AVM-DE_Cable', 'Cable', -1], ['X_AVM-DE_LTE', 'LTE', -1], ['unknown', 'unknown', -1]
        ],
        self::Connect          => [[0, 'Reconnect', 0xff0000]],
        self::ConnectionStatus => [[false, 'Disconnected', 0xff0000], [true, 'Connected', 0x00ff00]],
    ];

    /**
     * Liefert die Parameter einer Darstellung.
     *
     * @param string   $Presentation Konstante dieser Klasse, '' = keine Darstellung.
     * @param int      $VarType      Variablentyp (0 bool, 1 int, 2 float, 3 string).
     * @param bool     $Action       Variable hat eine Aktion (Aufzählungen werden dann zur Auswahl).
     * @param callable $Translate    Übersetzung der Beschriftungen (string): string.
     *
     * @return array|string Darstellung als Array, '' ohne Darstellung.
     *
     * @throws \InvalidArgumentException Unbekannte Darstellung.
     */
    public static function Get(string $Presentation, int $VarType, bool $Action, callable $Translate): array|string
    {
        if ($Presentation === '') {
            return '';
        }
        switch ($Presentation) {
            case self::OnOff:
                // Der Schalter ist nur für Variablen mit Aktion zulässig, sonst Wertanzeige mit An/Aus
                if ($Action) {
                    return ['PRESENTATION' => self::GUIDSwitch];
                }
                $Options = [];
                foreach ([[false, 'Off'], [true, 'On']] as [$Value, $Caption]) {
                    $Options[] = [
                        'Value'              => $Value,
                        'Caption'            => $Translate($Caption),
                        'IconActive'         => false,
                        'IconValue'          => '',
                        'ColorActive'        => false,
                        'ColorValue'         => -1,
                        'ContentColorActive' => false,
                        'ContentColorValue'  => -1
                    ];
                }
                return ['PRESENTATION' => self::GUIDValuePresentation, 'OPTIONS' => json_encode($Options)];
            case self::HTMLBox:
                return ['PRESENTATION' => self::GUIDWebContent];
            case self::TextBox:
                return ['PRESENTATION' => self::GUIDValuePresentation, 'MULTILINE' => true];
            case self::Timestamp:
                return ['PRESENTATION' => self::GUIDDateTime, 'DATE' => 1, 'TIME' => 1];
            case self::Date:
                return ['PRESENTATION' => self::GUIDDateTime, 'DATE' => 1, 'TIME' => 0];
        }
        if (isset(self::Values[$Presentation])) {
            [$Suffix, $Digits, $Min, $Max] = self::Values[$Presentation];
            $Result = ['PRESENTATION' => self::GUIDValuePresentation, 'SUFFIX' => $Suffix];
            if ($VarType === 2) {
                $Result['DIGITS'] = $Digits;
            }
            if ($Min !== null) {
                $Result['MIN'] = $Min;
                $Result['MAX'] = $Max;
            }
            if (isset(self::Scales[$Presentation])) {
                $Result['INTERVALS_ACTIVE'] = true;
                $Result['INTERVALS'] = json_encode(array_map([self::class, 'Interval'], self::Scales[$Presentation]));
            }
            return $Result;
        }
        if (isset(self::Options[$Presentation])) {
            $Options = [];
            foreach (self::Options[$Presentation] as [$Value, $Caption, $Color]) {
                if ($Action) {
                    $Options[] = [
                        'Value'      => $Value,
                        'Caption'    => $Translate($Caption),
                        'IconActive' => false,
                        'IconValue'  => '',
                        'Color'      => $Color
                    ];
                } else {
                    $Options[] = [
                        'Value'              => $Value,
                        'Caption'            => $Translate($Caption),
                        'IconActive'         => false,
                        'IconValue'          => '',
                        'ColorActive'        => $Color !== -1,
                        'ColorValue'         => $Color,
                        'ContentColorActive' => false,
                        'ContentColorValue'  => -1
                    ];
                }
            }
            return [
                'PRESENTATION' => $Action ? self::GUIDEnumeration : self::GUIDValuePresentation,
                'OPTIONS'      => json_encode($Options)
            ];
        }
        throw new \InvalidArgumentException('Unknown presentation: ' . $Presentation);
    }

    /**
     * Alle Darstellungen (für Tests).
     *
     * @return string[]
     */
    public static function Known(): array
    {
        return array_merge(
            [self::OnOff, self::HTMLBox, self::TextBox, self::Timestamp, self::Date],
            array_keys(self::Values),
            array_keys(self::Options)
        );
    }

    /**
     * Beschriftungen einer Aufzählung (für Tests der Übersetzungen).
     *
     * @return string[]
     */
    public static function Captions(string $Presentation): array
    {
        return array_map(fn ($Option) => $Option[1], self::Options[$Presentation] ?? []);
    }

    /**
     * Intervall der Wertanzeige mit eigener Einheit. Alle Felder müssen gesetzt sein.
     *
     * @param array $Scale [von, bis, Teiler, Suffix, Nachkommastellen]
     */
    private static function Interval(array $Scale): array
    {
        [$Min, $Max, $Factor, $Suffix, $Digits] = $Scale;
        return [
            'IntervalMinValue'   => $Min,
            'IntervalMaxValue'   => $Max,
            'ConversionFactor'   => $Factor,
            'ConstantActive'     => false,
            'ConstantValue'      => '',
            'DigitsActive'       => true,
            'DigitsValue'        => $Digits,
            'IconActive'         => false,
            'IconValue'          => '',
            'PrefixActive'       => false,
            'PrefixValue'        => '',
            'SuffixActive'       => true,
            'SuffixValue'        => $Suffix,
            'ColorActive'        => false,
            'ColorValue'         => -1,
            'ContentColorActive' => false,
            'ContentColorValue'  => -1
        ];
    }
}

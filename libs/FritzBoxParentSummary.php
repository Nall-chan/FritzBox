<?php

declare(strict_types=1);

namespace FritzBox;

/**
 * Zusammenfassung der Konfiguratoren: zeigt den Host der verbundenen FritzBox IO.
 * Die nutzende Klasse benötigt den BufferHelper und initialisiert SummaryParentID in Create.
 *
 * @property int $SummaryParentID IO, deren Einstellungen beobachtet werden
 */
trait ParentSummary
{
    /**
     * Beobachtet die verbundene IO und setzt die Zusammenfassung. Erst ab KR_READY aufrufen.
     */
    protected function UpdateParentSummary(): void
    {
        $ParentID = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $OldParentID = $this->SummaryParentID;
        if ($OldParentID != $ParentID) {
            if ($OldParentID > 0) {
                $this->UnregisterMessage($OldParentID, IM_CHANGESETTINGS);
                $this->UnregisterMessage($OldParentID, IM_CHANGESTATUS);
            }
            $this->SummaryParentID = $ParentID;
        }
        $Host = '';
        if (($ParentID > 0) && IPS_InstanceExists($ParentID)) {
            $this->RegisterMessage($ParentID, IM_CHANGESETTINGS);
            $this->RegisterMessage($ParentID, IM_CHANGESTATUS);
            // Beim Neuladen der Library ist die IO evtl. noch nicht erstellt (InstanceInterface is not available).
            // Die Zusammenfassung bleibt dann unverändert, der Statuswechsel der IO löst die Aktualisierung aus.
            $URL = @IPS_GetProperty($ParentID, \FritzBox\IO\Property::Host);
            if (!is_string($URL)) {
                return;
            }
            $Host = (string) parse_url($URL, PHP_URL_HOST);
        }
        $this->SetSummary($Host);
    }

    /**
     * Aktualisiert die Zusammenfassung, wenn die IO gewechselt oder ihre Einstellungen geändert wurden.
     */
    protected function ParentSummaryMessageSink(int $SenderID, int $Message): void
    {
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        switch ($Message) {
            case FM_CONNECT:
            case FM_DISCONNECT:
                $this->UpdateParentSummary();
                break;
            case IM_CHANGESETTINGS:
            case IM_CHANGESTATUS:
                if ($SenderID == $this->SummaryParentID) {
                    $this->UpdateParentSummary();
                }
                break;
        }
    }
}

<?php

declare(strict_types=1);

class ShutterControl extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();

        // Eigenschaften (Aktor-Auswahl und Zielinstanzen/-variablen)
        $this->RegisterPropertyString('ActorType', 'hmip_broll_2');
        $this->RegisterPropertyInteger('HmInstanceID', 0);
        $this->RegisterPropertyInteger('HmLevelVariableID', 0);
        $this->RegisterPropertyInteger('Z2MInstanceID', 0);
        $this->RegisterPropertyInteger('Z2MPositionVariableID', 0);
        $this->RegisterPropertyInteger('Z2MStopPosition', 50);
        $this->RegisterPropertyInteger('DefaultStep', 25);
        $this->RegisterPropertyBoolean('InvertPosition', false);

        // Interne Statusvariable (0 = geschlossen, 100 = offen)
        $this->RegisterVariableInteger('Position', $this->Translate('Position'), '~Intensity.100', 10);
        $this->EnableAction('Position');

        // Kachel-Visualisierung (HTML-SDK)
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        // Bestehende Referenzen und Nachrichten sauber zurücksetzen
        foreach ($this->GetReferenceList() as $referenceID) {
            $this->UnregisterReference($referenceID);
        }
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }

        $syncVarID = $this->GetSyncVariableID();
        if ($syncVarID > 0 && IPS_VariableExists($syncVarID)) {
            $this->RegisterReference($syncVarID);
            $this->RegisterMessage($syncVarID, VM_UPDATE);
            $this->SyncFromActorVariable($syncVarID);
        }

        $this->PushVisualizationState();
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === VM_UPDATE && $SenderID === $this->GetSyncVariableID()) {
            $this->SyncFromActorVariable($SenderID);
            $this->PushVisualizationState();
        }
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($Ident === 'Position') {
            $this->SetPosition((int) $Value);
            return;
        }

        throw new Exception('Invalid Ident: ' . $Ident);
    }

    public function ReceiveData(string $JSONString): string
    {
        $data = json_decode($JSONString, true);
        if (!is_array($data)) {
            return '';
        }

        $rawPayload = $data['Buffer'] ?? $data['payload'] ?? $data;
        if (is_string($rawPayload)) {
            $this->HandleVisualizationPayload($rawPayload);
        } elseif (is_array($rawPayload)) {
            $json = json_encode($rawPayload, JSON_THROW_ON_ERROR);
            $this->HandleVisualizationPayload($json);
        }

        return '';
    }

    public function GetVisualizationTile(): string
    {
        $path = __DIR__ . '/module.html';
        if (!is_file($path)) {
            return '';
        }

        $html = file_get_contents($path);
        return $html === false ? '' : $html;
    }

    public function MoveUp(): void
    {
        $this->SetPosition(100);
    }

    public function MoveDown(): void
    {
        $this->SetPosition(0);
    }

    public function Stop(): void
    {
        $actorType = $this->ReadPropertyString('ActorType');

        if ($actorType === 'hmip_broll_2') {
            $instanceID = $this->ReadPropertyInteger('HmInstanceID');
            if ($instanceID > 0 && IPS_InstanceExists($instanceID) && function_exists('HM_WriteValueBoolean')) {
                HM_WriteValueBoolean($instanceID, 'STOP', true);
            }
            return;
        }

        if ($actorType === 'iluminize_5128_10') {
            $instanceID = $this->ReadPropertyInteger('Z2MInstanceID');
            $stopPos = max(0, min(100, $this->ReadPropertyInteger('Z2MStopPosition')));
            if ($instanceID > 0 && IPS_InstanceExists($instanceID) && function_exists('Z2M_WriteValueInteger')) {
                Z2M_WriteValueInteger($instanceID, 'position', $stopPos);
            }
        }
    }

    public function SetPosition(int $Position): void
    {
        $position = max(0, min(100, $Position));
        $this->SetValue('Position', $position);

        $actorPosition = $this->ReadPropertyBoolean('InvertPosition') ? (100 - $position) : $position;
        $actorType = $this->ReadPropertyString('ActorType');

        if ($actorType === 'hmip_broll_2') {
            $this->SendHmIPBroll2Position($actorPosition);
        } elseif ($actorType === 'iluminize_5128_10') {
            $this->SendIluminizePosition($actorPosition);
        }

        $this->PushVisualizationState();
    }

    private function HandleVisualizationPayload(string $Payload): void
    {
        $msg = json_decode($Payload, true);
        if (!is_array($msg) || !isset($msg['type'])) {
            return;
        }

        if ($msg['type'] === 'setPosition' && isset($msg['value'])) {
            $this->SetPosition((int) $msg['value']);
            return;
        }

        if ($msg['type'] === 'command' && isset($msg['command'])) {
            match ($msg['command']) {
                'up'    => $this->MoveUp(),
                'down'  => $this->MoveDown(),
                'stop'  => $this->Stop(),
                default => null,
            };
        }
    }

    private function SendHmIPBroll2Position(int $Percent): void
    {
        $instanceID = $this->ReadPropertyInteger('HmInstanceID');
        if ($instanceID <= 0 || !IPS_InstanceExists($instanceID)) {
            return;
        }

        $level = max(0.0, min(1.0, $Percent / 100.0));
        if (function_exists('HM_WriteValueFloat')) {
            HM_WriteValueFloat($instanceID, 'LEVEL', $level);
        }
    }

    private function SendIluminizePosition(int $Percent): void
    {
        $instanceID = $this->ReadPropertyInteger('Z2MInstanceID');
        if ($instanceID <= 0 || !IPS_InstanceExists($instanceID)) {
            return;
        }

        if (function_exists('Z2M_WriteValueInteger')) {
            Z2M_WriteValueInteger($instanceID, 'position', $Percent);
        }
    }

    private function GetSyncVariableID(): int
    {
        return match ($this->ReadPropertyString('ActorType')) {
            'iluminize_5128_10' => $this->ReadPropertyInteger('Z2MPositionVariableID'),
            default              => $this->ReadPropertyInteger('HmLevelVariableID'),
        };
    }

    private function SyncFromActorVariable(int $VariableID): void
    {
        $raw = GetValue($VariableID);
        if (!is_numeric($raw)) {
            return;
        }

        $percent = match ($this->ReadPropertyString('ActorType')) {
            'iluminize_5128_10' => (int) round((float) $raw),
            default              => (int) round(((float) $raw) * 100.0),
        };

        $percent = max(0, min(100, $percent));
        if ($this->ReadPropertyBoolean('InvertPosition')) {
            $percent = 100 - $percent;
        }

        $this->SetValue('Position', $percent);
    }

    private function PushVisualizationState(): void
    {
        $payload = [
            'position'   => (int) $this->GetValue('Position'),
            'step'       => $this->ReadPropertyInteger('DefaultStep'),
            'actorType'  => $this->ReadPropertyString('ActorType'),
            'instanceID' => $this->InstanceID,
        ];

        $this->UpdateVisualizationValue(json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
<?php

declare(strict_types=1);

class ShutterControl extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();

        // Eigenschaften
        $this->RegisterPropertyInteger('PositionVariableID', 0);
        $this->RegisterPropertyInteger('ActionScriptID', 0);
        $this->RegisterPropertyInteger('DefaultStep', 25);
        $this->RegisterPropertyBoolean('InvertPosition', false);

        // Interne Statusvariablen
        $this->RegisterVariableInteger('Position', $this->Translate('Position'), '~Intensity.100', 10);
        $this->EnableAction('Position');

        // HTML-SDK Kachel-Darstellung aktivieren (9.1: 1 = HTML, 2 = HTML + Fullscreen)
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        // Alte Referenzen entfernen und Zielvariable registrieren
        foreach ($this->GetReferenceList() as $referenceID) {
            $this->UnregisterReference($referenceID);
        }

        $targetID = $this->ReadPropertyInteger('PositionVariableID');
        if ($targetID > 0 && IPS_VariableExists($targetID)) {
            $this->RegisterReference($targetID);
            $this->RegisterMessage($targetID, VM_UPDATE);
            $this->SyncFromTargetVariable($targetID);
        }

        $this->UpdateVisualizationValue();
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === VM_UPDATE && $SenderID === $this->ReadPropertyInteger('PositionVariableID')) {
            $this->SyncFromTargetVariable($SenderID);
            $this->UpdateVisualizationValue();
        }
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case 'Position':
                $this->SetPosition((int) $Value);
                break;
            default:
                throw new Exception('Invalid Ident: ' . $Ident);
        }
    }

    public function GetVisualizationTile(): string
    {
        $html = file_get_contents(__DIR__ . '/module.html');
        if ($html === false) {
            return '';
        }
        return $html;
    }

    // Öffentliche Modul-Funktionen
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
        $this->SendCommand('stop', $this->GetValue('Position'));
    }

    public function SetPosition(int $Position): void
    {
        $position = max(0, min(100, $Position));
        $this->SetValue('Position', $position);
        $this->SendCommand('position', $position);
        $this->UpdateVisualizationValue();
    }

    private function SyncFromTargetVariable(int $VariableID): void
    {
        $raw = GetValue($VariableID);
        if (!is_numeric($raw)) {
            return;
        }

        $value = (int) round((float) $raw);
        $value = max(0, min(100, $value));

        if ($this->ReadPropertyBoolean('InvertPosition')) {
            $value = 100 - $value;
        }

        $this->SetValue('Position', $value);
    }

    private function SendCommand(string $Command, int $Position): void
    {
        $targetID = $this->ReadPropertyInteger('PositionVariableID');
        $outputPosition = $this->ReadPropertyBoolean('InvertPosition') ? (100 - $Position) : $Position;

        if ($targetID > 0 && IPS_VariableExists($targetID)) {
            if ($Command !== 'stop') {
                RequestAction($targetID, $outputPosition);
            }
        }

        $scriptID = $this->ReadPropertyInteger('ActionScriptID');
        if ($scriptID > 0 && IPS_ScriptExists($scriptID)) {
            IPS_RunScriptEx($scriptID, [
                'SENDER'   => 'ShutterControl',
                'COMMAND'  => $Command,
                'POSITION' => $outputPosition,
            ]);
        }
    }

    private function UpdateVisualizationValue(): void
    {
        $targetID = $this->ReadPropertyInteger('PositionVariableID');
        $payload = [
            'position'   => (int) $this->GetValue('Position'),
            'step'       => $this->ReadPropertyInteger('DefaultStep'),
            'hasTarget'  => ($targetID > 0 && IPS_VariableExists($targetID)),
            'instanceID' => $this->InstanceID,
        ];

        $this->UpdateVisualizationValueJson(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function UpdateVisualizationValueJson(string $JSON): void
    {
        // In Symcon HTML-SDK wird der Payload über UpdateVisualizationValue an die Kachel gesendet
        $this->UpdateVisualizationValue($JSON);
    }
}

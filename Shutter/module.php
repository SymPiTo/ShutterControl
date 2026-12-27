<?php

declare(strict_types=1);

enum ShutterVendor: string
{
    case Homematic = 'homematic';
    case Zigbee = 'zigbee';
}

// Innerhalb von ShutterControl (IPSModuleStrict):

private function GetActiveVendor(): ShutterVendor
{
    return ShutterVendor::tryFrom($this->ReadPropertyString('Vendor')) ?? ShutterVendor::Homematic;
}

private function GetTargetPositionVariableID(): int
{
    return match ($this->GetActiveVendor()) {
        ShutterVendor::Homematic => $this->ReadPropertyInteger('LevelVariableID'),
        ShutterVendor::Zigbee    => $this->ReadPropertyInteger('ZigbeePositionVariableID'),
    };
}

private function SyncFromTargetVariable(int $VariableID): void
{
    if (!IPS_VariableExists($VariableID)) {
        return;
    }

    $raw = GetValue($VariableID);
    if (!is_numeric($raw)) {
        return;
    }

    $percent = match ($this->GetActiveVendor()) {
        // Homematic LEVEL: 0.0 (zu) .. 1.0 (offen) -> 0..100 %
        ShutterVendor::Homematic => (int) round(((float) $raw) * 100.0),
        // Zigbee position: 0..100 %
        ShutterVendor::Zigbee    => (int) round((float) $raw),
    };

    $percent = max(0, min(100, $percent));
    if ($this->ReadPropertyBoolean('InvertPosition')) {
        $percent = 100 - $percent;
    }

    $this->SetValue('Position', $percent);
}

private function DispatchMove(string $Direction): void
{
    $targetPercent = match ($Direction) {
        'up'   => 100,
        'down' => 0,
        default => throw new InvalidArgumentException('Invalid direction: ' . $Direction),
    };

    $this->SetValue('Position', $targetPercent);

    $vendor = $this->GetActiveVendor();
    $actorValue = $this->ReadPropertyBoolean('InvertPosition') ? (100 - $targetPercent) : $targetPercent;

    if ($vendor === ShutterVendor::Homematic) {
        $this->SendHomematicPosition($actorValue);
    } else {
        $this->SendZigbeeCommand($Direction === 'up' ? 'OPEN' : 'CLOSE', $actorValue);
    }

    $this->UpdateVisualizationValue();
}

private function DispatchPosition(int $Percent): void
{
    $clamped = max(0, min(100, $Percent));
    $this->SetValue('Position', $clamped);

    $actorValue = $this->ReadPropertyBoolean('InvertPosition') ? (100 - $clamped) : $clamped;

    if ($this->GetActiveVendor() === ShutterVendor::Homematic) {
        $this->SendHomematicPosition($actorValue);
    } else {
        $this->SendZigbeePosition($actorValue);
    }

    $this->UpdateVisualizationValue();
}

private function DispatchStop(): void
{
    if ($this->GetActiveVendor() === ShutterVendor::Homematic) {
        $stopVarID = $this->ReadPropertyInteger('HmStopVariableID');
        if ($stopVarID > 0 && IPS_VariableExists($stopVarID)) {
            RequestAction($stopVarID, true);
        }
        $this->RunFallbackScript('STOP', null);
    } else {
        $stateVarID = $this->ReadPropertyInteger('ZigbeeStateVariableID');
        if ($stateVarID > 0 && IPS_VariableExists($stateVarID)) {
            RequestAction($stateVarID, 'STOP');
        }
        $this->RunFallbackScript('STOP', null);
    }
}

private function SendHomematicPosition(int $Percent): void
{
    $levelVarID = $this->ReadPropertyInteger('LevelVariableID');
    $level = $Percent / 100.0; // 0.0 .. 1.0

    if ($levelVarID > 0 && IPS_VariableExists($levelVarID)) {
        RequestAction($levelVarID, $level);
    }
    $this->RunFallbackScript('LEVEL', $level);
}

private function SendZigbeePosition(int $Percent): void
{
    $posVarID = $this->ReadPropertyInteger('ZigbeePositionVariableID');
    if ($posVarID > 0 && IPS_VariableExists($posVarID)) {
        RequestAction($posVarID, $Percent);
    }
    $this->RunFallbackScript('POSITION', $Percent);
}

private function SendZigbeeCommand(string $State, int $Percent): void
{
    $stateVarID = $this->ReadPropertyInteger('ZigbeeStateVariableID');
    if ($stateVarID > 0 && IPS_VariableExists($stateVarID)) {
        RequestAction($stateVarID, $State);
    } else {
        $this->SendZigbeePosition($Percent);
    }
    $this->RunFallbackScript($State, $Percent);
}

private function RunFallbackScript(string $Command, mixed $Value): void
{
    $scriptID = $this->ReadPropertyInteger('FallbackScriptID');
    if ($scriptID > 0 && IPS_ScriptExists($scriptID)) {
        IPS_RunScriptEx($scriptID, [
            'SENDER'  => 'ShutterControl',
            'VENDOR'  => $this->GetActiveVendor()->value,
            'COMMAND' => $Command,
            'VALUE'   => $Value,
        ]);
    }
}

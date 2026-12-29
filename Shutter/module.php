<?php

declare(strict_types=1);

class ShutterControl extends IPSModuleStrict
{
    private const SCHEDULE_IDENT = 'AutoSchedule';
    private const BUTTON_DEBOUNCE_SEC = 0.25;

    /** @var array<string, mixed>|null */
    private ?array $cachedContext = null;

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('ActorType', 'hmip_broll_2');
        $this->RegisterPropertyInteger('HmInstanceID', 0);
        $this->RegisterPropertyInteger('HmLevelVariableID', 0);
        $this->RegisterPropertyInteger('Z2MInstanceID', 0);
        $this->RegisterPropertyInteger('Z2MPositionVariableID', 0);
        $this->RegisterPropertyInteger('Z2MStopPosition', 50);
        $this->RegisterPropertyInteger('Z2MRuntimeUpSec', 35);
        $this->RegisterPropertyInteger('Z2MRuntimeDownSec', 35);
        $this->RegisterPropertyBoolean('Z2MUseCalculatedPosition', true);

        $this->RegisterPropertyInteger('ButtonUpVarID', 0);
        $this->RegisterPropertyString('ButtonUpValue', '1_single');
        $this->RegisterPropertyInteger('ButtonDownVarID', 0);
        $this->RegisterPropertyString('ButtonDownValue', '2_single');
        $this->RegisterPropertyBoolean('ButtonStopOnRepeat', true);

        $this->RegisterPropertyInteger('DefaultStep', 25);
        $this->RegisterPropertyBoolean('InvertPosition', false);
        $this->RegisterPropertyBoolean('EnableMessageSink', true);
        $this->RegisterPropertyBoolean('AutoEnabled', false);
        $this->RegisterPropertyString('AutoMode', 'schedule'); // schedule | sun

        $this->RegisterPropertyString('SunMode', 'off');
        $this->RegisterPropertyInteger('SunriseVariableID', 0);
        $this->RegisterPropertyInteger('SunriseOffsetMinutes', 0);
        $this->RegisterPropertyInteger('SunsetVariableID', 0);
        $this->RegisterPropertyInteger('SunsetOffsetMinutes', 0);

        $this->RegisterAttributeInteger('VisualizationType', 1);
        $this->RegisterAttributeBoolean('AutoEnabled', false);
        $this->RegisterAttributeString('AutoMode', 'schedule');
        $this->RegisterAttributeString('LastSunTrigger', '');
        $this->RegisterAttributeString('LastSunPhase', '');
        $this->RegisterAttributeString('LastSunFiredDate', '');

        $this->RegisterAttributeBoolean('Moving', false);
        $this->RegisterAttributeString('MoveDirection', 'none'); // none | up | down
        $this->RegisterAttributeFloat('MoveStartPos', 0.0);
        $this->RegisterAttributeInteger('MoveTargetPos', 0);
        $this->RegisterAttributeFloat('MoveStartedAtMicro', 0.0);
        $this->RegisterAttributeBoolean('IgnoreNextStopEcho', false);
        $this->RegisterAttributeFloat('LastButtonHandledAtMicro', 0.0);
        $this->RegisterAttributeFloat('LastStopMicro', 0.0);
        $this->RegisterAttributeString('CachedScheduleJson', '');

        $this->RegisterVariableInteger('Position', $this->Translate('Position'), '~Shutter', 1);
        $this->EnableAction('Position');

        $this->RegisterVariableInteger('AutoMode', $this->Translate('Automatik-Modus'), '', 2);
        $this->EnableAction('AutoMode');

        $this->RegisterTimer('SunTimer', 0, 'SHC_CheckSunSchedule($_IPS[\'TARGET\']);');
        $this->RegisterTimer('MotionTimer', 0, 'SHC_UpdateMotion($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->cachedContext = null;

        $this->SetVisualizationType($this->ReadAttributeInteger('VisualizationType'));

        $this->UnregisterAllMessageSinks();

        $syncVarID = $this->GetSyncVariableID();
        if ($this->ReadPropertyBoolean('EnableMessageSink') && $syncVarID > 0 && IPS_VariableExists($syncVarID)) {
            $this->RegisterMessage($syncVarID, VM_UPDATE);
        }

        $buttonUpVarID = $this->ReadPropertyInteger('ButtonUpVarID');
        if ($buttonUpVarID > 0 && IPS_VariableExists($buttonUpVarID)) {
            $this->RegisterMessage($buttonUpVarID, VM_UPDATE);
        }

        $buttonDownVarID = $this->ReadPropertyInteger('ButtonDownVarID');
        if ($buttonDownVarID > 0 && IPS_VariableExists($buttonDownVarID) && $buttonDownVarID !== $buttonUpVarID) {
            $this->RegisterMessage($buttonDownVarID, VM_UPDATE);
        }

        if ($syncVarID > 0 && IPS_VariableExists($syncVarID)) {
            $this->SyncFromActorVariable($syncVarID, true);
        }

        $autoEnabled = $this->ReadPropertyBoolean('AutoEnabled');
        $autoMode = $this->NormalizeAutoMode($this->ReadPropertyString('AutoMode'));
        $this->WriteAttributeBoolean('AutoEnabled', $autoEnabled);
        $this->WriteAttributeString('AutoMode', $autoMode);

        $this->EnsureAutoModeProfileAndVariable($autoMode);

        $eventID = $this->EnsureScheduleEvent();
        if ($eventID > 0 && IPS_EventExists($eventID)) {
            $scheduleActive = $autoEnabled && ($autoMode === 'schedule');
            IPS_SetEventActive($eventID, $scheduleActive);
            $this->RegisterMessage($eventID, VM_UPDATE);
        }

        if (!$this->IsSunModeActive($this->ReadPropertyString('SunMode'))) {
            $this->WriteAttributeString('LastSunPhase', '');
        }

        $this->UpdateAutomationStates();
        $this->RefreshScheduleCache($eventID);
        $this->PushVisualizationState(true);
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message !== VM_UPDATE) {
            return;
        }

        $this->cachedContext = null;

        $buttonUpVarID = $this->ReadPropertyInteger('ButtonUpVarID');
        $buttonDownVarID = $this->ReadPropertyInteger('ButtonDownVarID');

        if (($buttonUpVarID > 0 && $SenderID === $buttonUpVarID) || ($buttonDownVarID > 0 && $SenderID === $buttonDownVarID)) {
            $this->HandleButtonVariableUpdate($SenderID, $Data);
            return;
        }

        $syncVarID = $this->GetSyncVariableID();
        if ($syncVarID > 0 && $SenderID === $syncVarID) {
            $changed = $this->SyncFromActorVariable($syncVarID, false);
            if ($changed) {
                $this->PushVisualizationState(false);
            }
            return;
        }

        $eventID = @IPS_GetObjectIDByIdent(self::SCHEDULE_IDENT, $this->InstanceID) ?: 0;
        if ($eventID > 0 && $SenderID === $eventID) {
            $event = IPS_GetEvent($eventID);
            $active = (bool) ($event['EventActive'] ?? false);
            if ($active && $this->ReadAttributeString('AutoMode') !== 'schedule') {
                $this->WriteAttributeString('AutoMode', 'schedule');
                $this->WriteAttributeBoolean('AutoEnabled', true);
                $this->SyncAutoModeVariable('schedule');
                $this->UpdateSunTimerState();
            }
            $this->RefreshScheduleCache($eventID);
            $this->PushVisualizationState(true);
        }
    }

    public function UpdateMotion(): void
    {
        $this->cachedContext = null;

        if (!$this->ReadAttributeBoolean('Moving')) {
            $this->SetTimerInterval('MotionTimer', 0);
            return;
        }

        $calcPos = $this->CalculateCurrentPosition();
        $target = $this->ReadAttributeInteger('MoveTargetPos');
        $dir = $this->ReadAttributeString('MoveDirection');

        $reached = ($dir === 'up' && $calcPos >= $target) || ($dir === 'down' && $calcPos <= $target);
        if ($reached) {
            $ctx = $this->GetActorContext();
            $this->SetValue('Position', $target);
            $this->SetMoving(false, 'none');
            $this->SetTimerInterval('MotionTimer', 0);

            if ($ctx['isZigbeeCalc'] && $target > 0 && $target < 100) {
                $this->Stop();
                return;
            }

            $this->PushVisualizationState(false);
            return;
        }

        $runtime = $this->GetRuntimeForDirection($dir);
        $remainingSec = max(0.25, abs($target - $calcPos) / 100.0 * $runtime);
        $this->SetTimerInterval('MotionTimer', (int) round($remainingSec * 1000));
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

    public function RequestAction(string $Ident, mixed $Value): void
    {
        $this->cachedContext = null;
        $this->SendDebug('RequestAction', $Ident . ' = ' . json_encode($Value), 0);

        switch ($Ident) {
            case 'Position':
                $this->SetPosition((int) $Value);
                return;

            case 'Stop':
                $this->Stop();
                return;

            case 'Command':
                $cmd = strtolower(trim((string) $Value));
                switch ($cmd) {
                    case 'up':
                        $this->MoveUp();
                        return;
                    case 'down':
                        $this->MoveDown();
                        return;
                    case 'stop':
                        $this->Stop();
                        return;
                    default:
                        $this->SendDebug('RequestAction', 'Unbekannter Command: ' . $cmd, 0);
                        return;
                }

            case 'AutoEnabled':
                $enabled = filter_var($Value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                $enabled = $enabled ?? ((int) $Value !== 0);
                $this->SetAutoEnabled($enabled);
                return;

            case 'AutoMode':
                if (is_int($Value) || is_bool($Value) || (is_string($Value) && is_numeric(trim($Value)))) {
                    $mode = ((int) $Value === 1) ? 'sun' : 'schedule';
                } else {
                    $mode = (string) $Value;
                }
                $this->SetAutoMode($mode);
                return;

            case 'Sync':
                $this->RefreshActorPosition(true, true);
                return;

            default:
                $this->SendDebug('RequestAction', 'Unbekannter Ident: ' . $Ident, 0);
        }
    }

    public function SetAutoEnabled(bool $Enabled): void
    {
        $this->WriteAttributeBoolean('AutoEnabled', $Enabled);
        $this->UpdateAutomationStates();
        $this->SendDebug('Auto', 'Automatik ' . ($Enabled ? 'aktiviert' : 'deaktiviert'), 0);
        $this->PushVisualizationState(false);
    }

    public function SetAutoMode(string $Mode): void
    {
        $normalized = $this->NormalizeAutoMode($Mode);
        $this->WriteAttributeString('AutoMode', $normalized);
        $this->SyncAutoModeVariable($normalized);
        $this->UpdateAutomationStates();
        $this->SendDebug('Auto', 'Automatik-Modus -> ' . $normalized, 0);
        $this->PushVisualizationState(false);
    }

    public function CheckSunSchedule(): void
    {
        $this->cachedContext = null;
        $mode = $this->ReadPropertyString('SunMode');
        if (!$this->IsSunModeActive($mode) || !$this->IsAutoEnabled() || $this->GetAutoMode() !== 'sun') {
            $this->SetTimerInterval('SunTimer', 0);
            return;
        }

        $now = time();
        $today = date('Y-m-d', $now);

        $sunriseVarID = $this->ReadPropertyInteger('SunriseVariableID');
        $sunriseOffset = $this->ReadPropertyInteger('SunriseOffsetMinutes');
        $sunsetVarID = $this->ReadPropertyInteger('SunsetVariableID');
        $sunsetOffset = $this->ReadPropertyInteger('SunsetOffsetMinutes');

        $targetUp = ($mode === 'up' || $mode === 'both')
            ? $this->ResolveSunTimestamp($sunriseVarID, $sunriseOffset, $now)
            : null;

        $targetDown = ($mode === 'down' || $mode === 'both')
            ? $this->ResolveSunTimestamp($sunsetVarID, $sunsetOffset, $now)
            : null;

        $dueUp = $targetUp !== null && $now >= $targetUp;
        $dueDown = $targetDown !== null && $now >= $targetDown;

        $firedUpToday = $this->HasSunFiredToday($today, 'up');
        $firedDownToday = $this->HasSunFiredToday($today, 'down');

        $phaseChanged = false;

        if ($mode === 'both') {
            if ($dueUp && $dueDown) {
                $latestPhase = ($targetDown >= $targetUp) ? 'down' : 'up';

                if ($latestPhase === 'down') {
                    if (!$firedDownToday) {
                        $this->MarkSunFiredToday($today, 'down');
                        $this->WriteAttributeString('LastSunPhase', 'down');
                        $phaseChanged = true;
                        $this->SendDebug('Sun', sprintf('Ausloesen ZU (Ziel %s, Offset %+d min)', date('H:i', $targetDown), $sunsetOffset), 0);
                        $this->MoveDown();
                    } elseif ($this->ReadAttributeString('LastSunPhase') !== 'down') {
                        $this->WriteAttributeString('LastSunPhase', 'down');
                        $phaseChanged = true;
                    }
                } else {
                    if (!$firedUpToday) {
                        $this->MarkSunFiredToday($today, 'up');
                        $this->WriteAttributeString('LastSunPhase', 'up');
                        $phaseChanged = true;
                        $this->SendDebug('Sun', sprintf('Ausloesen AUF (Ziel %s, Offset %+d min)', date('H:i', $targetUp), $sunriseOffset), 0);
                        $this->MoveUp();
                    } elseif ($this->ReadAttributeString('LastSunPhase') !== 'up') {
                        $this->WriteAttributeString('LastSunPhase', 'up');
                        $phaseChanged = true;
                    }
                }
            } elseif ($dueUp && !$firedUpToday) {
                $this->MarkSunFiredToday($today, 'up');
                $this->WriteAttributeString('LastSunPhase', 'up');
                $phaseChanged = true;
                $this->SendDebug('Sun', sprintf('Ausloesen AUF (Ziel %s, Offset %+d min)', date('H:i', $targetUp), $sunriseOffset), 0);
                $this->MoveUp();
            } elseif ($dueDown && !$firedDownToday) {
                $this->MarkSunFiredToday($today, 'down');
                $this->WriteAttributeString('LastSunPhase', 'down');
                $phaseChanged = true;
                $this->SendDebug('Sun', sprintf('Ausloesen ZU (Ziel %s, Offset %+d min)', date('H:i', $targetDown), $sunsetOffset), 0);
                $this->MoveDown();
            }
        } elseif ($mode === 'up') {
            if ($dueUp && !$firedUpToday) {
                $this->MarkSunFiredToday($today, 'up');
                $this->WriteAttributeString('LastSunPhase', 'up');
                $phaseChanged = true;
                $this->SendDebug('Sun', sprintf('Ausloesen AUF (Ziel %s, Offset %+d min)', date('H:i', $targetUp), $sunriseOffset), 0);
                $this->MoveUp();
            } elseif ($dueUp && $this->ReadAttributeString('LastSunPhase') !== 'up') {
                $this->WriteAttributeString('LastSunPhase', 'up');
                $phaseChanged = true;
            }
        } elseif ($mode === 'down') {
            if ($dueDown && !$firedDownToday) {
                $this->MarkSunFiredToday($today, 'down');
                $this->WriteAttributeString('LastSunPhase', 'down');
                $phaseChanged = true;
                $this->SendDebug('Sun', sprintf('Ausloesen ZU (Ziel %s, Offset %+d min)', date('H:i', $targetDown), $sunsetOffset), 0);
                $this->MoveDown();
            } elseif ($dueDown && $this->ReadAttributeString('LastSunPhase') !== 'down') {
                $this->WriteAttributeString('LastSunPhase', 'down');
                $phaseChanged = true;
            }
        }

        if ($phaseChanged) {
            $this->PushVisualizationState(false);
        }
    }

    public function MoveUp(): void
    {
        $this->cachedContext = null;
        $this->BeginMotion(100, 'up');
        $this->PushVisualizationState(false);
        $this->DispatchPositionToActor(100, false);
    }

    public function MoveDown(): void
    {
        $this->cachedContext = null;
        $this->BeginMotion(0, 'down');
        $this->PushVisualizationState(false);
        $this->DispatchPositionToActor(0, false);
    }

    public function Stop(): void
    {
        $ctx = $this->GetActorContext();
        $isZigbee = $ctx['isZigbee'];
        $useCalc = $ctx['isZigbeeCalc'];

        $stoppedPos = $useCalc
            ? (int) round(max(0.0, min(100.0, $this->CalculateCurrentPosition())))
            : (int) $this->GetValue('Position');

        $this->WriteAttributeFloat('LastStopMicro', microtime(true));
        $this->SetMoving(false, 'none');
        $this->SetTimerInterval('MotionTimer', 0);

        if ($useCalc) {
            $this->WriteAttributeBoolean('IgnoreNextStopEcho', true);
            $this->SetValue('Position', $stoppedPos);
        }

        $this->PushVisualizationState(false);

        if ($isZigbee) {
            $instanceID = $this->ReadPropertyInteger('Z2MInstanceID');
            $stopValue = $this->ReadPropertyInteger('Z2MStopPosition');
            $property = $this->ResolveZ2MPropertyIdent();
            if ($instanceID > 0 && IPS_InstanceExists($instanceID) && function_exists('Z2M_WriteValueInteger')) {
                $ok = Z2M_WriteValueInteger($instanceID, $property, $stopValue);
                $this->SendDebug('Z2M Stop', sprintf('%s=%d -> %s (pos=%d%%)', $property, $stopValue, $ok ? 'OK' : 'FAIL', $stoppedPos), 0);
            }
        } else {
            $instanceID = $this->ReadPropertyInteger('HmInstanceID');
            if ($instanceID > 0 && IPS_InstanceExists($instanceID) && function_exists('HM_WriteValueBoolean')) {
                $ok = HM_WriteValueBoolean($instanceID, 'STOP', true);
                $this->SendDebug('HmIP Stop', 'STOP=true -> ' . ($ok ? 'OK' : 'FAIL'), 0);
            }
            $this->RefreshActorPosition(false, false);
        }
    }

    public function SetPosition(int $Percent): void
    {
        $this->cachedContext = null;
        $ctx = $this->GetActorContext();

        $clamped = max(0, min(100, $Percent));
        $current = (int) round(max(0.0, min(100.0, $this->CalculateCurrentPosition())));

        if ($clamped === $current) {
            $this->SetMoving(false, 'none');
            $this->SetTimerInterval('MotionTimer', 0);
            $this->SetValue('Position', $clamped);
            $this->PushVisualizationState(false);
            if ($ctx['isZigbeeCalc']) {
                $this->Stop();
            }
            return;
        }

        $dir = $clamped > $current ? 'up' : 'down';
        $this->BeginMotion($clamped, $dir);
        $this->PushVisualizationState(false);

        if ($ctx['isZigbeeCalc']) {
            $this->DispatchPositionToActor($dir === 'up' ? 100 : 0, false);
            return;
        }

        $this->DispatchPositionToActor($clamped, false);
    }

    /**
     * @return array{actorType: string, isZigbee: bool, isZigbeeCalc: bool, invert: bool}
     */
    private function GetActorContext(): array
    {
        if ($this->cachedContext !== null) {
            return $this->cachedContext;
        }

        $actorType = $this->ReadPropertyString('ActorType');
        $isZigbee = $actorType === 'iluminize_5128_10';
        $isZigbeeCalc = $isZigbee && $this->ReadPropertyBoolean('Z2MUseCalculatedPosition');
        $invert = $this->ReadPropertyBoolean('InvertPosition');

        $this->cachedContext = [
            'actorType'    => $actorType,
            'isZigbee'     => $isZigbee,
            'isZigbeeCalc' => $isZigbeeCalc,
            'invert'       => $invert,
        ];

        return $this->cachedContext;
    }

    private function NormalizeAutoMode(string $Mode): string
    {
        $clean = strtolower(trim($Mode));
        if ($clean === '1' || $clean === 'sun') {
            return 'sun';
        }
        return 'schedule';
    }

    private function AutoModeToInt(string $Mode): int
    {
        return $this->NormalizeAutoMode($Mode) === 'sun' ? 1 : 0;
    }

    private function EnsureAutoModeProfileAndVariable(string $Mode): void
    {
        $varID = @$this->GetIDForIdent('AutoMode');
        if (!is_int($varID) || $varID <= 0 || !IPS_VariableExists($varID)) {
            return;
        }

        $profileName = 'SHC.AutoMode.' . $this->InstanceID;
        if (!IPS_VariableProfileExists($profileName)) {
            IPS_CreateVariableProfile($profileName, VARIABLETYPE_INTEGER);
        }
        IPS_SetVariableProfileAssociation($profileName, 0, $this->Translate('Wochenplan'), '', -1);
        IPS_SetVariableProfileAssociation($profileName, 1, $this->Translate('Sonnenstand'), '', -1);

        if (IPS_GetVariable($varID)['VariableCustomProfile'] !== $profileName) {
            IPS_SetVariableCustomProfile($varID, $profileName);
        }

        $this->SyncAutoModeVariable($Mode);
    }

    private function SyncAutoModeVariable(string $Mode): void
    {
        $varID = @$this->GetIDForIdent('AutoMode');
        if (!is_int($varID) || $varID <= 0 || !IPS_VariableExists($varID)) {
            return;
        }

        $targetValue = $this->AutoModeToInt($Mode);
        if ((int) GetValue($varID) !== $targetValue) {
            $this->SetValue('AutoMode', $targetValue);
        }
    }

    private function UpdateAutomationStates(): void
    {
        $enabled = $this->IsAutoEnabled();
        $mode = $this->GetAutoMode();

        $eventID = $this->EnsureScheduleEvent();
        if ($eventID > 0 && IPS_EventExists($eventID)) {
            IPS_SetEventActive($eventID, $enabled && $mode === 'schedule');
        }

        $this->UpdateSunTimerState();
    }

    private function IsAutoEnabled(): bool
    {
        return $this->ReadAttributeBoolean('AutoEnabled');
    }

    private function GetAutoMode(): string
    {
        return $this->NormalizeAutoMode($this->ReadAttributeString('AutoMode'));
    }

    private function UpdateSunTimerState(): void
    {
        $sunActive = $this->IsSunModeActive($this->ReadPropertyString('SunMode'));
        $shouldRun = $sunActive && $this->IsAutoEnabled() && ($this->GetAutoMode() === 'sun');

        $this->SetTimerInterval('SunTimer', $shouldRun ? 60 * 1000 : 0);
        $this->SendDebug(
            'Sun',
            'SunTimer ' . ($shouldRun ? 'aktiv (60s, Modus Sonne)' : 'aus'),
            0
        );
    }

    private function BeginMotion(int $TargetPercent, string $Direction): void
    {
        $target = max(0, min(100, $TargetPercent));
        $prevDir = $this->ReadAttributeString('MoveDirection');
        $wasMoving = $this->ReadAttributeBoolean('Moving');

        $currentPos = $this->CalculateCurrentPosition();
        $intPos = (int) round(max(0.0, min(100.0, $currentPos)));
        $this->SetValue('Position', $intPos);

        $this->WriteAttributeBoolean('IgnoreNextStopEcho', false);

        if ($intPos === $target && !$wasMoving) {
            $this->SetMoving(false, 'none');
            $this->SetTimerInterval('MotionTimer', 0);
            return;
        }

        if ($wasMoving && $prevDir !== 'none' && $prevDir !== $Direction) {
            $this->SendDebug('Motion', sprintf('Richtungswechsel %s -> %s bei %.1f%%', $prevDir, $Direction, $currentPos), 0);
        }

        $this->WriteAttributeFloat('MoveStartPos', (float) $intPos);
        $this->WriteAttributeInteger('MoveTargetPos', $target);
        $this->WriteAttributeFloat('MoveStartedAtMicro', microtime(true));
        $this->SetMoving(true, $Direction);

        $runtime = $this->GetRuntimeForDirection($Direction);
        $remainingSec = max(0.25, abs($target - $intPos) / 100.0 * $runtime);
        $timerMs = (int) round($remainingSec * 1000);

        $this->SetTimerInterval('MotionTimer', 0);
        $this->SetTimerInterval('MotionTimer', $timerMs);

        $this->SendDebug(
            'Motion',
            sprintf('Start %s->%s pos=%d%% target=%d%% oneShot=%dms', $prevDir, $Direction, $intPos, $target, $timerMs),
            0
        );
    }

    private function GetRuntimeForDirection(string $Direction): int
    {
        return $Direction === 'down'
            ? max(1, $this->ReadPropertyInteger('Z2MRuntimeDownSec'))
            : max(1, $this->ReadPropertyInteger('Z2MRuntimeUpSec'));
    }

    private function CalculateCurrentPosition(): float
    {
        if (!$this->ReadAttributeBoolean('Moving')) {
            return (float) $this->GetValue('Position');
        }

        $startPos = $this->ReadAttributeFloat('MoveStartPos');
        $targetPos = $this->ReadAttributeInteger('MoveTargetPos');
        $startedAt = $this->ReadAttributeFloat('MoveStartedAtMicro');
        $dir = $this->ReadAttributeString('MoveDirection');

        if ($startedAt <= 0.0 || $startPos === (float) $targetPos) {
            return (float) $targetPos;
        }

        $elapsed = max(0.0, microtime(true) - $startedAt);
        $runtime = $this->GetRuntimeForDirection($dir);
        $delta = ($elapsed / $runtime) * 100.0;

        $minBound = min($startPos, (float) $targetPos);
        $maxBound = max($startPos, (float) $targetPos);

        if ($dir === 'up') {
            return max($minBound, min($maxBound, $startPos + $delta));
        }

        return max($minBound, min($maxBound, $startPos - $delta));
    }

    private function DispatchPositionToActor(int $Percent, bool $SetVarImmediately): void
    {
        $ctx = $this->GetActorContext();

        if ($SetVarImmediately || !$ctx['isZigbeeCalc']) {
            $this->SetValue('Position', $Percent);
        }

        $actorPercent = $ctx['invert'] ? (100 - $Percent) : $Percent;

        if ($ctx['isZigbee']) {
            $this->SendIluminizePosition($actorPercent);
        } else {
            $this->SendHmIPBroll2Position($actorPercent);
        }
    }

    private function SetMoving(bool $Moving, string $Direction): void
    {
        $this->WriteAttributeBoolean('Moving', $Moving);
        $this->WriteAttributeString('MoveDirection', $Moving ? $Direction : 'none');
        if (!$Moving) {
            $this->WriteAttributeInteger('MoveTargetPos', 0);
            $this->WriteAttributeFloat('MoveStartedAtMicro', 0.0);
        }
        $this->SendDebug('Motion', 'Moving=' . ($Moving ? 'true (' . $Direction . ')' : 'false'), 0);
    }

    private function IsCurrentlyMoving(): bool
    {
        if (!$this->ReadAttributeBoolean('Moving')) {
            return false;
        }

        $calcPos = $this->CalculateCurrentPosition();
        $target = $this->ReadAttributeInteger('MoveTargetPos');
        $dir = $this->ReadAttributeString('MoveDirection');

        if (($dir === 'up' && $calcPos >= $target) || ($dir === 'down' && $calcPos <= $target)) {
            $this->SetValue('Position', (int) round(max(0.0, min(100.0, $calcPos))));
            $this->SetMoving(false, 'none');
            $this->SetTimerInterval('MotionTimer', 0);
            return false;
        }

        return true;
    }

    private function HandleButtonVariableUpdate(int $SenderID, array $Data): void
    {
        if (!IPS_VariableExists($SenderID)) {
            return;
        }

        $value = trim((string) ($Data[0] ?? GetValue($SenderID)));
        if ($value === '') {
            return;
        }

        $upVarID = $this->ReadPropertyInteger('ButtonUpVarID');
        $downVarID = $this->ReadPropertyInteger('ButtonDownVarID');
        $upExpected = trim($this->ReadPropertyString('ButtonUpValue'));
        $downExpected = trim($this->ReadPropertyString('ButtonDownValue'));

        $direction = null;
        if ($upVarID > 0 && $SenderID === $upVarID && $upExpected !== '' && $value === $upExpected) {
            $direction = 'up';
        } elseif ($downVarID > 0 && $SenderID === $downVarID && $downExpected !== '' && $value === $downExpected) {
            $direction = 'down';
        }

        if ($direction === null) {
            return;
        }

        $now = microtime(true);
        $lastHandled = $this->ReadAttributeFloat('LastButtonHandledAtMicro');
        if (($now - $lastHandled) < self::BUTTON_DEBOUNCE_SEC) {
            $this->SendDebug('Button', sprintf('Debounce (%.0fms) ignoriert %s (%s)', ($now - $lastHandled) * 1000, $value, $direction), 0);
            return;
        }
        $this->WriteAttributeFloat('LastButtonHandledAtMicro', $now);

        $this->SendDebug('Button', sprintf('VarID=%d Wert=%s -> %s', $SenderID, $value, strtoupper($direction)), 0);

        if ($this->ReadPropertyBoolean('ButtonStopOnRepeat') && $this->IsCurrentlyMoving()) {
            $this->SendDebug('Button', 'Moving aktiv -> sofort STOPP', 0);
            $this->Stop();
            return;
        }

        if ($direction === 'up') {
            $this->MoveUp();
        } else {
            $this->MoveDown();
        }
    }

    private function IsSunModeActive(string $Mode): bool
    {
        return in_array($Mode, ['up', 'down', 'both'], true);
    }

    private function HasSunFiredToday(string $Today, string $Direction): bool
    {
        $raw = $this->ReadAttributeString('LastSunFiredDate');
        if ($raw === '') {
            return false;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return false;
        }
        return ($decoded[$Direction] ?? '') === $Today;
    }

    private function MarkSunFiredToday(string $Today, string $Direction): void
    {
        $raw = $this->ReadAttributeString('LastSunFiredDate');
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $decoded = [];
        }
        $decoded[$Direction] = $Today;
        $this->WriteAttributeString('LastSunFiredDate', json_encode($decoded));
        $this->WriteAttributeString('LastSunTrigger', $Today . ':' . $Direction);
    }

    private function ResolveSunTimestamp(int $VariableID, int $OffsetMinutes, int $Now): ?int
    {
        if ($VariableID <= 0 || !IPS_VariableExists($VariableID)) {
            return null;
        }

        $raw = (int) GetValue($VariableID);
        if ($raw <= 0) {
            return null;
        }

        $hour = (int) date('H', $raw);
        $minute = (int) date('i', $raw);
        $second = (int) date('s', $raw);
        $todayBase = mktime($hour, $minute, $second, (int) date('n', $Now), (int) date('j', $Now), (int) date('Y', $Now));

        return $todayBase + ($OffsetMinutes * 60);
    }

    private function EnsureScheduleEvent(): int
    {
        $eventID = @IPS_GetObjectIDByIdent(self::SCHEDULE_IDENT, $this->InstanceID);
        $isNew = false;

        if ($eventID <= 0 || !IPS_EventExists($eventID)) {
            $eventID = IPS_CreateEvent(2);
            if ($eventID === false || $eventID <= 0) {
                $this->SendDebug('Auto', 'IPS_CreateEvent(2) fehlgeschlagen', 0);
                return 0;
            }

            IPS_SetParent($eventID, $this->InstanceID);
            IPS_SetIdent($eventID, self::SCHEDULE_IDENT);
            IPS_SetName($eventID, $this->Translate('Wochenplan'));
            $isNew = true;
        }

        $okDown = IPS_SetEventScheduleAction(
            $eventID,
            1,
            $this->Translate('Zu'),
            0x475569,
            'SHC_MoveDown(' . $this->InstanceID . ');'
        );
        $okUp = IPS_SetEventScheduleAction(
            $eventID,
            2,
            $this->Translate('Auf'),
            0x3B82F6,
            'SHC_MoveUp(' . $this->InstanceID . ');'
        );

        $this->SendDebug(
            'Auto',
            sprintf('ScheduleActions EventID=%d -> Zu=%s, Auf=%s', $eventID, $okDown ? 'OK' : 'FAIL', $okUp ? 'OK' : 'FAIL'),
            0
        );

        if ($isNew) {
            IPS_SetEventScheduleGroup($eventID, 0, 31);
            IPS_SetEventScheduleGroupPoint($eventID, 0, 0, 6, 45, 0, 2);
            IPS_SetEventScheduleGroupPoint($eventID, 0, 1, 21, 30, 0, 1);

            IPS_SetEventScheduleGroup($eventID, 1, 96);
            IPS_SetEventScheduleGroupPoint($eventID, 1, 0, 8, 30, 0, 2);
            IPS_SetEventScheduleGroupPoint($eventID, 1, 1, 22, 0, 0, 1);
        }

        $active = $this->IsAutoEnabled() && ($this->GetAutoMode() === 'schedule');
        IPS_SetEventActive($eventID, $active);
        return $eventID;
    }

    private function RefreshScheduleCache(int $EventID): void
    {
        $summary = $this->BuildScheduleSummary($EventID);
        $this->WriteAttributeString('CachedScheduleJson', json_encode($summary, JSON_THROW_ON_ERROR));
    }

    private function BuildScheduleSummary(int $EventID): array
    {
        if ($EventID <= 0 || !IPS_EventExists($EventID)) {
            return [];
        }

        $event = IPS_GetEvent($EventID);
        $actions = [];
        foreach ($event['ScheduleActions'] ?? [] as $action) {
            $actions[(int) ($action['ID'] ?? 0)] = (string) ($action['Name'] ?? '');
        }

        $groups = [];
        foreach ($event['ScheduleGroups'] ?? [] as $group) {
            $days = (int) ($group['Days'] ?? 0);
            $label = match ($days) {
                31 => 'Mo–Fr',
                96 => 'Sa–So',
                127 => 'Täglich',
                default => 'Tage ' . $days,
            };

            $points = [];
            foreach ($group['Points'] ?? [] as $point) {
                $hour = (int) ($point['Start']['Hour'] ?? 0);
                $minute = (int) ($point['Start']['Minute'] ?? 0);
                $actionID = (int) ($point['ActionID'] ?? 0);
                $points[] = [
                    'time'   => sprintf('%02d:%02d', $hour, $minute),
                    'action' => $actions[$actionID] ?? ('Aktion #' . $actionID),
                ];
            }

            usort($points, static fn(array $a, array $b): int => strcmp($a['time'], $b['time']));
            $groups[] = [
                'label'  => $label,
                'points' => $points,
            ];
        }

        return $groups;
    }

    private function RefreshActorPosition(bool $ForcePush = true, bool $IncludeSchedule = false): int
    {
        $syncVarID = $this->GetSyncVariableID();
        $changed = false;
        if ($syncVarID > 0 && IPS_VariableExists($syncVarID)) {
            $changed = $this->SyncFromActorVariable($syncVarID, false);
        }

        $current = (int) $this->GetValue('Position');
        if ($ForcePush || $changed) {
            $this->PushVisualizationState($IncludeSchedule);
        }
        return $current;
    }

    private function SendHmIPBroll2Position(int $Percent): void
    {
        $instanceID = $this->ReadPropertyInteger('HmInstanceID');
        if ($instanceID <= 0 || !IPS_InstanceExists($instanceID)) {
            $this->SendDebug('HmIP', 'Ungueltige HmInstanceID: ' . $instanceID, 0);
            return;
        }

        $instance = IPS_GetInstance($instanceID);
        $status = (int) ($instance['InstanceStatus'] ?? 0);
        if ($status < 102 || $status >= 200) {
            $this->SendDebug('HmIP', sprintf('Instanz %d nicht aktiv (Status %d)', $instanceID, $status), 0);
            return;
        }

        if (!function_exists('HM_WriteValueFloat')) {
            $this->SendDebug('HmIP', 'HM_WriteValueFloat nicht verfuegbar', 0);
            return;
        }

        $level = max(0.0, min(1.0, $Percent / 100.0));

        try {
            $ok = @HM_WriteValueFloat($instanceID, 'LEVEL', $level);
            $this->SendDebug('HmIP', sprintf('ID=%d LEVEL=%.2f -> %s', $instanceID, $level, $ok ? 'OK' : 'FAIL'), 0);
        } catch (Throwable $e) {
            $this->SendDebug('HmIP', 'Fehler bei HM_WriteValueFloat: ' . $e->getMessage(), 0);
        }
    }

    private function SendIluminizePosition(int $Percent): void
    {
        $instanceID = $this->ReadPropertyInteger('Z2MInstanceID');
        if ($instanceID <= 0 || !IPS_InstanceExists($instanceID)) {
            $this->SendDebug('Z2M', 'Ungueltige Z2MInstanceID: ' . $instanceID, 0);
            return;
        }

        if (!function_exists('Z2M_WriteValueInteger')) {
            $this->SendDebug('Z2M', 'Z2M_WriteValueInteger nicht verfuegbar', 0);
            return;
        }

        $property = $this->ResolveZ2MPropertyIdent();
        $ok = Z2M_WriteValueInteger($instanceID, $property, $Percent);
        $this->SendDebug('Z2M', sprintf('%s=%d -> %s', $property, $Percent, $ok ? 'OK' : 'FAIL'), 0);
    }

    private function ResolveZ2MPropertyIdent(): string
    {
        $varID = $this->ReadPropertyInteger('Z2MPositionVariableID');
        if ($varID > 0 && IPS_VariableExists($varID)) {
            $ident = (string) (IPS_GetObject($varID)['ObjectIdent'] ?? '');
            if ($ident !== '') {
                return strtolower($ident);
            }
        }
        return 'position';
    }

    private function GetSyncVariableID(): int
    {
        $ctx = $this->GetActorContext();
        if ($ctx['isZigbee']) {
            $varID = $this->ReadPropertyInteger('Z2MPositionVariableID');
            if ($varID > 0 && IPS_VariableExists($varID)) {
                return $varID;
            }

            $instanceID = $this->ReadPropertyInteger('Z2MInstanceID');
            if ($instanceID <= 0 || !IPS_InstanceExists($instanceID)) {
                return 0;
            }
            $id = @IPS_GetObjectIDByIdent('position', $instanceID);
            return $id > 0 ? $id : (@IPS_GetObjectIDByIdent('Position', $instanceID) ?: 0);
        }

        $varID = $this->ReadPropertyInteger('HmLevelVariableID');
        if ($varID > 0 && IPS_VariableExists($varID)) {
            return $varID;
        }

        $instanceID = $this->ReadPropertyInteger('HmInstanceID');
        if ($instanceID <= 0 || !IPS_InstanceExists($instanceID)) {
            return 0;
        }
        return @IPS_GetObjectIDByIdent('LEVEL', $instanceID) ?: 0;
    }

    private function SyncFromActorVariable(int $VarID, bool $ForceSet = false): bool
    {
        if (!IPS_VariableExists($VarID)) {
            return false;
        }

        $ctx = $this->GetActorContext();
        $raw = GetValue($VarID);
        if (!$ctx['isZigbee'] && (is_float($raw) || (is_numeric($raw) && (float) $raw <= 1.0))) {
            $actorPercent = (int) round(max(0.0, min(1.0, (float) $raw)) * 100);
        } else {
            $actorPercent = (int) round(max(0.0, min(100.0, (float) $raw)));
        }

        $uiPercent = $ctx['invert'] ? (100 - $actorPercent) : $actorPercent;

        if ($ctx['isZigbeeCalc']) {
            $stopValue = $this->ReadPropertyInteger('Z2MStopPosition');

            if ($actorPercent === $stopValue) {
                if ($this->ReadAttributeBoolean('IgnoreNextStopEcho')) {
                    $this->WriteAttributeBoolean('IgnoreNextStopEcho', false);
                    $this->SendDebug('SyncLevel', sprintf('Zigbee Stopp-Echo %d ignoriert (Flag)', $actorPercent), 0);
                    return false;
                }

                if ($this->ReadAttributeBoolean('Moving')) {
                    $this->SendDebug('SyncLevel', sprintf('Zigbee Stopp-Echo %d während Fahrt ignoriert', $actorPercent), 0);
                    return false;
                }

                $stoppedPos = (int) round(max(0.0, min(100.0, $this->CalculateCurrentPosition())));
                $this->SetTimerInterval('MotionTimer', 0);
                $changed = (int) $this->GetValue('Position') !== $stoppedPos;
                if ($ForceSet || $changed) {
                    $this->SetValue('Position', $stoppedPos);
                }
                $this->SendDebug('SyncLevel', sprintf('Zigbee Stopp-Echo %d -> Position=%d%%', $actorPercent, $stoppedPos), 0);
                return $changed;
            }

            if ($actorPercent === 0 || $actorPercent === 100) {
                $this->SendDebug('SyncLevel', sprintf('Zigbee Echo %d bei berechneter Position ignoriert', $actorPercent), 0);
                return false;
            }

            $this->SendDebug('SyncLevel', sprintf('Zigbee Zwischenwert %d (berechnet aktiv)', $actorPercent), 0);
            return false;
        }

        $changed = (int) $this->GetValue('Position') !== $uiPercent;
        if ($ForceSet || $changed) {
            $this->SetValue('Position', $uiPercent);
        }

        if ($this->ReadAttributeBoolean('Moving')) {
            $dir = $this->ReadAttributeString('MoveDirection');
            $target = $this->ReadAttributeInteger('MoveTargetPos');
            if (($dir === 'up' && $uiPercent >= 100) || ($dir === 'down' && $uiPercent <= 0) || $uiPercent === $target) {
                $this->SetMoving(false, 'none');
                $this->SetTimerInterval('MotionTimer', 0);
            }
        }

        $this->SendDebug('SyncLevel', sprintf('VarID=%d raw=%s -> ui=%d%%', $VarID, (string) $raw, $uiPercent), 0);
        return $changed;
    }

    private function BuildVisualizationPayload(bool $IncludeSchedule = false): string
    {
        $ctx = $this->GetActorContext();
        $moving = $this->ReadAttributeBoolean('Moving');
        $direction = $this->ReadAttributeString('MoveDirection');

        $payload = [
            'position'      => (int) $this->GetValue('Position'),
            'moving'        => $moving,
            'moveDirection' => $direction,
            'moveTargetPos' => $moving ? $this->ReadAttributeInteger('MoveTargetPos') : null,
            'runtimeSec'    => $ctx['isZigbee']
                ? ($direction === 'down'
                    ? max(1, $this->ReadPropertyInteger('Z2MRuntimeDownSec'))
                    : max(1, $this->ReadPropertyInteger('Z2MRuntimeUpSec')))
                : null,
            'step'          => max(1, min(50, $this->ReadPropertyInteger('DefaultStep'))),
            'actorType'     => $ctx['actorType'],
            'instanceID'    => $this->InstanceID,
            'instanceName'  => IPS_GetName($this->InstanceID),
            'autoEnabled'   => $this->IsAutoEnabled(),
            'autoMode'      => $this->GetAutoMode(),
            'sunMode'       => $this->ReadPropertyString('SunMode'),
            'sunPhase'      => $this->ReadAttributeString('LastSunPhase'),
            'sunriseOffset' => $this->ReadPropertyInteger('SunriseOffsetMinutes'),
            'sunsetOffset'  => $this->ReadPropertyInteger('SunsetOffsetMinutes'),
        ];

        if ($IncludeSchedule) {
            $eventID = @IPS_GetObjectIDByIdent(self::SCHEDULE_IDENT, $this->InstanceID) ?: 0;
            $cachedJson = $this->ReadAttributeString('CachedScheduleJson');
            if ($cachedJson === '' && $eventID > 0) {
                $this->RefreshScheduleCache($eventID);
                $cachedJson = $this->ReadAttributeString('CachedScheduleJson');
            }
            $payload['scheduleID'] = $eventID;
            $payload['scheduleGroups'] = $cachedJson !== '' ? json_decode($cachedJson, true) : [];
        }

        return json_encode($payload, JSON_THROW_ON_ERROR);
    }

    private function PushVisualizationState(bool $IncludeSchedule = false): void
    {
        try {
            $this->UpdateVisualizationValue($this->BuildVisualizationPayload($IncludeSchedule));
        } catch (Throwable $e) {
            $this->SendDebug('Visu', 'UpdateVisualizationValue fehlgeschlagen: ' . $e->getMessage(), 0);
        }
    }

    private function UnregisterAllMessageSinks(): void
    {
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage((int) $senderID, (int) $message);
            }
        }
    }
}

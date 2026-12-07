<?php

declare(strict_types=1);

use Bition\Software\BitControl\AliasValidator;
use Bition\Software\BitControl\FormBuilder;
use Bition\Software\BitControl\RuleEvaluator;
use Bition\Software\BitControl\ScriptCapacity;
use Bition\Software\BitControl\TimingEvaluator;
use Bition\Software\BitControl\TimingSchedule;
use Bition\Software\BitControl\TriggerManager;
use Bition\Software\BitLicense\LicenseGuids;
use Bition\Software\BitLicense\ProLoader;

require_once __DIR__ . '/../bitLICENSEclient/libs/LicenseGuids.php';
require_once __DIR__ . '/../bitLICENSEclient/libs/ProLoader.php';
require_once __DIR__ . '/libs/AliasValidator.php';
require_once __DIR__ . '/libs/TimingEvaluator.php';
require_once __DIR__ . '/libs/TimingSchedule.php';
require_once __DIR__ . '/libs/RuleEvaluator.php';
require_once __DIR__ . '/libs/ScriptCapacity.php';
require_once __DIR__ . '/libs/TriggerManager.php';
require_once __DIR__ . '/libs/FormBuilder.php';

class bitCONTROL extends IPSModuleStrict
{
    private const MODE_EXPERT = 2;

    /** Script threads an expert run needs beside the one the module call already holds. */
    private const EXPERT_THREADS = 1;

    /** Exception code of the expert provider for a start Symcon refused; the Pro package ships separately. */
    private const EXPERT_CAPACITY_REFUSED = 1001;

    /** Retry delay of a deferred expert run; the spread keeps instances from checking in the same moment. */
    private const EXPERT_RETRY_MS = 1000;
    private const EXPERT_RETRY_SPREAD_MS = 500;

    /** Age up to which a deferred run is still meant (owner decision 2026-12-02); a new trigger starts its own time. */
    private const EXPERT_PENDING_VALID_SECONDS = 600;

    /** Refusals in a row, each with a free thread seen before, after which the cause is not a full pool. */
    private const EXPERT_MAX_REFUSALS = 5;

    public function Create(): void
    {
        parent::Create();

        // Properties
        $this->RegisterPropertyBoolean('Active', false);
        $this->RegisterPropertyInteger('Mode', 0);
        $this->RegisterPropertyString('Triggers', '[]');
        $this->RegisterPropertyString('Rules', '[]');
        $this->RegisterPropertyInteger('RuleEvaluation', 0);
        $this->RegisterPropertyBoolean('RuleSkipHeatup', false);
        $this->RegisterPropertyBoolean('RuleSkipCooldown', false);
        $this->RegisterPropertyBoolean('RuleSkipInterval', false);
        $this->RegisterPropertyString('FormulaOutputs', '[]');
        $this->RegisterPropertyInteger('FormulaEvaluation', 1);
        $this->RegisterPropertyBoolean('FormulaSkipHeatup', false);
        $this->RegisterPropertyBoolean('FormulaSkipCooldown', false);
        $this->RegisterPropertyBoolean('FormulaSkipInterval', false);
        $this->RegisterPropertyString('ExpertScript', '');
        $this->RegisterPropertyString('ExpertOutputs', '[]');
        $this->RegisterPropertyInteger('ExpertInterval', 0);
        $this->RegisterPropertyInteger('ExpertIntervalUnit', 1);
        $this->RegisterPropertyString('CombinedOrder', '[]');
        $this->RegisterPropertyInteger('CombinedEvaluation', 1);
        $this->RegisterPropertyBoolean('CombinedSkipHeatup', false);
        $this->RegisterPropertyBoolean('CombinedSkipCooldown', false);
        $this->RegisterPropertyBoolean('CombinedSkipInterval', false);

        // Attributes
        $this->RegisterAttributeString('RuleState', '{}');
        $this->RegisterAttributeString('FormulaState', '{}');
        $this->RegisterAttributeString('CombinedState', '{}');
        $this->RegisterAttributeString('ExpertLastRun', '0');
        $this->RegisterAttributeInteger('ExpertPendingSince', 0);
        $this->RegisterAttributeInteger('ExpertRefusals', 0);

        // Timers
        $this->RegisterTimer('ExpertRetry', 0, 'BIT_RetryExpert($_IPS[\'TARGET\']);');

        // Variables
        $this->RegisterVariableBoolean('Active', $this->Translate('Active'), '~Switch', 0);
        $this->RegisterVariableString('ActiveRule', $this->Translate('Active Rule'), '', 1);
        $this->RegisterVariableInteger('LastEvaluation', $this->Translate('Last Evaluation'), '~UnixTimestamp', 2);

        $this->EnableAction('Active');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();


        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }

        foreach ($this->GetReferenceList() as $referenceID) {
            $this->UnregisterReference($referenceID);
        }

        // Armed again below, once the configuration has proven valid.
        $this->SetTimerInterval('ExpertRetry', 0);
        if (!$this->expertEnabled()) {
            $this->settleExpert();
        }

        if (!$this->ReadPropertyBoolean('Active')) {
            $this->SetValue('Active', false);
            (new TriggerManager($this->InstanceID))->removeAllEvents();
            $this->SetStatus(104);
            return;
        }

        $this->ensureProLoader();
        $triggers = $this->getAllTriggers();
        $mode = $this->ReadPropertyInteger('Mode');

        $triggerManager = new TriggerManager($this->InstanceID);
        $triggerErrors = $triggerManager->validateTriggers($triggers);
        if (!empty($triggerErrors)) {
            $this->SetStatus(200);
            return;
        }

        if (count($triggers) > $triggerManager->getMaxTriggers()) {
            $this->SetStatus(206);
            $this->SendDebug('LimitCheck', 'Trigger limit exceeded', 0);
            return;
        }

        if ($mode === 1 && !ProLoader::has('formula')) {
            $this->SetStatus(208);
            $this->SendDebug('LimitCheck', 'Formula mode requires Plus license', 0);
            return;
        }

        if ($mode === 2 && !ProLoader::has('expert')) {
            $this->SetStatus(209);
            $this->SendDebug('LimitCheck', 'Expert mode requires Pro license', 0);
            return;
        }

        if ($mode === 3 && !ProLoader::has('combined')) {
            $this->SetStatus(210);
            $this->SendDebug('LimitCheck', 'Combined mode requires Pro license', 0);
            return;
        }

        $outputs = $this->getAllOutputs($mode);
        $aliasErrors = AliasValidator::validateAll($triggers, $outputs);
        if (!empty($aliasErrors)) {
            $this->SetStatus(201);
            $this->SendDebug('AliasValidation', implode('; ', $aliasErrors), 0);
            return;
        }

        $allAliases = $this->collectAllAliases($triggers, $outputs);

        if ($mode === 0) {
            $rules = json_decode($this->ReadPropertyString('Rules'), true) ?: [];
            if (count($rules) > RuleEvaluator::getMaxRules()) {
                $this->SetStatus(207);
                $this->SendDebug('LimitCheck', 'Rule limit exceeded', 0);
                return;
            }
            $ruleNames = [];
            foreach ($rules as $rule) {
                $name = $rule['name'] ?? '';
                if ($name !== '' && in_array($name, $ruleNames, true)) {
                    $this->SetStatus(205);
                    $this->SendDebug('RuleValidation', 'Duplicate rule name: ' . $name, 0);
                    return;
                }
                if ($name !== '') {
                    $ruleNames[] = $name;
                }
            }
        }

        if ($mode === 1 && ProLoader::has('formula')) {
            $formulaProvider = ProLoader::get('formula');
            $formulaOutputs = json_decode($this->ReadPropertyString('FormulaOutputs'), true) ?: [];
            foreach ($formulaOutputs as $output) {
                $formula = $output['formula'] ?? '';
                if ($formula === '') {
                    continue;
                }
                $error = $formulaProvider->validate($formula, $allAliases);
                if ($error !== '') {
                    $this->SetStatus(202);
                    $this->SendDebug('FormulaValidation', $error, 0);
                    return;
                }
                $fallbackFormula = !empty($output['fallbackFormulaEnabled']) ? ($output['fallbackFormula'] ?? '') : '';
                if ($fallbackFormula !== '') {
                    $error = $formulaProvider->validate($fallbackFormula, $allAliases);
                    if ($error !== '') {
                        $this->SetStatus(202);
                        $this->SendDebug('FallbackFormulaValidation', $error, 0);
                        return;
                    }
                }
            }
        }

        if ($mode === 2 && ProLoader::has('expert')) {
            $expertProvider = ProLoader::get('expert');
            $script = $this->ReadPropertyString('ExpertScript');
            if ($script !== '') {
                $outputAliases = array_filter(array_map(
                    static fn (array $o) => $o['alias'] ?? '',
                    $outputs
                ), static fn (string $a) => $a !== '');
                $error = $expertProvider->validate($script, $outputAliases);
                if ($error !== '') {
                    $this->SetStatus(203);
                    $this->SendDebug('ExpertValidation', $error, 0);
                    return;
                }
            }
        }

        $triggerManager->applyTriggers($triggers);

        foreach ($triggers as $trigger) {
            $variableID = $trigger['variableID'] ?? 0;
            if ($variableID > 0 && IPS_VariableExists($variableID)) {
                $this->RegisterReference($variableID);
            }
        }

        foreach ($outputs as $output) {
            $variableID = $output['variableID'] ?? 0;
            if ($variableID > 0) {
                $this->RegisterReference($variableID);
            }
        }

        $this->pruneOrphanedState($mode);
        $this->syncTimers($mode);

        if ($mode === 3) {
            $this->syncCombinedOrder();
        }

        $modeNames = [0 => 'Rule', 1 => 'Formula', 2 => 'Expert', 3 => 'Combined'];
        $this->SetSummary($modeNames[$mode] ?? 'Unknown');
        $this->SetValue('Active', true);
        $this->SetStatus(102);
        $this->resumeExpert();
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case 'Active':
                $this->SetValue('Active', $Value);
                IPS_SetProperty($this->InstanceID, 'Active', $Value);
                IPS_ApplyChanges($this->InstanceID);
                break;
        }
    }

    public function Evaluate(): bool
    {
        return $this->runEvaluation(false);
    }

    /**
     * Entry point of the per-entry one-shot events BIT_Timing_<key>: same flow as
     * Evaluate(), but only transitions caused by elapsed time execute actions.
     */
    public function EvaluateTiming(): bool
    {
        return $this->runEvaluation(true);
    }

    /**
     * Entry point of the timer ExpertRetry. It runs only a run that is still
     * pending, never a script nobody asked for: the timer can fire once more
     * after the run was made up for. It does not wait for the lock, the next
     * tick tries again.
     */
    public function RetryExpert(): bool
    {
        $semaphore = $this->evaluationLock();
        if (!IPS_SemaphoreEnter($semaphore, 1)) {
            return false;
        }

        try {
            if (!$this->expertEnabled()) {
                $this->settleExpert();
                return false;
            }
            $since = $this->ReadAttributeInteger('ExpertPendingSince');
            if ($since === 0) {
                $this->SetTimerInterval('ExpertRetry', 0);
                // A trigger may have deferred a run since the read above.
                $this->resumeExpert();
                return false;
            }
            if ($this->dropOutdatedExpertRun($since)) {
                return false;
            }
            return $this->runEvaluationLocked(false, $since);
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }
    }

    /**
     * A timer event and a trigger can fire in the same second. The elapsed
     * latches in TimingEvaluator are read-modify-write on the same state
     * attribute, so evaluation is serialized per instance.
     */
    private function runEvaluation(bool $timingOnly): bool
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return false;
        }

        $semaphore = $this->evaluationLock();
        if (!IPS_SemaphoreEnter($semaphore, 5000)) {
            $this->SendDebug($timingOnly ? 'EvaluateTiming' : 'Evaluate', 'skipped: another evaluation is running', 0);
            if (!$timingOnly) {
                // The running script may have read its values before this trigger.
                $this->deferExpert(time());
            }
            return false;
        }

        try {
            // The instance may have been deactivated during the wait.
            return $this->ReadPropertyBoolean('Active') && $this->runEvaluationLocked($timingOnly);
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }
    }

    private function evaluationLock(): string
    {
        return 'bitCONTROL_' . $this->InstanceID;
    }

    /** @param int $dueSince when the deferred run this evaluation makes up for was asked for, 0 for a trigger of now */
    private function runEvaluationLocked(bool $timingOnly, int $dueSince = 0): bool
    {
        // Settled before the triggers are read: a trigger that arrives from
        // here on sets it again and is not lost to this run's end.
        if (!$timingOnly && $this->expertEnabled()) {
            $this->settleExpert();
        }

        $triggers = $this->getAllTriggers();
        $triggerManager = new TriggerManager($this->InstanceID);
        $aliasMap = $triggerManager->buildAliasMap($triggers);

        $this->ensureProLoader();
        $mode = $this->ReadPropertyInteger('Mode');
        $result = match ($mode) {
            0 => $this->evaluateRules($timingOnly),
            1 => ProLoader::has('formula') ? $this->evaluateFormulas($aliasMap, $timingOnly) : $this->featureUnavailable('Formula', 'Plus'),
            2 => $timingOnly ? null : (ProLoader::has('expert') ? $this->evaluateExpert($aliasMap, $dueSince > 0 ? $dueSince : time()) : $this->featureUnavailable('Expert', 'Pro')),
            3 => ProLoader::has('combined') ? $this->evaluateCombined($aliasMap, $timingOnly) : $this->featureUnavailable('Combined', 'Pro'),
            default => null,
        };

        $this->SetValue('LastEvaluation', time());
        if (!$timingOnly) {
            $this->SetValue('ActiveRule', $result ?? '');
        }
        $this->SendDebug($timingOnly ? 'EvaluateTiming' : 'Evaluate', $result ?? 'no result', 0);

        // The schedule is derived from the state, not from the evaluation run:
        // only after the evaluation is it settled which phase is running.
        $this->syncTimers($mode);

        return true;
    }

    /**
     * Next expiry per timed entry, derived from the persisted state.
     *
     * @return array<string, ?int> eventName => unix timestamp, or null to deactivate
     */
    private function timerSchedule(int $mode): array
    {
        if (!ProLoader::has('timing')) {
            return [];
        }

        $state = json_decode($this->ReadAttributeString($this->stateAttributeForMode($mode)), true) ?: [];
        $now = time();
        $schedule = [];

        $add = function (array $entry, string $name, string $stateKey) use (&$schedule, $state, $now): void {
            // Name collision: the first entry wins. In rule mode the duplicate guard
            // (status 205) prevents it anyway; in combined mode duplicate or empty
            // names share one state key and therefore one event (unchanged behavior).
            if (array_key_exists($name, $schedule)) {
                return;
            }
            $schedule[$name] = TimingSchedule::next($entry, $stateKey, $state, $now);
        };

        $rules = json_decode($this->ReadPropertyString('Rules'), true) ?: [];
        $formulaOutputs = json_decode($this->ReadPropertyString('FormulaOutputs'), true) ?: [];

        if ($mode === 0) {
            foreach (RuleEvaluator::stateKeys($rules) as $entry) {
                $rule = $entry['rule'];
                if (empty($rule['timerEnabled'])) {
                    continue;
                }
                $add($rule, TimingSchedule::eventName(RuleEvaluator::ruleKey($rule)), $entry['key']);
            }
        }

        if ($mode === 3) {
            // Combined evaluates every rule on its own → its state key is always rank 0.
            foreach ($rules as $rule) {
                if (empty($rule['active']) || empty($rule['timerEnabled'])) {
                    continue;
                }
                $add($rule, TimingSchedule::eventName(RuleEvaluator::ruleKey($rule)), RuleEvaluator::ruleKey($rule, 0));
            }
        }

        if ($mode === 1 || $mode === 3) {
            foreach ($formulaOutputs as $output) {
                // The same preselection as runFormulaEvaluator(): what is never
                // evaluated can never clear its own state either.
                if (empty($output['active']) || ($output['formula'] ?? '') === '' || ($output['variableID'] ?? 0) === 0) {
                    continue;
                }
                if (empty($output['timerEnabled'])) {
                    continue;
                }
                $stateKey = $this->formulaStateKey($output);
                $add($output, TimingSchedule::eventName($stateKey), $stateKey);
            }
        }

        return $schedule;
    }

    private function syncTimers(int $mode): void
    {
        (new TriggerManager($this->InstanceID))->syncTimingEvents($this->timerSchedule($mode));
    }

    public function GetActiveRule(): string
    {
        return $this->GetValue('ActiveRule');
    }

    public function SetMode(int $mode): bool
    {
        if ($mode < 0 || $mode > 3) {
            return false;
        }

        IPS_SetProperty($this->InstanceID, 'Mode', $mode);
        IPS_ApplyChanges($this->InstanceID);

        return true;
    }

    public function ValidateFormula(string $formula): string
    {
        $this->ensureProLoader();
        if (!ProLoader::has('formula')) {
            return 'Formula mode requires bitCONTROL Plus';
        }

        $triggers = $this->getAllTriggers();
        $mode = $this->ReadPropertyInteger('Mode');
        $outputs = $this->getAllOutputs($mode);
        $allAliases = $this->collectAllAliases($triggers, $outputs);
        $provider = ProLoader::get('formula');

        if ($formula === '') {
            $formulaOutputs = json_decode($this->ReadPropertyString('FormulaOutputs'), true) ?: [];
            foreach ($formulaOutputs as $output) {
                $f = $output['formula'] ?? '';
                if ($f === '') {
                    continue;
                }
                $error = $provider->validate($f, $allAliases);
                if ($error !== '') {
                    return $error;
                }
            }
            return '';
        }

        return $provider->validate($formula, $allAliases);
    }

    public function ValidateScript(string $script): string
    {
        $this->ensureProLoader();
        if (!ProLoader::has('expert')) {
            return 'Expert mode requires bitCONTROL Pro';
        }

        if ($script === '') {
            $script = $this->ReadPropertyString('ExpertScript');
        }

        $outputs = $this->getAllOutputs(2);
        $outputAliases = array_filter(array_map(
            static fn (array $o) => $o['alias'] ?? '',
            $outputs
        ), static fn (string $a) => $a !== '');

        return ProLoader::get('expert')->validate($script, $outputAliases);
    }

    /**
     * The console offers and connects the bitLICENSE IO module only (spec
     * § 6.1): the data-flow GUIDs would also admit the migration shim, which
     * no new instance may be connected to. `connect`, as a type-3 module
     * answers by default (probe 2026-12-01, 9.1-813).
     */
    public function GetCompatibleParents(): string
    {
        return (string) json_encode(['type' => 'connect', 'moduleIDs' => [LicenseGuids::MODULE_IO]]);
    }

    public function GetConfigurationForm(): string
    {
        $this->ensureProLoader();
        $mode = $this->ReadPropertyInteger('Mode');
        $triggers = $this->getAllTriggers();
        $rules = json_decode($this->ReadPropertyString('Rules'), true) ?: [];
        $formulaOutputs = json_decode($this->ReadPropertyString('FormulaOutputs'), true) ?: [];
        $expertOutputs = json_decode($this->ReadPropertyString('ExpertOutputs'), true) ?: [];

        $eventTriggers = array_values(array_filter($triggers, fn ($t) => ($t['type'] ?? 'event') === 'event'));

        $triggerManager = new TriggerManager($this->InstanceID);
        $deactivatedByLimit = $triggerManager->getDeactivatedByLimit();

        $formulaEvaluation   = $this->ReadPropertyInteger('FormulaEvaluation');
        $ruleEvaluation      = $this->ReadPropertyInteger('RuleEvaluation');
        $combinedOrder       = json_decode($this->ReadPropertyString('CombinedOrder'), true) ?: [];
        $combinedEvaluation  = $this->ReadPropertyInteger('CombinedEvaluation');
        FormBuilder::setTranslator(fn (string $s) => $this->Translate($s));
        $timingState = json_decode($this->ReadAttributeString($this->stateAttributeForMode($mode)), true) ?: [];
        $form = FormBuilder::build(
            $mode,
            $triggers,
            $eventTriggers,
            $rules,
            $formulaOutputs,
            $expertOutputs,
            $formulaEvaluation,
            $ruleEvaluation,
            $deactivatedByLimit,
            $combinedOrder,
            $combinedEvaluation,
            $timingState
        );

        return json_encode($form);
    }

    private function evaluateRules(bool $timingOnly = false): ?string
    {
        $rules          = json_decode($this->ReadPropertyString('Rules'), true) ?: [];
        $evaluationMode = $this->ReadPropertyInteger('RuleEvaluation');
        $hasTiming      = ProLoader::has('timing');
        $skipHeatup     = $hasTiming && $this->ReadPropertyBoolean('RuleSkipHeatup');
        $skipCooldown   = $hasTiming && $this->ReadPropertyBoolean('RuleSkipCooldown');
        $skipInterval   = $hasTiming && $this->ReadPropertyBoolean('RuleSkipInterval');

        return $this->runRuleEvaluator($rules, $evaluationMode, $skipHeatup, $skipCooldown, $skipInterval, 'rule', $timingOnly);
    }

    private function runRuleEvaluator(array $rules, int $evaluationMode, bool $skipHeatup, bool $skipCooldown, bool $skipInterval, string $stateSource, bool $timingOnly = false): ?string
    {
        $readState = fn (string $key): int => $this->readState($stateSource, $key);
        $writeState = function (string $key, int $value) use ($stateSource): void {
            $this->writeState($stateSource, $key, $value);
        };

        $evaluator = new RuleEvaluator($this->InstanceID, $readState, $writeState);
        return $evaluator->evaluate($rules, $evaluationMode, $skipHeatup, $skipCooldown, $skipInterval, ProLoader::has('timing'), ProLoader::has('limiter'), $timingOnly);
    }

    private function evaluateFormulas(array $aliasMap, bool $timingOnly = false): ?string
    {
        $formulaOutputs = json_decode($this->ReadPropertyString('FormulaOutputs'), true) ?: [];
        $evaluationMode = $this->ReadPropertyInteger('FormulaEvaluation');
        $hasTiming      = ProLoader::has('timing');
        $skipHeatup     = $hasTiming && $this->ReadPropertyBoolean('FormulaSkipHeatup');
        $skipCooldown   = $hasTiming && $this->ReadPropertyBoolean('FormulaSkipCooldown');
        $skipInterval   = $hasTiming && $this->ReadPropertyBoolean('FormulaSkipInterval');

        return $this->runFormulaEvaluator($formulaOutputs, $aliasMap, $evaluationMode, $skipHeatup, $skipCooldown, $skipInterval, 'formula', $timingOnly);
    }

    private function runFormulaEvaluator(array $formulaOutputs, array $aliasMap, int $evaluationMode, bool $skipHeatup, bool $skipCooldown, bool $skipInterval, string $stateSource, bool $timingOnly = false): ?string
    {
        $isFirstMatch = $evaluationMode === 0;

        $timing = new TimingEvaluator(
            fn (string $key): int => $this->readState($stateSource, $key),
            function (string $key, int $value) use ($stateSource): void {
                $this->writeState($stateSource, $key, $value);
            }
        );

        $results = [];

        $computedOutputs = [];
        foreach ($formulaOutputs as $output) {
            $alias      = $output['alias'] ?? '';
            $variableID = $output['variableID'] ?? 0;
            if ($alias !== '' && $variableID > 0 && IPS_VariableExists($variableID)) {
                $computedOutputs[$alias] = GetValue($variableID);
            }
        }

        foreach ($formulaOutputs as $output) {
            $formula    = $output['formula'] ?? '';
            $variableID = $output['variableID'] ?? 0;
            $alias      = $output['alias'] ?? '';

            if (empty($output['active']) || $formula === '' || $variableID === 0) {
                continue;
            }

            $stateKey = $this->formulaStateKey($output);

            $conditions    = $output['conditions'] ?? '[]';
            $conditionsMet = ($conditions === '' || $conditions === '[]') ? true : (bool)IPS_IsConditionPassing($conditions);
            $hasTiming     = ProLoader::has('timing');
            $delaySeconds  = $hasTiming ? (int)($output['delaySeconds'] ?? 0) * (int)($output['delayUnit'] ?? 1) : 0;
            $cooldownSeconds = $hasTiming ? (int)($output['cooldownSeconds'] ?? 0) * (int)($output['cooldownUnit'] ?? 1) : 0;
            $heatupReset   = (bool)($output['heatupResetOnInterruption'] ?? true);
            $cooldownReset = (bool)($output['cooldownResetOnReactivation'] ?? true);

            if ($conditionsMet) {
                $heatupStatus = $timing->checkHeatup($stateKey, $delaySeconds);
                if (!TimingEvaluator::isHeatupPassed($heatupStatus)) {
                    if ($isFirstMatch && !$skipHeatup) {
                        break;
                    }
                    continue;
                }

                if ($timingOnly && $heatupStatus !== 'elapsed') {
                    // Poll: only the heatup expiry writes; otherwise the formula stays untouched.
                    // The cooldown bookkeeping still runs; otherwise a stale CooldownStart_
                    // remains and the next switch-off is not delayed at all.
                    $timing->markActive($stateKey, $cooldownReset);
                    if ($isFirstMatch) {
                        break;
                    }
                    continue;
                }

                $timing->markActive($stateKey, $cooldownReset);
            } else {
                $timing->cancelHeatup($stateKey, $heatupReset);
                $cooldownStatus = $timing->checkCooldown($stateKey, $cooldownSeconds);

                if (!TimingEvaluator::isCooldownOver($cooldownStatus)) {
                    if ($skipCooldown) {
                        continue;
                    }
                    if ($isFirstMatch) {
                        break;
                    }
                    continue;
                }

                $timing->markInactive($stateKey);
                $mayFallback = !$timingOnly || $cooldownStatus === 'elapsed';
                $fallbackFormula = ($mayFallback && ProLoader::has('limiter') && !empty($output['fallbackFormulaEnabled'])) ? ($output['fallbackFormula'] ?? '') : '';
                if ($fallbackFormula !== '' && $variableID > 0) {
                    $evalMap = array_merge($aliasMap, $computedOutputs);
                    if ($alias !== '' && IPS_VariableExists($variableID)) {
                        $evalMap[$alias] = GetValue($variableID);
                    }
                    try {
                        $fallbackResult = ProLoader::get('formula')->evaluate($fallbackFormula, $evalMap);
                        $this->writeOutput($variableID, $fallbackResult);
                    } catch (\Throwable $e) {
                        IPS_LogMessage('bitCONTROL', sprintf(
                            'Instance %d: Fallback formula failed for "%s": %s',
                            $this->InstanceID,
                            $alias ?: (string)$variableID,
                            $e->getMessage()
                        ));
                    }
                }
                continue;
            }

            $intervalSeconds = $hasTiming ? (int)($output['intervalSeconds'] ?? 0) * (int)($output['intervalUnit'] ?? 1) : 0;
            if (!$timing->checkInterval($stateKey, $intervalSeconds)) {
                if ($isFirstMatch && !$skipInterval) {
                    break;
                }
                continue;
            }
            $timing->markLastRun($stateKey);

            $evalMap = array_merge($aliasMap, $computedOutputs);
            if ($alias !== '' && IPS_VariableExists($variableID)) {
                $evalMap[$alias] = GetValue($variableID);
            }

            $result = ProLoader::get('formula')->evaluate($formula, $evalMap);
            $this->writeOutput($variableID, $result);

            if ($alias !== '') {
                $computedOutputs[$alias] = $result;
            }

            $label = $alias !== '' ? $alias : (string)$variableID;
            $results[] = $label . '=' . (is_scalar($result) ? (string)$result : json_encode($result));

            if ($isFirstMatch) {
                break;
            }
        }

        return !empty($results) ? implode(', ', $results) : null;
    }

    /** @param int $dueSince when this run was asked for; a deferral keeps it */
    private function evaluateExpert(array $aliasMap, int $dueSince): ?string
    {
        $lastRun = $this->ReadAttributeString('ExpertLastRun');
        $interval = $this->ReadPropertyInteger('ExpertInterval') * $this->ReadPropertyInteger('ExpertIntervalUnit');
        if ($interval > 0 && (int)$lastRun > 0 && (time() - (int)$lastRun) < $interval) {
            // Skipped for good, a deferred request too: made up for after the
            // interval, it would command without a trigger, hours later.
            return null;
        }

        $script = $this->ReadPropertyString('ExpertScript');
        if ($script === '') {
            return null;
        }

        if (ScriptCapacity::freeThreads() < self::EXPERT_THREADS) {
            return $this->deferExpert($dueSince);
        }

        if ($interval > 0) {
            $this->WriteAttributeString('ExpertLastRun', (string)time());
        }

        $aliasToVariable = $this->expertOutputVariables();
        try {
            $results = ProLoader::get('expert')->execute($script, $aliasMap, array_keys($aliasToVariable));
        } catch (\Throwable $e) {
            if ($e->getCode() === self::EXPERT_CAPACITY_REFUSED) {
                // Nothing ran, so the interval is not consumed.
                $this->WriteAttributeString('ExpertLastRun', $lastRun);
                if ($this->countExpertRefusal() < self::EXPERT_MAX_REFUSALS) {
                    return $this->deferExpert($dueSince, $e->getMessage());
                }
            }
            return $this->failExpert($e);
        }

        try {
            return $this->writeExpertOutputs($results, $aliasToVariable);
        } catch (\Throwable $e) {
            return $this->failExpert($e);
        }
    }

    /** @return array<string, int> output alias => variable */
    private function expertOutputVariables(): array
    {
        $aliasToVariable = [];
        foreach (json_decode($this->ReadPropertyString('ExpertOutputs'), true) ?: [] as $output) {
            $alias = $output['alias'] ?? '';
            $variableID = $output['variableID'] ?? 0;
            if ($alias !== '' && $variableID > 0) {
                $aliasToVariable[$alias] = $variableID;
            }
        }

        return $aliasToVariable;
    }

    private function writeExpertOutputs(array $results, array $aliasToVariable): string
    {
        $this->WriteAttributeInteger('ExpertRefusals', 0);

        // A Pro package older than this module has no such method.
        $provider = ProLoader::get('expert');
        $printed = method_exists($provider, 'lastPrinted') ? $provider->lastPrinted() : '';
        if ($printed !== '') {
            $this->SendDebug('ExpertOutput', $printed, 0);
        }

        if (!$this->expertEnabled()) {
            return 'Discarded: the instance was deactivated or left the expert mode during the run';
        }

        foreach ($results as $alias => $value) {
            if ($value !== null && isset($aliasToVariable[$alias])) {
                $this->writeOutput($aliasToVariable[$alias], $value);
            }
        }

        return !empty($results) ? implode(', ', array_map(
            static fn (string $k, mixed $v) => $k . '=' . (is_scalar($v) ? (string)$v : json_encode($v)),
            array_keys($results),
            array_values($results)
        )) : 'executed';
    }

    private function failExpert(\Throwable $error): string
    {
        $this->WriteAttributeInteger('ExpertRefusals', 0);
        $this->SendDebug('ExpertEvaluation', $error->getMessage(), 0);
        $this->SetStatus(203);

        return 'Error: ' . $error->getMessage();
    }

    private function countExpertRefusal(): int
    {
        $refusals = $this->ReadAttributeInteger('ExpertRefusals') + 1;
        $this->WriteAttributeInteger('ExpertRefusals', $refusals);

        return $refusals;
    }

    private function expertEnabled(): bool
    {
        return $this->ReadPropertyBoolean('Active') && $this->ReadPropertyInteger('Mode') === self::MODE_EXPERT;
    }

    /**
     * Remembers that a run is due since the given time. Only the fact is kept,
     * never the values: the retry reads the triggers as they are then, so any
     * number of deferred runs is one run.
     */
    private function deferExpert(int $since, string $reason = 'no free script thread'): string
    {
        if ($this->expertEnabled()) {
            $this->WriteAttributeInteger('ExpertPendingSince', $since);
            $this->armExpertRetry();
            $this->SendDebug('ExpertEvaluation', 'deferred: ' . $reason, 0);
        }

        return 'Deferred: ' . $reason;
    }

    /** Takes a pending run up again after a restart or a new configuration. */
    private function resumeExpert(): void
    {
        $since = $this->ReadAttributeInteger('ExpertPendingSince');
        if ($since > 0 && !$this->dropOutdatedExpertRun($since)) {
            $this->armExpertRetry();
        }
    }

    /** A command whose reason has passed is not made up for, neither after a restart nor after a long overload. */
    private function dropOutdatedExpertRun(int $since): bool
    {
        if (time() - $since <= self::EXPERT_PENDING_VALID_SECONDS) {
            return false;
        }
        $this->SendDebug('ExpertEvaluation', 'deferred run dropped: due since ' . date('Y-m-d H:i:s', $since), 0);
        $this->settleExpert();

        return true;
    }

    private function armExpertRetry(): void
    {
        $this->SetTimerInterval('ExpertRetry', self::EXPERT_RETRY_MS + random_int(0, self::EXPERT_RETRY_SPREAD_MS));
    }

    private function settleExpert(): void
    {
        $this->WriteAttributeInteger('ExpertPendingSince', 0);
        $this->SetTimerInterval('ExpertRetry', 0);
    }

    private function evaluateCombined(array $aliasMap, bool $timingOnly = false): ?string
    {
        $combinedOrder  = json_decode($this->ReadPropertyString('CombinedOrder'), true) ?: [];
        $evaluationMode = $this->ReadPropertyInteger('CombinedEvaluation');
        $hasTiming      = ProLoader::has('timing');
        $skipHeatup     = $hasTiming && $this->ReadPropertyBoolean('CombinedSkipHeatup');
        $skipCooldown   = $hasTiming && $this->ReadPropertyBoolean('CombinedSkipCooldown');
        $skipInterval   = $hasTiming && $this->ReadPropertyBoolean('CombinedSkipInterval');
        $isFirstMatch   = $evaluationMode === 0;

        $rules          = json_decode($this->ReadPropertyString('Rules'), true) ?: [];
        $formulaOutputs = json_decode($this->ReadPropertyString('FormulaOutputs'), true) ?: [];

        $refs = $this->resolveCombinedRefs($combinedOrder, $rules, $formulaOutputs);

        $results = [];

        foreach ($refs as $ref) {
            [$type, $indexStr] = explode(':', $ref, 2);
            $index = (int)$indexStr;

            if ($type === 'rule' && isset($rules[$index])) {
                $result = $this->runRuleEvaluator([$rules[$index]], 1, $skipHeatup, $skipCooldown, $skipInterval, 'combined', $timingOnly);
                if ($result !== null) {
                    $results[] = $result;
                    if ($isFirstMatch) {
                        break;
                    }
                }
            } elseif ($type === 'formula' && isset($formulaOutputs[$index])) {
                $result = $this->runFormulaEvaluator([$formulaOutputs[$index]], $aliasMap, 1, $skipHeatup, $skipCooldown, $skipInterval, 'combined', $timingOnly);
                if ($result !== null) {
                    $results[] = $result;
                    if ($isFirstMatch) {
                        break;
                    }
                }
            }
        }

        return !empty($results) ? implode(', ', $results) : null;
    }

    private function syncCombinedOrder(): void
    {
        $rules = json_decode($this->ReadPropertyString('Rules'), true) ?: [];
        $formulaOutputs = json_decode($this->ReadPropertyString('FormulaOutputs'), true) ?: [];
        $combinedOrder = json_decode($this->ReadPropertyString('CombinedOrder'), true) ?: [];

        $refs = $this->resolveCombinedRefs($combinedOrder, $rules, $formulaOutputs);

        $newOrder = [];
        foreach ($refs as $i => $ref) {
            [$type, $indexStr] = explode(':', $ref, 2);
            $index = (int)$indexStr;
            if ($type === 'rule' && isset($rules[$index])) {
                $newOrder[] = [
                    'ref' => $ref,
                    'position' => $i + 1,
                    'entryType' => 'Rule',
                    'entryName' => $rules[$index]['name'] ?? 'Rule ' . ($index + 1),
                    'active' => !empty($rules[$index]['active']),
                ];
            } elseif ($type === 'formula' && isset($formulaOutputs[$index])) {
                $newOrder[] = [
                    'ref' => $ref,
                    'position' => $i + 1,
                    'entryType' => 'Formula',
                    'entryName' => $formulaOutputs[$index]['alias'] ?? 'Formula ' . ($index + 1),
                    'active' => !empty($formulaOutputs[$index]['active']),
                ];
            }
        }

        if (json_encode($newOrder) === json_encode($combinedOrder)) {
            return;
        }

        IPS_SetProperty($this->InstanceID, 'CombinedOrder', json_encode($newOrder));
        IPS_ApplyChanges($this->InstanceID);
    }

    private function resolveCombinedRefs(array $combinedOrder, array $rules, array $formulaOutputs): array
    {
        $refs = [];
        foreach ($combinedOrder as $entry) {
            $ref = is_array($entry) ? ($entry['ref'] ?? '') : (string)$entry;
            if (is_string($ref) && str_contains($ref, ':')) {
                $refs[] = $ref;
            }
        }

        $allRefs = [];
        foreach ($rules as $i => $rule) {
            $allRefs[] = 'rule:' . $i;
        }
        foreach ($formulaOutputs as $i => $output) {
            $allRefs[] = 'formula:' . $i;
        }

        foreach ($allRefs as $ref) {
            if (!in_array($ref, $refs, true)) {
                $refs[] = $ref;
            }
        }

        return $refs;
    }

    private function featureUnavailable(string $mode, string $tier): ?string
    {
        $this->SendDebug('Evaluate', sprintf('%s mode requires bitCONTROL %s', $mode, $tier), 0);
        return sprintf('%s mode unavailable', $mode);
    }

    private function ensureProLoader(): void
    {
        ProLoader::boot(__DIR__ . '/../bitLICENSEclient/data', 'bitrule');
    }

    private function stateAttributeForMode(int $mode): string
    {
        return match ($mode) {
            1 => 'FormulaState',
            3 => 'CombinedState',
            default => 'RuleState',
        };
    }

    /** The one state key of a formula output — used by evaluation, prune and timers alike. */
    private function formulaStateKey(array $output): string
    {
        $alias = $output['alias'] ?? '';
        $variableID = $output['variableID'] ?? 0;
        return preg_replace('/[^a-zA-Z0-9_]/', '_', $alias ?: (string)$variableID);
    }

    public function UIGetTriggerPopupForm(mixed $row): array
    {
        $row         = json_decode(json_encode($row), true) ?? [];
        $type        = $row['type'] ?? 'event';
        $dayPattern  = (int)($row['dayPattern'] ?? 0);
        $timePattern = (int)($row['timePattern'] ?? 0);
        $unlimited   = (bool)($row['unlimited'] ?? true);
        $isEvent     = $type === 'event';

        $hasInterval   = in_array($dayPattern, [0, 1, 2], true);
        $hasDateBounds = in_array($dayPattern, [0, 1, 2, 3], true);
        $suffixes      = [0 => ' Tag(e)', 1 => ' Woche(n)', 2 => ' Monat(e)'];
        $tSuffixes     = [1 => ' Sek.', 2 => ' Min.', 3 => ' Std.'];

        $form = [
            ['type' => 'CheckBox', 'name' => 'active', 'caption' => 'Active'],
            ['type' => 'Select', 'name' => 'type', 'caption' => 'Type',
                'options' => [['caption' => 'Event', 'value' => 'event'], ['caption' => 'Cyclic', 'value' => 'cyclic']],
                'onChange' => 'BIT_UIToggleTriggerType($id, $type);'],

            ['type' => 'SelectVariable', 'name' => 'variableID', 'caption' => 'Variable'],
            ['type' => 'RowLayout', 'name' => 'triggerRow', 'items' => [
                ['type' => 'Select', 'name' => 'eventType', 'caption' => 'Trigger',
                    'options' => [
                        ['caption' => 'On Change',      'value' => 1], ['caption' => 'On Update',     'value' => 0],
                        ['caption' => 'Limit Exceed',   'value' => 2], ['caption' => 'Limit Drop',    'value' => 3],
                        ['caption' => 'Specific Value', 'value' => 4],
                    ],
                    'onChange' => 'BIT_UIToggleThreshold($id, $eventType);'],
                ['type' => 'ValidationTextBox', 'name' => 'threshold', 'caption' => 'Threshold',
                    'visible' => $isEvent && in_array((int)($row['eventType'] ?? 1), [2, 3, 4], true)],
                ['type' => 'Select', 'name' => 'triggerRepeat', 'caption' => 'Subsequent Execution',
                    'options' => [
                        ['caption' => 'Once on first condition match', 'value' => 0],
                        ['caption' => 'On each update while condition met', 'value' => 1],
                    ],
                    'visible' => $isEvent && in_array((int)($row['eventType'] ?? 1), [2, 3, 4], true)],
                ['type' => 'NumberSpinner', 'name' => 'triggerLimit', 'caption' => 'Execution Limit',
                    'minimum' => 0, 'suffix' => ' (0 = unlimited)',
                    'visible' => $isEvent && in_array((int)($row['eventType'] ?? 1), [2, 3, 4], true)],
            ]],
            ['type' => 'ExpansionPanel', 'name' => 'triggerConditionsPanel', 'caption' => 'Event Conditions',
                'expanded' => false, 'visible' => $isEvent, 'items' => [
                ['type' => 'SelectCondition', 'name' => 'triggerConditions', 'multi' => true, 'caption' => ' '],
            ]],
            ['type' => 'ValidationTextBox', 'name' => 'alias', 'caption' => 'Alias',
                'validate'  => '^\$[a-zA-Z_][a-zA-Z0-9_]*$',
                'onChange'  => 'BIT_UIValidateAlias($id, $alias);'],
            ['type' => 'Label', 'name' => 'aliasError', 'caption' => '', 'foreground' => '0xFF0000'],

            ['type' => 'RowLayout', 'name' => 'dayPatternRow', 'items' => [
                ['type' => 'Select', 'name' => 'dayPattern', 'caption' => 'Day Pattern',
                    'options' => [
                        ['caption' => 'Day Interval',      'value' => 0], ['caption' => 'Week Interval',   'value' => 1],
                        ['caption' => 'Month Interval',    'value' => 2], ['caption' => 'One Day per Year', 'value' => 3],
                        ['caption' => 'Specific Date',     'value' => 4],
                    ],
                    'onChange' => 'BIT_UIToggleCyclicFields($id, $dayPattern);'],
                ['type' => 'NumberSpinner', 'name' => 'dayInterval', 'caption' => 'Every', 'minimum' => 1,
                    'suffix' => $suffixes[$dayPattern] ?? ' Tag(e)'],
            ]],

            ['type' => 'RowLayout', 'name' => 'weekdayRow', 'items' => [
                ['type' => 'CheckBox', 'name' => 'wdMon', 'caption' => 'Mo'],
                ['type' => 'CheckBox', 'name' => 'wdTue', 'caption' => 'Tu'],
                ['type' => 'CheckBox', 'name' => 'wdWed', 'caption' => 'We'],
                ['type' => 'CheckBox', 'name' => 'wdThu', 'caption' => 'Th'],
                ['type' => 'CheckBox', 'name' => 'wdFri', 'caption' => 'Fr'],
                ['type' => 'CheckBox', 'name' => 'wdSat', 'caption' => 'Sa'],
                ['type' => 'CheckBox', 'name' => 'wdSun', 'caption' => 'Su'],
            ]],

            ['type' => 'RowLayout', 'name' => 'monthRow', 'items' => [
                ['type' => 'Select', 'name' => 'monthOrdinal', 'caption' => 'On',
                    'options' => [
                        ['caption' => '1.', 'value' => 1], ['caption' => '2.', 'value' => 2],
                        ['caption' => '3.', 'value' => 3], ['caption' => '4.', 'value' => 4],
                        ['caption' => 'Last.', 'value' => 5],
                    ]],
                ['type' => 'Select', 'name' => 'monthDayType', 'caption' => 'Day Type',
                    'options' => [
                        ['caption' => 'Day', 'value' => 0],        ['caption' => 'Weekday',   'value' => 1],
                        ['caption' => 'Monday', 'value' => 2],     ['caption' => 'Tuesday',   'value' => 3],
                        ['caption' => 'Wednesday', 'value' => 4],  ['caption' => 'Thursday',  'value' => 5],
                        ['caption' => 'Friday', 'value' => 6],     ['caption' => 'Saturday',  'value' => 7],
                        ['caption' => 'Sunday', 'value' => 8],
                    ]],
            ]],

            ['type' => 'RowLayout', 'name' => 'yearRow', 'items' => [
                ['type' => 'NumberSpinner', 'name' => 'yearDay', 'caption' => 'Day', 'minimum' => 1, 'maximum' => 31],
                ['type' => 'Select', 'name' => 'yearMonth', 'caption' => 'Month',
                    'options' => [
                        ['caption' => 'January', 'value' => 1],    ['caption' => 'February',  'value' => 2],
                        ['caption' => 'March',   'value' => 3],    ['caption' => 'April',     'value' => 4],
                        ['caption' => 'May',     'value' => 5],    ['caption' => 'June',      'value' => 6],
                        ['caption' => 'July',    'value' => 7],    ['caption' => 'August',    'value' => 8],
                        ['caption' => 'September', 'value' => 9],  ['caption' => 'October',   'value' => 10],
                        ['caption' => 'November',  'value' => 11], ['caption' => 'December',  'value' => 12],
                    ]],
            ]],

            ['type' => 'SelectDate', 'name' => 'specificDate', 'caption' => 'On'],
            ['type' => 'RowLayout', 'name' => 'dateRow', 'items' => [
                ['type' => 'SelectDate', 'name' => 'dateFrom',  'caption' => 'From'],
                ['type' => 'SelectDate', 'name' => 'dateTo',    'caption' => 'To'],
                ['type' => 'CheckBox',   'name' => 'unlimited', 'caption' => 'Unlimited',
                    'onChange' => 'BIT_UIToggleUnlimited($id, $unlimited);'],
            ]],

            ['type' => 'RowLayout', 'name' => 'timePatternRow', 'items' => [
                ['type' => 'Select', 'name' => 'timePattern', 'caption' => 'Time Pattern',
                    'options' => [
                        ['caption' => 'At Specific Time', 'value' => 0], ['caption' => 'Every Second', 'value' => 1],
                        ['caption' => 'Every Minute',     'value' => 2], ['caption' => 'Every Hour',   'value' => 3],
                    ],
                    'onChange' => 'BIT_UIToggleTimePattern($id, $timePattern);'],
                ['type' => 'SelectTime',    'name' => 'timeValue',    'caption' => 'At'],
                ['type' => 'NumberSpinner', 'name' => 'timeInterval', 'caption' => 'Every', 'minimum' => 1,
                    'suffix' => $tSuffixes[$timePattern] ?? ''],
            ]],
            ['type' => 'RowLayout', 'name' => 'timeRow', 'items' => [
                ['type' => 'SelectTime', 'name' => 'timeFrom', 'caption' => 'From'],
                ['type' => 'SelectTime', 'name' => 'timeTo',   'caption' => 'To'],
            ]],
        ];

        foreach ($form as &$el) {
            $name = $el['name'] ?? '';
            $el['visible'] = match ($name) {
                'type' => true,
                'variableID', 'triggerRow', 'eventType' => $isEvent,
                'threshold' => $isEvent && in_array((int)($row['eventType'] ?? 1), [2, 3, 4], true),
                'triggerConditionsPanel' => $isEvent,
                'alias' => $isEvent,
                'aliasError' => false,
                'dayPattern', 'timePattern' => !$isEvent,
                'dayPatternRow', 'dayInterval' => !$isEvent && $hasInterval,
                'weekdayRow', 'wdMon', 'wdTue', 'wdWed', 'wdThu', 'wdFri', 'wdSat', 'wdSun' => !$isEvent && $dayPattern === 1,
                'monthRow', 'monthOrdinal', 'monthDayType' => !$isEvent && $dayPattern === 2,
                'yearRow', 'yearDay', 'yearMonth' => !$isEvent && $dayPattern === 3,
                'specificDate' => !$isEvent && $dayPattern === 4,
                'dateRow', 'dateFrom', 'unlimited' => !$isEvent && $hasDateBounds,
                'dateTo' => !$isEvent && $hasDateBounds && !$unlimited,
                'timePatternRow', 'timeValue' => !$isEvent && $timePattern === 0,
                'timeRow', 'timeInterval', 'timeFrom', 'timeTo' => !$isEvent && $timePattern > 0,
                default => true,
            };
        }
        unset($el);

        usort($form, fn ($a, $b) => ($b['visible'] ? 1 : 0) - ($a['visible'] ? 1 : 0));

        return $form;
    }

    public function UIToggleRuleSkip(int $mode): void
    {
        $visible = $mode === 0;
        $this->UpdateFormField('RuleSkipHeatup', 'visible', $visible);
        $this->UpdateFormField('RuleSkipCooldown', 'visible', $visible);
        $this->UpdateFormField('RuleSkipInterval', 'visible', $visible);
    }

    public function UIGetRulePopupForm(mixed $row): array
    {
        $this->ensureProLoader();
        $row = json_decode(json_encode($row), true) ?? [];
        FormBuilder::setTranslator(fn (string $s) => $this->Translate($s));
        return FormBuilder::buildRulePopupForm($row);
    }

    public function UIGetFormulaPopupForm(mixed $row): array
    {
        $this->ensureProLoader();
        $row = json_decode(json_encode($row), true) ?? [];
        $triggers = $this->getAllTriggers();
        $triggerAliases = array_filter(array_column(
            array_filter($triggers, fn ($t) => ($t['type'] ?? 'event') === 'event'),
            'alias'
        ));
        FormBuilder::setTranslator(fn (string $s) => $this->Translate($s));
        return FormBuilder::buildFormulaPopupForm($row, $triggerAliases);
    }

    public function UIGetCombinedPopupForm(mixed $row): array
    {
        $this->ensureProLoader();
        $row = json_decode(json_encode($row), true) ?? [];
        $ref = $row['ref'] ?? '';
        FormBuilder::setTranslator(fn (string $s) => $this->Translate($s));

        $form = [];
        $data = [];
        if (str_starts_with($ref, 'rule:')) {
            $index = (int)substr($ref, 5);
            $rules = json_decode($this->ReadPropertyString('Rules'), true) ?: [];
            $data = $rules[$index] ?? [];
            $form = FormBuilder::buildRulePopupForm($data);
        } elseif (str_starts_with($ref, 'formula:')) {
            $index = (int)substr($ref, 8);
            $formulaOutputs = json_decode($this->ReadPropertyString('FormulaOutputs'), true) ?: [];
            $data = $formulaOutputs[$index] ?? [];
            $triggers = $this->getAllTriggers();
            $triggerAliases = array_filter(array_column(
                array_filter($triggers, fn ($t) => ($t['type'] ?? 'event') === 'event'),
                'alias'
            ));
            $form = FormBuilder::buildFormulaPopupForm($data, $triggerAliases);
        }

        $this->applyValuesAndDisable($form, $data);

        return $form;
    }

    private function applyValuesAndDisable(array &$form, array $data): void
    {
        foreach ($form as &$element) {
            if (!is_array($element)) {
                continue;
            }
            $element['enabled'] = false;
            $name = $element['name'] ?? '';
            if ($name !== '' && array_key_exists($name, $data)) {
                $element['value'] = $data[$name];
            }
            if (isset($element['items'])) {
                $this->applyValuesAndDisable($element['items'], $data);
            }
        }
        unset($element);
    }

    public function UIToggleFallbackActions(bool $enabled): void
    {
        $this->UpdateFormField('fallbackActions', 'visible', $enabled);
    }

    public function UIToggleFallbackFormula(bool $enabled): void
    {
        $this->UpdateFormField('fallbackFormula', 'visible', $enabled);
    }

    public function UIToggleFormulaSkip(int $mode): void
    {
        $visible = $mode === 0;
        $this->UpdateFormField('FormulaSkipHeatup', 'visible', $visible);
        $this->UpdateFormField('FormulaSkipCooldown', 'visible', $visible);
        $this->UpdateFormField('FormulaSkipInterval', 'visible', $visible);
    }

    public function UIToggleCombinedSkip(int $mode): void
    {
        $visible = $mode === 0;
        $this->UpdateFormField('CombinedSkipHeatup', 'visible', $visible);
        $this->UpdateFormField('CombinedSkipCooldown', 'visible', $visible);
        $this->UpdateFormField('CombinedSkipInterval', 'visible', $visible);
    }

    public function UIToggleTriggerType(string $type): void
    {
        $isEvent = $type === 'event';

        $this->UpdateFormField('variableID', 'visible', $isEvent);
        $this->UpdateFormField('triggerRow', 'visible', $isEvent);
        $this->UpdateFormField('eventType', 'visible', $isEvent);
        $this->UpdateFormField('threshold', 'visible', false);
        $this->UpdateFormField('triggerConditionsPanel', 'visible', $isEvent);
        $this->UpdateFormField('alias', 'visible', $isEvent);

        $this->UpdateFormField('dayPatternRow', 'visible', !$isEvent);
        $this->UpdateFormField('dayPattern', 'visible', !$isEvent);
        $this->UpdateFormField('timePatternRow', 'visible', !$isEvent);
        $this->UpdateFormField('timePattern', 'visible', !$isEvent);

        foreach ([
            'dayPatternRow', 'dayInterval', 'weekdayRow', 'wdMon', 'wdTue', 'wdWed', 'wdThu', 'wdFri', 'wdSat', 'wdSun',
            'monthRow', 'monthOrdinal', 'monthDayType', 'yearRow', 'yearDay', 'yearMonth',
            'dateRow', 'dateFrom', 'unlimited', 'dateTo', 'specificDate',
            'timePatternRow', 'timeRow', 'timeValue', 'timeInterval', 'timeFrom', 'timeTo',
        ] as $f) {
            $this->UpdateFormField($f, 'visible', false);
        }

        if (!$isEvent) {
            $this->UIToggleCyclicFields(0);
            $this->UIToggleTimePattern(0);
        }
    }

    public function UIRefreshTriggers(mixed $currentTriggers): void
    {
        $triggers = json_decode(json_encode($currentTriggers), true) ?: [];
        $values      = [];
        $seenAliases = [];
        foreach ($triggers as $trigger) {
            $color  = FormBuilder::triggerRowColor($trigger, $seenAliases);
            $type   = $trigger['type'] ?? 'event';
            $alias  = $trigger['alias'] ?? '';

            if ($type === 'event') {
                if ($alias === '') {
                    $status = $this->Translate('Alias must not be empty');
                } elseif (in_array($alias, $seenAliases, true)) {
                    $status = $this->Translate('Alias must be unique');
                } elseif (!preg_match('/^\$[a-zA-Z_][a-zA-Z0-9_]*$/', $alias)) {
                    $status = $this->Translate('Invalid alias detected');
                } elseif (($trigger['variableID'] ?? 0) === 0) {
                    $status = $this->Translate('Variable does not exist');
                } else {
                    $status = 'OK';
                    $cond = $trigger['triggerConditions'] ?? '[]';
                    $condArr = is_string($cond) ? (json_decode($cond, true) ?: []) : (is_array($cond) ? $cond : []);
                    $condCount = count($condArr);
                    if ($condCount > 0) {
                        $status .= ' [+' . $condCount . ']';
                    }
                }
                if ($alias !== '') {
                    $seenAliases[] = $alias;
                }
            } else {
                $status = FormBuilder::formatCyclicStatusTranslated($trigger, fn (string $s) => $this->Translate($s));
            }

            $values[] = array_merge($trigger, ['rowColor' => $color, 'triggerStatus' => $status]);
        }

        $this->UpdateFormField('Triggers', 'values', json_encode($values));
    }

    public function UIValidateFormulaField(string $formula): void
    {
        $this->ensureProLoader();
        $triggers = $this->getAllTriggers();
        $mode     = $this->ReadPropertyInteger('Mode');
        $outputs  = $this->getAllOutputs($mode);
        $allAliases = $this->collectAllAliases($triggers, $outputs);

        $error    = $formula === '' ? '' : (ProLoader::has('formula') ? ProLoader::get('formula')->validate($formula, $allAliases) : 'Formula mode requires bitCONTROL Plus');
        $hasError = $error !== '';

        $this->UpdateFormField('formulaError', 'caption', $hasError ? $error : '');
        $this->UpdateFormField('formulaError', 'visible', $hasError);
        $this->UpdateFormField('formula', 'caption', $hasError ? '⚠ Formula' : 'Formula');
    }

    public function UIValidateFallbackFormulaField(string $formula): void
    {
        $this->ensureProLoader();
        $triggers = $this->getAllTriggers();
        $mode     = $this->ReadPropertyInteger('Mode');
        $outputs  = $this->getAllOutputs($mode);
        $allAliases = $this->collectAllAliases($triggers, $outputs);

        $error    = $formula === '' ? '' : (ProLoader::has('formula') ? ProLoader::get('formula')->validate($formula, $allAliases) : 'Formula mode requires bitCONTROL Plus');
        $hasError = $error !== '';

        $this->UpdateFormField('fallbackFormulaError', 'caption', $hasError ? $error : '');
        $this->UpdateFormField('fallbackFormulaError', 'visible', $hasError);
        $this->UpdateFormField('fallbackFormula', 'caption', $hasError ? '⚠ Fallback' : ' ');
    }

    public function UIValidateAlias(string $alias): void
    {
        $existing = [];
        $triggers = json_decode($this->ReadPropertyString('Triggers'), true) ?: [];
        foreach ($triggers as $t) {
            $a = $t['alias'] ?? '';
            if ($a !== '') {
                $existing[] = $a;
            }
        }

        $error    = AliasValidator::validate($alias, $existing);
        $hasError = $error !== '';

        $this->UpdateFormField('aliasError', 'visible', $hasError);
        $this->UpdateFormField('aliasError', 'caption', $hasError ? $error : '');
    }

    public function UIToggleThreshold(int $eventType): void
    {
        $this->UpdateFormField('triggerRow', 'visible', true);
        $this->UpdateFormField('threshold', 'visible', in_array($eventType, [2, 3, 4], true));
        $this->UpdateFormField('triggerRepeat', 'visible', in_array($eventType, [2, 3, 4], true));
        $this->UpdateFormField('triggerLimit', 'visible', in_array($eventType, [2, 3, 4], true));
    }

    public function UIToggleCyclicFields(int $dayPattern): void
    {
        $hasInterval = in_array($dayPattern, [0, 1, 2], true);
        $this->UpdateFormField('dayPatternRow', 'visible', true);
        $this->UpdateFormField('dayInterval', 'visible', $hasInterval);
        $suffixes = [0 => ' Tag(e)', 1 => ' Woche(n)', 2 => ' Monat(e)'];
        $this->UpdateFormField('dayInterval', 'suffix', $suffixes[$dayPattern] ?? '');

        $this->UpdateFormField('weekdayRow', 'visible', $dayPattern === 1);
        foreach (['wdMon', 'wdTue', 'wdWed', 'wdThu', 'wdFri', 'wdSat', 'wdSun'] as $f) {
            $this->UpdateFormField($f, 'visible', $dayPattern === 1);
        }

        $this->UpdateFormField('monthRow', 'visible', $dayPattern === 2);
        $this->UpdateFormField('monthOrdinal', 'visible', $dayPattern === 2);
        $this->UpdateFormField('monthDayType', 'visible', $dayPattern === 2);

        $this->UpdateFormField('yearRow', 'visible', $dayPattern === 3);
        $this->UpdateFormField('yearDay', 'visible', $dayPattern === 3);
        $this->UpdateFormField('yearMonth', 'visible', $dayPattern === 3);

        $hasDateBounds = in_array($dayPattern, [0, 1, 2, 3], true);
        $this->UpdateFormField('dateRow', 'visible', $hasDateBounds);
        $this->UpdateFormField('dateFrom', 'visible', $hasDateBounds);
        $this->UpdateFormField('unlimited', 'visible', $hasDateBounds);
        $this->UpdateFormField('dateTo', 'visible', false);

        $this->UpdateFormField('specificDate', 'visible', $dayPattern === 4);
    }

    public function UIToggleUnlimited(bool $unlimited): void
    {
        $this->UpdateFormField('dateTo', 'visible', !$unlimited);
    }

    public function UIToggleTimePattern(int $timePattern): void
    {
        $isInterval = $timePattern > 0;
        $this->UpdateFormField('timePatternRow', 'visible', true);
        $this->UpdateFormField('timeValue', 'visible', !$isInterval);
        $this->UpdateFormField('timeRow', 'visible', $isInterval);
        $this->UpdateFormField('timeInterval', 'visible', $isInterval);
        $this->UpdateFormField('timeFrom', 'visible', $isInterval);
        $this->UpdateFormField('timeTo', 'visible', $isInterval);
        $suffixes = [1 => ' Sek.', 2 => ' Min.', 3 => ' Std.'];
        if (isset($suffixes[$timePattern])) {
            $this->UpdateFormField('timeInterval', 'suffix', $suffixes[$timePattern]);
        }
    }

    private function getAllTriggers(): array
    {
        return json_decode($this->ReadPropertyString('Triggers'), true) ?: [];
    }

    private function getAllOutputs(int $mode): array
    {
        return match ($mode) {
            1 => json_decode($this->ReadPropertyString('FormulaOutputs'), true) ?: [],
            2 => json_decode($this->ReadPropertyString('ExpertOutputs'), true) ?: [],
            3 => json_decode($this->ReadPropertyString('FormulaOutputs'), true) ?: [],
            default => [],
        };
    }

    private function collectAllAliases(array $triggers, array $outputs): array
    {
        $aliases = [];

        foreach ($triggers as $trigger) {
            $alias = $trigger['alias'] ?? '';
            if ($alias !== '') {
                $aliases[] = $alias;
            }
        }

        foreach ($outputs as $output) {
            $alias = $output['alias'] ?? '';
            if ($alias !== '') {
                $aliases[] = $alias;
            }
        }

        return $aliases;
    }

    private function pruneOrphanedState(int $mode): void
    {
        if ($mode === 0) {
            $rules = json_decode($this->ReadPropertyString('Rules'), true) ?: [];
            $validKeys = array_column(RuleEvaluator::stateKeys($rules), 'key');
            $state = json_decode($this->ReadAttributeString('RuleState'), true) ?: [];
            $pruned = $this->pruneStateKeys($state, $validKeys);
            $this->WriteAttributeString('RuleState', json_encode($pruned));
        }

        if ($mode === 1) {
            $formulaOutputs = json_decode($this->ReadPropertyString('FormulaOutputs'), true) ?: [];
            $validKeys = array_map(fn ($o) => $this->formulaStateKey($o), $formulaOutputs);
            $state = json_decode($this->ReadAttributeString('FormulaState'), true) ?: [];
            $pruned = $this->pruneStateKeys($state, $validKeys);
            $this->WriteAttributeString('FormulaState', json_encode($pruned));
        }

        if ($mode === 3) {
            $rules = json_decode($this->ReadPropertyString('Rules'), true) ?: [];
            $formulaOutputs = json_decode($this->ReadPropertyString('FormulaOutputs'), true) ?: [];
            // Combined evaluates every rule on its own → its key is always rank 0.
            $validKeys = array_merge(
                array_map(static fn ($r) => RuleEvaluator::ruleKey($r, 0), $rules),
                array_map(fn ($o) => $this->formulaStateKey($o), $formulaOutputs)
            );
            $state = json_decode($this->ReadAttributeString('CombinedState'), true) ?: [];
            $pruned = $this->pruneStateKeys($state, $validKeys);
            $this->WriteAttributeString('CombinedState', json_encode($pruned));
        }
    }

    private function pruneStateKeys(array $state, array $validKeys): array
    {
        $prefixes = ['HeatupStart_', 'HeatupDone_', 'WasActive_', 'CooldownStart_', 'LastRun_', 'DelayStart_'];
        $pruned = [];

        foreach ($state as $key => $value) {
            $isOrphan = false;
            foreach ($prefixes as $prefix) {
                if (str_starts_with($key, $prefix)) {
                    $stateKey = substr($key, strlen($prefix));
                    if (!in_array($stateKey, $validKeys, true)) {
                        $isOrphan = true;
                    }
                    break;
                }
            }
            if (!$isOrphan) {
                $pruned[$key] = $value;
            }
        }

        return $pruned;
    }

    private function readState(string $source, string $key): int
    {
        $attribute = match ($source) {
            'rule' => 'RuleState',
            'formula' => 'FormulaState',
            'combined' => 'CombinedState',
            default => 'RuleState',
        };
        $state = json_decode($this->ReadAttributeString($attribute), true) ?: [];
        return $state[$key] ?? 0;
    }

    private function writeState(string $source, string $key, int $value): void
    {
        $attribute = match ($source) {
            'rule' => 'RuleState',
            'formula' => 'FormulaState',
            'combined' => 'CombinedState',
            default => 'RuleState',
        };
        $state = json_decode($this->ReadAttributeString($attribute), true) ?: [];
        if ((int)($state[$key] ?? 0) === $value) {
            // The timing pass writes an unchanged markInactive/markActive on every poll;
            // without this guard the whole attribute would be serialized again each time.
            return;
        }
        $state[$key] = $value;
        $this->WriteAttributeString($attribute, json_encode($state));
    }

    private function writeOutput(int $variableID, mixed $value): void
    {
        $var = IPS_GetVariable($variableID);
        if ($var['VariableAction'] > 0 && $var['VariableCustomAction'] === 0) {
            RequestAction($variableID, $value);
        } else {
            SetValue($variableID, $value);
        }
    }
}

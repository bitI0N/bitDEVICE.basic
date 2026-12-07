<?php

declare(strict_types=1);

namespace Bition\Software\BitControl;

use Bition\Software\BitLicense\ProLoader;

class RuleEvaluator
{
    private int $instanceID;
    private TimingEvaluator $timing;

    public function __construct(int $instanceID, callable $readState, callable $writeState)
    {
        $this->instanceID = $instanceID;
        $this->timing = new TimingEvaluator($readState, $writeState);
    }

    public function evaluate(array $rules, int $evaluationMode, bool $skipHeatup = false, bool $skipCooldown = false, bool $skipInterval = false, bool $timingEnabled = true, bool $fallbackEnabled = true, bool $timingOnly = false): ?string
    {
        $isFirstMatch = $evaluationMode === 0;

        $activeRuleName = null;

        foreach (self::stateKeys($rules) as $entry) {
            $stateKey = $entry['key'];
            $rule     = $entry['rule'];
            $conditionsMet = $this->checkConditions($rule);

            $heatupReset   = (bool)($rule['heatupResetOnInterruption'] ?? true);
            $cooldownReset = (bool)($rule['cooldownResetOnReactivation'] ?? true);

            if ($conditionsMet) {
                $delaySeconds = $timingEnabled ? (int)($rule['delaySeconds'] ?? 0) * (int)($rule['delayUnit'] ?? 1) : 0;

                $heatupStatus = $this->timing->checkHeatup($stateKey, $delaySeconds);
                if (!TimingEvaluator::isHeatupPassed($heatupStatus)) {
                    if ($isFirstMatch && !$skipHeatup) {
                        return ($rule['name'] ?? '') . ' (heatup)';
                    }
                    $activeRuleName = ($rule['name'] ?? '') . ' (heatup)';
                    continue;
                }

                // Timing pass: only the moment the heatup expires may switch.
                $shouldExecute = !$timingOnly || $heatupStatus === 'elapsed';

                if ($shouldExecute) {
                    $intervalSeconds = $timingEnabled ? (int)($rule['intervalSeconds'] ?? 0) * (int)($rule['intervalUnit'] ?? 1) : 0;
                    if (!$this->timing->checkInterval($stateKey, $intervalSeconds)) {
                        if ($isFirstMatch && !$skipInterval) {
                            return null;
                        }
                        continue;
                    }

                    $this->executeActions($rule);
                    $this->timing->markActive($stateKey, $cooldownReset);
                    $this->timing->markLastRun($stateKey);
                } else {
                    // Timing pass without an expiry: no actions, no markLastRun — but the
                    // bookkeeping must still run. Otherwise a rule whose condition becomes
                    // true again without a trigger (e.g. a time window) keeps its stale
                    // CooldownStart_ and the next switch-off counts as expired at once.
                    $this->timing->markActive($stateKey, $cooldownReset);
                }

                if ($isFirstMatch) {
                    return $rule['name'] ?? null;
                }

                $activeRuleName = $rule['name'] ?? null;
            } else {
                $this->timing->cancelHeatup($stateKey, $heatupReset);

                $cooldownSeconds = $timingEnabled ? (int)($rule['cooldownSeconds'] ?? 0) * (int)($rule['cooldownUnit'] ?? 1) : 0;
                $cooldownStatus = $this->timing->checkCooldown($stateKey, $cooldownSeconds);

                if (!TimingEvaluator::isCooldownOver($cooldownStatus)) {
                    if ($skipCooldown) {
                        continue;
                    }
                    if ($isFirstMatch) {
                        return ($rule['name'] ?? '') . ' (cooldown)';
                    }
                    $activeRuleName = ($rule['name'] ?? '') . ' (cooldown)';
                    continue;
                }

                $this->timing->markInactive($stateKey);
                // Timing pass: only the moment the cooldown expires may switch off.
                $shouldFallback = !$timingOnly || $cooldownStatus === 'elapsed';
                if ($shouldFallback && $fallbackEnabled && $this->executeFallbackActions($rule)) {
                    if ($isFirstMatch) {
                        return ($rule['name'] ?? '') . ' (fallback)';
                    }
                    $activeRuleName = ($rule['name'] ?? '') . ' (fallback)';
                }
            }
        }

        return $activeRuleName;
    }

    /**
     * The one ranking of the rule state keys: active rules, sorted by `position`,
     * 0-based rank. Every place that needs state keys (evaluate(), the FormBuilder
     * display, the prune in module.php) must use this list — otherwise ApplyChanges
     * prunes keys the evaluation is using.
     *
     * @return list<array{key: string, rule: array}>
     */
    public static function stateKeys(array $rules): array
    {
        $activeRules = array_filter($rules, static fn (array $rule) => !empty($rule['active']));
        usort($activeRules, static fn (array $a, array $b) => ($a['position'] ?? 0) <=> ($b['position'] ?? 0));

        $keys = [];
        foreach ($activeRules as $rank => $rule) {
            $keys[] = ['key' => self::ruleKey($rule, $rank), 'rule' => $rule];
        }

        return $keys;
    }

    public static function ruleKey(array $rule, int $index = -1): string
    {
        $name = preg_replace('/[^a-zA-Z0-9_]/', '_', $rule['name'] ?? 'rule');
        return $index >= 0 ? $name . '_' . $index : $name;
    }

    private function checkConditions(array $rule): bool
    {
        $conditions = $rule['conditions'] ?? '';

        if ($conditions === '' || $conditions === '[]') {
            return true;
        }

        try {
            return IPS_IsConditionPassing($conditions);
        } catch (\Throwable $e) {
            IPS_LogMessage('bitCONTROL', sprintf(
                'Instance %d: Condition check failed for rule "%s": %s',
                $this->instanceID,
                $rule['name'] ?? 'unknown',
                $e->getMessage()
            ));

            return false;
        }
    }

    private function executeActions(array $rule): void
    {
        $this->runActions($rule['actions'] ?? [], $rule['name'] ?? 'unknown');
    }

    private function executeFallbackActions(array $rule): bool
    {
        if (empty($rule['fallbackEnabled'])) {
            return false;
        }
        $fallback = $rule['fallbackActions'] ?? [];
        if (empty($fallback) || $fallback === '{}' || $fallback === '[]') {
            return false;
        }
        $this->runActions($fallback, ($rule['name'] ?? 'unknown') . ' [fallback]');
        return true;
    }

    public static function getMaxRules(): int
    {
        $limiter = ProLoader::get('limiter');
        if ($limiter) {
            return $limiter->getLimit('rules');
        }
        return self::getCommunityLimits()['rules'];
    }

    public static function isAtLimit(array $rules): bool
    {
        return count($rules) >= self::getMaxRules();
    }

    private static function getCommunityLimits(): array
    {
        static $limits = null;
        if ($limits === null) {
            $limits = json_decode(file_get_contents(__DIR__ . '/limits.json'), true);
        }
        return $limits;
    }

    private function runActions(mixed $actions, string $context): void
    {
        if (is_string($actions)) {
            $decoded = json_decode($actions, true);
            if ($decoded !== null) {
                $actions = isset($decoded['actionID']) ? [$decoded] : $decoded;
            } else {
                $actions = [];
            }
        }

        foreach ((array)$actions as $action) {
            try {
                IPS_RunAction($action['actionID'], $action['parameters'] ?? []);
            } catch (\Throwable $e) {
                IPS_LogMessage('bitCONTROL', sprintf(
                    'Instance %d: Action execution failed for "%s": %s',
                    $this->instanceID,
                    $context,
                    $e->getMessage()
                ));
            }
        }
    }
}

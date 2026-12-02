<?php

declare(strict_types=1);

require_once __DIR__ . '/LicensePackageClaim.php';

/**
 * One entry of the token's `entitlements` list: an offering (`plus`, `pro`)
 * with its usage right, its update right, its features and, once the license
 * service delivers packages, the package that goes with it.
 *
 * Only `kind: tier` entitlements exist for this client; LicenseClaims refuses a
 * token carrying any other kind, so this class never sees one.
 *
 * The dates follow bitPOLARIS's entitlement rule since 2026-08-29: `null` is
 * no right at all, and a right that never ends is written as the perpetual
 * marker (LicenseClaims::isPerpetual()). A reader that needs "does the usage
 * right hold now" asks holdsAt(); nobody compares the dates by hand.
 */
final class LicenseEntitlement
{
    /**
     * @param list<string> $features
     */
    private function __construct(
        public readonly string $offering,
        public readonly ?DateTimeImmutable $validUntil,
        public readonly ?DateTimeImmutable $updatesUntil,
        public readonly ?string $versionLocked,
        public readonly array $features,
        public readonly ?LicensePackageClaim $package,
    ) {
    }

    /**
     * @return self|null null when any member is malformed or the kind is not `tier`
     */
    public static function fromClaim(mixed $claim): ?self
    {
        if (!is_array($claim) || ($claim['kind'] ?? null) !== LicenseClaims::KIND_TIER) {
            return null;
        }

        $offering = $claim['offering'] ?? null;
        if (!is_string($offering) || $offering === '') {
            return null;
        }

        $validUntil = LicenseClaims::instant($claim['valid_until'] ?? null);
        $updatesUntil = LicenseClaims::instant($claim['updates_until'] ?? null);
        if ($validUntil === false || $updatesUntil === false) {
            return null;
        }

        $versionLocked = $claim['version_locked'] ?? null;
        if ($versionLocked !== null && !is_string($versionLocked)) {
            return null;
        }

        $features = self::features($claim['features'] ?? null);
        if ($features === null) {
            return null;
        }

        $package = null;
        if (array_key_exists('package', $claim) && $claim['package'] !== null) {
            $package = LicensePackageClaim::fromClaim($claim['package']);
            if ($package === null) {
                return null;
            }
        }

        return new self($offering, $validUntil, $updatesUntil, $versionLocked, $features, $package);
    }

    /** Whether the usage right exists and has not ended at $now: perpetual, or later than $now. */
    public function holdsAt(DateTimeImmutable $now): bool
    {
        if ($this->validUntil === null) {
            return false;
        }

        return LicenseClaims::isPerpetual($this->validUntil) || $this->validUntil > $now;
    }

    /** @return list<string>|null */
    private static function features(mixed $features): ?array
    {
        if (!is_array($features) || !array_is_list($features)) {
            return null;
        }

        foreach ($features as $feature) {
            if (!is_string($feature)) {
                return null;
            }
        }

        return $features;
    }
}

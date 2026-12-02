<?php

declare(strict_types=1);

require_once __DIR__ . '/LicenseEntitlement.php';

/**
 * The one reader of a bitPOLARIS v2 token's claims.
 *
 * TokenVerifier establishes that the claims were signed by a pinned key and
 * hands them over unread; this class turns them into typed values. It is the
 * only code that knows claim names: the gate, the client and the status view
 * consume its values, so the grace end, the product and the dates cannot be
 * read differently in two places (the v1 readers drifted on the grace end).
 *
 * A malformed claim, an entitlement of a kind other than `tier` or a missing
 * `product` yields null, never a partial reading: a token this reader cannot
 * read completely unlocks nothing (owner decision of 2026-11-08, Q5: a token
 * without `product` is refused).
 *
 * The perpetual marker is bitPOLARIS's PerpetualRight, ported: one constant,
 * one predicate on the parsed instant, and nothing else sees the literal. The
 * comparison is made on the instant, so `9990-12-31T23:59:59Z` and the
 * `+00:00` spelling are the same marker, and everything on or after it is
 * perpetual as well, so an accidentally more distant value stays harmless.
 *
 * `exp` stays a number and is never cast to int: `iat` + 1826 days fits every
 * runtime, but a 32-bit PHP would turn a cast of a larger value into garbage
 * while the numeric comparison stays exact. Display uses `revalidate_by`.
 */
final class LicenseClaims
{
    public const KIND_TIER = 'tier';

    /** The marker as the service writes it; for test data and contract examples. Compare with isPerpetual(). */
    public const PERPETUAL_MARKER = '9990-12-31T23:59:59+00:00';

    /** bitPOLARIS: `^[a-z][a-z0-9-]{1,31}$`. */
    private const PRODUCT_PATTERN = '/^[a-z][a-z0-9-]{1,31}$/';

    /** bitPOLARIS: `^[A-Za-z0-9._:-]{1,64}$`. */
    private const INSTALLATION_ID_PATTERN = '/^[A-Za-z0-9._:-]{1,64}$/';

    /** RFC 3339 as bitPOLARIS writes it (DATE_ATOM), with `Z` and fractional seconds admitted. */
    private const INSTANT_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/';

    private const SECONDS_PER_DAY = 86400;

    /**
     * @param int|float                $expiresAt    `exp`; float only on a runtime whose int cannot hold it
     * @param list<LicenseEntitlement> $entitlements
     */
    private function __construct(
        public readonly string $product,
        public readonly string $subject,
        public readonly ?string $subjectHint,
        public readonly string $installationId,
        public readonly int $issuedAt,
        public readonly int|float $expiresAt,
        public readonly int $graceDays,
        public readonly ?DateTimeImmutable $revalidateBy,
        public readonly array $entitlements,
    ) {
    }

    /**
     * @param array<string, mixed> $payload the claims TokenVerifier::verify() returned
     *
     * @return self|null null for any payload that is not a complete v2 claim set
     */
    public static function fromPayload(array $payload): ?self
    {
        $product = $payload['product'] ?? null;
        $subject = $payload['sub'] ?? null;
        $subjectHint = $payload['subject_hint'] ?? null;
        $installationId = $payload['installation_id'] ?? null;
        $issuedAt = $payload['iat'] ?? null;
        $expiresAt = $payload['exp'] ?? null;
        $graceDays = $payload['grace_days'] ?? null;

        if (!is_string($product) || preg_match(self::PRODUCT_PATTERN, $product) !== 1) {
            return null;
        }
        if (!is_string($subject) || ($subjectHint !== null && !is_string($subjectHint))) {
            return null;
        }
        if (!is_string($installationId) || preg_match(self::INSTALLATION_ID_PATTERN, $installationId) !== 1) {
            return null;
        }
        if (!is_int($issuedAt) || $issuedAt <= 0 || !self::isInstantNumber($expiresAt) || $expiresAt <= $issuedAt) {
            return null;
        }
        if (!is_int($graceDays) || $graceDays < 0) {
            return null;
        }

        $revalidateBy = self::instant($payload['revalidate_by'] ?? null);
        if ($revalidateBy === false) {
            return null;
        }

        $entitlements = self::entitlements($payload['entitlements'] ?? null);
        if ($entitlements === null) {
            return null;
        }

        return new self(
            $product,
            $subject,
            $subjectHint,
            $installationId,
            $issuedAt,
            $expiresAt,
            $graceDays,
            $revalidateBy,
            $entitlements,
        );
    }

    /** The entitlement of one offering, or null when the token carries none for it. */
    public function entitlement(string $offering): ?LicenseEntitlement
    {
        foreach ($this->entitlements as $entitlement) {
            if ($entitlement->offering === $offering) {
                return $entitlement;
            }
        }

        return null;
    }

    /** Whether $now lies before `exp` plus the signed grace period; cast-free on purpose. */
    public function withinGrace(int $now): bool
    {
        return $now <= $this->expiresAt + $this->graceDays * self::SECONDS_PER_DAY;
    }

    /** Whether $now lies before `exp` itself; the term is not yet in its grace period. */
    public function withinTerm(int $now): bool
    {
        return $now <= $this->expiresAt;
    }

    /** The instant `exp` plus the grace period ends, for display. */
    public function graceEnd(): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . (string) (int) ($this->expiresAt + $this->graceDays * self::SECONDS_PER_DAY)))
            ->setTimezone(new DateTimeZone('UTC'));
    }

    public static function marker(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::PERPETUAL_MARKER, new DateTimeZone('UTC'));
    }

    /**
     * Does this right never end? `null` is no right at all, not a perpetual one.
     */
    public static function isPerpetual(?DateTimeImmutable $moment): bool
    {
        return $moment !== null && $moment >= self::marker();
    }

    /**
     * Parse an RFC 3339 date-time claim.
     *
     * @return DateTimeImmutable|null|false the instant in UTC; null for an absent (`null`) claim;
     *                                      false for anything that is not an RFC 3339 instant
     */
    public static function instant(mixed $claim): DateTimeImmutable|null|false
    {
        if ($claim === null) {
            return null;
        }
        if (!is_string($claim) || preg_match(self::INSTANT_PATTERN, $claim) !== 1) {
            return false;
        }

        try {
            return (new DateTimeImmutable($claim))->setTimezone(new DateTimeZone('UTC'));
        } catch (Exception) {
            // The pattern admits a calendar date that does not exist (a 13th month); that is malformed, not absent.
            return false;
        }
    }

    /** @return list<LicenseEntitlement>|null */
    private static function entitlements(mixed $claims): ?array
    {
        if (!is_array($claims) || !array_is_list($claims)) {
            return null;
        }

        $entitlements = [];
        foreach ($claims as $claim) {
            $entitlement = LicenseEntitlement::fromClaim($claim);
            if ($entitlement === null) {
                return null;
            }
            $entitlements[] = $entitlement;
        }

        return $entitlements;
    }

    private static function isInstantNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value > 0;
    }
}

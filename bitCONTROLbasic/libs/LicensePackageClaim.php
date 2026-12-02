<?php

declare(strict_types=1);

/**
 * The `package` member of an entitlement claim: what the license service
 * delivered for that offering (the step-1 delivery contract, spec § 5.8).
 *
 * `checksum` covers the ZIP as downloaded, `digest` the extracted file set as
 * PackageDigest::compute() hashes it. Both are `sha256:` followed by 64 hex
 * characters; anything else is not a claim this client acts on.
 */
final class LicensePackageClaim
{
    private const HASH_PATTERN = '/^sha256:[0-9a-f]{64}$/';

    private function __construct(
        public readonly string $version,
        public readonly string $checksum,
        public readonly string $digest,
    ) {
    }

    /** @return self|null null for any shape other than the contract's */
    public static function fromClaim(mixed $claim): ?self
    {
        if (!is_array($claim)) {
            return null;
        }

        $version = $claim['version'] ?? null;
        $checksum = $claim['checksum'] ?? null;
        $digest = $claim['digest'] ?? null;
        if (!is_string($version) || $version === '' || !self::isHash($checksum) || !self::isHash($digest)) {
            return null;
        }

        return new self($version, $checksum, $digest);
    }

    private static function isHash(mixed $value): bool
    {
        return is_string($value) && preg_match(self::HASH_PATTERN, $value) === 1;
    }
}

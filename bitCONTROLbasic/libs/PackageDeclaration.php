<?php

declare(strict_types=1);

/**
 * What a paid package provides, read from its capabilities.json as data.
 *
 * The build writes the file (pipelines/scripts/build/declare-capabilities.php)
 * from build/config.json: the PHP files ProLoader includes, and the class that
 * provides each capability key. Reading it never executes package code, so
 * every boot() can register the whole set again, also for files this process
 * has already included.
 *
 * A declaration that is missing, unreadable, oversized or malformed reads as
 * none, quietly; the package then loads nothing. The file lies inside the
 * digested package, so the entitlement gate has vouched for its content.
 */
final class PackageDeclaration
{
    public const FILE_NAME = 'capabilities.json';
    public const FORMAT = 1;

    /** A real declaration is a few hundred bytes. */
    private const MAX_BYTES = 65536;

    /** json_decode depth: the object, its `files` list and `capabilities` map, their string values. */
    private const MAX_DEPTH = 3;

    /** A file directly inside the package; no path, no traversal. */
    private const FILE_PATTERN = '/^[A-Za-z0-9_]+\.php$/';

    /** A class name as PHP spells it, optionally namespaced. */
    private const CLASS_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/';

    /**
     * @param list<string>          $files        package files to include, in order
     * @param array<string, string> $capabilities capability key => provider class
     */
    private function __construct(
        public readonly array $files,
        public readonly array $capabilities,
    ) {
    }

    public static function read(string $proDir): ?self
    {
        $raw = self::contents($proDir . '/' . self::FILE_NAME);
        if ($raw === null) {
            return null;
        }

        try {
            $data = json_decode($raw, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT) {
            return null;
        }

        $files = self::files($proDir, $data['files'] ?? null);
        $capabilities = self::capabilities($data['capabilities'] ?? null);
        if ($files === null || $capabilities === null) {
            return null;
        }

        return new self($files, $capabilities);
    }

    private static function contents(string $file): ?string
    {
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }

        $size = filesize($file);
        if ($size === false || $size > self::MAX_BYTES) {
            return null;
        }

        $raw = file_get_contents($file, false, null, 0, self::MAX_BYTES);

        return $raw === false ? null : $raw;
    }

    /** @return list<string>|null */
    private static function files(string $proDir, mixed $files): ?array
    {
        if (!is_array($files) || !array_is_list($files)) {
            return null;
        }

        foreach ($files as $file) {
            if (!is_string($file) || preg_match(self::FILE_PATTERN, $file) !== 1 || !is_file($proDir . '/' . $file)) {
                return null;
            }
        }

        return $files;
    }

    /** @return array<string, string>|null */
    private static function capabilities(mixed $capabilities): ?array
    {
        if (!is_array($capabilities) || $capabilities === [] || array_is_list($capabilities)) {
            return null;
        }

        foreach ($capabilities as $key => $class) {
            if (!is_string($key) || $key === '' || !is_string($class) || preg_match(self::CLASS_PATTERN, $class) !== 1) {
                return null;
            }
        }

        return $capabilities;
    }
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/EntitlementGate.php';
require_once __DIR__ . '/PackageDeclaration.php';

class ProLoader
{
    private static array $capabilities = [];
    private static bool $booted = false;

    private function __construct()
    {
    }

    /**
     * Load the installed paid package — but only if it is entitled to run here.
     *
     * The check sits inside this method rather than at any call site because
     * bitCONTROLbasic/module.php reaches it from 10 places and the splitter
     * from several more, each in its own Symcon process. Guarding the call
     * sites would mean guarding all of them, forever, correctly.
     */
    public static function boot(string $dataPath): void
    {
        if (self::$booted) {
            return;
        }

        self::$booted = true;

        if (!EntitlementGate::allows($dataPath, self::currentLicensee())) {
            return;
        }

        self::loadPackage($dataPath . '/pro');
    }

    /**
     * The Symcon license this installation runs under.
     *
     * Read here rather than passed in: an injectable licensee would re-create
     * the overridable-identity seam that spec §2 removed (finding B).
     */
    private static function currentLicensee(): string
    {
        return function_exists('IPS_GetLicensee') ? IPS_GetLicensee() : '';
    }

    public static function register(string $key, object $provider): void
    {
        self::$capabilities[$key] = $provider;
    }

    public static function get(string $key): ?object
    {
        return self::$capabilities[$key] ?? null;
    }

    public static function has(string $key): bool
    {
        return isset(self::$capabilities[$key]);
    }

    public static function tier(): string
    {
        if (self::has('expert')) {
            return 'pro';
        }

        if (self::has('formula')) {
            return 'plus';
        }

        return 'community';
    }

    public static function reset(): void
    {
        self::$capabilities = [];
        self::$booted = false;
    }

    /**
     * Include the files the package declares and register every capability
     * it declares, all or nothing.
     *
     * The declaration is data, never executed, so each boot() registers the
     * whole set again: after reset() within one request, files this process
     * already included are skipped by require_once and their capabilities are
     * registered all the same.
     *
     * A package without a readable declaration, with a file that does not
     * compile or with a provider that cannot be constructed loads nothing and
     * raises nothing; a broken package must not take down the module, and
     * only a complete tier may appear.
     */
    private static function loadPackage(string $proDir): void
    {
        $declaration = PackageDeclaration::read($proDir);
        if ($declaration === null) {
            return;
        }

        try {
            $providers = self::providers($proDir, $declaration);
        } catch (Error) {
            // ParseError, a missing class or function, a provider constructor
            // that fails: the package is broken and stays unloaded.
            return;
        }

        foreach ($providers ?? [] as $key => $provider) {
            self::register($key, $provider);
        }
    }

    /**
     * @return array<string, object>|null null when a declared provider class
     *                                    does not exist once the files are in
     */
    private static function providers(string $proDir, PackageDeclaration $declaration): ?array
    {
        foreach ($declaration->files as $file) {
            require_once $proDir . '/' . $file;
        }

        $providers = [];
        foreach ($declaration->capabilities as $key => $class) {
            if (!class_exists($class, false)) {
                return null;
            }
            $providers[$key] = new $class();
        }

        return $providers;
    }
}

<?php

declare(strict_types=1);

namespace Bition\Software\BitLicense;

/**
 * Step 2 of the splitter migration (spec § 7.2), decided without Symcon: a
 * splitter instance finds the one bitLICENSE instance or asks for one to be
 * created with its own name and its `Active` setting; the service URL comes
 * along only when it already names the v2 API, so a v1 URL is never carried
 * over. With several bitLICENSE instances the one with the lowest id is the
 * license client (its own rule), and the others are left alone.
 */
final class ShimHandover
{
    public const API_SUFFIX = '/api/v2';

    private function __construct()
    {
    }

    /**
     * @param list<int> $ioInstances every bitLICENSE instance that exists
     *
     * @return array{create: false, io: int}|array{create: true, name: string, active: bool, serverUrl: string|null}
     */
    public static function plan(array $ioInstances, string $splitterName, bool $active, string $serverUrl): array
    {
        if ($ioInstances !== []) {
            return ['create' => false, 'io' => min($ioInstances)];
        }

        $url = trim($serverUrl);

        return [
            'create' => true,
            'name' => $splitterName,
            'active' => $active,
            'serverUrl' => $url !== '' && str_ends_with($url, self::API_SUFFIX) ? $url : null,
        ];
    }
}

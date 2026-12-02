<?php

declare(strict_types=1);

namespace PigMobileUse;

use Pig\CodingAgent\Utils\Yaml;
use RuntimeException;

final class AppCatalog
{
    /** Resolve only known names; never infer a package from a brand name. */
    public static function androidPackage(string $query): string
    {
        $query = trim($query);
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z0-9_]+)+$/D', $query) === 1) {
            return $query;
        }
        $matches = [];
        $wanted = mb_strtolower($query);
        foreach (glob(dirname(__DIR__) . '/skills/mobile-use/apps/*/APP.md') ?: [] as $file) {
            if (!preg_match('/\A---\n(.*?)\n---\n/s', (string) file_get_contents($file), $m)) {
                continue;
            }
            $front = Yaml::parse($m[1]);
            foreach ([$front['name'] ?? '', $front['display'] ?? '', $front['open'] ?? '', ...($front['aliases'] ?? [])] as $name) {
                if (is_string($name) && mb_strtolower($name) === $wanted) {
                    $matches = [...$matches, ...($front['packages'] ?? [])];
                    break;
                }
            }
        }
        $matches = array_values(array_unique($matches));
        if (count($matches) !== 1) {
            throw new RuntimeException($matches === [] ? 'Unknown Android app. Use mobile_apps and specify its package ID.' : 'Ambiguous app name; specify one of: ' . implode(', ', $matches));
        }
        return $matches[0];
    }
}

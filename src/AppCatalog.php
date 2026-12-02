<?php

declare(strict_types=1);

namespace PigMobileUse;

use Pig\CodingAgent\Utils\Yaml;
use RuntimeException;

final class AppCatalog
{
    /** @var list<array{file: string, front: array}>|null */
    private static ?array $guides = null;

    private static function guides(): array
    {
        if (self::$guides !== null) { return self::$guides; }
        $guides = [];
        foreach (glob(dirname(__DIR__) . '/skills/mobile-use/apps/*/APP.md') ?: [] as $file) {
            if (preg_match('/\A---\n(.*?)\n---\n/s', (string) file_get_contents($file), $m)) {
                $front = Yaml::parse($m[1]);
                if (is_array($front)) { $guides[] = ['file' => $file, 'front' => $front]; }
            }
        }
        return self::$guides = $guides;
    }

    /** App-specific guidance for the actual observed identifier, not an inferred name. */
    public static function guideFor(string $platform, string $identifier): ?array
    {
        $key = $platform === 'ios' ? 'ios_bundle_ids' : 'packages';
        foreach (self::guides() as $guide) {
            if (!in_array($identifier, $guide['front'][$key] ?? [], true)) { continue; }
            $result = ['path' => $guide['file'], 'instruction' => 'Read the app guide before doing an app-specific task.'];
            $battle = dirname($guide['file']) . '/battle.md';
            if (is_file($battle)) {
                $result['battle'] = $battle;
                $result['profile'] = GameDecision::profile();
                $result['instruction'] = $result['profile'] === 'classic'
                    ? 'Classic mode: read the battle guide; use direct vision plus OCR and main-model card decisions. Do not use a classifier.'
                    : 'Enhanced mode: read the battle guide and use mobile_game phase/wait/choose; do not poll OCR in long loops.';
            }
            return $result;
        }
        return null;
    }

    /** Resolve only known names; never infer a package from a brand name. */
    public static function androidPackage(string $query): string
    {
        $query = trim($query);
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z0-9_]+)+$/D', $query) === 1) {
            return $query;
        }
        $matches = [];
        $wanted = mb_strtolower($query);
        foreach (self::guides() as $guide) {
            $front = $guide['front'];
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

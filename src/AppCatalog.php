<?php

declare(strict_types=1);

namespace PigMobileUse;

use Pig\CodingAgent\Utils\Yaml;
use PigMobileUse\Screen\Resolution;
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

    private static function findGuide(string $platform, ?string $identifier): ?array
    {
        if ($identifier === null || $identifier === '') { return null; }
        $key = $platform === 'ios' ? 'ios_bundle_ids' : 'packages';
        foreach (self::guides() as $guide) {
            if (in_array($identifier, $guide['front'][$key] ?? [], true)) { return $guide; }
        }
        return null;
    }

    /** Only verified app identifiers select an automatic screenshot resolution. */
    public static function resolutionFor(string $platform, ?string $identifier, string $requested = Resolution::AUTO): string
    {
        $guide = self::findGuide($platform, $identifier);
        return Resolution::resolve($requested, $guide['front']['type'] ?? null);
    }

    /** App-specific guidance for the actual observed identifier, not an inferred name. */
    public static function guideFor(string $platform, string $identifier): ?array
    {
        $guide = self::findGuide($platform, $identifier);
        if ($guide !== null) {
            $type = $guide['front']['type'] ?? null;
            $result = ['path' => $guide['file'], 'type' => $type, 'screenshot_resolution' => Resolution::resolve(Resolution::AUTO, $type), 'instruction' => 'Read the app guide before doing an app-specific task.'];
            $battle = dirname($guide['file']) . '/battle.md';
            if (is_file($battle)) {
                $result['battle'] = $battle;
                $result['profile'] = $platform === 'android' ? GameDecision::profile() : 'classic';
                $result['instruction'] = $result['profile'] === 'classic'
                    ? 'Classic mode: read the battle guide; use direct vision plus OCR and main-model card decisions. Do not use a classifier.'
                    : 'Enhanced mode: read the battle guide. Choose each move as the main model and use mobile_game(mode=execute) with action_type, concise reason and expected outcome. Review its returned board directly; observed is not failure. Reuse phase/wait images rather than requesting state again; use state only when needed. Inspect the intended hand card after a wrong-card rejection. Review recorded game traces after battle.';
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

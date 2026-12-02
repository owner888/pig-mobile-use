<?php

declare(strict_types=1);

namespace PigMobileUse\Ios;

use Pig\Tui\Process;
use RuntimeException;

/** Apple's iOS Simulator is a local XCTest target, not a USB device. */
final class Simulator
{
    public static function devices(): array
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            return [];
        }
        [$exit, $out, $err] = Process::run(['xcrun', 'simctl', 'list', 'devices', '-j'], timeout: 10.0);
        if ($exit !== 0) {
            throw new RuntimeException('Cannot list iOS simulators: ' . trim($err));
        }
        return self::parseDevices($out);
    }

    public static function parseDevices(string $json): array
    {
        $document = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $devices = [];
        foreach ($document['devices'] ?? [] as $runtime => $rows) {
            if (!str_contains($runtime, '.iOS-')) {
                continue;
            }
            foreach ($rows as $row) {
                if (!is_string($row['udid'] ?? null) || ($row['isAvailable'] ?? false) !== true) {
                    continue;
                }
                $devices[] = [
                    'platform' => 'ios', 'kind' => 'simulator', 'transport' => 'simulator',
                    'device' => $row['udid'], 'udid' => $row['udid'], 'name' => $row['name'] ?? null,
                    'state' => $row['state'] ?? null, 'runtime' => $runtime,
                    'available' => ($row['state'] ?? '') === 'Booted',
                ];
            }
        }
        return $devices;
    }

    public static function installed(string $udid): array
    {
        Config::validateUdid($udid);
        [$exit, $out, $err] = Process::run(['xcrun', 'simctl', 'listapps', $udid], timeout: 15.0);
        if ($exit !== 0) {
            throw new RuntimeException('Cannot list simulator apps: ' . trim($err));
        }
        $file = tempnam(sys_get_temp_dir(), 'pig-sim-apps-');
        if ($file === false) {
            throw new RuntimeException('Cannot create temporary app list.');
        }
        try {
            file_put_contents($file, $out);
            [$exit, $json, $err] = Process::run(['plutil', '-convert', 'json', '-o', '-', $file], timeout: 5.0);
            if ($exit !== 0) {
                throw new RuntimeException('Cannot read simulator app list: ' . trim($err));
            }
            return self::parseApps($json);
        } finally {
            unlink($file);
        }
    }

    public static function parseApps(string $json): array
    {
        $result = [];
        foreach (json_decode($json, true, flags: JSON_THROW_ON_ERROR) as $key => $app) {
            if (!is_array($app)) { continue; }
            $id = $app['CFBundleIdentifier'] ?? $key;
            $name = $app['CFBundleDisplayName'] ?? $app['CFBundleName'] ?? null;
            if (is_string($id) && $id !== '') {
                $result[] = ['bundle_id' => $id, 'name' => is_string($name) ? $name : null];
            }
        }
        return $result;
    }
}

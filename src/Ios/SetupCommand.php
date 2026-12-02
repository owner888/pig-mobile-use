<?php

declare(strict_types=1);

namespace PigMobileUse\Ios;

use PigMobileUse\DeviceManager;
use RuntimeException;

/** Slash commands are deliberate user actions; they may install, build and start WDA. */
final class SetupCommand
{
    public const string HELP = '/mobile ios devices | doctor | setup [UDID] [--team TEAM --bundle BUNDLE] [--version TAG] | build/start/stop/restart/status/logs [UDID] | update [UDID] --version TAG';

    public function __construct(private readonly DeviceManager $devices)
    {
    }

    public function execute(string $input): array
    {
        [$operation, $udid, $flags] = self::parse($input);
        if ($operation === 'help') { return ['usage' => self::HELP]; }
        if ($operation === 'devices') { return $this->devices->iosDevices(); }
        if ($operation === 'doctor' && $udid === null) {
            return Setup::environment() + $this->devices->iosDevices();
        }
        if ((new Config())->externalUrl() !== null) {
            throw new RuntimeException('IPHONE_WDA_URL is set to an externally managed service. Unset it before local device setup.');
        }
        $config = $this->target($udid, in_array($operation, ['stop', 'status', 'logs', 'doctor'], true));
        $setup = new Setup($config);
        $phone = new Phone($config);
        switch ($operation) {
            case 'setup':
                $setup->configure($flags['version'] ?? Setup::DEFAULT_VERSION, $flags['team'] ?? '', $flags['bundle'] ?? ($config->kind() === 'simulator' ? 'org.pigagent.WebDriverAgentRunner' : ''));
                $setup->build();
                return ['configured' => true, 'built' => true] + $phone->ready();
            case 'build':
                $setup->build();
                return $setup->status(false);
            case 'update':
                $setup->update($flags['version']);
                return $setup->status(false);
            case 'start':
                return $phone->ready();
            case 'stop':
                return ['udid' => $config->udid(), 'stopped' => $phone->runner->stop()];
            case 'restart':
                $phone->runner->stop();
                $config->reload();
                return $phone->ready();
            case 'status':
                return $setup->status();
            case 'logs':
                return ['udid' => $config->udid(), 'build' => $phone->runner->tail($config->own() . '/build.log'), 'wda' => $phone->runner->tail($phone->runner->log())];
            case 'doctor':
                return Setup::environment() + $setup->status();
            default:
                throw new RuntimeException(self::HELP);
        }
    }

    private function target(?string $udid, bool $allowOffline): Config
    {
        $config = new Config();
        $devices = $this->devices->iosDevices()['devices'];
        if ($udid !== null) {
            Config::validateUdid($udid);
            foreach ($devices as $device) {
                if ($device['device'] === $udid && ($device['available'] || $allowOffline)) {
                    $config->selectUdid($udid, $device['kind']);
                    return $config;
                }
            }
            // Status/logs/stop must still work after an unplug or shutdown.
            if ($allowOffline) {
                $file = $config->root() . '/devices/' . $udid . '/config.json';
                if (is_file($file)) {
                    $values = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
                    $config->selectUdid($udid, $values['kind'] ?? 'device');
                    return $config;
                }
            }
            throw new RuntimeException('Device not available. Connect/unlock the phone or boot the simulator, then retry.');
        }
        $device = DeviceManager::select($devices, 'ios', null);
        $config->selectUdid($device['device'], $device['kind']);
        return $config;
    }

    /** A deliberately small grammar, never a shell command. */
    public static function parse(string $input): array
    {
        $words = preg_split('/\s+/', trim($input), -1, PREG_SPLIT_NO_EMPTY);
        $op = strtolower(array_shift($words) ?? 'help');
        if (!in_array($op, ['help', 'devices', 'doctor', 'setup', 'build', 'update', 'start', 'stop', 'restart', 'status', 'logs'], true)) {
            throw new RuntimeException(self::HELP);
        }
        $udid = null;
        $flags = [];
        while ($words !== []) {
            $word = array_shift($words);
            if (str_starts_with($word, '--')) {
                $flag = substr($word, 2);
                $allowed = $op === 'setup' ? ['team', 'bundle', 'version'] : ($op === 'update' ? ['version'] : []);
                if (!in_array($flag, $allowed, true) || isset($flags[$flag]) || $words === [] || str_starts_with($words[0], '--')) {
                    throw new RuntimeException(self::HELP);
                }
                $flags[$flag] = array_shift($words);
            } elseif ($udid === null && !in_array($op, ['help', 'devices'], true)) {
                Config::validateUdid($word);
                $udid = $word;
            } else {
                throw new RuntimeException(self::HELP);
            }
        }
        if ($op === 'update' && !isset($flags['version'])) {
            throw new RuntimeException('Specify --version with the official WDA release tag.');
        }
        return [$op, $udid, $flags];
    }
}

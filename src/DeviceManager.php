<?php

declare(strict_types=1);

namespace PigMobileUse;

use PigMobileUse\Android\AdbClient;
use PigMobileUse\Ios\Config;
use PigMobileUse\Ios\Simulator;
use PigMobileUse\Ios\Usbmux;
use RuntimeException;

/** Discover without touching the screen. Never silently pick a different phone. */
final class DeviceManager
{
    public function __construct(private readonly AdbClient $adb = new AdbClient(), private readonly Config $ios = new Config())
    {
    }

    public function discover(?string $platform = null): array
    {
        $devices = [];
        $errors = [];
        if (($platform === null || $platform === 'android') && $this->adb->isAvailable()) {
            try {
                foreach ($this->adb->devices() as $d) {
                    $devices[] = ['platform' => 'android', 'device' => $d['serial'], 'available' => $d['state'] === 'device'] + $d;
                }
            } catch (RuntimeException $error) {
                $errors['android'] = $error->getMessage();
            }
        }
        if ($platform !== null && $platform !== 'ios') {
            return ['devices' => $devices, 'errors' => $errors];
        }
        $ios = $this->iosDevices();
        return ['devices' => [...$devices, ...$ios['devices']], 'errors' => $errors + $ios['errors']];
    }

    public function iosDevices(): array
    {
        $devices = [];
        $errors = [];
        if ($this->ios->externalUrl() !== null) {
            return ['devices' => [['platform' => 'ios', 'kind' => 'external', 'device' => $this->ios->externalUrl(), 'available' => true, 'transport' => 'wda_url']], 'errors' => []];
        }
        if (Usbmux::available()) {
            try {
                foreach (Usbmux::devices() as $d) {
                    $devices[] = ['platform' => 'ios', 'kind' => 'device', 'device' => $d['udid'], 'available' => true, 'transport' => $d['connection']] + $d;
                }
            } catch (RuntimeException $error) {
                $errors['ios'] = $error->getMessage();
            }
        }
        try {
            $devices = [...$devices, ...Simulator::devices()];
        } catch (\RuntimeException | \JsonException $error) {
            $errors['simulator'] = $error->getMessage();
        }
        return ['devices' => $devices, 'errors' => $errors];
    }

    public function choose(?string $platform, ?string $device): array
    {
        return self::select($this->discover($platform)['devices'], $platform, $device);
    }

    public static function select(array $devices, ?string $platform, ?string $device): array
    {
        $matches = array_values(array_filter($devices, static fn (array $d): bool => $d['available'] && ($platform === null || $d['platform'] === $platform) && ($device === null || $d['device'] === $device)));
        if (count($matches) !== 1) {
            throw new RuntimeException($matches === [] ? 'No matching available device. Check mobile_devices and mobile_doctor.' : 'More than one device matches. Choose platform and device explicitly from mobile_devices.');
        }
        return $matches[0];
    }
}

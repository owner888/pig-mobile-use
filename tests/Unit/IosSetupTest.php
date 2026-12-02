<?php

declare(strict_types=1);

namespace PigMobileUse\Test\Ios;

use PHPUnit\Framework\TestCase;
use PigMobileUse\DeviceManager;
use PigMobileUse\Ios\Config;
use PigMobileUse\Ios\Runner;
use PigMobileUse\Ios\Setup;
use PigMobileUse\Ios\SetupCommand;
use PigMobileUse\Ios\Simulator;
use RuntimeException;

final class IosSetupTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/pig-ios-setup-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($walk as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testSimulatorDiscoveryDistinguishesBootedShutdownAndOtherPlatforms(): void
    {
        $rows = Simulator::parseDevices(json_encode(['devices' => [
            'com.apple.CoreSimulator.SimRuntime.iOS-26-0' => [
                ['udid' => 'SIM-A', 'name' => 'Test phone', 'state' => 'Booted', 'isAvailable' => true],
                ['udid' => 'SIM-B', 'state' => 'Shutdown', 'isAvailable' => true],
                ['udid' => 'SIM-C', 'state' => 'Booted', 'isAvailable' => false],
            ],
            'com.apple.CoreSimulator.SimRuntime.tvOS-26-0' => [['udid' => 'TV', 'state' => 'Booted', 'isAvailable' => true]],
        ]]));
        self::assertCount(2, $rows);
        self::assertSame('simulator', $rows[0]['kind']);
        self::assertTrue($rows[0]['available']);
        self::assertFalse($rows[1]['available']);
        self::assertSame('SIM-A', DeviceManager::select($rows, 'ios', null)['device']);
    }

    public function testIndependentConfigBuildMarkerAndTransportArePerTarget(): void
    {
        $source = $this->root . '/sources/v1.2.3';
        mkdir($source . '/WebDriverAgent.xcodeproj', 0700, true);
        $config = new Config(root: $this->root);
        $config->selectUdid('SIM-A', 'simulator');
        self::assertNull($config->file());
        $common = ['version' => 'v1.2.3', 'bundle_id' => 'com.example.wda', 'source_dir' => $source];
        $config->save(['udid' => 'SIM-A', 'kind' => 'simulator', 'team_id' => '', 'device_port' => 18100, 'mjpeg_port' => 19100] + $common);
        self::assertTrue($config->managed());
        self::assertSame('http://127.0.0.1:18100', $config->wdaUrl());
        [$plan] = $config->buildPlan();
        self::assertSame('simulator', $plan['kind']);
        self::assertNull($config->build()[0]);
        mkdir($plan['derived_data'] . '/Build/Products', 0700, true);
        touch($plan['derived_data'] . '/Build/Products/Test.xctestrun');
        Config::writeJson($config->own() . '/build.json', ['fingerprint' => Config::fingerprint($plan)]);
        self::assertSame($plan, $config->build()[0]);

        $config->selectUdid('PHONE-B');
        self::assertNull($config->file());
        self::assertNull($config->wdaUrl());
        $config->save(['udid' => 'PHONE-B', 'kind' => 'device', 'team_id' => 'ABCDE12345', 'device_port' => 8100] + $common);
        self::assertNull($config->build()[0]);
        self::assertNotSame($plan['derived_data'], $config->buildPlan()[0]['derived_data']);
        $config->selectUdid('SIM-A', 'simulator');
        self::assertSame($plan, $config->build()[0]);
        $values = $config->values();
        $values['device_port'] = 18101;
        $config->save($values);
        self::assertNull($config->build()[0], 'changed configuration invalidates the old build');
    }

    public function testTheSimulatorBuildDoesNotRequireSigningAndUsesExplicitPort(): void
    {
        $plan = ['kind' => 'simulator', 'udid' => 'SIM-A', 'project' => '/tmp/wda/WebDriverAgent.xcodeproj', 'derived_data' => '/tmp/build', 'bundle_id' => 'com.example.wda', 'port' => 18100, 'mjpeg_port' => 19100];
        $build = Runner::command($plan, true);
        self::assertContains('platform=iOS Simulator,id=SIM-A', $build);
        self::assertContains('CODE_SIGNING_ALLOWED=NO', $build);
        self::assertNotContains('-allowProvisioningUpdates', $build);
        self::assertSame('build-for-testing', end($build));
        self::assertContains('TEST_RUNNER_USE_PORT=18100', Runner::environment($plan));
        self::assertContains('TEST_RUNNER_USE_IP=127.0.0.1', Runner::environment($plan));
        $start = Runner::command($plan);
        self::assertSame('test-without-building', end($start));
        Setup::validateSigning('simulator', '', 'com.example.wda');
        $this->expectExceptionMessage('Apple Development Team ID');
        Setup::validateSigning('device', '', 'com.example.wda');
    }

    public function testSetupCommandsAndAppListAreParsedWithoutGuessing(): void
    {
        self::assertSame(['setup', 'SIM-A', ['version' => 'v1.2.3']], SetupCommand::parse('setup SIM-A --version v1.2.3'));
        self::assertSame(['update', 'PHONE-B', ['version' => 'v2.0.0']], SetupCommand::parse('update PHONE-B --version v2.0.0'));
        self::assertSame([['bundle_id' => 'com.example.app', 'name' => 'Example'], ['bundle_id' => 'com.example.unknown', 'name' => null]], Simulator::parseApps(json_encode(['com.example.app' => ['CFBundleName' => 'Example'], 'com.example.unknown' => []])));
        $this->expectException(RuntimeException::class);
        SetupCommand::parse('setup ../wrong');
    }

    public function testSimulatorDoesNotAdoptAnUnownedLocalService(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket);
        try {
            $address = stream_socket_get_name($socket, false);
            $port = (int) substr($address, strrpos($address, ':') + 1);
            $config = new Config(root: $this->root);
            $config->selectUdid('SIM-A', 'simulator');
            $config->save(['udid' => 'SIM-A', 'kind' => 'simulator', 'team_id' => '', 'version' => 'v1.2.3', 'bundle_id' => 'com.example.wda', 'source_dir' => $this->root, 'device_port' => $port, 'mjpeg_port' => $port === 9100 ? 9101 : 9100]);
            try {
                (new \PigMobileUse\Ios\Phone($config))->ready(false);
                self::fail('Unowned service must not be accepted.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('WDA is not answering', $error->getMessage());
            }
            self::assertFalse(@stream_socket_accept($socket, 0), 'No connection was made to the unrelated local service.');
        } finally {
            fclose($socket);
        }
    }

    public function testOperationLockIsReleasedWhileSpawnedProcessIsRunning(): void
    {
        $file = $this->root . '/operation.lock';
        $process = Config::withLock($file, static function () {
            return proc_open([PHP_BINARY, '-r', 'usleep(2000000);'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        });
        self::assertIsResource($process);
        try {
            self::assertTrue(proc_get_status($process)['running']);
            self::assertSame('available', Config::withLock($file, static fn () => 'available'));
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function testUnmanagedPidRecordCannotBeStopped(): void
    {
        $config = new Config(root: $this->root);
        $config->selectUdid('PHONE-A');
        Config::writeJson($config->own() . '/wda-process.json', ['pid' => getmypid(), 'udid' => 'PHONE-A', 'started' => 'stale', 'derived_data' => '/tmp/build']);
        $runner = new Runner($config);
        self::assertNull($runner->running());
        self::assertFalse($runner->stop());
    }
}

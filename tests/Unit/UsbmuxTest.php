<?php

declare(strict_types=1);

namespace PigMobileUse\Test\Ios;

use PHPUnit\Framework\TestCase;
use PigMobileUse\Ios\Config;
use PigMobileUse\Ios\Usbmux;
use PigMobileUse\Ios\Wda;

/** Through a stand-in usbmuxd with a stand-in WDA behind it: the whole way a request goes. */
final class UsbmuxTest extends TestCase
{
    private string $socket;

    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        $this->socket = sys_get_temp_dir() . '/pig-usbmuxd-' . bin2hex(random_bytes(4)) . '.sock';
        $this->server = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/fake-usbmuxd.php', $this->socket, dirname(__DIR__, 2) . '/src/Ios/Plist.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertSame("ready\n", fgets($pipes[1]));
        putenv('USBMUXD_SOCKET_ADDRESS=unix:' . $this->socket);
    }

    protected function tearDown(): void
    {
        putenv('USBMUXD_SOCKET_ADDRESS');
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        @unlink($this->socket);
        @unlink($this->socket . '.locked');
    }

    public function testThePhoneIsListedAndWdaIsReachedThroughIt(): void
    {
        $this->assertSame([['device_id' => 42, 'udid' => '00008110-FAKE', 'connection' => 'USB', 'product_id' => null]], Usbmux::devices());

        $wda = new Wda(new Config());
        $this->assertSame('18.1', $wda->status()['os']['version'] ?? null);
        $this->assertSame('S1', $wda->session());
        $this->assertSame(['width' => 393.0, 'height' => 852.0], $wda->windowSize());
    }

    public function testInsideACoroutineTheWaitsGoThroughTheLoop(): void
    {
        // How the tools run in pig: waiting on the phone suspends the call, the terminal goes on.
        $ticked = 0;
        \Pig\Async\Loop::reset();
        $size = \Pig\Async\Async::run(static function () use (&$ticked): array {
            $wda = new Wda(new Config());
            \Pig\Async\Async::spawn(static function () use (&$ticked): void {
                $ticked++;
            });

            return $wda->windowSize();
        });

        $this->assertSame(['width' => 393.0, 'height' => 852.0], $size);
        $this->assertSame(1, $ticked, 'other work ran while the request waited');
    }

    public function testUnifiedToolsSelectAndOperateTheFakeIphone(): void
    {
        $old = getenv('ADB_PATH');
        putenv('ADB_PATH=/bin/false');
        try {
            $root = dirname(__DIR__, 2);
            [$loaded, $errors] = \Pig\CodingAgent\Extensions\ExtensionLoader::load($root, cliPaths: [$root . '/extensions/pig-mobile-use.php']);
            $this->assertSame([], $errors);
            $ext = array_values(array_filter($loaded, static fn ($e) => $e->name === 'pig-mobile-use'))[0];
            $tools = [];
            foreach ($ext->api->tools() as $tool) {
                $tools[$tool->name] = $tool;
            }
            $call = static fn ($name, $args) => json_decode(($tools[$name]->execute)('call', $args)->content[0]->text, true);
            $ready = $call('mobile_ready', ['platform' => 'ios', 'device' => '00008110-FAKE']);
            $this->assertTrue($ready['ready']);
            $this->assertSame('ios', $ready['platform']);
            $tree = $call('mobile_tree', []);
            $this->assertSame('adequate', $tree['tree_quality']);
            $this->assertCount(6, $tree['nodes']);
            [$x, $y] = $tree['nodes'][0]['tap'];
            $tap = $call('mobile_tap', ['x' => $x, 'y' => $y]);
            $this->assertTrue($tap['action_executed']);
            $batch = $call('mobile_batch', ['steps' => [['op' => 'tap', 'args' => ['x' => $x, 'y' => $y]], ['op' => 'launch_app', 'args' => ['app' => 'com.example.test']], ['op' => 'tap', 'args' => ['x' => $x, 'y' => $y]]]]);
            $this->assertSame(1, $batch['completed']);
            $this->assertSame(1, $batch['stopped_at']);
            $this->expectExceptionMessage('screen is not supported');
            $call('mobile_tap', ['x' => $x, 'y' => $y, 'screen' => 'background']);
        } finally {
            $old === false ? putenv('ADB_PATH') : putenv('ADB_PATH=' . $old);
        }
    }

    public function testLockedPhoneIsNotReadyWithoutOpeningASession(): void
    {
        touch($this->socket . '.locked');
        $phone = new \PigMobileUse\Ios\Phone(new Config());
        $ready = $phone->ready(false);
        self::assertFalse($ready['ready']);
        self::assertTrue($ready['locked']);
        self::assertArrayNotHasKey('viewport', $ready);
    }

    public function testAPortNothingListensOnSaysSo(): void
    {
        $this->expectExceptionMessage('nothing is listening on that port (is WDA running?)');
        Usbmux::connect(42, 9999);
    }
}

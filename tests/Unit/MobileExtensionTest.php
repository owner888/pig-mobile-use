<?php

declare(strict_types=1);

namespace PigMobileUse\Test;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Extensions\ExtensionLoader;
use PigMobileUse\AppCatalog;
use PigMobileUse\DeviceManager;
use PigMobileUse\Extension;
use PigMobileUse\Ios\TreeParser;
use PigMobileUse\Ios\TreeQuality;
use RuntimeException;

final class MobileExtensionTest extends TestCase
{
    public function testOnlyUnifiedToolsAreActiveByDefault(): void
    {
        $root = dirname(__DIR__, 2);
        [$loaded, $errors] = ExtensionLoader::load($root, cliPaths: [$root . '/extensions/pig-mobile-use.php']);
        self::assertSame([], $errors);
        $extension = array_values(array_filter($loaded, static fn ($e) => $e->name === 'pig-mobile-use'))[0];
        $active = array_values(array_filter($extension->api->tools(), static fn ($t) => $t->defaultActive));
        self::assertCount(13, $active);
        foreach ($active as $tool) {
            self::assertStringStartsWith('mobile_', $tool->name);
            if ($tool->name === 'mobile_tap') {
                $tap = $tool;
            }
        }
        self::assertArrayHasKey('mobile', $extension->api->commands());
        $ui = new \Pig\CodingAgent\Test\Extensions\NoticingUi();
        ($extension->api->commands()['mobile']->handler)('ios help', new \Pig\CodingAgent\Extensions\ExtensionContext($root, ui: $ui, hasUi: true));
        self::assertStringContainsString('/mobile ios devices', implode("\n", $ui->notices));
        ($extension->api->commands()['mobile']->handler)('background off', new \Pig\CodingAgent\Extensions\ExtensionContext($root, ui: $ui, hasUi: true));
        self::assertStringContainsString('Call mobile_ready', implode("\n", $ui->notices), 'release requires a selected device');
        $this->expectExceptionMessage('Call mobile_ready');
        ($tap->execute)('test', ['x' => 10, 'y' => 10]);
    }

    public function testDeviceSelectionMustBeUnambiguous(): void
    {
        $devices = [
            ['platform' => 'android', 'device' => 'A', 'available' => true],
            ['platform' => 'android', 'device' => 'B', 'available' => false],
            ['platform' => 'ios', 'device' => 'I', 'available' => true],
        ];
        self::assertSame('I', DeviceManager::select($devices, 'ios', null)['device']);
        self::assertSame('A', DeviceManager::select($devices, 'android', null)['device']);
        $this->expectExceptionMessage('More than one device');
        DeviceManager::select($devices, null, null);
    }

    public function testAppLookupAndPlatformButtons(): void
    {
        self::assertSame('com.tencent.mm', AppCatalog::androidPackage('微信'));
        self::assertSame('com.tencent.mm', Extension::actionArgs('android', 'launch_app', ['app' => 'WeChat'])['package']);
        $this->expectException(RuntimeException::class);
        Extension::actionArgs('ios', 'press_button', ['name' => 'back']);
    }

    public function testInvisibleNodesDoNotMakeAUsableTree(): void
    {
        $xml = '<AppiumAUT><XCUIElementTypeButton type="XCUIElementTypeButton" label="hidden" visible="false" x="0" y="0" width="100" height="100"/></AppiumAUT>';
        $screen = ['width' => 100, 'height' => 200];
        $parsed = TreeParser::parse($xml, [1.0, 1.0], $screen);
        self::assertSame([], $parsed['nodes']);
        self::assertSame('unusable', TreeQuality::ofNodes($parsed['nodes'], $screen)['quality']);
        $line = ['text' => 'Hello screen', 'confidence' => 0.9, 'rect' => [1, 1, 20, 20]];
        self::assertSame([$line], TreeQuality::missingLines([$line], []));
        self::assertSame([], TreeQuality::missingLines([$line], [['text' => 'Hello screen', 'rect' => [0, 0, 50, 30]]]));
    }
}

<?php

declare(strict_types=1);

namespace PigMobileUse\Test;

use PHPUnit\Framework\TestCase;
use Pig\Async\AbortController;
use Pig\CodingAgent\Extensions\ExtensionContext;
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
        self::assertCount(14, $active);
        foreach ($active as $tool) {
            self::assertStringStartsWith('mobile_', $tool->name);
            if ($tool->name === 'mobile_tap') {
                $tap = $tool;
            }
        }
        foreach (['mobile', 'android', 'iphone'] as $command) {
            self::assertArrayHasKey($command, $extension->api->commands());
        }
        $ui = new \Pig\CodingAgent\Test\Extensions\NoticingUi();
        ($extension->api->commands()['mobile']->handler)('ios help', new \Pig\CodingAgent\Extensions\ExtensionContext($root, ui: $ui, hasUi: true));
        self::assertStringContainsString('/mobile ios devices', implode("\n", $ui->notices));
        ($extension->api->commands()['mobile']->handler)('background off', new \Pig\CodingAgent\Extensions\ExtensionContext($root, ui: $ui, hasUi: true));
        self::assertStringContainsString('Call mobile_ready', implode("\n", $ui->notices), 'release requires a selected device');
        $this->expectExceptionMessage('Call mobile_ready');
        ($tap->execute)('test', ['x' => 10, 'y' => 10]);
    }

    public function testGameToolAcceptsHostArgumentsAndTracesReadinessFailures(): void
    {
        $root = dirname(__DIR__, 2);
        [$loaded, $errors] = ExtensionLoader::load($root, cliPaths: [$root . '/extensions/pig-mobile-use.php']);
        self::assertSame([], $errors);
        $extension = array_values(array_filter($loaded, static fn ($e) => $e->name === 'pig-mobile-use'))[0];
        $tools = array_column($extension->api->tools(), null, 'name');
        self::assertArrayHasKey('mobile_game', $tools);

        $home = sys_get_temp_dir() . '/mobile-game-tool-' . bin2hex(random_bytes(8));
        $previous = getenv('PIG_CODING_AGENT_DIR');
        putenv('PIG_CODING_AGENT_DIR=' . $home);
        try {
            $error = null;
            try {
                ($tools['mobile_game']->execute)('test', ['mode' => 'phase'], (new AbortController())->signal, static function (): void {}, new ExtensionContext($root));
            } catch (RuntimeException $error) {
                // The tool must preserve the original failure after attempting to write the trace.
            }
            self::assertInstanceOf(RuntimeException::class, $error);
            self::assertStringContainsString('Call mobile_ready', $error->getMessage());
            $files = glob($home . '/artifacts/pokemon-game-*.jsonl') ?: [];
            self::assertCount(1, $files);
            $record = json_decode((string) file_get_contents($files[0]), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('test', $record['tool_call_id']);
            self::assertSame(['mode' => 'phase'], $record['request']);
            self::assertSame($error->getMessage(), $record['error']);
        } finally {
            putenv($previous === false ? 'PIG_CODING_AGENT_DIR' : 'PIG_CODING_AGENT_DIR=' . $previous);
            foreach (glob($home . '/artifacts/pokemon-game-*.jsonl') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($home . '/artifacts')) {
                rmdir($home . '/artifacts');
            }
            if (is_dir($home)) {
                rmdir($home);
            }
        }
    }

    public function testClassicComparisonDisablesTheDefaultEnhancedTool(): void
    {
        $old = getenv('MOBILE_GAME_PROFILE');
        $root = dirname(__DIR__, 2);
        try {
            foreach (['classic' => false, 'enhanced' => true] as $profile => $expected) {
                putenv('MOBILE_GAME_PROFILE=' . $profile);
                [$loaded, $errors] = ExtensionLoader::load($root, cliPaths: [$root . '/extensions/pig-mobile-use.php']);
                self::assertSame([], $errors);
                $ext = array_values(array_filter($loaded, static fn ($e) => $e->name === 'pig-mobile-use'))[0];
                $names = array_map(static fn ($tool) => $tool->name, $ext->api->tools());
                self::assertSame($expected, in_array('mobile_game', $names, true));
                self::assertSame($profile, AppCatalog::guideFor('android', 'jp.pokemon.pokemontcgp')['profile']);
            }
        } finally {
            $old === false ? putenv('MOBILE_GAME_PROFILE') : putenv('MOBILE_GAME_PROFILE=' . $old);
        }
    }

    public function testTextOnlyOcrAndUnusableNativeTreeRetainTheirDistinctSemantics(): void
    {
        $ocr = ['tree_quality' => 'unusable', 'ocr_lines' => [['text' => 'Next', 'rect' => [10, 20, 80, 30]]]];
        self::assertTrue(Extension::includeObservationImage($ocr, 'tree', 'auto'), 'Unusable native tree retains visual evidence as in the Android flow');
        self::assertFalse(Extension::includeObservationImage($ocr, 'ocr', 'auto'));
        self::assertTrue(Extension::includeObservationImage($ocr, 'both', 'never'));
        self::assertTrue(Extension::includeObservationImage($ocr, 'tree', 'always'));
        self::assertTrue(Extension::includeObservationImage(['tree_quality' => 'unusable', 'ocr_lines' => []], 'tree', 'auto'));
        self::assertFalse(Extension::includeObservationImage(['tree_quality' => 'unusable'], 'tree', 'never'));
        self::assertFalse(Extension::includeObservationImage(['tree_quality' => 'partial', 'ocr_lines' => [], 'nodes' => [['text' => 'OK']]], 'tree', 'auto'));
    }

    public function testAndroidReadyWithoutScreenshotNeverRunsTheEncoder(): void
    {
        $dir = sys_get_temp_dir() . '/pig-mobile-ready-' . bin2hex(random_bytes(5));
        mkdir($dir, 0700);
        $script = $dir . '/adb';
        $log = $dir . '/calls';
        file_put_contents($script, <<<'SH'
#!/bin/sh
printf '%s\n' "$*" >> "$MOBILE_READY_TEST_LOG"
if [ "$1" = "-s" ]; then shift 2; fi
case "$*" in
  'devices -l') printf 'List of devices attached\nFAKE device product:test model:Test transport_id:1\n';;
  'shell dumpsys power'*) printf 'mWakefulness=Awake\n';;
  'shell wm size') printf 'Physical size: 1080x2400\n';;
  'shell dumpsys window displays') printf 'Display: mDisplayId=0\n  mCurrentFocus=Window{abcd u0 jp.pokemon.pokemontcgp/.Main}\n';;
  'shell getprop ro.build.version.sdk') printf '35\n';;
  *) exit 1;;
esac
SH);
        chmod($script, 0700);
        $previous = getenv('ADB_PATH');
        putenv('ADB_PATH=' . $script);
        putenv('MOBILE_READY_TEST_LOG=' . $log);
        try {
            $root = dirname(__DIR__, 2);
            [$loaded, $errors] = ExtensionLoader::load($root, cliPaths: [$root . '/extensions/pig-mobile-use.php']);
            self::assertSame([], $errors);
            $ext = array_values(array_filter($loaded, static fn ($e) => $e->name === 'pig-mobile-use'))[0];
            $tools = []; foreach ($ext->api->tools() as $tool) { $tools[$tool->name] = $tool; }
            $result = ($tools['mobile_ready']->execute)('test', ['platform' => 'android', 'device' => 'FAKE', 'screenshot' => false]);
            $facts = json_decode($result->content[0]->text, true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($facts['ready']);
            self::assertSame('screen_size', $facts['viewport_source']);
            self::assertSame('normal', $facts['resolution']);
            self::assertSame(['width' => 540, 'height' => 1200], $facts['viewport']);
            self::assertCount(1, $result->content);
            $result = ($tools['mobile_ready']->execute)('test', ['platform' => 'android', 'device' => 'FAKE', 'screenshot' => false, 'resolution' => 'detail']);
            $facts = json_decode($result->content[0]->text, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('detail', $facts['resolution']);
            self::assertSame(['width' => 706, 'height' => 1568], $facts['viewport']);
            self::assertSame(['auto', 'fast', 'normal', 'detail'], $tools['mobile_observe']->parameters['properties']['resolution']['enum']);
            self::assertDoesNotMatchRegularExpression('/screencap|screenrecord|ffmpeg/', (string) file_get_contents($log));
        } finally {
            $previous === false ? putenv('ADB_PATH') : putenv('ADB_PATH=' . $previous);
            putenv('MOBILE_READY_TEST_LOG');
            @unlink($log); unlink($script); rmdir($dir);
        }
    }

    public function testCombinedObservationAlignsEncoderRoundingAndRejectsDifferentApps(): void
    {
        $tree = ['app' => 'com.example.app', 'screen_size' => ['width' => 1440, 'height' => 3200], 'viewport' => ['width' => 707, 'height' => 1568], 'nodes' => [['rect' => [600, 100, 107, 40], 'tap' => [653, 120]]]];
        $shot = ['app' => 'com.example.app', 'screen_size' => $tree['screen_size'], 'viewport' => ['width' => 706, 'height' => 1568], 'pixel_to_point' => [2.0397, 2.0408]];
        $aligned = Extension::alignTreeToScreenshot($tree, $shot);
        self::assertSame($shot['viewport'], $aligned['viewport']);
        self::assertSame($shot['pixel_to_point'], $aligned['pixel_to_point']);
        self::assertLessThan(706, $aligned['nodes'][0]['tap'][0]);
        $shot['app'] = 'com.example.other';
        $this->expectExceptionMessage('Foreground app changed');
        Extension::alignTreeToScreenshot($tree, $shot);
    }

    public function testCombinedObservationRescalesAcrossProfilesOnIos(): void
    {
        $tree = ['app' => 'jp.pokemon.pokemontcgp', 'screen_points' => ['width' => 390.0, 'height' => 844.0],
            'resolution' => 'detail', 'viewport' => ['width' => 724, 'height' => 1568], 'nodes' => [['rect' => [100, 200, 80, 40], 'tap' => [140, 220]]]];
        $shot = ['app' => $tree['app'], 'screen_points' => $tree['screen_points'], 'resolution' => 'normal',
            'viewport' => ['width' => 540, 'height' => 1169], 'pixel_to_point' => [0.7222, 0.7220]];
        $aligned = Extension::alignTreeToScreenshot($tree, $shot);
        self::assertSame('normal', $aligned['resolution']);
        self::assertSame($shot['viewport'], $aligned['viewport']);
        self::assertSame($shot['pixel_to_point'], $aligned['pixel_to_point']);
        self::assertEqualsWithDelta(140 * 540 / 724, $aligned['nodes'][0]['tap'][0], 1.0);
        self::assertEqualsWithDelta(220 * 1169 / 1568, $aligned['nodes'][0]['tap'][1], 1.0);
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

<?php

declare(strict_types=1);

namespace PigMobileUse\Test\Android;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Extensions\ExtensionLoader;
use PigMobileUse\Android\AdbClient;
use PigMobileUse\Android\Helper;
use PigMobileUse\Android\InputManager;
use Pig\Tui\Process;
use PigMobileUse\Screen\ScreenCapture;

final class AndroidUseExtensionTest extends TestCase
{
    private string $tempHome;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tempHome = sys_get_temp_dir() . '/pig-test-android-' . uniqid();
        mkdir($this->tempHome, 0755, true);
        putenv("PIG_CODING_AGENT_DIR={$this->tempHome}");
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv('PIG_CODING_AGENT_DIR');
        if (is_dir($this->tempHome)) {
            $deleteRecursive = static function (string $dir) use (&$deleteRecursive): void {
                $items = scandir($dir) ?: [];
                foreach ($items as $item) {
                    if ($item === '.' || $item === '..') {
                        continue;
                    }
                    $path = $dir . '/' . $item;
                    if (is_dir($path)) {
                        $deleteRecursive($path);
                    } else {
                        unlink($path);
                    }
                }
                rmdir($dir);
            };
            $deleteRecursive($this->tempHome);
        }
        parent::tearDown();
    }

    public function testAndroidUseExtensionLoadsAndRegistersToolsAndSlashCommand(): void
    {
        $root = dirname(__DIR__, 2);
        $extPath = $root . '/extensions/pig-mobile-use.php';
        $this->assertFileExists($extPath);

        [$loaded, $errors] = ExtensionLoader::load($root, cliPaths: [$extPath], home: $this->tempHome);
        $this->assertSame([], $errors);

        $androidExt = null;
        foreach ($loaded as $ext) {
            if ($ext->name === 'pig-mobile-use') {
                $androidExt = $ext;
                break;
            }
        }

        $this->assertNotNull($androidExt);
        $this->assertSame('pig-mobile-use', $androidExt->name);

        // Verify slash command
        $commands = $androidExt->api->commands();
        $this->assertArrayHasKey('android', $commands);

        // Verify all 11 tools
        $toolNames = array_map(static fn ($t) => $t->name, $androidExt->api->tools());
        $expectedTools = [
            'android_doctor',
            'android_ready',
            'android_observe',
            'android_tap',
            'android_swipe',
            'android_type_text',
            'android_press_button',
            'android_launch_app',
            'android_connect',
            'android_tree',
            'android_batch',
        ];

        foreach ($expectedTools as $expected) {
            $this->assertContains($expected, $toolNames, "Tool {$expected} should be registered");
        }
    }

    public function testScreenCapturePngDimensions(): void
    {
        // 1. Synthetic valid PNG header: width 1080 (0x00000438), height 2400 (0x00000960)
        $validPng = "\x89PNG\r\n\x1a\n"
                  . "\x00\x00\x00\x0d" // chunk length 13
                  . "IHDR"
                  . "\x00\x00\x04\x38" // 1080
                  . "\x00\x00\x09\x60" // 2400
                  . "\x08\x06\x00\x00\x00";

        $dims = ScreenCapture::pngDimensions($validPng);
        $this->assertNotNull($dims);
        $this->assertSame(1080, $dims['width']);
        $this->assertSame(2400, $dims['height']);

        // 2. Corrupt / non-PNG data
        $this->assertNull(ScreenCapture::pngDimensions('not a png image'));
        $this->assertNull(ScreenCapture::pngDimensions("\x89PNG\r\n\x1a\nshort"));
    }

    public function testIncompletePngIsNotAcceptedAsARealScreenshot(): void
    {
        $header = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR\x00\x00\x04\x38\x00\x00\x09\x60";
        self::assertNotNull(ScreenCapture::pngDimensions($header));
        $this->expectExceptionMessage('incomplete PNG');
        ScreenCapture::process($header);
    }

    public function testScreenshotsGoWhereTheExtensionIsTold(): void
    {
        // The extension hands over `artifactsDirectory()`, which an incognito session points at
        // a scratch directory it removes; asked on each screenshot, not once at load.
        $directory = $this->tempHome . '/scratch-' . uniqid();
        ScreenCapture::useDirectory(static fn(): string => $directory);

        $paths = ScreenCapture::createArtifactPath();

        $this->assertStringStartsWith($directory . '/mobile-', $paths['jpg']);
        $this->assertDirectoryExists($directory);
    }

    public function testScreenCaptureFitDimensions(): void
    {
        // Vertical mobile: 1080 x 2400
        // maxShort: 768, maxLong: 1568
        // 768 / 1080 = 0.7111
        // 1568 / 2400 = 0.6533 -> scale is 0.6533
        $fitted = ScreenCapture::fitDimensions(1080, 2400);
        $this->assertSame(706, $fitted['width']);
        $this->assertSame(1568, $fitted['height']);
        $this->assertLessThanOrEqual(768, $fitted['width']);
        $this->assertLessThanOrEqual(1568, $fitted['height']);

        // Small image below limits stays unchanged
        $small = ScreenCapture::fitDimensions(400, 600);
        $this->assertSame(400, $small['width']);
        $this->assertSame(600, $small['height']);
        $this->assertSame(1.0, $small['scale']);
    }

    public function testPngProcessingUsesTheRequestedResolutionAndActualCoordinates(): void
    {
        // A valid synthetic grayscale PNG, independent of GD and real device data.
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 720, 1600, 8, 0, 0, 0, 0))
            . $chunk('IDAT', gzcompress(str_repeat("\0" . str_repeat("\x80", 720), 1600))) . $chunk('IEND', '');
        ScreenCapture::useDirectory(fn(): string => $this->tempHome);
        $shot = ScreenCapture::process($png, 'normal');
        if ($shot['mimeType'] === 'image/png') { self::markTestSkipped('Neither native image resize nor GD is available'); }
        self::assertSame([540, 1200], [$shot['width'], $shot['height']]);
        self::assertSame([720, 1600], [$shot['raw_width'], $shot['raw_height']]);
        self::assertSame([1.3333, 1.3333], $shot['pixel_to_point']);
    }

    public function testInputManagerKeycodes(): void
    {
        $this->assertSame(3, InputManager::BUTTON_KEYCODES['home']);
        $this->assertSame(4, InputManager::BUTTON_KEYCODES['back']);
        $this->assertSame(26, InputManager::BUTTON_KEYCODES['power']);
        $this->assertSame(187, InputManager::BUTTON_KEYCODES['app_switch']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Unknown button 'invalid_btn'");
        InputManager::pressButton(new AdbClient('/bin/echo'), 'invalid_btn');
    }

    public function testInputManagerTapCoordinateScale(): void
    {
        $adb = new AdbClient('/bin/echo');

        $res = InputManager::tap($adb, 200.0, 400.0, [1.5, 1.5]);
        $this->assertSame(300, $res['real_x']);
        $this->assertSame(600, $res['real_y']);
        InputManager::assertPointInViewport(99, 199, ['width' => 100, 'height' => 200]);
        $this->expectExceptionMessage('outside the observed Android display');
        InputManager::assertPointInViewport(100, 200, ['width' => 100, 'height' => 200]);
    }

    public function testInputManagerSwipeDirectionCalculations(): void
    {
        $adb = new AdbClient('/bin/echo');
        $screen = ['width' => 1000, 'height' => 2000];

        // up swipe scrolls down: start from lower, move up
        $up = InputManager::swipeDirection($adb, 'up', $screen);
        $this->assertSame(500, $up['from_x']);
        $this->assertSame(500, $up['to_x']);
        $this->assertGreaterThan($up['to_y'], $up['from_y']);

        // down swipe scrolls up: start from upper, move down
        $down = InputManager::swipeDirection($adb, 'down', $screen);
        $this->assertLessThan($down['to_y'], $down['from_y']);
    }

    public function testTreeParserParsesCompactNodes(): void
    {
        $rawXml = <<<XML
<?xml version='1.0' encoding='UTF-8' standalone='yes' ?>
<hierarchy rotation="0">
  <node index="0" text="" resource-id="" class="android.widget.FrameLayout" package="com.tencent.mm" content-desc="" checkable="false" checked="false" clickable="false" enabled="true" focusable="false" focused="false" scrollable="false" long-clickable="false" password="false" selected="false" bounds="[0,0][1080,2400]">
    <node index="0" text="微信" resource-id="com.tencent.mm:id/title" class="android.widget.TextView" package="com.tencent.mm" content-desc="" checkable="false" checked="false" clickable="true" enabled="true" focusable="false" focused="false" scrollable="false" long-clickable="false" password="false" selected="false" bounds="[40,120][200,180]" />
    <node index="1" text="" resource-id="" class="android.widget.ImageView" package="com.tencent.mm" content-desc="搜索" checkable="false" checked="false" clickable="true" enabled="true" focusable="false" focused="false" scrollable="false" long-clickable="false" password="false" selected="false" bounds="[900,120][1040,180]" />
  </node>
</hierarchy>
XML;

        $nodes = \PigMobileUse\Android\TreeParser::parse($rawXml, [1.0, 1.0], 10);
        $this->assertCount(2, $nodes);

        $this->assertSame('TextView', $nodes[0]['type']);
        $this->assertSame('微信', $nodes[0]['text']);
        $this->assertSame('id/title', $nodes[0]['id']);
        $this->assertSame([40, 120, 160, 60], $nodes[0]['rect']);
        $this->assertSame([120, 150], $nodes[0]['tap'], 'the centre, ready to pass to android_tap');
        $this->assertTrue($nodes[0]['clickable']);

        $this->assertSame('ImageView', $nodes[1]['type']);
        $this->assertSame('搜索', $nodes[1]['desc']);
    }

    public function testInputManagerBatchExecution(): void
    {
        $adb = new AdbClient('/bin/echo');

        $steps = [
            ['op' => 'tap', 'args' => ['x' => 100, 'y' => 200]],
            ['op' => 'type_text', 'args' => ['text' => 'hello']],
            ['op' => 'press_button', 'args' => ['name' => 'back']],
        ];

        $res = InputManager::batch($adb, $steps, [1.0, 1.0]);
        $this->assertSame(1, $res['completed']);
        $this->assertCount(1, $res['results']);
        $this->assertSame('tap', $res['results'][0]['op']);
        $this->assertSame(1, $res['stopped_at']);
        $this->assertArrayHasKey('failed_step', $res);
        $ok = InputManager::batch($adb, [$steps[0], $steps[2]], [1.0, 1.0]);
        $this->assertSame(2, $ok['completed']);
        $this->assertSame('press_button', $ok['results'][1]['op']);
    }

    public function testScreenCaptureCreateArtifactPath(): void
    {
        $paths = ScreenCapture::createArtifactPath();
        $this->assertArrayHasKey('base', $paths);
        $this->assertArrayHasKey('jpg', $paths);
        $this->assertArrayHasKey('png', $paths);
        $this->assertStringEndsWith('.jpg', $paths['jpg']);
        $this->assertStringEndsWith('.png', $paths['png']);
        $this->assertDirectoryExists(dirname($paths['jpg']));
    }

    public function testAdbClientFfmpegBinaryProbe(): void
    {
        $adb = new AdbClient('/bin/echo');
        $ffmpeg = $adb->ffmpegBinary();
        if ($ffmpeg !== null) {
            $this->assertFileExists($ffmpeg);
            $this->assertTrue(is_executable($ffmpeg));
        } else {
            $this->assertNull($ffmpeg);
        }
    }

    public function testHardwareScreenshotDecodesHelperKeyFrameWithoutRunningAdbRecorder(): void
    {
        $adb = new AdbClient('/bin/false', 'FAKE');
        $ffmpeg = $adb->ffmpegBinary();
        if ($ffmpeg === null) { self::markTestSkipped('FFmpeg is not installed'); }
        $file = $this->tempHome . '/fixture.h264';
        [$exit] = Process::run([$ffmpeg, '-nostdin', '-hide_banner', '-loglevel', 'error', '-f', 'lavfi', '-i', 'color=c=blue:s=64x128:r=30', '-frames:v', '1', '-c:v', 'libx264', '-f', 'h264', $file], timeout: 5.0);
        if ($exit !== 0) { self::markTestSkipped('FFmpeg has no libx264 test encoder'); }
        $code = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($server, false);
echo substr($address, strrpos($address, ':') + 1), "\n"; flush();
for ($i = 0; $i < 2; $i++) {
    $peer = stream_socket_accept($server, 5);
    if ($peer === false) { exit(1); }
    $request = json_decode(fgets($peer), true);
    echo $request['cmd'], ' ', $request['max_short'], 'x', $request['max_long'], "\n"; flush();
    fwrite($peer, json_encode(['ok' => true, 'raw_width' => 64, 'raw_height' => 128, 'width' => $i === 0 ? 64 : 128, 'height' => 128, 'h264' => base64_encode(file_get_contents($argv[1]))]) . "\n");
    fclose($peer);
}
fclose($server);
PHP;
        $process = proc_open([PHP_BINARY, '-r', $code, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            $port = (int) trim((string) fgets($pipes[1]));
            self::assertGreaterThan(0, $port);
            $helper = new Helper($adb);
            (new \ReflectionProperty(Helper::class, 'sessions'))->setValue($helper, ['FAKE' => ['port' => $port, 'token' => 'test']]);
            ScreenCapture::useDirectory(fn(): string => $this->tempHome);
            $shot = $adb->captureHardwareH264('FAKE', $helper, 'normal');
            self::assertNotNull($shot);
            self::assertSame('hardware_h264', $shot['method']);
            self::assertSame([64, 128], [$shot['width'], $shot['height']]);
            self::assertSame('image/jpeg', $shot['mimeType']);
            self::assertSame([1.0, 1.0], $shot['pixel_to_point']);
            self::assertSame([$file], glob($this->tempHome . '/*.h264'), 'temporary encoded image must be removed');
            self::assertNull($adb->captureHardwareH264('FAKE', $helper, 'fast'), 'reject inconsistent helper geometry');
            self::assertSame("capture_h264 540x1200\ncapture_h264 480x1080\n", stream_get_contents($pipes[1]));
        } finally {
            proc_terminate($process);
            fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
        }
    }

    public function testAdbClientCaptureScreenFallbackWhenNoDevice(): void
    {
        // Dummy adb that fails
        $adb = new AdbClient('/bin/false');
        $res = $adb->captureScreen();
        $this->assertNull($res);
    }

    public function testTheSlashCommandAnswersOnScreenAndNotToTheModel(): void
    {
        // It used to call `$pig->sendMessage()` with one argument, which needs a custom type and the
        // content — an ArgumentCountError on every `/android` — and what it says is for the person.
        $root = dirname(__DIR__, 2);
        [$loaded] = ExtensionLoader::load($root, cliPaths: [$root . '/extensions/pig-mobile-use.php'], home: $this->tempHome);
        $ext = array_values(array_filter($loaded, static fn ($e): bool => $e->name === 'pig-mobile-use'))[0];
        $ui = new \Pig\CodingAgent\Test\Extensions\NoticingUi();

        ($ext->api->commands()['android']->handler)('bogus', new \Pig\CodingAgent\Extensions\ExtensionContext($this->tempHome, ui: $ui, hasUi: true));

        $this->assertSame(["[warning] Unknown command '/android bogus'."], array_map(static fn (string $n): string => explode('. Available', $n)[0] . '.', $ui->notices));
    }
}

<?php

declare(strict_types=1);

namespace PigMobileUse\Test\Android;

use PHPUnit\Framework\TestCase;
use PigMobileUse\Android\AdbClient;
use PigMobileUse\Android\Helper;
use PigMobileUse\Android\InputManager;

/**
 * The adb-side pieces of the background screen. The helper itself runs on a phone and is tried
 * there; what is checked here is everything pig reads from or writes to adb around it.
 */
final class BackgroundScreenTest extends TestCase
{
    public function testInputGoesToTheDisplayAskedFor(): void
    {
        $this->assertSame('input', InputManager::input(null));
        $this->assertSame('input -d 7', InputManager::input(7));
    }

    public function testTheHelperStartsDetachedWithItsSocketAndToken(): void
    {
        $command = Helper::startCommand('abc123');

        $this->assertSame(
            'CLASSPATH=/data/local/tmp/pig-android-helper.dex setsid nohup app_process / pig.androiduse.helper.Main pig-android-helper abc123'
            . ' > /data/local/tmp/pig-android-helper.log 2>&1 < /dev/null &',
            $command,
        );
    }

    public function testTheForwardedPortIsWhatAdbPrints(): void
    {
        $this->assertSame(41237, Helper::forwardedPort("41237\n"));
        $this->assertNull(Helper::forwardedPort(''));
        $this->assertNull(Helper::forwardedPort("adb: error: cannot bind listener\n"));
    }

    public function testCachedHelperReadsAvoidPingButMutationsKeepPreflight(): void
    {
        $code = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($server, false);
echo substr($address, strrpos($address, ':') + 1), "\n";
flush();
for ($i = 0; $i < 3; $i++) {
    $peer = stream_socket_accept($server, 5);
    if ($peer === false) { exit(1); }
    $request = json_decode(fgets($peer), true);
    echo $request['cmd'], "\n";
    flush();
    fwrite($peer, json_encode(['ok' => true, 'version' => (int) $argv[1]]) . "\n");
    fclose($peer);
}
fclose($server);
PHP;
        $process = proc_open([PHP_BINARY, '-r', $code, (string) Helper::VERSION], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            $port = (int) trim((string) fgets($pipes[1]));
            self::assertGreaterThan(0, $port);
            $helper = new Helper(new AdbClient('/bin/false'));
            $sessions = new \ReflectionProperty(Helper::class, 'sessions');
            $sessions->setValue($helper, ['FAKE' => ['port' => $port, 'token' => 'test']]);
            self::assertTrue($helper->request('FAKE', 'tree', [], 2)['ok']);
            self::assertTrue($helper->request('FAKE', 'type', [], 2)['ok']);
            self::assertSame("tree\nping\ntype\n", stream_get_contents($pipes[1]));
        } finally {
            proc_terminate($process);
            fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
        }
    }

    public function testShortBackgroundBatchReusesDisplayCheckOnlyInsideItsScope(): void
    {
        $code = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($server, false);
echo substr($address, strrpos($address, ':') + 1), "\n"; flush();
for ($i = 0; $i < 6; $i++) {
    $peer = stream_socket_accept($server, 5);
    if ($peer === false) { exit(1); }
    $request = json_decode(fgets($peer), true);
    echo $request['cmd'], "\n"; flush();
    fwrite($peer, json_encode(['ok' => true, 'version' => (int) $argv[1], 'displays' => [7], 'screen' => ['state' => 2, 'group' => 1]]) . "\n");
    fclose($peer);
}
fclose($server);
PHP;
        $process = proc_open([PHP_BINARY, '-r', $code, (string) Helper::VERSION], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            $port = (int) trim((string) fgets($pipes[1]));
            self::assertGreaterThan(0, $port);
            $helper = new Helper(new AdbClient('/bin/false'));
            (new \ReflectionProperty(Helper::class, 'sessions'))->setValue($helper, ['FAKE' => ['port' => $port, 'token' => 'test']]);
            self::assertSame([7, 7], $helper->withBackgroundBatch('FAKE', fn () => [$helper->backgroundScreen('FAKE'), $helper->backgroundScreen('FAKE')]));
            self::assertSame(7, $helper->backgroundScreen('FAKE'));
            self::assertSame("ping\nping\nactivity\nping\nping\nactivity\n", stream_get_contents($pipes[1]));
        } finally {
            proc_terminate($process);
            fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
        }
    }

    public function testReleaseDoesNotRestartAnExpiredHelper(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($server, false);
        $port = (int) substr($address, strrpos($address, ':') + 1);
        fclose($server);
        $helper = new Helper(new AdbClient('/bin/false'));
        (new \ReflectionProperty(Helper::class, 'sessions'))->setValue($helper, ['FAKE' => ['port' => $port, 'token' => 'test']]);
        (new \ReflectionProperty(Helper::class, 'screens'))->setValue($helper, ['FAKE' => 7]);
        self::assertFalse($helper->releaseBackground('FAKE'));
        self::assertNull($helper->existingScreen('FAKE'));
    }

    public function testOnlyObsoleteForwardsForTheSelectedHelperAreRemoved(): void
    {
        $list = "PHONE-A tcp:12001 localabstract:pig-android-helper\nPHONE-A tcp:12002 localabstract:pig-android-helper\nPHONE-B tcp:12003 localabstract:pig-android-helper\nPHONE-A tcp:12004 localabstract:another-service\n";
        $this->assertSame(['tcp:12001', 'tcp:12002'], Helper::obsoleteForwards($list, 'PHONE-A'));
        $this->assertSame(['tcp:12001'], Helper::obsoleteForwards($list, 'PHONE-A', 12002));
        $this->assertSame([], Helper::obsoleteForwards($list, 'UNKNOWN'));
    }

    public function testTheDensityIsTheOverrideWhenThereIsOne(): void
    {
        $this->assertSame(480, AdbClient::parseDensity("Physical density: 480\n"));
        $this->assertSame(420, AdbClient::parseDensity("Physical density: 480\nOverride density: 420\n"));
        $this->assertNull(AdbClient::parseDensity(''));
    }

    public function testTheFocusOfADisplayIsReadFromItsOwnSection(): void
    {
        $dumpsys = <<<TXT
ACTIVITY MANAGER ACTIVITIES (dumpsys activity activities)
Display #0 (activities from top to bottom):
  * Task{1 #12 type=standard A=10123:com.tencent.mm}
    topResumedActivity=ActivityRecord{1a2b3c u0 com.tencent.mm/.ui.LauncherUI t12}
  ResumedActivity: ActivityRecord{1a2b3c u0 com.tencent.mm/.ui.LauncherUI t12}
Display #7 (activities from top to bottom):
  * Task{2 #31 type=standard A=10200:com.xingin.xhs}
  ResumedActivity: ActivityRecord{4d5e6f u0 com.xingin.xhs/com.xingin.xhs.index.v2.IndexActivityV2 t31}
TXT;

        $this->assertSame(['package' => 'com.tencent.mm', 'activity' => 'com.tencent.mm.ui.LauncherUI'], AdbClient::parseDisplayFocus($dumpsys, 0));
        $this->assertSame(['package' => 'com.xingin.xhs', 'activity' => 'com.xingin.xhs.index.v2.IndexActivityV2'], AdbClient::parseDisplayFocus($dumpsys, 7));
        $this->assertNull(AdbClient::parseDisplayFocus($dumpsys, 3));
    }

    public function testWindowFocusUsesDisplayIdEvenWhenBackgroundIsListedFirst(): void
    {
        $dump = <<<TXT
WINDOW MANAGER DISPLAY CONTENTS
  Display: mDisplayId=7 (organized)
  mCurrentFocus=Window{1a2b u0 com.example.background/.Calculate}
  mFocusedApp=null
  Display: mDisplayId=0 (organized)
  mCurrentFocus=Window{2b3c u0 com.android.settings/com.android.settings.Settings}
  mFocusedApp=ActivityRecord{2d3e u0 com.example.previous/.Main t12}
TXT;
        $this->assertSame(['package' => 'com.android.settings', 'activity' => 'com.android.settings.Settings'], AdbClient::parseWindowDisplayFocus($dump, 0));
        $this->assertSame(['package' => 'com.example.background', 'activity' => 'com.example.background.Calculate'], AdbClient::parseWindowDisplayFocus($dump, 7));
        $this->assertNull(AdbClient::parseWindowDisplayFocus($dump, 3));
        $this->assertNull(AdbClient::parseSingleWindowFocus($dump), 'unscoped multiple focused windows are ambiguous');
        $this->assertSame(['package' => 'com.example.app', 'activity' => 'com.example.app.Main'], AdbClient::parseSingleWindowFocus("mCurrentFocus=Window{abcd u0 com.example.app/.Main}\n"));
        $this->assertSame(['package' => 'com.example.app', 'activity' => 'com.example.app.Main'], AdbClient::parseSingleWindowFocus("mCurrentFocus=null\nmFocusedApp=ActivityRecord{abcd u0 com.example.app/.Main t1}\n"));
    }

    public function testLogicalDisplayGeometryUsesRotatedCurrentSize(): void
    {
        $dump = "Display: mDisplayId=4 (organized)\n  init=1080x2400 cur=2400x1080 app=2400x1080\nDisplay: mDisplayId=0 (organized)\n  init=1440x3200 cur=1440x3200 app=1440x3100\n";
        self::assertSame(['width' => 2400, 'height' => 1080], AdbClient::parseWindowDisplaySize($dump, 4));
        self::assertSame(['width' => 1440, 'height' => 3200], AdbClient::parseWindowDisplaySize($dump, 0));
        self::assertNull(AdbClient::parseWindowDisplaySize($dump, 3));
        self::assertTrue(AdbClient::captureGeometryMatches(1440, 3200, 706, 1568));
        self::assertFalse(AdbClient::captureGeometryMatches(1440, 3200, 1568, 706));
        self::assertFalse(AdbClient::captureGeometryMatches(0, 3200, 706, 1568));
    }

    public function testTheLauncherActivityIsTheLastLineResolveActivityPrints(): void
    {
        $this->assertSame('com.tencent.mm/.ui.LauncherUI', AdbClient::launcherComponent("priority=0 preferredOrder=0 match=0x108000 specificIndex=-1 isDefault=false\ncom.tencent.mm/.ui.LauncherUI\n"));
        $this->assertNull(AdbClient::launcherComponent("No activity found\n"));
        $this->assertNull(AdbClient::launcherComponent(''));
    }

    public function testThePackageShipsTheHelperItTalksTo(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/helper/src/pig/androiduse/helper/Main.java');

        $this->assertSame(1, preg_match('/static final int VERSION = (\d+);/', $source, $m));
        $this->assertSame(Helper::VERSION, (int) $m[1], 'Helper::VERSION follows Main.VERSION');
        $this->assertTrue(is_file(Helper::localDex()), 'helper/pig-android-helper.dex is built (helper/build.sh) and committed');
    }
}

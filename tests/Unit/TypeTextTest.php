<?php

declare(strict_types=1);

namespace PigMobileUse\Test\Android;

use PHPUnit\Framework\TestCase;
use PigMobileUse\Android\AdbClient;
use PigMobileUse\Android\Helper;
use PigMobileUse\Android\InputManager;

/**
 * What android_type_text does without the helper, against a stand-in `adb` that writes down what
 * it is asked: the helper's own path (setting the field's text) needs a phone.
 */
final class TypeTextTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pig-type-' . getmypid();
        @mkdir($this->dir);
        file_put_contents("{$this->dir}/adb", "#!/bin/sh\necho \"\$@\" >> \"{$this->dir}/calls\"\n");
        chmod("{$this->dir}/adb", 0755);
    }

    protected function tearDown(): void
    {
        @unlink("{$this->dir}/adb");
        @unlink("{$this->dir}/calls");
        @rmdir($this->dir);
    }

    /** @return list<string> */
    private function calls(): array
    {
        return is_file("{$this->dir}/calls") ? (file("{$this->dir}/calls", FILE_IGNORE_NEW_LINES) ?: []) : [];
    }

    public function testAPlainWordGoesAsKeysToTheScreenAsked(): void
    {
        $typed = InputManager::typeText(new AdbClient("{$this->dir}/adb", 'S1'), 'hello', null, 17);

        $this->assertSame(['method' => 'keys', 'verified' => null], $typed);
        $this->assertSame(["-s S1 shell input -d 17 text 'hello'"], $this->calls());
    }

    public function testAsciiUsesVerifiedHelperAndSecureFieldsNeverFallBack(): void
    {
        $code = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($server, false);
echo substr($address, strrpos($address, ':') + 1), "\n"; flush();
for ($i = 0; $i < 4; $i++) {
    $peer = stream_socket_accept($server, 5);
    if (!$peer) { exit(1); }
    $request = json_decode(fgets($peer), true);
    $reply = $request['cmd'] === 'ping' ? ['ok'=>true,'version'=>(int)$argv[1]] : ($request['text']==='hello' ? ['ok'=>true,'typed'=>true,'verified'=>true,'text'=>'hello'] : ['ok'=>true,'typed'=>false,'reason'=>'secure_field']);
    fwrite($peer, json_encode($reply)."\n"); fclose($peer);
}
fclose($server);
PHP;
        $process = proc_open([PHP_BINARY, '-r', $code, (string) Helper::VERSION], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            $port = (int) trim((string) fgets($pipes[1]));
            $adb = new AdbClient("{$this->dir}/adb", 'S1');
            $helper = new Helper($adb);
            (new \ReflectionProperty(Helper::class, 'sessions'))->setValue($helper, ['S1' => ['port' => $port, 'token' => 'test']]);
            $typed = InputManager::typeText($adb, 'hello', null, 17, $helper);
            self::assertSame('set_text', $typed['method']);
            self::assertTrue($typed['verified']);
            $secure = InputManager::typeText($adb, 'sample', null, 17, $helper);
            self::assertSame('none', $secure['method']);
            self::assertFalse($secure['verified']);
            self::assertSame([], $this->calls());
        } finally {
            proc_terminate($process); fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
        }
    }

    public function testBackgroundChineseWithoutHelperDoesNotOverwriteClipboard(): void
    {
        $typed = InputManager::typeText(new AdbClient("{$this->dir}/adb", 'S1'), '显示', null, 17);
        $this->assertSame('none', $typed['method']);
        $this->assertFalse($typed['verified']);
        $this->assertSame([], $this->calls());
    }

    public function testMainChineseFallbackIsExplicitlyUnverified(): void
    {
        $typed = InputManager::typeText(new AdbClient("{$this->dir}/adb", 'S1'), '显示');
        $this->assertSame('paste', $typed['method']);
        $this->assertFalse($typed['verified']);
        $this->assertSame(["-s S1 shell cmd clipboard set text '显示'", '-s S1 shell input keyevent 279'], $this->calls());
    }
}

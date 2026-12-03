<?php

declare(strict_types=1);

namespace PigMobileUse\Test\Ios;

use PHPUnit\Framework\TestCase;
use PigMobileUse\Ios\Apps;
use PigMobileUse\Ios\Config;
use PigMobileUse\Ios\Phone;
use PigMobileUse\Ios\Runner;

final class PhoneTest extends TestCase
{
    public function testTextIsTypedInPiecesThatNeverSplitACharacter(): void
    {
        $text = str_repeat('显示', 30) . '👍🏽';
        $pieces = Phone::pieces($text, 40);

        $this->assertSame($text, implode('', $pieces));
        $this->assertCount(2, $pieces);
        $this->assertSame(['hi'], Phone::pieces('hi', 40));
    }

    public function testAppsAreFoundByNameAndNeverGuessed(): void
    {
        $apps = new Apps();

        $this->assertSame('com.tencent.xin', $apps->resolve('com.tencent.xin', null), 'a bundle id as given');
        $this->assertSame('com.apple.Preferences', $apps->resolve('设置', null));
        $this->assertSame('com.apple.Preferences', $apps->resolve('settings', null));
        $this->assertSame('com.tencent.xin', $apps->resolve('微信', null), 'the catalog');
        $this->assertSame('com.tencent.xin', $apps->resolve('WeChat', null), 'and its aliases');
        $this->assertSame('com.360buy.jdmobile', $apps->resolve('JD.com', null));
        $this->assertSame('me.ele.ios.eleme', $apps->resolve('Ele.me', null));
        $this->assertSame('me.ele.ios.eleme', $apps->resolve('饿了么', null));
        $this->assertSame('com.google.chrome.ios', $apps->resolve('Chrome', null));
        $this->assertSame('net.whatsapp.WhatsApp', $apps->resolve('WhatsApp Messenger', null));
        $this->assertSame('ph.telegra.Telegraph', $apps->resolve('Telegram', null));
        $this->assertSame('jp.pokemon.pokemontcgp', $apps->resolve('TCGP', null));

        $this->expectExceptionMessage('No app called "没有这个"');
        $apps->resolve('没有这个', null);
    }

    public function testCatalogRecordsHaveAppleIdentifiersAndUnambiguousNames(): void
    {
        $document = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/apps.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(2, $document['schemaVersion']);
        self::assertSame('https://itunes.apple.com/lookup', $document['verification']['lookupEndpoint']);
        self::assertNotNull(new \DateTimeImmutable($document['verification']['verifiedAt']));
        self::assertCount(count($document['apps']), Apps::catalog());
        self::assertGreaterThanOrEqual(43, count($document['apps']));
        $ids = $names = $storeIds = [];
        foreach ($document['apps'] as $app) {
            self::assertMatchesRegularExpression('/^[A-Za-z][\w-]*(\.[\w-]+)+$/D', $app['bundleId']);
            self::assertIsInt($app['appStoreId']);
            self::assertGreaterThan(0, $app['appStoreId']);
            self::assertMatchesRegularExpression('/^[a-z]{2}$/D', $app['storefront']);
            self::assertNotSame('', $app['seller']);
            self::assertStringStartsWith('https://apps.apple.com/', $app['storeUrl']);
            self::assertArrayNotHasKey($app['bundleId'], $ids);
            self::assertArrayNotHasKey($app['appStoreId'], $storeIds);
            $ids[$app['bundleId']] = true;
            $storeIds[$app['appStoreId']] = true;
            foreach ([$app['name'], ...$app['aliases']] as $name) {
                $key = mb_strtolower(trim($name));
                self::assertNotSame('', $key);
                self::assertArrayNotHasKey($key, $names, 'An app name must resolve to exactly one bundle ID');
                $names[$key] = true;
            }
        }
    }

    public function testDevicectlsListOfAppsIsRead(): void
    {
        $json = json_encode(['result' => ['apps' => [
            ['bundleIdentifier' => 'com.example.one', 'name' => 'One'],
            ['bundleIdentifier' => 'com.example.two'],
        ]]]);

        $this->assertSame([['name' => 'One', 'bundle_id' => 'com.example.one']], Apps::parseInstalled((string) $json));
    }

    public function testPhysicalDeviceBuildUsesOnlyItsOwnConfigurationAndVerifiedArtifacts(): void
    {
        $dir = sys_get_temp_dir() . '/pig-mobile-config-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/wda/WebDriverAgent.xcodeproj", 0o700, true);
        try {
            $config = new Config(root: $dir);
            $config->selectUdid('00008110-AAAA');
            [$none, $why] = $config->build();
            $this->assertNull($none);
            $this->assertSame('no WDA has been set up on this Mac yet', $why);

            // A configuration outside the device's own directory is never discovered.
            Config::writeJson("{$dir}/config.json", ['udid' => '00008110-AAAA']);
            $config->reload();
            $this->assertNull($config->file());
            $config->save([
                'udid' => '00008110-AAAA', 'kind' => 'device', 'version' => 'v1.2.3',
                'team_id' => 'ABCDE12345', 'bundle_id' => 'com.example.WebDriverAgentRunner',
                'device_port' => 8100, 'mjpeg_port' => 9100, 'source_dir' => "{$dir}/wda",
            ]);
            [$plan, $why] = $config->buildPlan();
            $this->assertNull($why);
            $this->assertSame("{$dir}/devices/00008110-AAAA/derived_data/v1.2.3", $plan['derived_data']);
            $this->assertNull($config->build()[0]);
            mkdir($plan['derived_data'] . '/Build/Products', 0o700, true);
            touch($plan['derived_data'] . '/Build/Products/Test.xctestrun');
            $this->assertNull($config->build()[0], 'an artifact without the build marker is not trusted');
            Config::writeJson($config->own() . '/build.json', ['fingerprint' => Config::fingerprint($plan)]);
            [$build, $why] = $config->build();
            $this->assertNull($why);
            $this->assertSame($plan, $build);
            $this->assertSame(8100, $build['port']);
            $command = Runner::command($build);
            $this->assertSame('test-without-building', end($command));
            $this->assertContains('id=00008110-AAAA', $command);
            $this->assertContains('DEVELOPMENT_TEAM=ABCDE12345', $command);
            $this->assertContains('USE_PORT=8100', $command);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
}

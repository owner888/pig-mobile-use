<?php

declare(strict_types=1);

namespace PigMobileUse\Test\Android;

use PHPUnit\Framework\TestCase;
use PigMobileUse\Screen\ScreenCapture;
use PigMobileUse\Screen\Resolution;
use PigMobileUse\Android\TreeParser;

/**
 * Tree rects and screenshots of one screen share one coordinate space — the one its own size gives
 * (the helper reports it with the tree; the nodes need not cover the screen) — so a target read
 * from the tree is tapped where it is whether or not a screenshot came in between.
 */
final class CoordinatesTest extends TestCase
{
    public function testTheSpaceOfAScreenIsTheOneItsScreenshotHas(): void
    {
        $space = ScreenCapture::spaceFor(1440, 3200);

        $this->assertSame(['width' => 706, 'height' => 1568], $space['viewport']);
        $this->assertSame([2.0397, 2.0408], $space['pixel_to_point']);

        $fitted = ScreenCapture::fitDimensions(1440, 3200);
        $this->assertSame([$fitted['width'], $fitted['height']], [$space['viewport']['width'], $space['viewport']['height']]);

        $this->assertSame(['width' => 1568, 'height' => 706], ScreenCapture::spaceFor(3200, 1440)['viewport']);
    }

    public function testResolutionCapsRespectDifferentAspectRatiosAndOrientation(): void
    {
        self::assertSame([480, 1080], Resolution::bounds(Resolution::FAST));
        self::assertSame([540, 1200], Resolution::bounds(Resolution::NORMAL));
        self::assertSame([768, 1568], Resolution::bounds(Resolution::DETAIL));
        foreach ([
            [1440, 3200, 540, 1200], [1080, 2340, 540, 1170], [1080, 1920, 540, 960],
            [1080, 2520, 514, 1200], [1600, 2000, 540, 675], [3200, 1440, 1200, 540],
            [320, 640, 320, 640],
        ] as [$width, $height, $outWidth, $outHeight]) {
            $space = ScreenCapture::spaceFor($width, $height, Resolution::NORMAL);
            self::assertSame(['width' => $outWidth, 'height' => $outHeight], $space['viewport']);
            self::assertEqualsWithDelta($width, $outWidth * $space['pixel_to_point'][0], 0.1);
            self::assertEqualsWithDelta($height, $outHeight * $space['pixel_to_point'][1], 0.1);
        }
        self::assertSame(['width' => 480, 'height' => 1067], ScreenCapture::spaceFor(1440, 3200, Resolution::FAST)['viewport']);
    }

    public function testATreeRectInThatSpaceMapsBackToTheDevice(): void
    {
        $xml = '<hierarchy><node bounds="[0,0][1440,3200]"><node text="Display" clickable="true" class="android.widget.TextView" bounds="[0,2300][1440,2420]" /></node></hierarchy>';
        foreach ([Resolution::FAST, Resolution::NORMAL, Resolution::DETAIL] as $resolution) {
            $space = ScreenCapture::spaceFor(1440, 3200, $resolution);
            $node = TreeParser::parse($xml, $space['pixel_to_point'])[0];
            $centreY = $node['tap'][1] * $space['pixel_to_point'][1];
            $this->assertLessThan(3.0, abs($centreY - 2360), 'the centre of the row, back on the device');
        }
    }
}

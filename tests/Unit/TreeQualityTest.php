<?php

declare(strict_types=1);

namespace PigMobileUse\Test\Android;

use PHPUnit\Framework\TestCase;
use PigMobileUse\Android\TreeQuality;
use PigMobileUse\Ios\TreeParser as IosParser;
use PigMobileUse\Screen\TreeQuality as ScreenQuality;
use PigMobileUse\Screen\VisionOcr;

final class TreeQualityTest extends TestCase
{
    private const array SCREEN = ['width' => 400, 'height' => 800];

    public function testDistributedNativeLabelsAreAdequateOnBothPlatforms(): void
    {
        $android = $ios = '';
        foreach ([40, 240, 440, 640] as $i => $top) {
            $android .= sprintf('<node text="Item %d" clickable="true" class="android.widget.Button" bounds="[20,%d][380,%d]" />', $i, $top, $top + 80);
            $ios .= sprintf('<XCUIElementTypeButton type="XCUIElementTypeButton" label="Item %d" visible="true" x="20" y="%d" width="360" height="80" />', $i, $top);
        }
        $a = TreeQuality::ofTree(self::android($android), self::SCREEN);
        $evidence = [];
        IosParser::parse('<AppiumAUT>' . $ios . '</AppiumAUT>', [1.0, 1.0], self::SCREEN, evidence: $evidence);
        self::assertSame(['quality' => ScreenQuality::ADEQUATE, 'reason' => null], $a);
        self::assertSame($a, ScreenQuality::ofNodes($evidence, self::SCREEN));
    }

    public function testMissingLabelsCannotDescribeTheScreen(): void
    {
        self::assertSame('no_accessibility_nodes', TreeQuality::ofTree('')['reason']);
        self::assertSame(ScreenQuality::UNUSABLE, TreeQuality::ofTree('not xml')['quality']);
        $nodes = '<node clickable="true" class="android.widget.Button" bounds="[0,0][400,100]" />';
        self::assertSame(['quality' => ScreenQuality::UNUSABLE, 'reason' => 'no_accessible_labels'], TreeQuality::ofTree(self::android($nodes), self::SCREEN));
    }

    public function testToolbarAloneIsPartialAndDominantCanvasRequiresImage(): void
    {
        $toolbar = '';
        foreach (['Back', 'Title', 'More', 'Help'] as $i => $label) {
            $toolbar .= sprintf('<node text="%s" class="android.widget.TextView" bounds="[%d,0][%d,60]" />', $label, $i * 100, ($i + 1) * 100);
        }
        self::assertSame('limited_screen_evidence', TreeQuality::ofTree(self::android($toolbar), self::SCREEN)['reason']);
        $canvas = '<node content-desc="Game" class="android.view.SurfaceView" bounds="[0,60][400,800]" />';
        self::assertSame(['quality' => ScreenQuality::UNUSABLE, 'reason' => 'visual_surface_dominates'], TreeQuality::ofTree(self::android($toolbar . $canvas), self::SCREEN));
        $overlays = '<node text="Play" class="android.widget.Button" bounds="[20,200][180,280]" /><node text="Score" class="android.widget.TextView" bounds="[220,500][380,580]" />';
        self::assertSame('visual_surface_dominates', TreeQuality::ofTree(self::android($toolbar . $canvas . $overlays), self::SCREEN)['reason']);
        $evidence = [];
        IosParser::parse('<AppiumAUT><XCUIElementTypeButton type="XCUIElementTypeButton" label="Back" x="0" y="0" width="100" height="60"/><XCUIElementTypeOther type="XCUIElementTypeOther" x="0" y="60" width="400" height="740"/></AppiumAUT>', [1.0, 1.0], self::SCREEN, evidence: $evidence);
        self::assertSame('visual_surface_dominates', ScreenQuality::ofNodes($evidence, self::SCREEN)['reason']);
    }

    public function testChildLabelRepresentsRowAndUnlabelledControlsRequireObservation(): void
    {
        $rows = '';
        foreach ([40, 240, 440] as $top) {
            $rows .= sprintf('<node clickable="true" class="android.widget.LinearLayout" bounds="[0,%1$d][400,%2$d]"><node text="Row %1$d" class="android.widget.TextView" bounds="[20,%1$d][300,%2$d]" /></node>', $top, $top + 80);
        }
        self::assertSame(ScreenQuality::ADEQUATE, TreeQuality::ofTree(self::android($rows), self::SCREEN)['quality']);
        $buttons = '';
        foreach ([0, 100, 200] as $x) {
            $buttons .= sprintf('<node clickable="true" class="android.widget.ImageButton" bounds="[%d,700][%d,780]" />', $x, $x + 80);
        }
        self::assertSame('unlabelled_targets', TreeQuality::ofTree(self::android($rows . $buttons), self::SCREEN)['reason']);
    }

    public function testLabelledNativeListDoesNotNeedOcrForAdjacentIconButtons(): void
    {
        $rows = '';
        foreach ([40, 240, 440, 640] as $top) {
            $rows .= sprintf('<node text="Item %1$d" class="android.widget.TextView" bounds="[110,%1$d][160,%2$d]"/><node text="Details %1$d" class="android.widget.TextView" bounds="[220,%1$d][380,%2$d]"/><node clickable="true" class="android.widget.ImageButton" bounds="[170,%1$d][198,%2$d]"/>', $top, $top + 60);
        }
        self::assertSame(['quality' => ScreenQuality::ADEQUATE, 'reason' => null], TreeQuality::ofTree(self::android($rows), self::SCREEN));
    }

    public function testOcrMatchingUsesLocationAndDoesNotDropNewNumbers(): void
    {
        $xml = self::android('<node text="Sign in" class="android.widget.Button" bounds="[0,0][200,100]" /><node text="Unread" class="android.widget.TextView" bounds="[0,200][200,300]" />');
        $lines = [
            self::line('SIGN IN.', [10, 20, 80, 30]),
            self::line('Sign in', [10, 500, 80, 30]), // a different visible location
            self::line('Unread 3', [10, 220, 80, 30]), // actual visible value is new
            self::line('7', [10, 600, 20, 30], 0.5), // actual Vision confidence for isolated calculator digits
            self::line('AC', [20, 700, 50, 30], 0.5),
            self::line('noise', [0, 0, 100, 30], 0.3),
        ];
        self::assertSame(['Sign in', 'Unread 3', '7', 'AC'], array_column(TreeQuality::missingLines($lines, $xml), 'text'));
        self::assertSame([], TreeQuality::missingLines([self::line('Sign in', [5, 10, 40, 15])], $xml, [2.0, 2.0]));
    }

    public function testEvidenceIgnoresHiddenAndOffscreenNodes(): void
    {
        $nodes = [
            ['type' => 'Button', 'text' => 'Hidden', 'rect' => [0, 0, 100, 50], 'visible' => false],
            ['type' => 'Button', 'text' => 'Outside', 'rect' => [450, 0, 100, 50]],
        ];
        self::assertSame('no_accessible_labels', ScreenQuality::ofNodes($nodes, self::SCREEN)['reason']);
    }

    public function testVisionBoxesBecomeTopLeftPixels(): void
    {
        $lines = VisionOcr::toLines([
            ['text' => ' 确定 ', 'confidence' => 0.987, 'x' => 0.25, 'y' => 0.75, 'w' => 0.5, 'h' => 0.1],
            ['text' => '', 'confidence' => 1.0, 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1],
            'not an observation',
        ], 1000, 2000);
        self::assertSame([['text' => '确定', 'confidence' => 0.99, 'rect' => [250, 300, 500, 200]]], $lines);
    }

    public function testOcrBoundsAreClippedToTheActualImage(): void
    {
        $lines = VisionOcr::toLines([
            ['text'=>'partial','confidence'=>1.0,'x'=>-0.1,'y'=>0.9,'w'=>0.3,'h'=>0.3],
            ['text'=>'outside','confidence'=>1.0,'x'=>1.2,'y'=>0.4,'w'=>0.2,'h'=>0.2],
        ], 100, 200);
        self::assertCount(1, $lines);
        self::assertSame([0, 0, 20, 20], $lines[0]['rect']);
    }

    private static function line(string $text, array $rect, float $confidence = 0.95): array
    {
        return ['text' => $text, 'confidence' => $confidence, 'rect' => $rect];
    }

    private static function android(string $children): string
    {
        return '<hierarchy><node class="android.widget.FrameLayout" bounds="[0,0][400,800]">' . $children . '</node></hierarchy>';
    }
}

<?php

declare(strict_types=1);

namespace PigMobileUse\Test;

use PHPUnit\Framework\TestCase;
use Pig\Ai\ClassifierApi;
use Pig\Ai\ClassifierChoiceAnswer;
use Pig\Ai\ClassifierResult;
use Pig\Ai\ImageContent;
use Pig\Ai\StopReason;
use PigMobileUse\GameDecision;
use RuntimeException;

final class GameDecisionTest extends TestCase
{
    public function testOnlyActiveGameCardDragsRequireVerifiedExecution(): void
    {
        $drag = ['from_x'=>10, 'from_y'=>20, 'to_x'=>30, 'to_y'=>40];
        self::assertTrue(GameDecision::requiresVerifiedDrag('enhanced', GameDecision::PACKAGE, 'own_turn', 'swipe', $drag));
        self::assertTrue(GameDecision::requiresVerifiedDrag('enhanced', GameDecision::PACKAGE, 'setup', 'swipe', $drag));
        self::assertFalse(GameDecision::requiresVerifiedDrag('classic', GameDecision::PACKAGE, 'own_turn', 'swipe', $drag));
        self::assertFalse(GameDecision::requiresVerifiedDrag('enhanced', GameDecision::PACKAGE, 'menu', 'swipe', $drag));
        self::assertFalse(GameDecision::requiresVerifiedDrag('enhanced', 'com.example.app', 'own_turn', 'swipe', $drag));
        self::assertFalse(GameDecision::requiresVerifiedDrag('enhanced', GameDecision::PACKAGE, 'own_turn', 'swipe', ['direction'=>'up']));
    }

    public function testOpeningSetupIsActionableAndMatchmakingIsWaiting(): void
    {
        self::assertContains('setup', GameDecision::DEFAULT_WAIT_TARGETS);
        self::assertContains('setup', GameDecision::ACTIONABLE_PHASES);
        self::assertContains('matchmaking', GameDecision::WAITING_PHASES);
        self::assertContains('intro', GameDecision::WAITING_PHASES);
        self::assertNotContains('setup', GameDecision::WAITING_PHASES);
    }

    public function testExplicitWaitingTextDoesNotBecomeSetupConfirmation(): void
    {
        self::assertSame('opponent_turn', GameDecision::phaseFromText([['text'=>'正在等待對手準備完畢。'], ['text'=>'準備完畢']])['phase']);
        self::assertSame('setup', GameDecision::phaseFromText([['text'=>'請將基礎寶可夢放置於戰鬥場。']])['phase']);
        self::assertSame('result', GameDecision::phaseFromText([['text'=>'勝利！']])['phase']);
        self::assertNull(GameDecision::phaseFromText([['text'=>'Time Limit 84']]));
        self::assertContains('animation', GameDecision::WAITING_PHASES);
        $target = GameDecision::phaseFromText([['text'=>'無法選擇寶可夢以外的卡牌。']]);
        self::assertSame('choose_target', $target['phase']);
        self::assertSame('pokemon', $target['target_type']);
    }

    public function testObservedCandidatesContainOnlyBoundedGameplaySteps(): void
    {
        $candidates = GameDecision::validateCandidates([['id'=>'attack','meaning'=>'Observed attack button','expected'=>'Opponent HP decreases or battle ends','steps'=>[['op'=>'tap','args'=>['x'=>20,'y'=>30]]]]]);
        self::assertSame('tap', $candidates['attack']['steps'][0]['op']);
        self::assertSame(['x'=>20,'y'=>30], $candidates['attack']['steps'][0]['args']);
        self::assertSame('Opponent HP decreases or battle ends', $candidates['attack']['expected']);
        $this->expectException(RuntimeException::class);
        GameDecision::validateCandidates([['id'=>'unknown','meaning'=>'Unknown', 'steps'=>[['op'=>'launch_app','args'=>['app'=>'other']]]]]);
    }

    public function testUnchangedEvidenceNeverTreatsLargeVisualChangesAsSuccess(): void
    {
        $same = new ImageContent('AA==', 'image/png');
        self::assertSame('identical_frame', GameDecision::unchangedEvidence($same, $same, 'other')['source']);
        if (!function_exists('imagecreatetruecolor')) { return; }
        $frame = static function (int $variant): ImageContent {
            $im = imagecreatetruecolor(96, 192);
            imagefilledrectangle($im, 0, 0, 95, 191, 0xaaaaaa);
            if ($variant === 1) { imagefilledrectangle($im, 80, 80, 85, 85, 0x999999); }
            if ($variant === 2) { imagefilledrectangle($im, 10, 115, 60, 175, 0x000000); }
            // Small active-slot change: conservative global/lower averages alone miss it.
            if ($variant === 3) { imagefilledrectangle($im, 36, 96, 47, 107, 0x000000); }
            ob_start(); imagepng($im); $bytes = (string) ob_get_clean();
            unset($im);
            return new ImageContent(base64_encode($bytes), 'image/png');
        };
        self::assertSame('visual_similarity', GameDecision::unchangedEvidence($frame(0), $frame(1), 'card_placement')['source']);
        self::assertNull(GameDecision::unchangedEvidence($frame(0), $frame(1), 'other'));
        self::assertNull(GameDecision::unchangedEvidence($frame(0), $frame(2), 'card_placement'));
        self::assertNull(GameDecision::unchangedEvidence($frame(0), $frame(3), 'card_placement'));
    }

    public function testSemanticActionPreservesRationaleAndRestrictsKnownPrompts(): void
    {
        $c = GameDecision::validateCandidates([['id'=>'basic','meaning'=>'Place Basic','reason'=>'Empty active spot', 'action_type'=>'play_basic', 'expected'=>'Active occupied', 'steps'=>[['op'=>'tap','args'=>['x'=>20,'y'=>30]]]]])['basic'];
        self::assertSame('play_basic', $c['action_type']);
        self::assertSame('card_placement', $c['expect_kind']);
        self::assertSame('Empty active spot', $c['reason']);
        self::assertTrue(GameDecision::compatibleAction('play_basic', ['phase'=>'setup']));
        self::assertFalse(GameDecision::compatibleAction('attack', ['phase'=>'setup']));
        self::assertFalse(GameDecision::compatibleAction('end_turn', ['phase'=>'choose_target']));
        self::assertTrue(GameDecision::compatibleAction('attach_energy', ['phase'=>'choose_target']));
        self::assertTrue(GameDecision::compatibleAction('attack', null));
    }

    public function testLocalReviewIsDefaultAndOnlyExplicitPhaseTransitionsAreApplied(): void
    {
        self::assertSame('local', GameDecision::verificationMode([]));
        self::assertSame('classifier', GameDecision::verificationMode(['verify'=>'classifier']));
        self::assertSame('ocr_phase_transition', GameDecision::localAppliedEvidence('end_turn',['phase'=>'own_turn'],['phase'=>'opponent_turn'])['source']);
        self::assertSame('ocr_phase_transition', GameDecision::localAppliedEvidence('confirm',['phase'=>'setup'],['phase'=>'own_turn'])['source']);
        self::assertNull(GameDecision::localAppliedEvidence('attack',['phase'=>'own_turn'],['phase'=>'opponent_turn']));
        self::assertNull(GameDecision::localAppliedEvidence('end_turn',['phase'=>'own_turn'],null));
        self::assertNull(GameDecision::localAppliedEvidence('play_basic',['phase'=>'setup'],['phase'=>'own_turn']));
        self::assertSame('main_model_review', GameDecision::diagnose('observed',['completed'=>1],1)['category']);
        self::assertSame('own_turn', GameDecision::phaseFromText([['text'=>'自己回合']])['phase']);
        self::assertSame('choose_target', GameDecision::phaseFromText([['text'=>'確定要結束自己的回合嗎？'],['text'=>'結束回合']])['phase']);
    }

    public function testAttackPickerRequiresAUniqueExactLabel(): void
    {
        $lines = [['text'=>'水晶旋擊','tap'=>[265,900]],['text'=>'撤退','tap'=>[400,980]]];
        self::assertSame(['x'=>265,'y'=>900],GameDecision::attackTarget($lines,'水晶旋擊'));
        self::assertNull(GameDecision::attackTarget($lines,'水晶旋'));
        self::assertNull(GameDecision::attackTarget([$lines[0],$lines[0]],'水晶旋擊'));
        $c = GameDecision::validateCandidates([['id'=>'attack','meaning'=>'Attack','action_type'=>'attack','attack_label'=>'水晶旋擊','steps'=>[['op'=>'tap','args'=>['x'=>270,'y'=>680]]]]]);
        self::assertSame('水晶旋擊',$c['attack']['attack_label']);
        self::assertSame('opponent_turn',GameDecision::phaseFromText([['text'=>'對手正在操作……']])['phase']);
        self::assertSame('intro',GameDecision::phaseFromText([['text'=>'對戰開始']])['phase']);
    }

    public function testWrongCardRetryGuardBlocksNearbyBlindDragsButNotUnrelatedMoves(): void
    {
        $viewport = ['width'=>540,'height'=>1200];
        $first = ['from_x'=>264,'from_y'=>1066,'to_x'=>143,'to_y'=>873];
        $guard = ['drag'=>$first,'viewport'=>$viewport,'phase'=>'own_turn','time'=>100.0];
        $candidate = ['action_type'=>'play_basic','steps'=>[['op'=>'swipe','args'=>['from_x'=>294,'from_y'=>1113,'to_x'=>410,'to_y'=>859]]]];
        self::assertTrue(GameDecision::wrongCardEvidence('play_basic',['reason_code'=>'supporter_conditions']));
        self::assertFalse(GameDecision::wrongCardEvidence('play_supporter',['reason_code'=>'supporter_conditions']));
        self::assertTrue(GameDecision::blocksCardRetry($guard,$candidate,$viewport,'own_turn',110.0));
        self::assertFalse(GameDecision::blocksCardRetry($guard,$candidate,$viewport,'setup',110.0));
        self::assertFalse(GameDecision::blocksCardRetry($guard,$candidate,$viewport,'own_turn',131.0));
        self::assertFalse(GameDecision::blocksCardRetry(null,$candidate,$viewport,'own_turn',110.0));
        $candidate['action_type'] = 'attach_energy';
        self::assertFalse(GameDecision::blocksCardRetry($guard,$candidate,$viewport,'own_turn',110.0));
    }

    public function testDiagnosisDoesNotConflateInputAndStrategy(): void
    {
        $ok = ['completed'=>1];
        self::assertSame('success', GameDecision::diagnose('applied', $ok, 1)['category']);
        self::assertSame('no_visible_change', GameDecision::diagnose('unchanged', $ok, 1)['category']);
        self::assertSame('game_rule_or_target', GameDecision::diagnose('invalid', $ok, 1)['category']);
        self::assertSame('animation_or_timing', GameDecision::diagnose('transition', $ok, 1)['category']);
        self::assertSame('verification_unavailable', GameDecision::diagnose('inspect', $ok, 1, 'timeout')['category']);
        self::assertSame('insufficient_evidence', GameDecision::diagnose('inspect', $ok, 1)['category']);
        self::assertSame('operation_failure', GameDecision::diagnose('inspect', ['completed'=>0,'error'=>'input failed'], 1)['category']);
    }

    public function testGameDragsRequireObservedEndpoints(): void
    {
        $this->expectExceptionMessage('observed endpoints');
        GameDecision::validateCandidates([['id'=>'drag','meaning'=>'Move card','steps'=>[['op'=>'swipe','args'=>['direction'=>'up']]]]]);
    }

    public function testOnlyConfidentKnownClassifierChoicesAreAccepted(): void
    {
        $result = static fn ($choice, $confidence, $reason = StopReason::Stop) => new ClassifierResult(
            ClassifierApi::TypesafeSystemOne, 'typesafe', 'jev-latest',
            ['decision'=>new ClassifierChoiceAnswer($choice, [$choice=>$confidence], $confidence)], $reason, 0,
        );
        self::assertSame('own_turn', GameDecision::acceptedChoice($result('own_turn', 0.95), array_keys(GameDecision::PHASES))?->choice);
        self::assertNull(GameDecision::acceptedChoice($result('own_turn', 0.4), array_keys(GameDecision::PHASES)));
        self::assertNull(GameDecision::acceptedChoice($result('own_turn', 0.68), array_keys(GameDecision::PHASES)));
        self::assertSame('own_turn', GameDecision::phaseHint($result('own_turn', 0.68))?->choice);
        self::assertNull(GameDecision::phaseHint($result('opponent_turn', 0.68)));
        self::assertNull(GameDecision::acceptedChoice($result('invented', 1.0), array_keys(GameDecision::PHASES)));
        self::assertNull(GameDecision::acceptedChoice($result('own_turn', 1.0, StopReason::Error), array_keys(GameDecision::PHASES)));
        $board = new ClassifierResult(ClassifierApi::TypesafeSystemOne, 'typesafe', 'jev-latest', [
            'phase' => new ClassifierChoiceAnswer('result', ['result' => 1.0], 1.0),
            'decision' => new ClassifierChoiceAnswer('inspect', ['inspect' => 1.0], 1.0),
        ], StopReason::Stop, 0);
        self::assertSame('result', GameDecision::acceptedChoice($board, array_keys(GameDecision::PHASES), 'phase')?->choice);
    }
}

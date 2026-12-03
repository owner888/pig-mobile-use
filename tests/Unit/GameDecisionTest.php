<?php

declare(strict_types=1);

namespace PigMobileUse\Test;

use PHPUnit\Framework\TestCase;
use Pig\Ai\ClassifierApi;
use Pig\Ai\ClassifierChoiceAnswer;
use Pig\Ai\ClassifierResult;
use Pig\Ai\StopReason;
use PigMobileUse\GameDecision;
use RuntimeException;

final class GameDecisionTest extends TestCase
{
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

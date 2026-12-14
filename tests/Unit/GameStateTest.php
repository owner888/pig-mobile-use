<?php

declare(strict_types=1);

namespace PigMobileUse\Test;

use PHPUnit\Framework\TestCase;
use Pig\Ai\ClassifierApi;
use Pig\Ai\ClassifierChoiceAnswer;
use Pig\Ai\ClassifierResult;
use Pig\Ai\StopReason;
use PigMobileUse\GameState;

final class GameStateTest extends TestCase
{
    public function testSpecificSetupAndTargetPromptsAreDistinguished(): void
    {
        self::assertSame('setup_place_active', GameState::interactionFromText([['text'=>'請將基礎寶可夢放置於戰鬥場。']])['interaction']);
        self::assertSame('setup_place_bench', GameState::interactionFromText([['text'=>'請將最多3隻基礎寶可夢放置於備戰區，'], ['text'=>'準備完畢']])['interaction']);
        self::assertSame('waiting', GameState::interactionFromText([['text'=>'正在等待對手準備完畢。'], ['text'=>'準備完畢']])['interaction']);
        $invalid=GameState::interactionFromText([['text'=>'無法選擇寶可夢以外的卡牌。']]);
        self::assertSame('invalid_target',$invalid['interaction']);
        self::assertSame('pokemon',$invalid['target_type']);
    }

    public function testObservedRejectionBannersAreNotAmbiguousActions(): void
    {
        self::assertSame('supporter_conditions', GameState::rejectionFromText([['text'=>'未滿足使用支援者卡的條件。']])['reason_code']);
        self::assertSame('no_evolution_target', GameState::rejectionFromText([['text'=>'沒有能進化的寶可夢。']])['reason_code']);
        self::assertSame('invalid_pokemon_target', GameState::rejectionFromText([['text'=>'無法選擇寶可夢以外的卡牌。']])['reason_code']);
        self::assertNull(GameState::rejectionFromText([['text'=>'請選擇要進化的寶可夢。']]));
        self::assertSame('select_pokemon', GameState::interactionFromText([['text'=>'請選擇要進化的寶可夢。']])['interaction']);
        self::assertSame('choose_target', GameState::interactionFromText([['text'=>'請選擇要互換的寶可夢。']])['phase']);
    }

    public function testTimerMustComeFromObservedNearbyDigits(): void
    {
        $lines=[['text'=>'Time Limit','rect'=>[300,400,80,20]],['text'=>'84','rect'=>[330,425,25,30]],['text'=>'140','rect'=>[100,350,40,20]]];
        self::assertSame(84,GameState::remainingSeconds($lines));
        self::assertNull(GameState::remainingSeconds([['text'=>'Time Limit','rect'=>[300,400,80,20]],['text'=>'140','rect'=>[100,350,40,20]]]));
    }

    public function testStateOnlyReportsConfidentObservedFactsAndUnknownCards(): void
    {
        $r=new ClassifierResult(ClassifierApi::TypesafeSystemOne,'typesafe','jev-latest',[
            'interaction'=>new ClassifierChoiceAnswer('turn_board',['turn_board'=>0.95],0.95),
            'own_active'=>new ClassifierChoiceAnswer('present',['present'=>0.9],0.9),
            'bench_count'=>new ClassifierChoiceAnswer('2',['2'=>0.9],0.9),
            'hand_count'=>new ClassifierChoiceAnswer('5',['5'=>0.6],0.6),
            'energy_available'=>new ClassifierChoiceAnswer('yes',['yes'=>0.9],0.9),
        ],StopReason::Stop,0);
        $state=GameState::summarize(['viewport'=>['width'=>400,'height'=>800],'ocr_lines'=>[['text'=>'結束回合','rect'=>[200,350,100,40]]]],null,$r);
        self::assertSame('own_turn',$state['phase']);
        self::assertSame('turn_board',$state['interaction']);
        self::assertTrue($state['board']['own_active']['present']);
        self::assertNull($state['board']['own_active']['name']);
        self::assertSame(2,$state['board']['bench']['count']);
        self::assertNull($state['board']['hand']['count']);
        self::assertTrue($state['board']['energy_available']);
        self::assertNull($state['legal_actions']);
        self::assertSame('end_turn',$state['observed_actions'][0]['action_type']);
        self::assertFalse($state['legal_actions_complete']);
    }
}

<?php

declare(strict_types=1);

namespace PigMobileUse;

use Pig\Ai\ClassifierChoiceAnswer;
use Pig\Ai\ClassifierChoiceQuestion;
use Pig\Ai\ClassifierContext;
use Pig\Ai\ClassifierModel;
use Pig\Ai\ClassifierOptions;
use Pig\Ai\ClassifierResult;
use Pig\Ai\ImageContent;
use Pig\Ai\StopReason;
use Pig\Async\AbortSignal;
use Pig\CodingAgent\ModelRegistry;
use RuntimeException;

/** Bounded decisions for the observed Pokémon TCG Pocket board, never invented coordinates. */
final class GameDecision
{
    public const string PACKAGE = 'jp.pokemon.pokemontcgp';
    public const array PHASES = [
        'matchmaking' => 'Searching for an opponent, including 正在尋找對戰對手; no move is available yet.',
        'intro' => 'Matchup presentation, player avatars, coin toss, or empty battle board before a visible hand is dealt. No player action yet.',
        'animation' => 'A transient in-battle effect or card animation (glow, damage or transition overlay) obscures normal actionable controls; wait for the stable board.',
        'setup' => 'Opening setup before turn one: the hand is visible, active/Bench slots are empty or being filled, a timer or setup confirmation may be visible; place Basic Pokémon.',
        'own_turn' => 'The player can currently play cards, attach Energy, attack or end an actual turn after opening setup.',
        'opponent_turn' => 'Opponent turn or explicitly waiting for the opponent to complete preparation, including 正在等待對手準備完畢; the player cannot act yet.',
        'choose_target' => 'The game visibly requests the player to choose a card, effect target or replacement active Pokémon.',
        'result' => 'Battle victory, defeat, or result screen.',
        'menu' => 'Game home, battle selection or navigation page outside an active match.',
        'inspect' => 'The screen or available player action is ambiguous.',
    ];
    public const array ACTIONABLE_PHASES = ['setup', 'own_turn', 'choose_target'];
    public const array WAITING_PHASES = ['matchmaking', 'intro', 'animation', 'opponent_turn'];
    public const array DEFAULT_WAIT_TARGETS = ['setup', 'own_turn', 'choose_target', 'result'];
    public const float MIN_CONFIDENCE = 0.7;
    public const array OUTCOMES = [
        'applied' => 'The expected visible game-state change occurred, not merely a touch event.',
        'unchanged' => 'The relevant hand, card placement, Energy or board remains unchanged; action did not visibly take effect.',
        'invalid' => 'The game visibly rejected the move or target, or displays an invalid-selection message.',
        'transition' => 'An animation or effect is still in progress; the expected result cannot yet be confirmed.',
        'inspect' => 'The result is ambiguous or cannot be verified from these images.',
    ];

    /** Verified fast decisions are the default; classic is available for comparison. */
    public static function profile(): string
    {
        return getenv('MOBILE_GAME_PROFILE') === 'classic' ? 'classic' : 'enhanced';
    }

    /** Explicit UI text can settle an otherwise uncertain phase, but never approves a move. */
    public static function phaseFromText(array $lines): ?array
    {
        $labels = [
            'matchmaking' => ['正在尋找對戰對手', '正在寻找对战对手', 'searching for an opponent', 'searching for opponent'],
            'opponent_turn' => ['正在等待對手準備完畢', '正在等待对手准备完毕', '等待對手', '等待对手', 'waiting for your opponent', 'waiting for opponent'],
            'setup' => ['請將基礎寶可夢放置於戰鬥場', '请将基础宝可梦放置于战斗场', 'place a basic pokémon in the active spot'],
            'choose_target' => ['無法選擇寶可夢以外的卡牌', '无法选择宝可梦以外的卡牌', '請選擇寶可夢', '请选择宝可梦', 'choose a pokémon', 'select a pokémon'],
        ];
        foreach ($labels as $phase => $phrases) {
            foreach ($lines as $line) {
                $text = (string) ($line['text'] ?? '');
                foreach ($phrases as $phrase) {
                    if (str_contains(mb_strtolower($text), mb_strtolower($phrase))) {
                        return ['phase' => $phase, 'text' => $text] + ($phase === 'choose_target' ? ['target_type' => 'pokemon'] : []);
                    }
                }
            }
        }
        foreach ($lines as $line) {
            $text = (string) ($line['text'] ?? '');
            $label = mb_strtolower((string) preg_replace('/[\\s\\p{P}]+/u', '', $text));
            if (in_array($label, ['勝利', '胜利', '敗北', 'defeat', 'victory'], true)) { return ['phase' => 'result', 'text' => $text]; }
            if (in_array($label, ['準備完畢', '准备完毕'], true)) { return ['phase' => 'setup', 'text' => $text]; }
            if (in_array($label, ['結束回合', '结束回合', 'endturn'], true)) { return ['phase' => 'own_turn', 'text' => $text]; }
        }
        return null;
    }

    /** Prefer the measured fast vision model when configured; never retry across providers. */
    public static function selectModel(ModelRegistry $registry): ?ClassifierModel
    {
        $fallback = null;
        foreach ($registry->getAvailableOfType('classifier') as $model) {
            if (!$model instanceof ClassifierModel || !in_array('image', $model->input, true)) { continue; }
            if ($model->provider === 'typesafe' && $model->id === 'jev-latest') { return $model; }
            $fallback ??= $model;
        }
        return $fallback;
    }

    /** @param list<ImageContent> $images */
    public static function phase(ModelRegistry $registry, ClassifierModel $model, array $images, ?AbortSignal $signal = null): ClassifierResult
    {
        return $registry->classify($model, new ClassifierContext(
            ['game' => 'Pokémon TCG Pocket'],
            ['decision' => new ClassifierChoiceQuestion('Determine the actual visible phase. Distinguish matchmaking and intro animations from opening setup (empty active/Bench slots with a visible hand and timer) and actual turns. Do not require an End Turn label to recognize setup. Choose inspect if uncertain.', self::PHASES)],
            $images,
        ), new ClassifierOptions(signal: $signal, timeoutMs: 3000, maxRetries: 0));
    }

    /** @param list<ImageContent> $images */
    public static function choose(ModelRegistry $registry, ClassifierModel $model, array $images, array $state, array $candidates, ?AbortSignal $signal = null, ?array $knownPhase = null): ClassifierResult
    {
        $criteria = ['inspect' => 'Insufficient evidence, changed board, or no confirmed legal candidate.'];
        foreach ($candidates as $id => $candidate) {
            $criteria[$id] = $candidate['meaning'];
        }
        $questions = ['decision' => new ClassifierChoiceQuestion('Choose the best currently visible legal action. Prefer a confirmed winning attack, otherwise compare available resources and risk. If the image conflicts with the supplied board or no candidate is legal, choose inspect.', $criteria)];
        // A fresh, explicit actionable UI label removes the redundant second question. The
        // image still has to support the actual legal candidate; it is not a coordinate guess.
        if (!in_array($knownPhase['phase'] ?? null, self::ACTIONABLE_PHASES, true)) {
            $questions['phase'] = new ClassifierChoiceQuestion('Check whether the player can act on the actual visible screen. Choose inspect if uncertain.', self::PHASES);
        }
        return $registry->classify($model, new ClassifierContext(
            ['game' => 'Pokémon TCG Pocket', 'observed_board' => $state, 'current_phase_evidence' => $knownPhase],
            $questions,
            $images,
        ), new ClassifierOptions(signal: $signal, timeoutMs: 4000, maxRetries: 0));
    }

    /** Verify the actual visible outcome of one known move; a successful ADB event is not proof. */
    public static function verify(ModelRegistry $registry, ClassifierModel $model, ImageContent $before, ImageContent $after, string $meaning, string $expected, ?AbortSignal $signal = null): ClassifierResult
    {
        return $registry->classify($model, new ClassifierContext(
            ['game' => 'Pokémon TCG Pocket', 'action' => $meaning, 'expected_visible_outcome' => $expected,
                'image_order' => ['before', 'after']],
            ['outcome' => new ClassifierChoiceQuestion('Compare the first (before) and second (after) images. Judge whether the specific expected game-state change occurred. Ignore countdown changes alone. If the hand/card placement/energy is unchanged, choose unchanged; do not assume success from an input attempt.', self::OUTCOMES)],
            [$before, $after],
        ), new ClassifierOptions(signal: $signal, timeoutMs: 3000, maxRetries: 0));
    }

    /** Read-only hints may be useful at lower confidence, but cannot authorize execution. */
    public static function phaseHint(?ClassifierResult $result): ?ClassifierChoiceAnswer
    {
        $answer = $result?->answers['decision'] ?? null;
        if ($result?->stopReason !== StopReason::Stop || !$answer instanceof ClassifierChoiceAnswer || $answer->confidence < 0.55) { return null; }
        return in_array($answer->choice, [...self::ACTIONABLE_PHASES, 'result', 'menu'], true) ? $answer : null;
    }

    /** Only a successful, confident, known choice is usable. */
    public static function acceptedChoice(ClassifierResult $result, array $allowed, string $question = 'decision'): ?ClassifierChoiceAnswer
    {
        $answer = $result->answers[$question] ?? null;
        return $result->stopReason === StopReason::Stop && $answer instanceof ClassifierChoiceAnswer
            && $answer->confidence >= self::MIN_CONFIDENCE && in_array($answer->choice, $allowed, true)
            ? $answer : null;
    }

    /** Candidate steps come from observed targets; allow only bounded, ordinary in-game gestures. */
    public static function validateCandidates(mixed $input): array
    {
        if (!is_array($input) || count($input) < 1 || count($input) > 12) {
            throw new RuntimeException('Choose requires 1–12 observed action candidates.');
        }
        $out = [];
        foreach ($input as $candidate) {
            if (!is_array($candidate) || !is_string($candidate['id'] ?? null) || !preg_match('/\A[A-Za-z0-9_-]{1,40}\z/', $candidate['id'])
                || $candidate['id'] === 'inspect' || isset($out[$candidate['id']]) || !is_string($candidate['meaning'] ?? null)
                || trim($candidate['meaning']) === '' || !is_array($candidate['steps'] ?? null) || count($candidate['steps']) < 1 || count($candidate['steps']) > 15) {
                throw new RuntimeException('Invalid game candidate; give a unique ID, meaning and 1–15 observed steps.');
            }
            $steps = [];
            foreach ($candidate['steps'] as $step) {
                if (!is_array($step) || !in_array($step['op'] ?? null, ['tap', 'swipe', 'wait'], true) || !is_array($step['args'] ?? null)) {
                    throw new RuntimeException('Game candidates may contain only observed taps, swipes and bounded waits.');
                }
                $args = $step['args'];
                if ($step['op'] === 'wait') {
                    $seconds = $args['seconds'] ?? null;
                    if (!is_numeric($seconds) || !is_finite((float) $seconds) || $seconds < 0 || $seconds > 3) {
                        throw new RuntimeException('Game candidate waits must be between zero and three seconds.');
                    }
                } else {
                    if ($step['op'] === 'swipe' && !isset($args['from_x'], $args['from_y'], $args['to_x'], $args['to_y'])) {
                        throw new RuntimeException('Provide both observed endpoints for a game drag.');
                    }
                    $args = Extension::actionArgs('android', $step['op'], $args);
                }
                $steps[] = ['op' => $step['op'], 'args' => $args];
            }
            $expected = $candidate['expected'] ?? null;
            if ($expected !== null && (!is_string($expected) || trim($expected) === '')) { throw new RuntimeException('Candidate expected outcome must be visible text describing the state change.'); }
            $out[$candidate['id']] = ['meaning' => $candidate['meaning'], 'steps' => $steps, 'expected' => $expected];
        }
        return $out;
    }
}

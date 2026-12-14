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
    /** Visible changes that distinguish game understanding from mere input delivery. */
    public const array ACTION_TYPES = [
        'play_basic' => 'The intended Basic card leaves the hand and occupies the intended own Active/Bench area.',
        'attach_energy' => 'The intended Pokémon visibly gains Energy and the available Energy state changes.',
        'evolve' => 'The intended Pokémon changes to the actual new evolution form.',
        'play_item' => 'The intended Item is used and its confirmed effect or required target prompt appears.',
        'play_supporter' => 'The intended Supporter is used and its confirmed effect or prompt appears.',
        'retreat' => 'The intended active Pokémon changes and the visible retreat result occurs.',
        'attack' => 'The selected attack resolves, visibly affecting HP, score, turn or a required target.',
        'select_target' => 'The required legal target is selected and the corresponding effect/prompt changes.',
        'replace_active' => 'The chosen Benched Pokémon becomes the actual active Pokémon.',
        'end_turn' => 'The game changes from the own playable turn to the opponent turn or result.',
        'confirm' => 'The intended confirmation closes or advances the actual prompt.',
        'other' => 'Use the supplied expected visible outcome; do not infer an unspecified effect.',
    ];

    public const array OUTCOMES = [
        'applied' => 'The expected visible game-state change occurred, not merely a touch event.',
        'unchanged' => 'The relevant hand, card placement, Energy or board remains unchanged; action did not visibly take effect.',
        'invalid' => 'The game visibly rejected the move or target, or displays an invalid-selection message.',
        'transition' => 'An animation or effect is still in progress; the expected result cannot yet be confirmed.',
        'inspect' => 'The result is ambiguous or cannot be verified from these images.',
    ];

    /** Local evidence is the default. A classifier is an explicit extra verification, not a prerequisite. */
    public static function verificationMode(array $params): string
    {
        $mode = $params['verify'] ?? 'local';
        if (!in_array($mode, ['local', 'classifier'], true)) { throw new RuntimeException('Unknown game verification mode.'); }
        return $mode;
    }

    /** Only explicit phase changes prove these two actions locally; a changed image alone never does. */
    public static function localAppliedEvidence(string $type, ?array $before, ?array $after): ?array
    {
        $from = $before['phase'] ?? null;
        $to = $after['phase'] ?? null;
        if (($type === 'end_turn' && $from === 'own_turn' && in_array($to, ['opponent_turn', 'result'], true))
            || ($type === 'confirm' && $from === 'setup' && in_array($to, ['opponent_turn', 'own_turn'], true))) {
            return ['source'=>'ocr_phase_transition','before'=>$before,'after'=>$after];
        }
        return null;
    }

    /** Wrong-card banners during a Basic placement expose a selection mismatch, not an ADB failure. */
    public static function wrongCardEvidence(string $type, ?array $rejection): bool
    {
        return $type === 'play_basic' && in_array($rejection['reason_code'] ?? null, ['supporter_conditions', 'no_evolution_target'], true);
    }

    public static function firstDrag(array $steps): ?array
    {
        foreach ($steps as $step) {
            if (($step['op'] ?? null) === 'swipe' && isset($step['args']['from_x'], $step['args']['from_y'])) { return $step['args']; }
        }
        return null;
    }

    /** Guard nearby repeat drag origins for a short period after a verified wrong-card selection. */
    public static function nearbyDrag(array $first, array $next, array $viewport): bool
    {
        if (!isset($first['from_x'], $first['from_y'], $next['from_x'], $next['from_y']) || ($viewport['width'] ?? 0) <= 0 || ($viewport['height'] ?? 0) <= 0) { return false; }
        return abs($first['from_x'] - $next['from_x']) <= $viewport['width'] * 0.12
            && abs($first['from_y'] - $next['from_y']) <= $viewport['height'] * 0.09;
    }

    public static function blocksCardRetry(?array $previous, array $candidate, array $viewport, ?string $phase, float $now): bool
    {
        if ($previous === null || ($candidate['action_type'] ?? null) !== 'play_basic' || $now - ($previous['time'] ?? 0) > 30
            || ($previous['viewport'] ?? null) !== $viewport || ($phase !== null && ($previous['phase'] ?? null) !== null && $phase !== $previous['phase'])) { return false; }
        $drag = self::firstDrag($candidate['steps'] ?? []);
        return $drag !== null && self::nearbyDrag($previous['drag'], $drag, $viewport);
    }

    /** Verified fast decisions are the default; classic is available for comparison. */
    public static function profile(): string
    {
        return getenv('MOBILE_GAME_PROFILE') === 'classic' ? 'classic' : 'enhanced';
    }

    /** Raw coordinate drags on a known actionable battle board use the verified execution path. */
    public static function requiresVerifiedDrag(string $profile, ?string $app, ?string $phase, string $op, array $args): bool
    {
        return $profile === 'enhanced' && $app === self::PACKAGE && in_array($phase, self::ACTIONABLE_PHASES, true)
            && $op === 'swipe' && isset($args['from_x'], $args['from_y'], $args['to_x'], $args['to_y']);
    }

    /** Explicit UI text can settle an otherwise uncertain phase, but never approves a move. */
    public static function phaseFromText(array $lines): ?array
    {
        $labels = [
            'matchmaking' => ['正在尋找對戰對手', '正在寻找对战对手', 'searching for an opponent', 'searching for opponent'],
            'opponent_turn' => ['正在等待對手準備完畢', '正在等待对手准备完毕', '等待對手', '等待对手', '對手正在操作', '对手正在操作', 'waiting for your opponent', 'waiting for opponent'],
            'intro' => ['已找到對戰對手', '已找到对战对手', '對戰開始', '对战开始'],
            'setup' => ['請將基礎寶可夢放置於戰鬥場', '请将基础宝可梦放置于战斗场', 'place a basic pokémon in the active spot', '請將最多3隻基礎寶可夢放置於備戰區', '请将最多3只基础宝可梦放置于备战区'],
            'choose_target' => ['無法選擇寶可夢以外的卡牌', '无法选择宝可梦以外的卡牌', '請選擇寶可夢', '请选择宝可梦', '請選擇要進化的寶可夢', '请选择要进化的宝可梦', '請選擇要互換的寶可夢', '请选择要互换的宝可梦', 'choose a pokémon', 'select a pokémon'],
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
            if (str_contains($text, '確定要結束自己的回合') || str_contains($text, '确定要结束自己的回合')) {
                return ['phase'=>'choose_target','text'=>$text];
            }
        }
        foreach ($lines as $line) {
            $text = (string) ($line['text'] ?? '');
            $label = mb_strtolower((string) preg_replace('/[\\s\\p{P}]+/u', '', $text));
            if (in_array($label, ['勝利', '胜利', '敗北', 'defeat', 'victory'], true)) { return ['phase' => 'result', 'text' => $text]; }
            if (in_array($label, ['準備完畢', '准备完毕'], true)) { return ['phase' => 'setup', 'text' => $text]; }
            if (in_array($label, ['結束回合', '结束回合', 'endturn', '自己回合', '自己的回合', 'yourturn'], true)) { return ['phase' => 'own_turn', 'text' => $text]; }
            if (in_array($label, ['對手回合', '对手回合', '對手的回合', '对手的回合', 'opponentturn'], true)) { return ['phase' => 'opponent_turn', 'text' => $text]; }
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

    /**
     * Fast, conservative unchanged evidence. Exact identical frames are useful for any visible
     * outcome; near-identity is used only for a declared large card-placement change. Never
     * infer success from pixels alone (animations can change the whole screen).
     */
    public static function unchangedEvidence(ImageContent $before, ImageContent $after, string $kind): ?array
    {
        if (hash_equals(hash('sha256', $before->data), hash('sha256', $after->data))) {
            return ['source' => 'identical_frame', 'global_difference' => 0.0, 'lower_board_difference' => 0.0];
        }
        if ($kind !== 'card_placement' || !function_exists('imagecreatefromstring') || !function_exists('imagecopyresampled')) { return null; }
        $a = @imagecreatefromstring((string) base64_decode($before->data, true));
        $b = @imagecreatefromstring((string) base64_decode($after->data, true));
        if ($a === false || $b === false || abs((imagesx($a) / imagesy($a)) / (imagesx($b) / imagesy($b)) - 1) > 0.02) {
            unset($a, $b);
            return null;
        }
        $w = 96; $h = 192;
        $smallA = imagecreatetruecolor($w, $h); $smallB = imagecreatetruecolor($w, $h);
        if ($smallA === false || $smallB === false) {
            unset($a, $b, $smallA, $smallB);
            return null;
        }
        imagecopyresampled($smallA, $a, 0, 0, 0, 0, $w, $h, imagesx($a), imagesy($a));
        imagecopyresampled($smallB, $b, 0, 0, 0, 0, $w, $h, imagesx($b), imagesy($b));
        $sum = $lower = 0.0; $count = $lowerCount = 0;
        $tiles = []; $tileCounts = [];
        for ($y = 10; $y < 185; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $p = imagecolorat($smallA, $x, $y); $q = imagecolorat($smallB, $x, $y);
                $diff = (abs(($p >> 16 & 255) - ($q >> 16 & 255)) + abs(($p >> 8 & 255) - ($q >> 8 & 255)) + abs(($p & 255) - ($q & 255))) / 765;
                $sum += $diff; $count++;
                if ($y >= 106) { $lower += $diff; $lowerCount++; }
                // A card can enter the Active Spot while the rest of the image is nearly
                // identical. Check localized changes from the middle down through the hand.
                if ($y >= 84) {
                    $tile = intdiv($y, 12) * 8 + intdiv($x, 12);
                    $tiles[$tile] = ($tiles[$tile] ?? 0.0) + $diff;
                    $tileCounts[$tile] = ($tileCounts[$tile] ?? 0) + 1;
                }
            }
        }
        unset($a, $b, $smallA, $smallB);
        $global = $sum / $count; $board = $lower / $lowerCount;
        $local = 0.0;
        foreach ($tiles as $tile => $value) { $local = max($local, $value / $tileCounts[$tile]); }
        // A localized visual change vetoes the unchanged shortcut. It does not prove
        // success: a card animation, changed hand or a rejected move can also change pixels.
        return $global <= 0.02 && $board <= 0.035 && $local <= 0.035
            ? ['source' => 'visual_similarity', 'global_difference' => round($global, 4), 'lower_board_difference' => round($board, 4), 'max_local_difference' => round($local, 4)] : null;
    }

    /** Verify the actual visible outcome of one known move; a successful ADB event is not proof. */
    public static function verify(ModelRegistry $registry, ClassifierModel $model, ImageContent $before, ImageContent $after, string $meaning, string $expected, ?AbortSignal $signal = null, string $actionType = 'other'): ClassifierResult
    {
        return $registry->classify($model, new ClassifierContext(
            ['game' => 'Pokémon TCG Pocket', 'action' => $meaning, 'action_type' => $actionType, 'expected_visible_outcome' => $expected,
                'action_specific_evidence' => self::ACTION_TYPES[$actionType] ?? self::ACTION_TYPES['other'], 'image_order' => ['before', 'after']],
            ['outcome' => new ClassifierChoiceQuestion('Compare the first (before) and second (after) images. Judge whether the specific expected game-state change occurred. Ignore countdown changes alone. If the hand/card placement/energy is unchanged, choose unchanged; do not assume success from an input attempt.', self::OUTCOMES)],
            [$before, $after],
        ), new ClassifierOptions(signal: $signal, timeoutMs: 4500, maxRetries: 0));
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

    /** Known prompt restrictions can reject an incompatible action before sending input. */
    public static function compatibleAction(string $type, ?array $phaseEvidence): bool
    {
        if ($type === 'other' || $phaseEvidence === null) { return true; }
        return match ($phaseEvidence['phase'] ?? null) {
            'setup' => in_array($type, ['play_basic', 'confirm', 'select_target'], true),
            // A generic target prompt can be part of an Item, attack or Energy effect.
            // Only reject actions that clearly cannot answer that prompt.
            'choose_target' => !in_array($type, ['play_basic', 'end_turn'], true),
            'own_turn' => true,
            'matchmaking', 'intro', 'animation', 'opponent_turn', 'result', 'menu' => false,
            default => true,
        };
    }

    /** Distinguish known failure evidence from an unproven explanation. */
    public static function diagnose(string $outcome, array $execution, int $expectedSteps, ?string $verificationError = null): array
    {
        if (($execution['completed'] ?? 0) !== $expectedSteps || isset($execution['error'])) {
            return ['category'=>'operation_failure','reason'=>'One or more input steps did not complete; inspect the execution error before judging game strategy.'];
        }
        return match ($outcome) {
            'applied' => ['category'=>'success','reason'=>'The expected visible game-state change was confirmed.'],
            'observed' => ['category'=>'main_model_review','reason'=>'Input completed and the current board was captured. Local evidence does not establish the exact outcome; review the returned image, not another capture.'],
            'invalid' => ['category'=>'game_rule_or_target','reason'=>'The game visibly rejected the action or target; reassess card rules, target restrictions and current interaction.'],
            'unchanged' => ['category'=>'no_visible_change','reason'=>'The expected state change was not visible. Gesture timing, drop target or card legality is not yet distinguished; do not repeat blindly.'],
            'transition' => ['category'=>'animation_or_timing','reason'=>'The game has not reached a stable outcome; observe the next stable state before assessing the move.'],
            default => $verificationError !== null
                ? ['category'=>'verification_unavailable','reason'=>'Outcome classification failed or timed out; this is not evidence of a failed move.']
                : ['category'=>'insufficient_evidence','reason'=>'The visible outcome cannot be established; inspect the current board.'],
        };
    }

    /** Resolve only one exact observed attack label; never invent a picker coordinate. */
    public static function attackTarget(array $lines, string $label): ?array
    {
        $matches = [];
        foreach ($lines as $line) {
            if (trim((string)($line['text'] ?? '')) === trim($label) && count($line['tap'] ?? []) === 2) {
                $matches[] = ['x'=>$line['tap'][0], 'y'=>$line['tap'][1]];
            }
        }
        return count($matches) === 1 ? $matches[0] : null;
    }

    /** Large local changes at the intended tap invalidate a previously observed attack target. */
    public static function staleAttackTarget(?string $previousPath, ?string $currentPath, array $tap): ?array
    {
        if ($previousPath === null || $currentPath === null || !function_exists('imagecreatefromstring') || !is_file($previousPath) || !is_file($currentPath)) { return null; }
        $a = @imagecreatefromstring((string)file_get_contents($previousPath));
        $b = @imagecreatefromstring((string)file_get_contents($currentPath));
        if ($a === false || $b === false || imagesx($a) !== imagesx($b) || imagesy($a) !== imagesy($b)) { return null; }
        $w = imagesx($a); $h = imagesy($a);
        $x = (int)($tap['x'] ?? -1); $y = (int)($tap['y'] ?? -1);
        if ($x < 0 || $y < 0 || $x >= $w || $y >= $h) { return null; }
        $rx = max(1, (int)round($w * 0.11)); $ry = max(1, (int)round($h * 0.033));
        $sum = 0.0; $n = 0;
        for ($j=max(0,$y-$ry); $j<min($h,$y+$ry+1); $j+=2) {
            for ($i=max(0,$x-$rx); $i<min($w,$x+$rx+1); $i+=2) {
                $p=imagecolorat($a,$i,$j);$q=imagecolorat($b,$i,$j);
                $sum += (abs(($p>>16&255)-($q>>16&255))+abs(($p>>8&255)-($q>>8&255))+abs(($p&255)-($q&255)))/765;
                $n++;
            }
        }
        $difference = $n > 0 ? $sum/$n : 0.0;
        return $difference >= 0.16 ? ['source'=>'changed_attack_region','difference'=>round($difference,4)] : null;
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
            $reason = $candidate['reason'] ?? null;
            if ($reason !== null && (!is_string($reason) || trim($reason) === '')) { throw new RuntimeException('Candidate reason must describe the observed decision rationale.'); }
            $actionType = $candidate['action_type'] ?? 'other';
            if (!is_string($actionType) || !isset(self::ACTION_TYPES[$actionType])) { throw new RuntimeException('Unknown game action type.'); }
            $attackLabel = $candidate['attack_label'] ?? null;
            if ($attackLabel !== null && ($actionType !== 'attack' || !is_string($attackLabel) || trim($attackLabel) === '' || count($steps) !== 1 || $steps[0]['op'] !== 'tap')) {
                throw new RuntimeException('attack_label requires one observed Active Pokémon tap and the exact localized attack name.');
            }
            $kind = $candidate['expect_kind'] ?? ($actionType === 'play_basic' ? 'card_placement' : 'other');
            if (!in_array($kind, ['card_placement', 'other'], true)) { throw new RuntimeException('Unknown expected outcome kind.'); }
            $out[$candidate['id']] = ['meaning' => $candidate['meaning'], 'steps' => $steps, 'expected' => $expected, 'expect_kind' => $kind, 'action_type' => $actionType, 'reason' => $reason, 'attack_label'=>$attackLabel];
        }
        return $out;
    }
}

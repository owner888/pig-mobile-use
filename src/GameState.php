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

/** Structured, evidence-based game state; missing facts remain unknown. */
final class GameState
{
    public const array INTERACTIONS = [
        'matchmaking' => 'Searching for an opponent, no move available.',
        'intro' => 'Match introduction or empty board before the hand is dealt.',
        'setup_place_active' => 'Opening setup asks for a Basic Pokémon in the empty own Active Spot.',
        'setup_place_bench' => 'Opening setup allows Basic Pokémon on the Bench before confirming readiness.',
        'setup_confirm' => 'Opening setup has a visible readiness confirmation.',
        'waiting' => 'Opponent is playing or explicitly waiting for opponent readiness.',
        'animation' => 'Temporary card/damage/effect animation, not a stable actionable board.',
        'turn_board' => 'Stable own turn board with hand, active Pokémon and playable controls.',
        'card_detail' => 'An enlarged card detail/effect description overlays the board.',
        'attack_picker' => 'Visible move selection panel for the active Pokémon.',
        'select_pokemon' => 'A prompt asks to select a Pokémon, not a Trainer/Item card.',
        'select_card' => 'A prompt asks for a specific hand/deck/discard card.',
        'retreat_picker' => 'Retreat or selection of a new active Pokémon is requested.',
        'replace_active' => 'A knocked-out active Pokémon must be replaced by a Benched Pokémon.',
        'confirm' => 'A visible confirmation prompt requires a decision.',
        'invalid_target' => 'The game explicitly rejected a selection or target.',
        'result' => 'Battle victory, defeat or results screen.',
        'menu' => 'Game navigation outside an active battle.',
        'unknown' => 'The current interaction cannot be established from the image.',
    ];

    public const array PHASE_BY_INTERACTION = [
        'matchmaking'=>'matchmaking', 'intro'=>'intro', 'setup_place_active'=>'setup', 'setup_place_bench'=>'setup',
        'setup_confirm'=>'setup', 'waiting'=>'opponent_turn', 'animation'=>'animation', 'turn_board'=>'own_turn',
        'card_detail'=>'inspect', 'attack_picker'=>'own_turn', 'select_pokemon'=>'choose_target', 'select_card'=>'choose_target',
        'retreat_picker'=>'choose_target', 'replace_active'=>'choose_target', 'confirm'=>'choose_target',
        'invalid_target'=>'choose_target', 'result'=>'result', 'menu'=>'menu', 'unknown'=>'inspect',
    ];

    /** Explicit rejection banners observed in real matches. They are not proof of a particular wrong gesture. */
    public static function rejectionFromText(array $lines): ?array
    {
        $messages = [
            'invalid_pokemon_target'=>['無法選擇寶可夢以外的卡牌', '无法选择宝可梦以外的卡牌'],
            'supporter_conditions'=>['未滿足使用支援者卡的條件', '未满足使用支援者卡的条件'],
            'no_evolution_target'=>['沒有能進化的寶可夢', '没有能进化的宝可梦'],
        ];
        foreach ($messages as $code => $phrases) {
            foreach ($lines as $line) {
                $text = (string) ($line['text'] ?? '');
                foreach ($phrases as $phrase) {
                    if (str_contains($text, $phrase)) { return ['source'=>'ocr_rejection','reason_code'=>$code,'text'=>$text]; }
                }
            }
        }
        return null;
    }

    /** Exact observed UI prompts; never infer card legality from an OCR fragment. */
    public static function interactionFromText(array $lines): ?array
    {
        $phase = GameDecision::phaseFromText($lines);
        if ($phase !== null && in_array($phase['phase'], ['matchmaking', 'opponent_turn', 'result'], true)) {
            return ['interaction' => $phase['phase'] === 'opponent_turn' ? 'waiting' : $phase['phase']] + $phase;
        }
        $prompts = [
            'confirm' => ['確定要結束自己的回合', '确定要结束自己的回合'],
            'invalid_target' => ['無法選擇寶可夢以外的卡牌', '无法选择宝可梦以外的卡牌'],
            'setup_place_active' => ['請將基礎寶可夢放置於戰鬥場', '请将基础宝可梦放置于战斗场', 'place a basic pokémon in the active spot'],
            'setup_place_bench' => ['請將最多3隻基礎寶可夢放置於備戰區', '请将最多3只基础宝可梦放置于备战区'],
            'select_pokemon' => ['請選擇寶可夢', '请选择宝可梦', '請選擇要進化的寶可夢', '请选择要进化的宝可梦', '請選擇要互換的寶可夢', '请选择要互换的宝可梦', 'choose a pokémon', 'select a pokémon'],
        ];
        foreach ($prompts as $interaction => $phrases) {
            foreach ($lines as $line) {
                $text = (string) ($line['text'] ?? '');
                foreach ($phrases as $phrase) {
                    if (str_contains(mb_strtolower($text), mb_strtolower($phrase))) {
                        return ['interaction'=>$interaction,'phase'=>self::PHASE_BY_INTERACTION[$interaction],'text'=>$text]
                            + (in_array($interaction, ['invalid_target','select_pokemon'], true) ? ['target_type'=>'pokemon'] : []);
                    }
                }
            }
        }
        if (($phase['phase'] ?? null) === 'setup') { return ['interaction'=>'setup_confirm'] + $phase; }
        if (($phase['phase'] ?? null) === 'own_turn') { return ['interaction'=>'turn_board'] + $phase; }
        return null;
    }

    /** Detailed categorical facts are optional, and no unobserved card identity is invented. */
    public static function inspect(ModelRegistry $registry, ClassifierModel $model, array $images, ?array $known, bool $detail, ?AbortSignal $signal = null): ?ClassifierResult
    {
        $questions = [];
        if ($known === null) {
            $questions['interaction'] = new ClassifierChoiceQuestion('Identify the exact visible interaction, especially opening placement, target prompts, attack picker and waiting. Choose unknown if unclear.', self::INTERACTIONS);
        }
        if ($detail) {
            $questions['own_active'] = new ClassifierChoiceQuestion('Is the lower (own) Active Spot visibly occupied by a Pokémon?', ['present'=>'Clearly present','empty'=>'Clearly empty','unknown'=>'Cannot tell']);
            $questions['bench_count'] = new ClassifierChoiceQuestion('How many own lower Bench slots are visibly occupied? Do not count hand cards.', ['0'=>'None','1'=>'One','2'=>'Two','3'=>'Three','unknown'=>'Cannot tell']);
            $questions['hand_count'] = new ClassifierChoiceQuestion('Count the actual visible own hand cards if distinguishable, otherwise unknown.', ['0'=>'Zero','1'=>'One','2'=>'Two','3'=>'Three','4'=>'Four','5'=>'Five','6'=>'Six','7'=>'Seven','8'=>'Eight','9'=>'Nine','10'=>'Ten','unknown'=>'Cannot tell']);
            $questions['energy_available'] = new ClassifierChoiceQuestion('Is the own Energy zone clearly offering playable Energy now?', ['yes'=>'Clearly available','no'=>'Clearly unavailable','unknown'=>'Cannot tell']);
            $points = ['0'=>'Zero points','1'=>'One point','2'=>'Two points','3'=>'Three points','unknown'=>'Cannot tell'];
            $questions['own_points'] = new ClassifierChoiceQuestion('Read the own score from actual visible score markers.', $points);
            $questions['opponent_points'] = new ClassifierChoiceQuestion('Read the opponent score from actual visible score markers.', $points);
        }
        if ($questions === []) { return null; }
        return $registry->classify($model, new ClassifierContext(['game'=>'Pokémon TCG Pocket','known_interaction'=>$known], $questions, $images),
            new ClassifierOptions(signal:$signal, timeoutMs:$detail ? 5000 : 3000, maxRetries:0));
    }

    /** Return the actual countdown only if OCR supplies a nearby numeric value. */
    public static function remainingSeconds(array $lines): ?int
    {
        foreach ($lines as $line) {
            $text = (string) ($line['text'] ?? '');
            if (!preg_match('/time\s*limit/i', $text)) { continue; }
            if (preg_match('/time\s*limit\D*(\d{1,3})/i', $text, $m)) { return (int) $m[1]; }
            if (count($line['rect'] ?? []) !== 4) { continue; }
            [$x,$y,$w,$h] = $line['rect'];
            $nearest = null; $distance = INF;
            foreach ($lines as $number) {
                if (!preg_match('/\A\s*(\d{1,3})\s*\z/', (string) ($number['text'] ?? ''), $m) || count($number['rect'] ?? []) !== 4) { continue; }
                [$nx,$ny,$nw,$nh] = $number['rect'];
                $dy = ($ny + $nh/2) - ($y + $h/2);
                $dx = abs(($nx + $nw/2) - ($x + $w/2));
                if ($dy < -$h || $dy > max(80, $h*4) || $dx > max($w/2, 40)) { continue; }
                $d = abs($dy) + $dx;
                if ($d < $distance) { $distance = $d; $nearest = (int) $m[1]; }
            }
            if ($nearest !== null) { return $nearest; }
        }
        return null;
    }

    /** Structured facts are explicitly qualified; raw text regions are not card identities. */
    public static function summarize(array $facts, ?array $known, ?ClassifierResult $result): array
    {
        $interactionAnswer = $result?->answers['interaction'] ?? null;
        $visual = $result?->stopReason === StopReason::Stop && $interactionAnswer instanceof ClassifierChoiceAnswer
            && $interactionAnswer->confidence >= 0.7 && isset(self::INTERACTIONS[$interactionAnswer->choice]) ? $interactionAnswer : null;
        $interaction = $known['interaction'] ?? $visual?->choice ?? 'unknown';
        $evidence = [];
        $read = static function (string $id, array $allowed) use ($result, &$evidence): ?string {
            $a = $result?->answers[$id] ?? null;
            if ($result?->stopReason !== StopReason::Stop || !$a instanceof ClassifierChoiceAnswer || $a->confidence < 0.8 || !in_array($a->choice, $allowed, true)) { return null; }
            $evidence[$id] = ['value'=>$a->choice,'confidence'=>$a->confidence];
            return $a->choice;
        };
        $active = $read('own_active', ['present','empty']);
        $bench = $read('bench_count', ['0','1','2','3']);
        $hand = $read('hand_count', ['0','1','2','3','4','5','6','7','8','9','10']);
        $energy = $read('energy_available', ['yes','no']);
        $ownPoints = $read('own_points', ['0','1','2','3']); $opponentPoints = $read('opponent_points', ['0','1','2','3']);
        $lines = $facts['ocr_lines'] ?? [];
        $regions = ['upper_screen'=>[], 'central_screen'=>[], 'lower_screen'=>[], 'bottom_screen'=>[]];
        $height = $facts['viewport']['height'] ?? 0;
        $observedActions = [];
        foreach ($lines as $index => $line) {
            $rect = $line['rect'] ?? [];
            if ($height > 0 && count($rect) === 4) {
                $y = ($rect[1]+$rect[3]/2)/$height;
                $regions[$y<0.35?'upper_screen':($y<0.65?'central_screen':($y<0.82?'lower_screen':'bottom_screen'))][] = $index;
                $label = mb_strtolower(trim((string) ($line['text'] ?? '')));
                $type = match ($label) {
                    '結束回合', '结束回合', 'end turn' => 'end_turn',
                    '準備完畢', '准备完毕', 'ready' => 'confirm',
                    default => null,
                };
                if ($type !== null) { $observedActions[] = ['action_type'=>$type,'label'=>$line['text'],'tap'=>[(int)round($rect[0]+$rect[2]/2),(int)round($rect[1]+$rect[3]/2)],'legality'=>'visible_label_only']; }
            }
        }
        $knownKinds = match ($interaction) {
            'setup_place_active' => ['play_basic'],
            'setup_place_bench' => ['play_basic', 'confirm'],
            'setup_confirm', 'confirm' => ['confirm'],
            'select_pokemon', 'select_card', 'invalid_target' => ['select_target'],
            'replace_active' => ['replace_active'],
            'retreat_picker' => ['retreat'],
            'attack_picker' => ['attack'],
            'matchmaking', 'intro', 'waiting', 'animation', 'result' => [],
            default => null,
        };
        return [
            'phase' => $known['phase'] ?? self::PHASE_BY_INTERACTION[$interaction],
            'interaction' => $interaction,
            'state_source' => $known !== null ? 'ocr' : ($visual !== null ? 'classifier' : 'unknown'),
            'interaction_confidence' => $known !== null ? null : $visual?->confidence,
            'constraints' => array_intersect_key($known ?? [], array_flip(['target_type','text'])),
            'board' => [
                'own_active' => ['present'=>$active === null ? null : $active === 'present', 'name'=>null, 'hp'=>null, 'energy'=>null],
                'opponent_active' => ['name'=>null,'hp'=>null,'energy'=>null],
                'bench' => ['count'=>$bench === null ? null : (int)$bench,'cards'=>null],
                'hand' => ['count'=>$hand === null ? null : (int)$hand,'cards'=>null],
                'energy_available'=>$energy === null ? null : $energy === 'yes',
                'points'=>['own'=>$ownPoints===null?null:(int)$ownPoints,'opponent'=>$opponentPoints===null?null:(int)$opponentPoints],
                'remaining_seconds'=>self::remainingSeconds($lines),
                'unknown_fields'=>['card identities','remaining HP by card','attached Energy by card','card effects','complete legal actions'],
            ],
            'categorical_evidence'=>$evidence,
            'observed_text_regions'=>$regions,
            'observed_actions'=>$observedActions,
            'interaction_action_kinds'=>$knownKinds,
            'legal_actions'=>null, // exact legal card actions need actual card/target evidence
            'legal_actions_complete'=>false,
        ];
    }
}

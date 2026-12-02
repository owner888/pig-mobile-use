# Pokémon TCG Pocket battle execution and decisions

## Separate strategy from execution

Reduce main-model round trips, not the evidence required for sound decisions. Use text-only OCR for menus, rewards and results. At battle start, draws, evolution, active Pokémon changes or knockouts, establish the current board from actual observations. OCR alone cannot reliably identify every card, Energy icon, slot or ready attack.

- The main model reasons deeply when a new board needs card-effect interpretation, coordinate identification or strategic adjustment. Establish a clear turn plan before executing known steps.
- A fast classifier inside codemode selects among observed, legal action candidates with known coordinates. Do not request another main-model turn for every card.
- Pass necessary images directly to an image-capable classifier in codemode. Return only compact state, choices and execution results to the main model unless a new layout needs inspection.
- Unlabeled icons and card art require real visual evidence. Coordinates come from fresh observations, not screen-size arithmetic. Do not reuse positions after a draw, board rearrangement or modal dialog.

## Board state per turn

Record only observed facts; use `unknown` for missing information:

| Field | Required evidence |
|---|---|
| Phase | Own turn, opponent turn, target selection, animation or results |
| Score | Both scores and the displayed win condition |
| Active Pokémon | Names, remaining HP, known damage, Energy requirements, conditions and confirmed effects |
| Available resources | Available Energy, hand, Bench, and effects already used this turn |
| Legal candidates | Ready attacks, Energy attachment, evolution, cards, retreat, end turn; corresponding observed action steps |
| Unknowns | Card details or values that need another observation |

Reuse previously verified card details for the same card and game version instead of repeatedly opening detail pages. Recheck when a card name is similar, a form differs or an effect has changed.

## Decision priorities

1. Prefer a legal attack or confirmed effect that immediately obtains the remaining points needed to win.
2. Determine whether the current attack can knock out the opponent. Use only confirmed damage, weakness and card effects; never invent an effect.
3. Check whether Energy attachment, evolution or a known card enables a useful attack this turn. Avoid spreading limited resources to cards that cannot contribute to the plan.
4. If the active Pokémon risks a knockout by a known opposing attack, compare remaining, legal retreat and replacement. Account for retreat cost, available Bench Pokémon and future attack opportunities.
5. End the turn only after checking available actions, their benefits and risks. An unread screen is not a reason to end the turn.
6. A draw, knockout, target-selection prompt, card reordering or new dialog invalidates stale plans. Obtain fresh facts before continuing.

Use the current game's displayed rules and card text as the authority. Official rules: [Pokémon TCG Pocket Battle Rules FAQ](https://support.pokemon.com/hc/en-us/articles/38906248102292-Pok%C3%A9mon-TCG-Pocket-Battle-Rules-FAQ).

## Fast classifiers in codemode

Prefer an already configured low-latency classifier. `typesafe/jev-latest` supports text and images; check other candidates through `getAvailableOfType('classifier')` and their `input` capabilities. A classifier is not an unconditional card-playing agent: execute only current observed legal candidates, and return to the main model on an `inspect` choice.

### Identify the screen phase without returning the image to the main model

```php
$obs = $tools->mobile_observe(['mode'=>'ocr','image'=>'always']);
if (!is_array($obs) || empty($obs['images'])) { text($obs); return; }
$facts = json_decode($obs['text'], true, flags: JSON_THROW_ON_ERROR);
$model = null;
foreach ($models->getAvailableOfType('classifier') as $candidate) {
    if (!in_array('image', $candidate['input'] ?? [], true)) continue;
    if ($model === null || ($candidate['provider'] === 'typesafe' && $candidate['id'] === 'jev-latest')) $model = $candidate;
}
if ($model === null) { text($facts); return; }
$r = $models->classify($model, [
    'state' => ['ocr' => $facts['ocr_lines'] ?? []],
    'images' => $obs['images'],
    'questions' => ['phase' => [
        'type'=>'choice', 'instructions'=>'Identify the visible game phase; choose inspect if uncertain.',
        'criteria'=>[
            'own_turn'=>'Own playable turn', 'opponent_turn'=>'Opponent turn or waiting animation',
            'choose_target'=>'Choose a specific target or card', 'result'=>'Battle result screen', 'inspect'=>'Unknown or changing state',
        ],
    ]],
]);
text(['phase'=>$r['answers']['phase'] ?? null, 'stopReason'=>$r['stopReason'] ?? null, 'ocr'=>$facts['ocr_lines'] ?? []]);
```

### Choose an observed card action and execute its known steps

The main model prepares `$state` and `$candidates` from the current board. Each candidate ID maps to a concrete action description and verified `mobile_batch` steps, such as attaching Energy to a visible card, using a confirmed effect, or choosing an observed attack button. The classifier selects an ID; it never generates coordinates. The following template selects and executes within one codemode call:

```php
// $state, $candidates and $model come from the current observed board.
// Each $candidates[id] contains 'meaning' and 'steps'.
$criteria = ['inspect' => 'Insufficient evidence; main-model inspection required'];
foreach ($candidates as $id => $candidate) $criteria[$id] = $candidate['meaning'];
$r = $models->classify($model, [
    'state'=>$state,
    'questions'=>['action'=>['type'=>'choice', 'instructions'=>'Choose the best current legal action; choose inspect if uncertain.', 'criteria'=>$criteria]],
]);
$a = $r['answers']['action'] ?? [];
$id = $a['choice'] ?? 'inspect';
if (($r['stopReason'] ?? '') !== 'stop' || ($a['confidence'] ?? 0) < 0.7 || !isset($candidates[$id])) {
    text(['needs_inspection'=>true,'choice'=>$id,'state'=>$state]); return;
}
text($tools->mobile_batch(['steps'=>$candidates[$id]['steps'],'observe'=>'ocr','image'=>'never']));
```

For Android background play, pass `screen: "background"` to every observation and action. Reuse verified candidates only within a bounded decision cycle. A single codemode call may handle several known confirmations with fresh text observations; stop when the expected state changes. Do not run an unbounded loop, tap fixed guessed coordinates, skip needed observations or circumvent game limits.

## Learning from results

After a solo battle, record deck, opponent, outcome, turn count and the specific decision that mattered. Mark a proposed adjustment as unverified, validate it against observable outcomes, and avoid treating a single win as a general rule. Keep a tally for each deck/opponent pairing, such as `Deck A vs Opponent B: 3 wins, 2 losses`, and prefer strategies supported by evidence.

Purchases, payments, account authentication, online matchmaking outside the requested task and other unapproved operations require the normal Mobile Use confirmation or handover rules.

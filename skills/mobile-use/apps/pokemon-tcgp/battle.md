# Pokémon TCG Pocket battle execution and decisions

## Classic profile (optional comparison only)

With `MOBILE_GAME_PROFILE=classic`, use the main model to interpret the actual battle image and decide which cards to play. Do not invoke a classifier or `mobile_game` in this profile. Observe a new board with `mobile_tree(image="always")` (the original-style tree/OCR/image observation) or `mobile_observe(mode="ocr", image="always")` to skip the unused native tree. For ordinary text-only confirmations use OCR without an image. Once several legal steps are known, execute them with `mobile_batch` and observe the result once.

When the screen visibly shows matchmaking, an opponent turn or an unfinished animation, wait for that actual transition and inspect again. Do not poll for a literal end-turn label or wait through an actionable setup prompt. Compare games using the same main-model provider, deck and solo opponent in a fresh session.

## Enhanced profile (default; verified actions)

The normal profile exposes `mobile_game`. It calls a configured vision classifier directly (prefers `typesafe/jev-latest` when available), reads OCR on the final frame, and verifies the visible outcome of executed card actions.

- `mobile_game(mode="phase")`: identify matchmaking, intro, opening setup, own turn, target selection, opponent turn or result. Actionable phases include the actual board image and OCR by default.
- `mobile_game(mode="wait", wait_for=["setup","own_turn","choose_target","result"], timeout_seconds=20)`: wait for an actionable phase or result. It polls only while the classifier confirms matchmaking, intro or opponent waiting. It returns immediately when the player can act, the menu appears, or the state is ambiguous.
- `mobile_game(mode="choose", state=..., candidates=..., execute=true)`: choose a current observed legal action using the image and board facts, then execute its already established steps and verify the expected visible outcome in one call. Use `execute=false` when the user merely wants advice.

**Do not write a codemode loop that performs 10–45 OCR observations waiting for `結束回合` or another literal label.** Opening setup does not have an end-turn button at all; the hand, empty board slots and setup timer indicate that Basic Pokémon must be placed. In classic mode inspect the actual visual state; in enhanced mode use the native phase/wait tool. Card positions, artwork and ambiguous facts require real visual evidence.

For a background Android display, pass the same `screen: "background"` to every game, observation and action call. The tool checks the actual Android game package; it is not a generic automatic action executor. No unrelated App, account, payment or purchase operation is authorized by a battle request.

## Separate strategy from execution

Reduce main-model round trips, not the evidence required for sound decisions. Menus, rewards and battle results can use text-only OCR. At opening setup, actual turn start, draws, evolution, active Pokémon changes or knockouts, establish the board from an image plus OCR, not text alone. `mobile_observe(mode="ocr", image="always")` gives both in one capture. OCR alone cannot reliably identify every card, Energy icon, slot or ready attack.

- The main model reasons deeply when a new board needs card-effect interpretation, coordinate identification or strategic adjustment. Establish a clear turn plan before executing known steps.
- Classic mode: the main model selects the legal action directly. Enhanced mode: the fast game tool can select among explicit, observed, legal candidates. Do not redo analysis for unchanged board facts.
- Use the latest screenshot to locate unlabeled icons and card art. Never guess coordinates from screen dimensions, and do not reuse positions after a draw, board rearrangement or modal dialog.
- A single frame can supply several known steps. Use `mobile_batch` for deterministic sequences; only enhanced mode may use `mobile_game(mode="choose")` for a choice among them. Reassess whenever the observed state invalidates the plan.

## Board state per turn

Record only observed facts; use `unknown` for missing information:

| Field | Required evidence |
|---|---|
| Phase | Matchmaking, intro, opening setup, own turn, opponent turn, target selection or results |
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

## Choose and execute in one tool call (enhanced only)

Prepare candidate IDs from the latest observed board. Each has `id`, `meaning`, `expected` (the visible game-state change required when executing), and `steps` (up to 15 observed taps, explicit-endpoint swipes or short waits). `state` records confirmed current board facts and relevant known effects. For example, candidates may describe attaching the available Energy to a visible card, using a known Trainer effect, attacking with the ready move, or ending the turn. Supply their actual steps; do not invent coordinates in the candidate list.

Call `mobile_game` with `mode: "choose"`, the current `state`, these `candidates`, and `execute: true`. The classifier sees the fresh image and selects a candidate ID, not coordinates. If it reports `needs_inspection`, investigate the current board instead of executing a guessed move. The tool verifies confidence, runs the chosen steps as a bounded batch and compares the actual before/after images against `expected`. Use `game_outcome` rather than ADB success: `applied` confirms a visible change; `unchanged` or `invalid` means reconsider the target and card, never repeat the same drag blindly; `transition` means wait for the stable board; `inspect` means the outcome is unknown. Use the returned observation directly, without immediately requesting an identical screenshot.

If no configured image classifier is available, use the main model for genuinely unclear choices. Do not fall back to repeated long OCR loops. For an ordinary known text confirmation, exact matching in codemode remains useful; it must be bounded and use the observed `tap` coordinate.

## Learning from results

After a solo battle, record deck, opponent, outcome, turn count and the specific decision that mattered. Mark a proposed adjustment as unverified, validate it against observable outcomes, and avoid treating a single win as a general rule. Keep a tally for each deck/opponent pairing, such as `Deck A vs Opponent B: 3 wins, 2 losses`, and prefer strategies supported by evidence.

Purchases, payments, account authentication, online matchmaking outside the requested task and other unapproved operations require the normal Mobile Use confirmation or handover rules. Respect game limits; never try to circumvent them.

---
name: pokemon-tcgp
type: game
display: 宝可梦卡牌口袋版
packages: ["jp.pokemon.pokemontcgp"]
ios_bundle_ids: ["jp.pokemon.pokemontcgp"]
aliases: ["Pokémon TCG Pocket", "Pokemon TCG Pocket", "Pokemon Pocket", "Pokémon Pocket", "Pokemen Pocket", "PTCGP", "宝可梦卡牌", "寶可夢集換式卡牌遊戲Pocket", "TCGP"]
sites: []
open: Pokémon TCG Pocket
description: Card collection, packs, Wonder Pick, missions, and solo battles
---

# Pokémon TCG Pocket

This Unity game uses a custom-drawn portrait screen. The UI language follows the account and may use Traditional Chinese labels such as `對戰` and `得卡挑戰`. The navigation examples below describe previously observed screens, not guaranteed positions for every version.

## Observation and execution

Automatic screenshot resolution is `normal` (540×1200 caps, preserving the actual display aspect ratio). For small card text or uncertain identity, open the detail view and observe with `resolution: "detail"`; rebuild targets from that observation's viewport. Android enhanced game choices reuse the preceding decision's resolution; on iOS use direct visual/OCR decisions.

The native tree usually does not represent game content. For text-driven menus, rewards, packs and results, prefer `mobile_observe(mode="ocr", image="never")` and use the OCR line's returned `tap` without sending an image to the main model.

**For battle tasks, read `battle.md` first.** The battle board requires the image as well as OCR: reuse the board image and OCR from phase/wait/execute in enhanced mode; use `mobile_game(mode="state")` only when the returned observation is insufficient. In classic mode use `mobile_observe(mode="ocr", image="always")` / `mobile_tree(image="always")`. Do not default to text-only for card placement, Energy icons or unknown attacks. In the default enhanced profile, the main model chooses the move and uses `mobile_game(mode="execute")` for every chosen card placement, Energy attachment and other visible board-changing move. Use phase/wait for stages and choose only for legal alternatives. Provide a semantic action_type, concise tactical reason and expected visible outcome for each executed candidate. Review the session game traces after battle to distinguish strategy, rules, targeting, input and timing problems. The tool checks local evidence and returns the resulting board for main-model review (`observed` is not failure). Extra outcome classification is not the default. For an already known ready attack, pass `attack_label` and the observed Active Pokémon tap in one execute candidate; avoid separate picker-opening and attack-selection model turns. After a wrong-card rejection inspect/select the intended card visually instead of retrying overlapping hand origins. The main model interprets new boards and chooses legal candidates; classic direct vision is an explicit comparison mode. Reassess when cards are drawn or the board changes. Never guess an icon's coordinates or fetch duplicate raw screenshots with adb.

Wait only when the observed animation is still in progress. Do not add a fixed delay after every tap. A previously observed cold launch took about ten seconds to reach the title screen.

## Previously observed screens

- **Title:** game logo and `點擊畫面開始遊戲` below it. The version and service ID are at the upper left, and a menu is at the upper right.
- **Home:** the current pack and its countdown, for example `05小時29分`. When ready, the interface may show `可以開封擴充包了。`. Other entries include `得卡挑戰`, `商店／兌換處`, `任務` and `可領取每日禮物`.
- **Navigation:** five unlabeled bottom icons were observed; `對戰` was the fourth from the left. Verify the actual current layout before tapping.
- **Battle page:** `與他人對戰`, `單人對戰` and `牌組`.

## Common tasks

- **Open a pack:** when the countdown is ready or the user has authorized a resource, open the pack picker, select the pack, swipe to open it, then reveal the cards or use the visible reveal/skip control. Confirm the result before returning.
- **Wonder Pick:** open `得卡挑戰`, select the authorized pick, wait until the card shuffle has finished, choose a visible card and confirm the result.
- **Missions and rewards:** inspect `任務`, `可領取每日禮物` and the shop for actually available rewards. Claim only the intended free reward or explicitly authorized item.
- **Solo battles:** enter `對戰` → `單人對戰`, select the intended opponent, and follow the battle flow below.

## Concrete battle flow

1. **Matchmaking/intro:** `正在尋找對戰對手`, the player-avatar presentation and opening animation are waiting screens. Do not drag cards on these screens. When the hand and empty battle slots appear, this is opening setup, not an opponent turn.
2. **Opening setup:** inspect the visible hand and identify a Basic Pokémon (card marked `基礎`). Drag it from its actual hand-card center to the empty own Active Spot. Optionally put up to three eligible Basic Pokémon in the empty Bench slots. Then use the actual setup confirmation, when displayed. Do not wait for `結束回合` during setup.
3. **Energy:** on an actual own turn, drag the available Energy from the Energy zone to the intended Pokémon that needs it for an attack. Check the displayed Energy requirements instead of guessing.
4. **Play cards:** drag Basic Pokémon from the hand to actual empty Bench slots. Drag an eligible evolution card onto its matching Pokémon. Use confirmed Item and Supporter effects where beneficial, selecting actual targets if prompted. Open a card detail view when its effect or identity is unclear.
5. **Attack:** tap the active Pokémon to reveal its moves. Select an actually enabled attack based on damage, cost and the current opponent. If the attack already ends the turn, do not send another end-turn tap; otherwise use `結束回合` only after the turn's useful actions are done.
6. **Replacement and result:** after an active Pokémon is knocked out, select a legal observed Benched replacement. At the result screen confirm victory/defeat and follow the visible continuation controls. Do not continue stale card actions on a result screen.

## Common pitfalls

- A tap or drag during an unfinished animation may be ignored. A returned ADB success is not proof of card placement. Check the actual hand and board after a move; never repeat the same failed drag without reassessing the card and destination.
- Hand cards overlap and Bench placement may be arranged by the game. On an observed board, repeated drops near an empty left Bench slot failed, while a subsequent drop near the middle Bench region placed the card successfully. Inspect the actual playable card and highlighted/accepted target rather than assuming every empty outline accepts the drop.
- Notices, event dialogs and network errors can cover the home page; handle the visible dialog before tapping covered controls. Use `重試` only for an observed retry prompt.
- Drag cards or Energy between their actual observed centers with `mobile_swipe`; a duration of 300–500 ms was previously successful.

## After a battle

Update `notes/android/jp.pokemon.pokemontcgp.md` in the agent state directory with the deck, opponent, result, turn count, pivotal decision and one proposed improvement. Create the note if it is missing. Mark hypotheses as unverified and keep a result tally by deck and opponent; do not infer a general rule from one win or loss.

## Hand over

Hand paid items, Pokémon Gold, Nintendo account sign-in, account linking and other authentication to the user. Follow the requested task and game limits.

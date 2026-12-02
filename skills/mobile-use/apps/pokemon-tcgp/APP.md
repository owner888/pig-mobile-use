---
name: pokemon-tcgp
display: 宝可梦卡牌口袋版
packages: ["jp.pokemon.pokemontcgp"]
aliases: ["Pokémon TCG Pocket", "Pokemon TCG Pocket", "Pokemon Pocket", "Pokémon Pocket", "Pokemen Pocket", "PTCGP", "宝可梦卡牌", "寶可夢集換式卡牌遊戲Pocket", "TCGP"]
sites: []
open: Pokémon TCG Pocket
description: Card collection, packs, Wonder Pick, missions, and solo battles
---

# Pokémon TCG Pocket

This Unity game uses a custom-drawn portrait screen. The UI language follows the account and may use Traditional Chinese labels such as `對戰` and `得卡挑戰`. The navigation examples below describe previously observed screens, not guaranteed positions for every version.

## Observation and execution

The native tree usually does not represent game content. For text-driven menus, rewards, packs and results, prefer `mobile_observe(mode="ocr", image="never")` and use the OCR line's returned `tap` without sending an image to the main model.

**For battle tasks, read `battle.md` first.** OCR alone cannot identify all cards, Energy icons or board conditions. When visual evidence is necessary, establish the board and action candidates from one fresh observation, then use a configured fast decision model inside codemode for legal choices and batch known steps. Do not call the main model with a full screenshot for every card. Reassess when cards are drawn or the board changes. Never guess an icon's coordinates or fetch duplicate raw screenshots with adb.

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
- **Solo battles:** enter `對戰` → `單人對戰`, select the intended opponent, and use the battle guide. Opening setup includes an active Basic Pokémon, optional Benched Pokémon and confirmation. During turns, attach Energy, play legal cards, evolve or retreat as appropriate, and attack or end the turn based on the observed board. A knocked-out active Pokémon may require choosing a replacement.

## Common pitfalls

- A tap during an unfinished animation may be ignored or land on the next screen. Check the actual state before retrying.
- Notices, event dialogs and network errors can cover the home page; handle the visible dialog before tapping covered controls. Use `重試` only for an observed retry prompt.
- Drag cards or Energy between their actual observed centers with `mobile_swipe`; a duration of 300–500 ms was previously successful.

## After a battle

Update `notes/android/jp.pokemon.pokemontcgp.md` in the agent state directory with the deck, opponent, result, turn count, pivotal decision and one proposed improvement. Create the note if it is missing. Mark hypotheses as unverified and keep a result tally by deck and opponent; do not infer a general rule from one win or loss.

## Hand over

Hand paid items, Pokémon Gold, Nintendo account sign-in, account linking and other authentication to the user. Follow the requested task and game limits.

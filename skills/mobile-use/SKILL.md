---
name: mobile-use
description: "Operate Android and iPhone with mobile_* tools: screenshots, view trees, taps, typing and apps. Read the platform note; start with mobile_ready and verify the final result."
---

# Mobile tasks

Agree with the person what is wanted and what counts as done. Use `mobile_devices` if the device is not known, then `mobile_ready(platform: ..., device: ...)`. With exactly one available device the arguments may be omitted. Never guess between devices. Continue only after `ready: true`. If a device locks or disconnects, stop, ask the person to unlock/reconnect if needed, and obtain readiness again. Do not rerun an uncertain action.

Read `android.md` or `ios.md` next to this file for platform-specific guidance. On Android try ADB first for tasks it can perform without screen navigation. Verify the device serial and use it explicitly.

## Observe and act

- **Text first.** Use `mobile_tree()` or `mobile_observe(mode: "tree")` for native pages. They return compact nodes and OCR text when needed. Use their direct `tap` coordinates; an incomplete native tree can still have useful OCR targets. Do not request a screenshot when the next target is already represented by text.
- For text-driven pages in a custom-drawn game, use `mobile_observe(mode: "ocr", image: "never")` to skip the native tree and return local OCR. For visual game boards, card placement, icons or ambiguous context, use `mobile_observe(mode: "ocr", image: "always")` or the image fallback of `mobile_tree()`: text alone is not sufficient. A popup or overlay can cover targets; inspect the actual image when visual evidence is required.
- Screenshot `resolution` defaults to `auto`: known games use `normal` (540×1200 caps), other apps use `detail` (768×1568). Use `fast` (480×1080) only for coarse visual tasks, or `detail` explicitly when fine text, OCR or card identity is unclear. These are aspect-ratio-preserving caps, not fixed dimensions; every observation returns its actual viewport.
- `mobile_tap(x, y)` takes a node or OCR line's `tap`, or a point from the current screenshot. Never guess from screen dimensions or reuse coordinates after the viewport/resolution changes.
- `mobile_swipe(direction: "up")` scrolls down the page; use all four coordinates for precise drags.
- Tap the editable field first, then `mobile_type_text(text: ...)`. If `verified` isn't true, observe before proceeding. Do not submit until the text and destination have been checked.
- `mobile_launch_app(app: "微信")` uses a known name or identifier. Use `mobile_apps` for installed identifiers. Unknown/ambiguous names must be resolved, not guessed.
- Set `observe: "tree"` (native UI) or `"ocr"` (custom-drawn text) on an action when the next decision needs it. Use `observe: "none"` for an intermediate known step. Do not follow a successful post-action observation with another identical one. Use `"screenshot"` or `"both"` only for a visual decision or ambiguity. If an observation fails after an action, inspect before retrying it.
- `mobile_batch` runs up to 15 known steps (`tap`, `swipe`, `type_text`, `press_button`, `launch_app`, `wait`). Do not batch speculative navigation or uncertain submissions. Inspect the stopped step and only continue remaining work.
- In codemode, batch known steps and make bounded fast decisions among fresh observed candidates. Use exact text matching when possible; for Pokémon use the native verified game decisions rather than repeating unverified card actions. Stop if the state or target is ambiguous. Avoid streaming intermediate images to the main model when compact facts answer the question. Do not add a fixed multi-second wait after every tap; wait only for a known transition or an actually observed unfinished animation.
- Verify the critical final result before reporting success.

## Reduce round trips for known text targets

For a target whose exact visible label is already established, use one codemode call to read fresh text, require a unique match, execute the requested action, and return the next text observation. Do not automate an ambiguous target or keep looping without a bounded task. For example, when the intended target is the exact label `確定`:

```php
$view = json_decode($tools->mobile_observe(['mode' => 'ocr', 'image' => 'never']), true, flags: JSON_THROW_ON_ERROR);
$matches = array_values(array_filter($view['ocr_lines'] ?? [], fn ($line) => trim($line['text'] ?? '') === '確定' && isset($line['tap'])));
if (count($matches) !== 1) { text($view); return; }
[$x, $y] = $matches[0]['tap'];
text($tools->mobile_tap(['x' => $x, 'y' => $y, 'observe' => 'ocr', 'image' => 'never']));
```

Use this pattern only for the intended, already authorized action. For native UI match `nodes` from `mobile_tree(image: "never")` instead. When the target is missing, inspect the latest screenshot; never substitute a guessed coordinate.

## Fast decisions for interactive games

When the user asks to play a game, read its app guide and battle reference before beginning. Pokémon TCG Pocket defaults to **enhanced mode**: use `mobile_game` for phase, bounded wait, state only when needed, and execution of already chosen observed moves (`execute` with `action_type`, concise tactical `reason`, and expected visible outcome); use `choose` only for genuine alternatives. Local evidence checks the move; `observed` means review the returned board directly, not a failure or a request to observe again. Extra outcome classification is not the default. `MOBILE_GAME_PROFILE=classic` remains an explicit comparison profile without the classifier tool. Never write long OCR polling loops for turn labels. Batch known steps and reobserve genuinely changed board states. In other games, a configured classifier can be used for bounded decisions if the task benefits from it.

For a new board or unknown card layout reuse the actual image and OCR returned by phase/wait/execute; use `mobile_game(mode: "state")` in enhanced Pokémon mode only if needed, or `mobile_tree(image: "always")` / `mobile_observe(mode: "ocr", image: "always")` otherwise. Do not hide the card layout from the deciding model. Enhanced mode returns the after image for immediate visual review; use `verify="classifier"` only for an extra check when genuinely useful. Classifiers select from explicit observed legal candidate IDs; coordinates and action steps come from the latest observed targets, never invented by a classifier. Batch a known plan, and reobserve when a draw, animation, dialog, or board change invalidates it. Limit any local decision cycle to a small number of steps and stop at uncertainty or user confirmation boundaries.

## App knowledge and experience

Read a matching `apps/<app>/APP.md` if present, then the platform-specific note (`android.md` or `ios.md` in that app's folder) when available. Task guides describe general app operations; match Android package or verified iOS bundle ID when listed. A platform-specific flow is valid only after observing it on that device.

Keep short notes outside the installed package under `$PIG_CODING_AGENT_DIR/mobile-use/notes/<platform>/<package-or-bundle-id>.md` (default `~/.pig/agent`). Read notes before the task and update them after, whether successful or not. Record the date, actual app version if known, observed screen labels, successful paths, and what failed. Use relative descriptions, not pixel positions. Mark a proposed alternative as unverified until tested; correct outdated entries. Never record credentials, private conversation content or personal device identifiers in shared app guides.

For chats and mail read `messaging.md` first. Show the recipient and draft to the person, obtain confirmation, then verify delivery.

## Hand over

Stop at passwords, passcodes, biometric authentication, permission requests not already authorized, CAPTCHA, payment or purchase confirmations. Ask the person to complete the step themselves. Continue only after their actual confirmation and a fresh observation. Respect app notices and limits; do not try to circumvent them.

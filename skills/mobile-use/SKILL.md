---
name: mobile-use
description: "Operate Android and iPhone with mobile_* tools: screenshots, view trees, taps, typing and apps. Read the platform note; start with mobile_ready and verify the final result."
---

# Mobile tasks

Agree with the person what is wanted and what counts as done. Use `mobile_devices` if the device is not known, then `mobile_ready(platform: ..., device: ...)`. With exactly one available device the arguments may be omitted. Never guess between devices. Continue only after `ready: true`. If a device locks or disconnects, stop, ask the person to unlock/reconnect if needed, and obtain readiness again. Do not rerun an uncertain action.

Read `android.md` or `ios.md` next to this file for platform-specific guidance. On Android try ADB first for tasks it can perform without screen navigation. Verify the device serial and use it explicitly.

## Observe and act

- `mobile_tree()` returns compact nodes, coordinates in screenshot pixels, and a quality estimate. An incomplete tree includes a screenshot and may include OCR lines; use the image for visual targets. `mobile_observe(mode: "both")` requests both. A node in the tree is not necessarily hittable: a popup or overlay may cover it.
- `mobile_tap(x, y)` takes the node's `tap` or a point from the current screenshot. Never guess from screen dimensions.
- `mobile_swipe(direction: "up")` scrolls down the page; use all four coordinates for precise drags.
- Tap the editable field first, then `mobile_type_text(text: ...)`. If `verified` isn't true, observe before proceeding. Do not submit until the text and destination have been checked.
- `mobile_launch_app(app: "微信")` uses a known name or identifier. Use `mobile_apps` for installed identifiers. Unknown/ambiguous names must be resolved, not guessed.
- Set `observe: "tree"`, `"screenshot"` or `"both"` on an action when the next decision needs it. If an observation fails after an action, inspect before retrying the action.
- `mobile_batch` runs up to 15 known steps (`tap`, `swipe`, `type_text`, `press_button`, `launch_app`, `wait`). Do not batch speculative navigation or uncertain submissions. Inspect the stopped step and only continue remaining work.
- Verify the critical final result before reporting success.

## App knowledge and experience

Read a matching `apps/<app>/APP.md` if present, then the platform-specific note (`android.md` or `ios.md` in that app's folder) when available. Task guides describe general app operations; match Android package or verified iOS bundle ID when listed. A platform-specific flow is valid only after observing it on that device.

Keep short notes outside the installed package under `$PIG_CODING_AGENT_DIR/mobile-use/notes/<platform>/<package-or-bundle-id>.md` (default `~/.pig/agent`). Read notes before the task and update them after, whether successful or not. Record the date, actual app version if known, observed screen labels, successful paths, and what failed. Use relative descriptions, not pixel positions. Mark a proposed alternative as unverified until tested; correct outdated entries. Never record credentials, private conversation content or personal device identifiers in shared app guides.

For chats and mail read `messaging.md` first. Show the recipient and draft to the person, obtain confirmation, then verify delivery.

## Hand over

Stop at passwords, passcodes, biometric authentication, permission requests not already authorized, CAPTCHA, payment or purchase confirmations. Ask the person to complete the step themselves. Continue only after their actual confirmation and a fresh observation. Respect app notices and limits; do not try to circumvent them.

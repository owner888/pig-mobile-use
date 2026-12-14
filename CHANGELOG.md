# Changelog

## 1.0.6 (2026-12-14)

- Add `mobile_game(mode="execute")` for one already selected observed move; verify the visible outcome without redundantly classifying the action choice.
- Detect identical frames and near-unchanged broad card placements locally before invoking the visual outcome classifier.
- Route explicit card drags on a recognized actionable Pokémon board through verified game execution; classic comparison mode and ordinary app/menu navigation remain unchanged.
- Add structured `state` observations with interaction-specific prompts, evidence-qualified board counts, timing, score and explicit unknowns.
- Add semantic action types, prompt compatibility checks, tactical rationale and action-specific verification criteria; retain before/after evidence and per-stage timing in session traces for post-match reviews.
- Prevent localized Active/Bench changes from triggering the near-unchanged shortcut; recognize observed Supporter/evolution rejection banners directly from OCR and retain raw outcome confidence for ambiguous classifier results.
- Default to local evidence and current-board review (`observed`); use explicit extra outcome classification only on request, reuse actionable observations, and prefer OCR before phase classification.
- Temporarily block nearby repeated Basic-card drags after wrong-card rejection until a visual card inspection or another legitimate move; expose observed interaction and countdown in action/phase results.
- Resolve an already chosen attack in one call using `attack_label` and an observed Active Pokémon tap; reject visibly stale attack coordinates before input.
- Use pig's extension artifact directory for traces and its current skill discovery API for guide tests.

## 1.0.5 (2026-12-14)

- Restore `/mobile`, `/android` and `/iphone` on pig 2.0.68+ by using the current command options API. Align the `mobile_game` callback with the host's tool argument order.
- Stop registering the Android live-preview route, since pig removed raw extension HTTP routes. Screenshots are still available through `mobile_observe`.

## 1.0.4 (2026-12-03)

- Add aspect-ratio-preserving screenshot resolution profiles (`auto`, `fast`, `normal`, `detail`) for Android hardware capture, background screens and iOS; known games default to 540×1200 caps, with per-observation overrides and aligned coordinates.
- Classify all 24 app guides by type and expand the verified iOS app catalog to 51 entries, including Pokémon TCG Pocket.
- Restore enhanced Pokémon decisions by default; verify executed card actions against their expected visible outcome using before/after frames. Do not repeat unchanged or rejected gestures blindly.
- Include explicit target restriction text and lower-confidence read-only phase hints without weakening the execution confidence gate.

## 1.0.3 (2026-12-03)

- Add native Pokémon `mobile_game` phase/wait/choose decisions using configured vision classifiers, eliminating repeated OCR label polling and executing only confident observed legal candidates in actionable phases.
- Distinguish matchmaking, intro and opening setup from actual turns; restore visual board observations for actionable phases and unusable native trees, and document the concrete card-placement and turn flow.
- Default Pokémon gameplay to classic direct visual decisions; enable classifier-assisted enhanced gameplay only through the explicit `MOBILE_GAME_PROFILE=enhanced` setting.

## 1.0.2 (2026-12-03)

- Android Helper v9: retain hardware H.264 screenshots via a bounded in-memory MediaCodec key frame, without the system recorder's media-indexing side effects; release encoder and mirror display after each capture.
- Helper build and targeted unit tests passed; real-device screenshot latency and compatibility validation are pending.

## 1.0.1 (2026-12-02)

- Surface app-specific guides upon selection and app changes; provide a dedicated Pokémon TCG Pocket battle guide with observed legal actions, codemode fast classifiers, visual-state handling and bounded turn plans.
- Use English for internal app task guides, game decision prompts and messaging instructions while retaining localized app names and observed UI labels.

## 1.0.0 (2026-12-02)

- Unified Android and iOS device operations with explicit device selection, app lookup and bounded batches.
- Independent per-device iOS setup, signed builds, diagnostics, logs, process ownership and explicit WDA version updates through `/mobile ios` commands.
- Apple iOS Simulator discovery, dedicated simulator builds and local ports, and installed app listing with simctl.
- Complete framed WDA HTTP responses without waiting for connection closure; release operation locks and wait for physical-device or simulator ports to close on stop.
- Common screenshot processing, shared screen-region accessibility assessment and location-aware Vision OCR matching on both platforms.
- Text-first observation, direct OCR mode with tap coordinates, optional image output, and screenshot-free Android readiness with platform-scoped discovery.
- Reuse one Android XML parse for screen assessment and OCR, avoid duplicate focus queries and preflight pings for safe reads, and reuse the checked background display during short batches.
- Android virtual displays and Unicode text input, with display-scoped foreground detection, selected-device background release and stale helper forward cleanup.
- Android Helper v8: validate actual display and decoded image geometry, stream the first H.264 frame directly to FFmpeg, prioritize focused windows, clip visible targets, verify full input text, and refuse insecure or unverified follow-up actions.
- Calibrate OCR confidence to retain useful short labels and digits verified on real screens.
- Real-device acceptance on Android main/background displays, Apple iOS Simulator, and USB iPhone, including mixed-language and multiline input, rotation, device isolation, and service lifecycle.
- Independent iOS app name catalog with 43 entries cross-verified through Apple Search and App Store ID Lookup.
- One mobile-use skill with independently written app task guides, messaging authorization rules and per-app experience notes.

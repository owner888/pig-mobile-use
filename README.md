# pig-mobile-use

One mobile extension for pig: real Android devices or emulators over ADB, and iPhones or Apple iOS Simulators over WebDriverAgent (WDA). Pure PHP drivers, shared screenshot processing and macOS Vision OCR, one skill and one mobile tool set.

[中文](README.zh-CN.md)

## Install

```sh
pig install git:github.com/owner888/pig-mobile-use
```

Requires pig 2.0.68 or later. For local development: `pig install ./path/to/pig-mobile-use`.

## Tools

| Tool | Purpose |
| --- | --- |
| `mobile_devices` | Discover available devices |
| `mobile_ready` | Select one device, check readiness and start an existing iOS WDA build if needed |
| `mobile_doctor` | Read environment and WDA diagnostics without starting WDA |
| `mobile_connect` | Connect an Android device with wireless debugging enabled |
| `mobile_apps` | List installed packages (Android) or app names and IDs (iOS via devicectl or simctl) |
| `mobile_observe` | Tree (default), text-only OCR, screenshot, or both |
| `mobile_tree` | Compact accessibility tree with quality, OCR/image fallback |
| `mobile_tap` | Tap a node's `tap` or an observed screenshot coordinate |
| `mobile_swipe` | Direction or explicit coordinates |
| `mobile_type_text` | Type into the focused field and report verification when available |
| `mobile_press_button` | Platform-supported buttons |
| `mobile_launch_app` | Launch a known name or package/bundle ID |
| `mobile_batch` | Up to 15 known steps, stopping on failure or unverified text |
| `mobile_game` | Pokémon phase/state/wait/choose/execute on Android, with move verification and post-match evidence |

Call `mobile_ready()` first. If discovery finds multiple available devices, pass `platform: "android"` or `"ios"` and, if necessary, `device` from `mobile_devices`. Successful readiness pins that device for subsequent mobile calls. Never switch devices implicitly. Android supports explicit serial selection; each iOS device or booted Simulator has its own configuration and build. Re-run readiness to switch or recover.

All screen coordinates are in screenshot pixels, including OCR line `tap` points. Actions can request `observe: "tree"`, `"ocr"`, `"screenshot"` or `"both"`. If input is unverified or an observation fails, inspect before continuing; do not replay uncertain actions. Hardware button support differs by platform. iOS has no Android back button.

`/mobile status`, `/mobile devices`, `/mobile screenshot` (after readiness). Additional platform controls are available through `/android`, `/iphone` and opt-in `android_*`/`iphone_*` tools. The old `/api/android/stream` viewer is no longer available on current pig. In Web, use `mobile_observe(mode: "screenshot")` to see the current screen in the conversation.

## Android setup

Install Android platform-tools (`adb`), enable USB debugging and trust the computer. For wireless debugging, pair the device first, then `mobile_connect(address: "<host>:<port>")`. `ADB_PATH` and `FFMPEG_PATH` override executable locations. FFmpeg is optional: on Android 12+ the bundled helper captures a hardware H.264 key frame directly in memory, without starting the system recorder or triggering media indexing. If the encoder is unavailable, still capture falls back to ADB screenshots.

Android 12+ supports the bundled Java helper for view trees, Unicode input and a separate virtual display. Use `mobile_launch_app(app: "微信", screen: "background")`, then specify `screen: "background"` on every operation for that display. It has its own coordinates. `/mobile background` shows the selected device's virtual display; `/mobile background off` releases it. The helper exits after 15 minutes idle. Some system interfaces and authentication require the person's main screen. Build the bundled DEX after changing the helper with `ANDROID_HOME=<sdk> helper/build.sh`.

## Setting up WDA (iOS)

Mobile Use manages WDA installation, signing, builds and runtime directly in PHP. Install macOS Xcode with the matching iOS SDK/runtime; open Xcode once and complete its installation. The default WDA source tag is `v16.15.3` from [Appium WebDriverAgent](https://github.com/appium/WebDriverAgent/releases/tag/v16.15.3). Choose a different official release with `--version` if needed for your Xcode/iOS combination.

### Real iPhone

Connect the phone, trust the Mac, enable Developer Mode and keep it unlocked. In Xcode Accounts, sign in to your Apple developer account and obtain the 10-character Team ID. Choose a unique WDA bundle identifier. In pig (these are slash commands, not shell commands):

```text
/mobile ios doctor
/mobile ios devices
/mobile ios setup <UDID> --team <TEAM_ID> --bundle <BUNDLE_ID>
```

Setup fetches the tagged WDA source, stores configuration, builds with Xcode automatic signing (including provisioning updates), then starts and checks WDA. Complete any Apple account, certificate trust, developer mode or unlock prompts yourself. If building or starting fails, use the logs and the separate build/start commands to resume; setup never overwrites existing device configuration.

### Apple iOS Simulator

Boot an iPhone/iPad simulator in Xcode or Simulator.app first. No Apple developer team or physical device trust is needed. Discover the simulator UDID and run:

```text
/mobile ios devices
/mobile ios setup <SIMULATOR_UDID>
```

The build targets `iOS Simulator`, disables physical-device code signing, and uses distinct local HTTP and MJPEG ports. `mobile_devices` lists available simulator runtimes and their boot state; only a booted device can be selected for operation. Select by `mobile_ready(platform: "ios", device: "<UDID>")` for either target. Simulators need apps built for simulator architecture, not arbitrary device-only IPA files. Other iOS virtual machines are not automatically supported; an already reachable compatible WDA may be connected explicitly.

### Management commands

| Command | Purpose |
|---|---|
| `/mobile ios doctor [UDID]` | Xcode, SDKs, signing identities and optional device status |
| `/mobile ios devices` | Physical devices and available iOS simulators |
| `/mobile ios setup [UDID] ...` | First configuration, source download, build and start |
| `/mobile ios build [UDID]` | Rebuild the configured version |
| `/mobile ios start [UDID]` | Start the verified build and check readiness |
| `/mobile ios stop [UDID]` | Stop only the recorded process owned by this package |
| `/mobile ios restart [UDID]` | Stop and start the selected WDA |
| `/mobile ios status [UDID]` | Read configuration, build and runtime state |
| `/mobile ios logs [UDID]` | Tail the build and runtime logs |
| `/mobile ios update [UDID] --version <TAG>` | Switch to an explicit release and rebuild (stop the runner first) |

Omit UDID only when exactly one iOS target is available. Builds have a fifteen-minute timeout. `mobile_ready` only starts existing builds; it never downloads source or changes signing automatically. State lives under `$PIG_CODING_AGENT_DIR/mobile-use/ios` (default `~/.pig/agent/mobile-use/ios`):

```text
sources/<WDA_TAG>/
devices/<UDID>/config.json
devices/<UDID>/derived_data/<WDA_TAG>/
devices/<UDID>/build.json
devices/<UDID>/build.log
devices/<UDID>/wda.log
devices/<UDID>/wda-process.json
```

Device configuration is read only from the Mobile Use state directory. `IPHONE_UDID` identifies a device; `IPHONE_WDA_PORT` selects the port of an independently running WDA when no managed configuration exists. Managed ports come from the selected device configuration. `IPHONE_WDA_URL` selects an externally reachable WDA without local startup or signing. Use only the main screen on iOS.

## Shared knowledge and perception

Screenshots preserve each device's actual aspect ratio and orientation. `resolution: "auto"` (default) uses the app guide's verified Android package or iOS bundle ID and `type`: known games use `normal`; other and unknown apps use `detail`.

| Resolution | Max short side | Max long side |
|---|---:|---:|
| `fast` | 480 | 1080 |
| `normal` | 540 | 1200 |
| `detail` | 768 | 1568 |

Override a single observation (or post-action observation) with `mobile_observe(mode: "ocr", resolution: "detail")` when small text or card details require it. The returned `resolution`, `viewport` and `pixel_to_point` describe the latest observation; do not reuse coordinates from a different viewport. Android hardware encoding uses the selected caps on the device itself; iOS resizes the WDA screenshot locally. Android and iOS normalize their accessibility evidence and use the same screen-region and labelled-target assessment. macOS Vision OCR supplements weak trees with text not already represented at the same location. The default `image: "auto"` prefers text for adequately represented pages but retains images for unusable native trees and visual game boards; `image: "never"` always suppresses image data for tree/ocr, and `image: "always"` explicitly includes it. For self-drawn games, `mobile_observe(mode: "ocr", image: "never")` skips the native tree and returns text with tap coordinates. Request a real screenshot when the target is not represented by text. A quality estimate is not proof of visibility or hittability.

`skills/mobile-use/` contains a single skill, platform notes, 24 app task guides and messaging confirmation guidance. The iOS name catalog (`resources/apps.json`) contains 51 common apps verified using Apple's public Search and Lookup APIs. Each record includes its bundle ID, App Store ID, storefront and seller; no network lookup is needed at runtime. Each app guide declares `packages`, `ios_bundle_ids` (empty when not verified), and `type`. App task guides do not assume a fixed navigation layout; actual device observations take precedence. Tools surface the guide when an app is identified. Pokémon battles default to local-first enhanced decisions: `execute` checks explicit rejection/phase/unchanged evidence and returns the actual current board for main-model review. `state` is used only when more board evidence is needed; `verify="classifier"` explicitly requests extra outcome classification. It records game evidence, rationale, diagnosis and timings in a local session artifact (`game_trace_path`) for post-match review; uncertain observations remain unknown. Start pig with `MOBILE_GAME_PROFILE=classic` to disable the classifier for a direct-vision comparison run. Personal observations are stored outside the package under the pig agent directory, `mobile-use/notes/<platform>/<app-id>.md`.

## Development

The platform implementations live in `src/Android/` and `src/Ios/`. `src/Screen/` holds shared screenshot and OCR code. `DeviceManager` handles discovery, and `Extension` provides the unified dispatch and batch layer. No new third-party runtime dependencies are needed.

```sh
PIG_DIR=~/path/to/pig ~/path/to/pig/vendor/bin/phpunit -c phpunit.xml
```

Tests include a fake usbmuxd/WDA and synthetic ADB commands; real-device acceptance is separate.

## License

Apache-2.0. The iOS PHP driver retains its MIT license in `licenses/ios-driver-MIT.txt`. See `LICENSE` and `NOTICE` for third-party attribution.

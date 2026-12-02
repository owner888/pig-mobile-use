# Android

ADB must be available and the selected device must be online (`adb devices`). Prefer normal ADB commands for app launch, package inspection, file transfer and authorized settings tasks when screen navigation is unnecessary. Pass `-s <selected serial>` explicitly. For UI inspection use `mobile_tree` (native or visual fallback) or `mobile_observe(mode="ocr", image="never")` for text-driven custom screens; use `image="always"` when game boards require visual evidence. Raw `adb screencap` and manual image reads are unnecessary and slower when Mobile Use is available.

For known app links, prefer the platform's normal VIEW intent to navigating through multiple menus; for a user-approved draft or file use a standard share picker, then verify the recipient before sending. Use the app's own search rather than scanning a long list when possible.

Use `mobile_connect(address: ...)` only for a device whose wireless debugging is already enabled. `mobile_press_button` supports `back`, `home`, `app_switch`, `power`, `volumeup`, `volumedown` and `enter`. When the Helper is available both ASCII and Unicode use verified field insertion. Key/clipboard fallbacks are unverified, so observe before continuing; a background screen never uses clipboard fallback and secure fields require the person.

`screen: "background"` is Android-only. On supported devices (Android 12+) it opens an independent virtual display; use `mobile_launch_app(app: ..., screen: "background")` to open the app, then specify the same screen in every operation. The user may keep using the main display. Main and background coordinates are separate. `/mobile background` shows the selected device's virtual display and `/mobile background off` releases it. Some system screens, permissions and app authentication require the main display and the person's participation.

For app knowledge read the appropriate APP.md based on package and aliases; never infer package names or assume a listed app is installed.

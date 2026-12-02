# Android

ADB must be available and the selected device must be online (`adb devices`). Prefer normal ADB commands for app launch, package inspection, file transfer and authorized settings tasks when screen navigation is unnecessary. Pass `-s <selected serial>` explicitly; use `mobile_*` when UI inspection is required.

Use `mobile_connect(address: ...)` only for a device whose wireless debugging is already enabled. `mobile_press_button` supports `back`, `home`, `app_switch`, `power`, `volumeup`, `volumedown` and `enter`. Plain ASCII input may be delivered as key events without readback: observe before continuing.

`screen: "background"` is Android-only. On supported devices (Android 12+) it opens an independent virtual display; use `mobile_launch_app(app: ..., screen: "background")` to open the app, then specify the same screen in every operation. The user may keep using the main display. Main and background coordinates are separate. `/android background off` releases the virtual display; this platform command operates on the default ADB device, so use it only when a single Android device is connected. Some system screens, permissions and app authentication require the main display and the person's participation.

For app knowledge read the appropriate APP.md based on package and aliases; never infer package names or assume a listed app is installed.

# iOS

Use `mobile_devices` to distinguish physical devices (`kind: device`), booted Apple iOS Simulators (`kind: simulator`) and external WDA. `mobile_ready` starts the configured build when necessary. If setup is missing, ask the person to run `/mobile ios setup <UDID>` (physical devices also need `--team` and `--bundle`); see the README. Only the person initiates installation, signing or updates. Simulator must already be booted and needs simulator-compatible apps. With `ready: false` and `locked: true`, ask the person to unlock the phone. If WDA fails after an action, observe first after recovery; do not replay an uncertain mutation.

Only the main screen is supported. There is no system back button: use the visible navigation control or the app's normal back gesture. Home and volume buttons are supported. iPhone Mirroring may prevent WDA from observing the phone; ask the person to close mirroring if necessary.

The tool works in screenshot pixels, not XCTest points. Use only observed coordinates. The same named node may be off-screen or covered; use a screenshot if the target is unclear.

The installed app catalog uses `xcrun devicectl` for physical devices and `simctl listapps` for simulators; if listing is unavailable, use the checked name catalog or a supplied bundle ID. Android app notes are not proof of iOS navigation paths. Verify actual labels and layout on this phone before using them.

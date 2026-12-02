# Changelog

## Unreleased

- Unified Android and iOS device operations with explicit device selection, app lookup and bounded batches.
- Independent per-device iOS setup, signed builds, diagnostics, logs, process ownership and explicit WDA version updates through `/mobile ios` commands.
- Apple iOS Simulator discovery, dedicated simulator builds and local ports, and installed app listing with simctl.
- Complete framed WDA HTTP responses without waiting for connection closure; release operation locks and wait for physical-device or simulator ports to close on stop.
- Common screenshot processing, shared screen-region accessibility assessment and location-aware Vision OCR matching on both platforms.
- Android virtual displays and Unicode text input, with display-scoped foreground detection, selected-device background release and stale helper forward cleanup.
- Independent iOS app name catalog with 43 entries cross-verified through Apple Search and App Store ID Lookup.
- One mobile-use skill with independently written app task guides, messaging authorization rules and per-app experience notes.

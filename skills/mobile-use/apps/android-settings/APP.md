---
name: android-settings
type: system
display: "Android 设置"
packages: ["com.android.settings"]
aliases: ["Settings","设置","系统设置"]
ios_bundle_ids: ["com.apple.Preferences"]
description: "System status and permissions"
---

# Settings

This task guide does not assume a fixed menu or button layout. Observe the current device first; a navigation path not verified in the current version is not a known fact.

## Task guidance

- Distinguish a read-only request from a settings change. Prefer platform diagnostics for version, battery, or network status; record the original value before an authorized change.
- Find the requested setting by its actual name or current category. Vendors and OS versions may organize settings differently.
- Confirm the scope of permission, network, account, or developer-setting changes. Recheck the actual setting after any authorized mutation.

## Completion

Record observed pages and the critical result. If blocked, report the actual reason. Store only verified device-specific navigation in local experience notes.

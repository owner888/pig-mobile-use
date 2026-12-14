# pig-mobile-use

pig 的统一移动设备操作扩展：Android 通过 ADB 操作真机或模拟器，iPhone 真机或 Apple iOS Simulator 通过 WebDriverAgent（WDA）操作。纯 PHP 驱动，公共截图处理与 macOS Vision OCR，共用一套工具和 Skill。

[English](README.md)

## 安装

```sh
pig install git:github.com/owner888/pig-mobile-use
```

需要 pig 2.0.68 或更高版本。本地开发也可使用 `pig install ./path/to/pig-mobile-use`。

## 工具

| 工具 | 用途 |
| --- | --- |
| `mobile_devices` | 发现可用手机 |
| `mobile_ready` | 选择设备、就绪检查，必要时启动已有的 iOS WDA 构建 |
| `mobile_doctor` | 环境与 WDA 诊断，不自动启动服务 |
| `mobile_connect` | 连接已启用无线调试的 Android |
| `mobile_apps` | 列出 Android 已安装包名，或通过 devicectl / simctl 列出 iOS 应用 |
| `mobile_observe` | 控件树（默认）、纯文字 OCR、截图或两者 |
| `mobile_tree` | 精简控件树，带质量评估及 OCR/截图补充 |
| `mobile_tap` | 点击节点的 `tap` 或截图中的坐标 |
| `mobile_swipe` | 按方向或指定坐标滑动 |
| `mobile_type_text` | 输入文字，有条件时回读验证 |
| `mobile_press_button` | 使用平台支持的按键 |
| `mobile_launch_app` | 按已知名称、包名或 Bundle ID 打开应用 |
| `mobile_batch` | 最多 15 个已知步骤，失败或输入未验证时停止 |
| `mobile_game` | Android 宝可梦阶段与结构化局面识别、限时等待、动作选择、执行验证与复盘记录 |

先调用 `mobile_ready()`。多台设备时指定 `platform: "android"` 或 `"ios"`，仍不明确时指定 `mobile_devices` 返回的 `device`。就绪成功后锁定当前设备，后续操作不自动换机。Android 支持按 serial 切换；iOS 真机与已启动的模拟器分别使用自己的配置和构建。换机或恢复连接时重新调用 ready。

坐标统一使用截图像素，OCR 文字也提供可直接点击的 `tap`。操作可附带 `observe: "tree"`、`"ocr"`、`"screenshot"` 或 `"both"`。输入未验证、操作后观察失败时先检查，不盲目重做。系统按键根据平台支持情况使用，iOS 无 Android 返回键。

`/mobile status`、`/mobile devices`、`/mobile screenshot`（先 ready）。平台辅助命令为 `/android`、`/iphone`，以及可选的 `android_*`、`iphone_*` 工具。新版 pig 不再提供旧的 `/api/android/stream` 实时预览。在 Web 会话里可以用 `mobile_observe(mode: "screenshot")` 查看当前画面。

## Android 配置

安装 Android platform-tools（`adb`），打开 USB 调试并信任电脑。无线调试需先完成设备配对，再用 `mobile_connect(address: "<host>:<port>")`。`ADB_PATH`、`FFMPEG_PATH` 可指定程序路径，FFmpeg 用于可选的 H.264 硬件截图：Android 12+ 由内置 Helper 通过硬件编码器在内存中获取关键帧，不调用系统录像程序，也不触发媒体索引；编码不可用时回退到 ADB 普通截图。

Android 12+ 支持随包附带的 Java 小助手（控件树、Unicode 输入和虚拟副屏）。用 `mobile_launch_app(app: "微信", screen: "background")` 打开副屏应用，后续操作均指定该屏幕。副屏有独立坐标。`/mobile background` 查看已选设备的副屏，`/mobile background off` 关闭该副屏，小助手空闲 15 分钟也会退出。系统界面及认证可能需要用户在主屏处理。修改 helper 后使用 `ANDROID_HOME=<sdk> helper/build.sh` 重新编译 DEX。

## iOS 配置 WDA

Mobile Use 通过 PHP 自主管理 WDA 安装、签名、构建和运行。需要 macOS 及带对应 iOS SDK/运行时的 Xcode，先打开 Xcode 完成首次安装。WDA 默认源码版本为 [Appium WebDriverAgent v16.15.3](https://github.com/appium/WebDriverAgent/releases/tag/v16.15.3)，根据 Xcode 和 iOS 兼容性可用 `--version` 指定其他官方版本。

### iPhone 真机

连接手机、信任 Mac、开启开发者模式并保持解锁。通过 Xcode Accounts 登录 Apple 开发者账号，准备 10 字符的 Team ID 和唯一 WDA Bundle ID。在 pig 中执行（这是 Slash 命令，不是 shell）：

```text
/mobile ios doctor
/mobile ios devices
/mobile ios setup <UDID> --team <TEAM_ID> --bundle <BUNDLE_ID>
```

Setup 下载指定版本源码、保存配置、使用 Xcode 自动签名（包括 provisioning updates）、构建并启动 WDA 检查就绪状态。Apple 账号、证书信任、开发者模式和解锁等步骤由用户本人完成。构建或启动失败时查看日志，再用 build/start 继续，setup 不会覆盖已有设备配置。

### Apple iOS Simulator

先通过 Xcode 或 Simulator.app 启动 iPhone/iPad 模拟器。不需要 Apple 开发团队或真机信任流程。获取模拟器 UDID 后执行：

```text
/mobile ios devices
/mobile ios setup <SIMULATOR_UDID>
```

模拟器单独使用 `iOS Simulator` 构建目标，不进行真机代码签名，分配各自的本机 HTTP 与 MJPEG 端口。`mobile_devices` 会列出可用模拟器及启动状态，仅已启动的设备可供操作。两类设备都通过 `mobile_ready(platform: "ios", device: "<UDID>")` 选择。模拟器必须安装兼容模拟器架构的 App，并非任意真机 IPA 都可运行。其他 iOS 虚拟机暂不自动支持；如果已有兼容 WDA 服务，可显式连接。

### 管理命令

| 命令 | 用途 |
|---|---|
| `/mobile ios doctor [UDID]` | Xcode、SDK、签名证书及可选设备状态检查 |
| `/mobile ios devices` | 列出真机和可用 iOS 模拟器 |
| `/mobile ios setup [UDID] ...` | 首次配置、下载源码、构建与启动 |
| `/mobile ios build [UDID]` | 重新构建已配置版本 |
| `/mobile ios start [UDID]` | 启动已验证构建并检查就绪 |
| `/mobile ios stop [UDID]` | 仅停止本包记录并拥有的进程 |
| `/mobile ios restart [UDID]` | 重启指定 WDA |
| `/mobile ios status [UDID]` | 查看配置、构建与运行状态 |
| `/mobile ios logs [UDID]` | 查看构建和运行日志末尾 |
| `/mobile ios update [UDID] --version <TAG>` | 切换指定官方版本并重新构建（先停止 WDA） |

只有一台可用 iOS 设备时可省略 UDID。构建超时为 15 分钟。`mobile_ready` 只启动已有构建，不自动下载源码或变更签名。数据保存于 `$PIG_CODING_AGENT_DIR/mobile-use/ios`（默认 `~/.pig/agent/mobile-use/ios`）：

```text
sources/<WDA_TAG>/
devices/<UDID>/config.json
devices/<UDID>/derived_data/<WDA_TAG>/
devices/<UDID>/build.json
devices/<UDID>/build.log
devices/<UDID>/wda.log
devices/<UDID>/wda-process.json
```

设备配置只从 Mobile Use 状态目录读取。`IPHONE_UDID` 指定设备；没有独立设备配置时，`IPHONE_WDA_PORT` 指定已运行 WDA 的端口。已管理的设备使用自己的配置端口。`IPHONE_WDA_URL` 显式连接已有 WDA 网络服务，不负责远程启动或签名。iOS 仅支持主屏。

## 共用感知及知识库

截图根据实际设备宽高比和横竖屏等比例缩放。默认 `resolution: "auto"` 按 App 指南中已核验的 Android 包名、iOS Bundle ID 和 `type` 选择档位：已知游戏使用 `normal`，其他及未知应用使用 `detail`。

| 档位 | 最大短边 | 最大长边 |
|---|---:|---:|
| `fast` | 480 | 1080 |
| `normal` | 540 | 1200 |
| `detail` | 768 | 1568 |

需要辨认细小文字或卡牌详情时，可以用 `mobile_observe(mode: "ocr", resolution: "detail")` 临时提高单次观察（也支持操作后观察）的分辨率。返回的 `resolution`、`viewport` 和 `pixel_to_point` 对应最新观察，不要跨分辨率复用旧坐标。Android 硬件编码在设备端采用选定上限；iOS 在本地缩放 WDA 截图。Android 和 iOS 将各自的控件树解析为统一证据，使用相同的屏幕区域和带标签目标评估算法。macOS Vision OCR 补充同一屏幕位置上控件树未表达的文字。默认 `image: "auto"` 优先返回足够的文字证据，但不可用的原生控件树及需要视觉判断的游戏局面仍保留图片；`image: "never"` 禁止 tree/ocr 返回图片，`image: "always"` 强制返回图片。自绘游戏可直接调用 `mobile_observe(mode: "ocr", image: "never")`，跳过原生控件树，只返回带点击坐标的文字。目标无法由文字定位时再请求截图。质量评估不是可见性、可点击性的保证。

`skills/mobile-use/` 只有一个主 Skill，另有平台说明、24 份常用 App 任务指南以及消息发送确认规范。iOS 应用名称目录（`resources/apps.json`）收录 51 个通过 Apple 公开 Search 和 Lookup API 核验的常用应用，每条记录保存 Bundle ID、App Store ID、地区及发行商，运行时无需联网查询。每份 App 指南声明 `packages`、`ios_bundle_ids`（未核验则为空）和 `type`。指南不预设固定导航布局，以当前设备的实际观察为准。进入已收录应用时工具会返回对应指南路径；宝可梦对战默认使用本地证据优先的增强模式，`execute` 检查明确拒绝、阶段变化及未变化证据，并直接返回当前画面供主模型判断。仅在缺少局面信息时调用 `state`；需要额外结果分类时显式传入 `verify="classifier"`。工具在本地会话产物中记录动作理由、证据、诊断与分阶段耗时（`game_trace_path`），用于赛后复盘；无法确认的状态保持未知。启动 Pig 时设置 `MOBILE_GAME_PROFILE=classic` 可关闭分类器进行直接视觉决策对照。实测经验保存在包外的 pig agent 目录下 `mobile-use/notes/<平台>/<App ID>.md`。

## 开发

平台驱动位于 `src/Android/`、`src/Ios/`，公共截图和 OCR 位于 `src/Screen/`。`DeviceManager` 负责设备发现，`Extension` 提供统一调度及批量操作。不需要新增第三方运行时依赖。

```sh
PIG_DIR=~/path/to/pig ~/path/to/pig/vendor/bin/phpunit -c phpunit.xml
```

测试包括模拟 usbmuxd/WDA 和模拟 ADB 命令；真机验收另行进行。

## 许可证

Apache-2.0。iOS PHP 驱动保留 MIT 许可证 `licenses/ios-driver-MIT.txt`，第三方声明见 `LICENSE` 和 `NOTICE`。

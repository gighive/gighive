# Feature: iPhone Video Player Screen Integration

**Status:** Implemented — pending on-device verification (Phase 1 check + manual items)
**Date:** 2026-12-07
**Related:** `refactored_video_player_page.md` (Phase 1 Unified Player), `problem_ios_testing_media_player_unification.md`

## Elevator Pitch

Watching a video will open the system's own full-screen player — the same one Apple uses — instead of a custom screen with a redundant "Close" button and a layout that scrambles when the phone rotates. The system player handles rotation, gestures, and dismissal itself, so the app's only job is to hand it the video. Custom chrome is reserved for the rare error case.

## Overview

Current behavior: `UnifiedVideoListView` pushes `UnifiedVideoPlayerView` via `NavigationLink` inside the app's `NavigationStack`, and the player view wraps itself in a **second** `NavigationView` (`UnifiedVideoPlayerView.swift:140-166` video, `212-243` audio) plus a "Close" button and a global `UINavigationBar.appearance()` mutation (`411-430`). Observable results (screenshots, 2026-12-07): a nav bar with both a back chevron and "Close", and a squashed video strip on rotation.

New behavior: video files open AVKit's **fullscreen presentation** — an `AVPlayerViewController` embedded in a `.fullScreenCover` that auto-enters fullscreen via `entersFullScreenWhenPlaybackBegins`. The system renders the entire interface (transport controls, rotation, PiP, AirPlay, and its own `⌄` collapse button top-left). Audio files keep the existing custom pushed screen, cleaned up the same way (no inner `NavigationView`, no Close button, system back chevron).

## Primary Use Case and Scope

- Tapping a **video** card in `UnifiedVideoListView` (guest or authenticated) opens the AVKit full-screen player; the `⌄` button dismisses it back to the list.
- Tapping an **audio** card pushes the custom audio screen with a system back chevron and title "Play Audio".
- `markViewed` / New-badge behavior, `MediaResourceLoader` auth-proxy streaming, and all KVO/observer machinery are preserved unchanged.
- **In scope:** `UnifiedVideoPlayerView.swift`, `UnifiedVideoListView.swift`, `GigHiveApp.swift`, `GigHiveUITests.swift`, `testing_ios.md`.
- **Out of scope:** playback-speed menus, rotate-to-fullscreen automation, PiP-on-backgrounding, audio screen redesign.

## Design Decisions

1. **Embedded player + AVKit fullscreen, NOT a modal present.** Original plan was `present(AVPlayerViewController)` — **it failed on device** (2026-12-08): the modal self-dismissed ~250 ms after `present()` with AVFoundation logging `Presented view is not of type AVPresentationContainerView. Falling back to out-of-band presented view.` AVKit insists on managing its own fullscreen container; an embedded `AVPlayerViewController` in a `.fullScreenCover` with `entersFullScreenWhenPlaybackBegins = true` takes AVKit's designed path — the same machinery its own `⤢` button uses — and is guaranteed to render the `⌄` collapse button. (`enterFullScreenPresentation` does not exist on iOS — tvOS/macOS only; the `entersFullScreenWhenPlaybackBegins` property is the iOS auto-enter mechanism.) Playback is started by the coordinator *after* the property is set and the embed is complete — ordering matters or the auto-enter trigger is missed.
2. **`.fullScreenCover` drives lifecycle.** The video card sets `selectedVideo`; the cover hosts the container VC plus the existing loading/error overlay machinery. Fullscreen end → `willEndFullScreenPresentationWithAnimationCoordinator` → `onDismiss()` → cover closes → `onDisappear` → existing `cleanup()` — all observers and the resource loader are torn down by code that already exists. The container VC's `viewDidAppear` is a second trigger: once `sawFullScreen` is set (in `willBegin`), the container reappearing means the fullscreen session ended. **Note:** `playerViewControllerShouldDismiss` is **tvOS-only** (`API_UNAVAILABLE(ios)` — caught at compile time).
3. **No custom chrome in the happy path.** No nav bar, no title, no buttons from us during playback — the system `⌄` is the exit. A small "Back" button (`unified_player_back`) is rendered at top-left on the cover but is **covered by the fullscreen presentation** during normal playback — it is the guaranteed exit during loading, on error, or if fullscreen never engages.
4. **Error/loading overlay retained.** The existing `PlaybackOverlayState` machinery stays: spinner during `preparePlayer`, error text if the item fails — visible whenever the fullscreen presentation isn't covering it.
5. **Video vs audio diverge at the call site.** `videoCard` shows a `Button` for `.video` (drives `.fullScreenCover`) and a `NavigationLink` for `.audio` (pushes the slimmed audio screen). `UnifiedVideoPlayerView` remains the single entry view; its video branch becomes the cover host.
6. **`presentationMode` → `dismiss`.** The deprecated `@Environment(\.presentationMode)` is replaced by `@Environment(\.dismiss)` (iOS 15+), which correctly closes both a pushed destination and a `fullScreenCover`.
7. **Dead code removed.** `if #available(iOS 16.0, *)` in `GigHiveApp.swift` is unreachable (`project.yml` targets iOS 17.0) — collapsed to the unconditional `NavigationStack`. User approved this removal.
8. **Video-end behavior.** `exitsFullScreenWhenPlaybackEnds = true` — when the video finishes, AVKit collapses fullscreen itself, which fires the same `willEnd` → cover close → back to list.

## UX Considerations

- **The `⌄` collapse button** is AVKit's own — same visual language as Apple's TV/Photos players. Not a custom "Close" text button.
- **No app title during video playback.** The system player shows no "Play Video" heading or event name — that's the point of the clean interface, but it means zero branding while watching.
- **Rotation is fully system-managed.** The fullscreen player rotates between portrait and both landscape orientations (all supported in `AppInfo.plist`) with AVKit's own transition — the exact behavior users know from native apps.
- **Error path UX changes slightly:** instead of error text under a nav bar with Close, the error shows on the bare cover; the always-rendered "Back" button top-left is the exit. Only reachable when playback fails or fullscreen never engages.
- **Edge-swipe does not dismiss** (it isn't a push) — the `⌄` button is the exit during playback, which is actually *more* predictable than the current dual back/Close arrangement.
- **PiP caveat:** entering PiP ends the fullscreen session → `willEnd` → cover closes and `cleanup()` pauses the player, so PiP does not survive cover dismissal. Acceptable for now; revisit if PiP-in-background is requested.

## UX Wireframe

```
STATE A — Video playing, portrait (AVKit fullscreen — zero app chrome)

┌──────────────────────────────┐
│ ⌄                            │  ← system dismiss button (AVKit),
│                              │     NOT a custom Close
│        ┌──────────────┐      │
│        │              │      │
│        │ ↺10  ▶  10↻  │      │  AVPlayerViewController native
│        │              │      │  controls (unchanged layout)
│        └──────────────┘      │
│ ◉ 0:05 ──●────────── -0:47 ⤢ │
└──────────────────────────────┘

STATE B — Video playing, landscape (AVKit fullscreen — system-managed)

┌─────────────────────────────────────────────────┐
│ ⌄                                               │
│ ┌─────────────────────────────────────────────┐ │
│ │                                             │ │
│ │           ↺10        ▶        10↻           │ │  ← video fills screen,
│ │                                             │ │    correct rotation
│ └─────────────────────────────────────────────┘ │
│ ◉ 0:05 ──────●──────────────────────── -0:47 ⤢  │
└─────────────────────────────────────────────────┘

STATE C — Loading (brief, before fullscreen engages)

┌──────────────────────────────┐
│ [Back]                       │  ← fallback exit (covered once AVKit
│           ◌                  │     fullscreen is active)
│      Loading media…          │
│                              │
└──────────────────────────────┘

STATE D — Error (fullscreen never engaged)

┌──────────────────────────────┐
│ [Back]                       │  ← same always-rendered button
│    Media failed to load      │
│    <error detail>            │
│                              │
└──────────────────────────────┘

STATE E — Audio file (pushed, unchanged layout)

┌──────────────────────────────┐
│ ‹ Event Name    Play Audio   │  ← changed: back chevron replaces Close
│                              │
│        🎵 / waveform         │
│        Play Audio            │
│   ──────●────────── 0:00 / N:NN
│    ⏮        ⏯       [Retry]  │
│                              │
└──────────────────────────────┘
```

## Implementation

### Step index

- [ ] **Step 1** — Device verification: open a video, confirm the AVKit fullscreen `⌄`/Done dismiss, rotation, and XCUITest-visibility of the dismiss control
- [x] **Step 2** — `UnifiedVideoPlayerView.swift`: add `FullScreenPlayerHost` representable (embedded AVPlayerViewController + `entersFullScreenWhenPlaybackBegins` + end-of-fullscreen dismiss detection)
- [x] **Step 3** — `UnifiedVideoPlayerView.swift`: video branch becomes cover content (black + host + overlay + fallback Back); remove `NavigationView`/Close/appearance machinery from both branches; `presentationMode` → `dismiss`
- [x] **Step 4** — `UnifiedVideoListView.swift`: video cards → `Button` + `.fullScreenCover(item:)`; audio cards keep `NavigationLink`; preview `NavigationView` → `NavigationStack`
- [x] **Step 5** — `GigHiveUITests.swift`: update tests 11–14, 17 to dismiss via the system affordance and assert `unified_player_screen`
- [x] **Step 6** — `UnifiedVideoPlayerView.swift`: audio branch cleanup — remove inner `NavigationView` + `.navigationViewStyle` + Close item; `.toolbarColorScheme(.dark)` on pushed content
- [x] **Step 7** — `GigHiveApp.swift`: collapse `#available(iOS 16)` to unconditional `NavigationStack`
- [x] **Step 8** — `testing_ios.md`: update Phase 1 inventory, items 11–14/17, identifiers table; add Phase 6 entries for tests 33–34
- [x] **Step 9** — `GigHiveUITests.swift`: add `// MARK: - Phase 6` tests 33–34

### Phase 1 — Verify the fullscreen dismiss affordance on device

**Goal:** prove the design's one load-bearing assumption — an `AVPlayerViewController` that auto-enters fullscreen via `entersFullScreenWhenPlaybackBegins` shows a working system `⌄` dismiss button — and confirm the embedded approach's behavior end-to-end.

- [ ] **Step 1** — Run the app and open any video from the list. Confirm: (a) the player auto-enters AVKit fullscreen with a `⌄`/Done affordance top-left; (b) tapping `⌄` dismisses cleanly back to the list (`willEndFullScreenPresentation` → cover `dismiss()` — `playerViewControllerShouldDismiss` is tvOS-only, confirmed at compile time); (c) rotation works correctly in fullscreen; (d) in XCUITest, the dismiss element is discoverable by the `playerDismissControl()` helper (`label/identifier CONTAINS 'done'`/`'dismiss'` — adjust the predicate if AVKit uses a different label; `debugPrint(app.buttons)` will reveal it); (e) letting a video play to the end auto-collapses back to the list (`exitsFullScreenWhenPlaybackEnds`).

*Verification:* all observations confirmed; if the XCUITest label differs, update `playerDismissControl()` accordingly.

**Recorded finding (2026-12-08):** the original modal-present approach was tried on device and **failed** — the presented `AVPlayerViewController` self-dismissed ~250 ms after `present()` (`Presented view is not of type AVPresentationContainerView. Falling back to out-of-band presented view`). The embedded + `entersFullScreenWhenPlaybackBegins` path replaced it. If fullscreen entry itself fails, the cover still shows the embedded player filling the screen with the `unified_player_back` button as the exit — degraded but functional.

---

### Phase 2 — Video player as an AVKit fullscreen presentation

**Goal:** video files open the AVKit fullscreen player with zero custom chrome; all existing buffering/auth/error machinery is preserved.

- [x] **Step 2** — In `UnifiedVideoPlayerView.swift`, add `FullScreenPlayerHost` (replaces the now-unused `PlayerViewController`). The container VC embeds `AVPlayerViewController` as a child and sets `entersFullScreenWhenPlaybackBegins = true` + `exitsFullScreenWhenPlaybackEnds = true` before calling `player.play()` — AVKit then presents its own fullscreen UI. Dismissal detection: `willEndFullScreenPresentationWithAnimationCoordinator` → `onDismiss()` → cover `dismiss()`; the container VC's `viewDidAppear` with `sawFullScreen == true` (set in `willBegin`) is a second trigger for any other fullscreen-exit path (covers manual `⤢`-enter too).

```swift
final class PlayerContainerViewController: UIViewController {
    var onDidAppear: (() -> Void)?
    var onPlayerDismissed: (() -> Void)?
    var sawFullScreen = false   // set in willBeginFullScreenPresentation

    override func viewDidAppear(_ animated: Bool) {
        super.viewDidAppear(animated)
        if sawFullScreen {
            onPlayerDismissed?()   // fullscreen ended; user never sees bare embed
            return
        }
        onDidAppear?()
    }
}

struct FullScreenPlayerHost: UIViewControllerRepresentable {
    let player: AVPlayer
    let onDismiss: () -> Void

    func makeUIViewController(context: Context) -> PlayerContainerViewController {
        let vc = PlayerContainerViewController()
        vc.view.backgroundColor = .black
        vc.onDidAppear = { context.coordinator.attachAndEnterFullScreen(on: vc) }
        vc.onPlayerDismissed = onDismiss
        return vc
    }

    func updateUIViewController(_ vc: PlayerContainerViewController, context: Context) {
        if vc.view.window != nil { context.coordinator.attachAndEnterFullScreen(on: vc) }
    }

    func makeCoordinator() -> Coordinator { Coordinator(player: player, onDismiss: onDismiss) }

    final class Coordinator: NSObject, AVPlayerViewControllerDelegate {
        var didAttach = false
        weak var container: PlayerContainerViewController?
        let player: AVPlayer
        let onDismiss: () -> Void
        init(player: AVPlayer, onDismiss: @escaping () -> Void) { ... }

        func attachAndEnterFullScreen(on vc: PlayerContainerViewController) {
            guard !didAttach else { return }
            didAttach = true
            container = vc
            let playerVC = AVPlayerViewController()
            playerVC.player = player
            playerVC.allowsPictureInPicturePlayback = true
            playerVC.showsPlaybackControls = true
            playerVC.delegate = self
            vc.addChild(playerVC)
            playerVC.view.frame = vc.view.bounds
            playerVC.view.autoresizingMask = [.flexibleWidth, .flexibleHeight]
            vc.view.addSubview(playerVC.view)
            playerVC.didMove(toParent: vc)
            playerVC.entersFullScreenWhenPlaybackBegins = true
            playerVC.exitsFullScreenWhenPlaybackEnds = true
            player.play()
        }

        func playerViewController(_ pvc: AVPlayerViewController, willBeginFullScreenPresentationWithAnimationCoordinator c: UIViewControllerTransitionCoordinator) {
            container?.sawFullScreen = true
        }

        func playerViewController(_ pvc: AVPlayerViewController, willEndFullScreenPresentationWithAnimationCoordinator c: UIViewControllerTransitionCoordinator) {
            onDismiss()   // system ⌄ tapped — close the cover
        }
    }
}
```

- [x] **Step 3** — `UnifiedVideoPlayerView.swift` video branch: replace the `NavigationView`/`PlayerViewController`/toolbar block with:

```swift
ZStack(alignment: .topLeading) {
    Color.black.ignoresSafeArea()
    if let player = player {
        FullScreenPlayerHost(player: player) { dismiss() }
            .ignoresSafeArea()
    }
    overlayContent
    // Fallback exit — covered by the AVKit fullscreen UI during playback;
    // visible during loading, on error, or if fullscreen never engages.
    VStack {
        Button("Back") { dismiss() }
            .accessibilityIdentifier("unified_player_back")
        Spacer()
    }
}
.accessibilityIdentifier("unified_player_screen")
```

  Also: replace `@Environment(\.presentationMode)` with `@Environment(\.dismiss)`; delete `close()`, `configureNavigationBarAppearance()`, `resetNavigationBarAppearance()` and their call sites; autoplay moved into the coordinator (property set before `play()` so the auto-fullscreen trigger isn't missed).
- [x] **Step 4** — `UnifiedVideoListView.swift`: in `videoCard`, split by `video.fileType` — `.video` renders a `Button` setting `@State selectedVideo` (drives `.fullScreenCover(item:)` → `UnifiedVideoPlayerView(config:onAppear:)`); `.audio` keeps the existing `NavigationLink`. `markViewed` continues to fire via the `onAppear` callback (cover's `onAppear`). Keep `unified_list_video_cell` on both elements. Also change the preview's `NavigationView` to `NavigationStack`.
- [x] **Step 5** — `GigHiveUITests.swift` Phase 1 block + `testGuestNewBadgeClearsAfterPlay`: replace `app.buttons["unified_player_close_button"]` lookups with `playerScreen()` (`descendants(matching: .any)` by identifier) and dismiss by tapping the system dismiss element identified in Step 1; rename `testGuestPlayerCloseButtonDismisses` → `testGuestPlayerSystemDismissReturnsToList` and `testAuthPlayerCloseButtonDismisses` → `testAuthPlayerSystemDismissReturnsToList`.

*Verification:* `xcodebuild build-for-testing` compiles; the five updated tests pass on the iPhone 12 simulator (iOS 17.5). Manual: open a video — AVKit fullscreen appears with `⌄`; rotate — clean fill; `⌄` returns to the list; video end auto-returns to list; New badge clears.

---

### Phase 3 — Audio screen and iOS 17 dead-code cleanup

**Goal:** the audio path keeps its custom UI but loses the same wrapper/dead code; app root is free of unreachable `NavigationView` fallback.

- [x] **Step 6** — `UnifiedVideoPlayerView.swift` `audioRootContent`: remove the inner `NavigationView`, `.navigationViewStyle(StackNavigationViewStyle())`, and the Close `ToolbarItem`; apply `.navigationTitle(titleText)`, `.navigationBarTitleDisplayMode(.inline)`, `.toolbarColorScheme(.dark, for: .navigationBar)` to the `VStack` — the outer `NavigationStack` supplies the back chevron; `onDisappear` → `cleanup()` still handles pop dismissal.
- [x] **Step 7** — `GigHiveApp.swift:43-58`: delete the `if #available(iOS 16.0, *)`/`else` structure; unconditional `NavigationStack { SplashView() }` with the three `.environmentObject` modifiers.

*Verification:* project builds; audio file pushes, back chevron dismisses, layout identical otherwise; cold launch reaches SplashView.

---

### Phase 4 — Phase 6 tests and registry

**Goal:** lock in the new dismissal model and rotation fix; keep `testing_ios.md` canonical. Registry updated **before** the tests that use the new identifiers.

- [x] **Step 8** — `testing_ios.md`:
  - "What is tested": rewrite items 11–14 and 17 for system-dismiss dismissal; append **Phase 6 — Player Screen Integration** items 33–34.
  - Phase 1 inventory: update the four rows (dismiss via system `⌄`; assert `unified_player_screen`).
  - Accessibility Identifiers: add Phase 6 group — `unified_player_screen` (player cover/pushed root), `unified_player_back` (fallback Back button — covered by the AVKit fullscreen UI during playback), plus the system dismiss identifier discovered in Step 1; mark `unified_player_close_button` **removed in Phase 6**.
  - Add the Phase 6 inventory table.
- [x] **Step 9** — `GigHiveUITests.swift`: add `// MARK: - Phase 6 — Player Screen Integration` with tests 33–34 (below).

*Verification:* `xcodebuild test -scheme GigHive -destination 'platform=iOS Simulator,id=BC84B10A-07EF-4DAD-A91A-F48B991C5C16' -only-testing:GigHiveUITests` — suite green.

---

## Files Under Change

### Modified

1. `GigHive/Sources/App/UnifiedVideoPlayerView.swift` *(gighiveapp repo)* — add `FullScreenPlayerHost` representable; video branch → AVKit-fullscreen cover content with fallback Back button; audio branch loses inner `NavigationView`/Close/style; remove `close()`, `configureNavigationBarAppearance()`, `resetNavigationBarAppearance()`; `presentationMode` → `dismiss`; add `unified_player_screen` and `unified_player_back` identifiers.
2. `GigHive/Sources/App/UnifiedVideoListView.swift` *(gighiveapp repo)* — `videoCard` splits: `.video` → `Button` + `.fullScreenCover(item:)`, `.audio` → `NavigationLink` (unchanged destination); preview `NavigationView` → `NavigationStack`.
3. `GigHive/Sources/App/GigHiveApp.swift` *(gighiveapp repo)* — collapse `if #available(iOS 16.0, *)` to unconditional `NavigationStack`; delete dead `NavigationView` fallback.
4. `GigHive/GigHiveUITests/GigHiveUITests.swift` *(gighiveapp repo)* — update tests 11–14, 17 to system-dismiss; rename two tests; add Phase 6 tests 33–34.
5. `gighiveinfra/docs/reference/testing_ios.md` *(gighiveinfra repo)* — update Phase 1 inventory + items 11–14/17; identifiers table (remove `unified_player_close_button`; add `unified_player_screen`, `unified_player_back`, system dismiss element); add Phase 6 inventory.

### Unchanged

- `GigHive/Sources/App/MediaResourceLoader.swift`, all KVO/observer logic, `AudioPlaybackState`, `UnifiedVideoListView` list/search/badge/delete behavior — no changes. The old `PlayerViewController` representable was removed (dead once video moved to the AVKit fullscreen presentation).

## Tests

Continues `testing_ios.md` numbering (last used: 32). New tests in `GigHiveUITests.swift` under `// MARK: - Phase 6 — Player Screen Integration`; `XCTSkip` when `GH_TEST_GUEST_NONCE` is absent.

| Test | Needs credentials | What it verifies |
|---|---|---|
| `testPlayerModalShowsSystemDismiss` | `GH_TEST_GUEST_NONCE` | Tapping a `unified_list_video_cell` video card opens the AVKit fullscreen player: `unified_player_screen` exists, `unified_player_close_button` does **not**, and the system dismiss element (identifier from Step 1) is present |
| `testPlayerModalLandscapeKeepsPlayer` | `GH_TEST_GUEST_NONCE` | With the fullscreen player open, `XCUIDevice.shared.orientation = .landscapeLeft` leaves the player and its dismiss affordance intact; rotating back to portrait likewise; dismissing returns to `unified_list_video_cell` |

**Updated existing tests (same change window as Phase 2):**

| Test | Change |
|---|---|
| `testGuestPlayerOpensFromGallery` | Assert `unified_player_screen`/system dismiss element instead of `unified_player_close_button` |
| `testGuestPlayerCloseButtonDismisses` → `testGuestPlayerSystemDismissReturnsToList` | Dismiss via system `⌄` element |
| `testAuthPlayerOpensAndShowsOverlay` | Assert `unified_player_screen` instead of `unified_player_close_button` |
| `testAuthPlayerCloseButtonDismisses` → `testAuthPlayerSystemDismissReturnsToList` | Dismiss via system `⌄` element |
| `testGuestNewBadgeClearsAfterPlay` | Dismiss via system `⌄` element before asserting badge cleared |

**Manual verification only — not automatable with XCUITest:**

| Item | Why manual |
|---|---|
| `⌄` button renders in the AVKit fullscreen presentation (auto-entered via `entersFullScreenWhenPlaybackBegins`) and tapping it returns to the list (`willEnd` delegate + container `viewDidAppear` detection) | Core assumption — `playerViewControllerShouldDismiss` is tvOS-only; the affordance itself needs an on-device check. NOTE: modal `present()` of AVPlayerViewController was tried and self-dismissed ~250 ms in — do not regress to it |
| Video fills the screen cleanly through rotation | `AVPlayerViewController` rendering is opaque to XCUITest; layout is visual |
| PiP and AirPlay controls present in the fullscreen presentation | AVKit internal UI; spot-check only. PiP ends the fullscreen session → cover closes → `cleanup()` pauses — PiP does not survive; known trade-off |

## SonarQube / Best-Practice Notes

- Net code deletion: inner `NavigationView` ×2, `StackNavigationViewStyle`, Close buttons, `close()`, global `UINavigationBar.appearance()` mutation, deprecated `presentationMode` — plus the new `FullScreenPlayerHost` is ~50 lines.
- No force unwraps; the presenter's `guard` pattern avoids optionals. Coordinator holds `onDismiss` strongly (escaped closure) — no retain cycle (View struct closure, no self capture).
- `didPresent` guard prevents re-presenting on every `updateUIViewController` pass — required because SwiftUI may call it repeatedly.
- No new public API surface: `UnifiedVideoPlayerConfig` signature unchanged; only the presentation plumbing changes.
- `unified_player_screen`/`unified_player_back` are the only new strings, registered in `testing_ios.md` before use per convention.

## Risks and Rollback

- **Risk:** `playerViewControllerShouldDismiss` turned out to be tvOS-only — discovered at compile time and replaced by container-VC reappearance detection (`viewDidAppear` + `didPresentPlayer` + `presentedViewController == nil`), which catches every dismissal path; `presentationControllerDidDismiss` is a second, idempotent trigger.
- **Risk:** if `entersFullScreenWhenPlaybackBegins` does not trigger the AVKit fullscreen presentation, the embedded player still fills the cover and `unified_player_back` is the exit — degraded but functional; Phase 1's device check catches it. **Recorded:** modal `present()` is a proven dead end — do not regress.
- **Risk:** the container-VC-presents-player pattern is a small amount of UIKit plumbing inside a SwiftUI cover — a known pattern, but the only one that yields the system dismiss button (an embedded player renders inline chrome with no Done button).
- **Rollback:** `git revert`. No schema, server, or API surface touched.

## Follow-on Tasks (not in scope)

- `.speeds` on `AVPlayerViewController` (iOS 16+ playback-rate picker).
- `canStartPictureInPictureAutomaticallyFromInline` — continue playback on app backgrounding.
- Rotate-to-fullscreen automation — unnecessary since videos always open into AVKit fullscreen, but relevant if a future inline mode returns. (Note: `enterFullScreenPresentation` is tvOS/macOS-only — iOS would need `entersFullScreenWhenPlaybackBegins` or a presented-player trick.)
- Same fullscreen treatment for audio if the custom audio UI is ever retired — `AVPlayerViewController` plays audio with system chrome.

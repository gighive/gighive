---
description: RCA for QR universal-link loss, version reset to 1.0, and dropped ATS exception caused by `xcodegen generate` overwriting generated config files; all values moved into project.yml
---

# Problem: xcodegen Regeneration Zapped Version, Entitlements, and ATS Config

## Business Summary

Scanning the guest-upload QR code stopped offering to open the GigHive app, and the app's version reverted to 1.0. Regenerating the Xcode project rebuilt two configuration files from an incomplete template, silently discarding settings that only existed in the generated files. The missing settings were moved into the project template so regeneration now produces them correctly.

## Summary

On Dec 7, iPhone Camera showed the bare `dev.gighive.app` domain badge instead of the `GigHive` badge when scanning the guest QR code, and the app's home screen reported `1.0 (1)` instead of `1.0.13 (1)`. Both symptoms trace to a single event: an `xcodegen generate` run on Dec 6 ~15:53 during the iOS 14→17 upgrade. The run rewrote `Configs/GigHive.entitlements` to an empty plist and regenerated `Configs/AppInfo.plist` with default literal values. Because `project.yml` carried none of these properties, every value that existed only in the generated artifacts was destroyed. All missing properties were moved into `project.yml`, making them regeneration-stable.

## Impact

- Universal Links dead for `dev.gighive.app`: the signed app contained no `applinks:` entitlements, so `swcd` never fetched the AASA and Camera fell back to the domain badge. Guests would land in the browser instead of the app.
- Version reset: home screen showed `1.0 (1)` instead of the expected `1.0.13 (1)`.
- ATS regression (latent): the `NSAppTransportSecurity` exception for `devvm.gighive.internal` was removed, which would block insecure-HTTP loads against the self-signed home-network server once a new build shipped.

## Symptoms

- iPhone Camera QR recognizer shows `dev.gighive.app`, not `GigHive` (was working the day before).
- App home screen prints `1.0 (1)`.
- No user-facing error, no server-side log entry — same silent-failure signature as `problem_iphone_qr_code_redirect.md`.

## Problems Encountered (Chronological)

### 1 — Server side eliminated first

Per the checklist in `problem_iphone_qr_code_redirect.md`, the server layers were verified healthy before looking at the client:

```bash
curl -s https://dev.gighive.app/.well-known/apple-app-site-association   # 200, application/json, WB7D4FC7XU.app.gighive.GigHive
curl -s https://app-site-association.cdn-apple.com/a/v1/dev.gighive.app  # identical correct AASA
openssl s_client -connect dev.gighive.app:443 -servername dev.gighive.app | openssl x509 -noout -dates  # valid GTS cert
```

All three layers correct → failure had to be client-side.

### 2 — `Configs/GigHive.entitlements` was empty at HEAD

```xml
<plist version="1.0">
<dict/>
</plist>
```

`codesign -d --entitlements -` on every `.app` in DerivedData showed **zero** `applinks` entries — including the Dec 6 19:38 device build. `git log` showed commit `f886c1e` (Dec 7, "upgrade from ios 14.0 to ios 17.0") captured the emptied file, but the file's on-disk mtime was **Dec 6 15:53** — emptied before yesterday's builds, not by the commit itself.

### 3 — Manual restore worked, then was destroyed again by `xcodegen generate`

The entitlements file was restored from `f886c1e^` and the QR→app handoff worked after reinstall. But a subsequent `xcodegen generate` rewrote `Configs/GigHive.entitlements` back to `<dict/>` and `Configs/AppInfo.plist` back to literal `1.0`/`1` — reproducing the original damage on demand. This proved the mechanism: **xcodegen regenerates these files from `project.yml`; they are build output, not source.** The Dec 6 15:53 emptying was the upgrade session's xcodegen run, not a manual edit and not Xcode signing (`CODE_SIGN_ALLOW_ENTITLEMENTS_MODIFICATION` was a plausible but disproven suspect).

### 4 — `AppInfo.plist` had the same problem in three places

The same regen had:

- Replaced `$(MARKETING_VERSION)` / `$(CURRENT_PROJECT_VERSION)` substitutions with literal `1.0` / `1` (plist literals override build settings entirely).
- Dropped the `NSAppTransportSecurity` → `NSExceptionDomains` → `devvm.gighive.internal` (`NSExceptionAllowsInsecureHTTPLoads`) block.
- The old committed pbxproj had hand-set target-level `MARKETING_VERSION = 1.0.12` (app target; project level was `1.0.4`) — GUI-only values with no `project.yml` backing, so they did not survive regen either.

## Root Cause

`project.yml` generated the artifacts but described none of their real content:

| Generated file | Driven by | project.yml had | xcodegen produced |
|---|---|---|---|
| `Configs/GigHive.entitlements` | `targets.GigHive.entitlements` | `path:` only, no `properties:` | `<dict/>` — empty |
| `Configs/AppInfo.plist` | `targets.GigHive.info` | `properties:` without version keys or ATS | literal `1.0`/`1`, no ATS block |
| `GigHive.xcodeproj/project.pbxproj` | `settings:` | `MARKETING_VERSION: 1.0` at base level | `1.0`; GUI's `1.0.12`/`1.0.4` gone |

Any value that lives only in a generated file (or only in the Xcode GUI, which edits `project.pbxproj`) has a lifespan of "until the next `xcodegen generate`."

## Resolution

All fixes went into `GigHive/project.yml` (the only source of truth); nothing was hand-edited in the generated files.

**1 — `targets.GigHive.entitlements` — added `properties:`:**

```yaml
    entitlements:
      path: Configs/GigHive.entitlements
      properties:
        com.apple.developer.associated-domains:
          - applinks:dev.gighive.app
          - applinks:dev.gighive.app?mode=developer
          - applinks:unclegreen.gighive.app
          - applinks:unclegreen.gighive.app?mode=developer
          - applinks:lab.gighive.app
          - applinks:lab.gighive.app?mode=developer
          - applinks:staging.gighive.app
          - applinks:staging.gighive.app?mode=developer
          - applinks:gighive2.gighive.internal?mode=developer
```

**2 — `targets.GigHive.info.properties` — restored variable substitutions and ATS:**

```yaml
        CFBundleShortVersionString: $(MARKETING_VERSION)
        CFBundleVersion: $(CURRENT_PROJECT_VERSION)
        NSAppTransportSecurity:
          NSExceptionDomains:
            devvm.gighive.internal:
              NSExceptionAllowsInsecureHTTPLoads: true
              NSIncludesSubdomains: true
```

**3 — `settings.base` — bumped version:**

```yaml
    CURRENT_PROJECT_VERSION: 1
    MARKETING_VERSION: 1.0.14
```

Then `xcodegen generate` and reinstall on device. `Configs/GigHiveShare.entitlements` is also generated and was already empty before the upgrade — unaffected.

## Verification

```bash
# Generated entitlements contain all 9 applinks (survives regen):
grep -c "applinks:" GigHive/Configs/GigHive.entitlements          # → 9

# Generated plist has variable substitutions + ATS:
grep -A1 CFBundleShortVersionString GigHive/Configs/AppInfo.plist # → $(MARKETING_VERSION)
grep NSAppTransportSecurity GigHive/Configs/AppInfo.plist         # → present

# pbxproj carries the new version (targets inherit from base):
grep "MARKETING_VERSION" GigHive/GigHive.xcodeproj/project.pbxproj # → 1.0.14

# Signed binary on next build (definitive):
codesign -d --entitlements - ~/Library/Developer/Xcode/DerivedData/<DD>/Build/Products/Debug-iphoneos/GigHive.app
```

Device result: delete + reinstall via Xcode → Camera shows `GigHive` badge; home screen shows `1.0.14 (1)`.

## Preventative Actions

- **Source vs. output:** `project.yml` is the source; `GigHive.xcodeproj/` and `Configs/*.entitlements` / `Configs/AppInfo.plist` are build output. GUI edits and hand-edits to generated files are ephemeral — treat them as scratch.
- **After every `xcodegen generate`,** run the verification block above (or at minimum `grep -c "applinks:" Configs/GigHive.entitlements`) before installing to a device.
- **Version bump workflow:** edit `settings.base.MARKETING_VERSION` / `CURRENT_PROJECT_VERSION` in `project.yml` → `xcodegen generate` → build. Never via the Xcode GUI.
- **New generated content** (entitlement keys, Info.plist entries) goes in `entitlements.properties` / `info.properties` in `project.yml` — if it isn't there, it doesn't exist.
- Cross-reference: `problem_iphone_qr_code_redirect.md` remains the authoritative checklist when the domain-badge symptom appears; this doc adds "generated artifacts emptied by xcodegen" as a distinct failure mode to check alongside the 13 documented there.

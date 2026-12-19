# TUSKit Custom URLSession Delegate Injection (Deprecated Init Resolved)

## Status

**Resolved** — migrated off the deprecated init on 2026-12-07 using the non-deprecated
`session:`-based overload added in TUSKit. This document is retained as historical context
for why the `allowInsecure` path passes a custom `URLSession`.

---

## Problem (Historical)

`TUSUploadClient` triggered a Swift deprecation warning:

```
'init(server:sessionIdentifier:storageDirectory:session:chunkSize:supportedExtensions:
reportingQueue:generateHeaders:)' is deprecated: Use the
init(server:sessionIdentifier:sessionConfiguration:...) initializer instead.
```

The deprecated `session:`-based initializer was **intentionally kept** for the `allowInsecure`
(local dev) path because it was, at the time, the only way to inject
`InsecureTrustDelegate` for TLS bypass on local dev instances with self-signed certificates.

---

## Resolution

TUSKit 3.7.0 (pinned in `GigHive/project.yml`, `Package.resolved`) ships a third, non-deprecated
initializer that still accepts a fully-constructed `URLSession`:

```swift
@available(iOS 15.0, macOS 12.0, watchOS 8.0, *)
public init(server: URL, storageDirectory: URL? = nil,
            session: URLSession = URLSession.shared, chunkSize: Int = 500 * 1024,
            supportedExtensions: [TUSProtocolExtension] = [.creation],
            reportingQueue: DispatchQueue = DispatchQueue.main,
            generateHeaders: HeaderGenerationHandler? = nil) throws
```

The `allowInsecure` path in `TUSUploadClient.swift` was migrated to this overload, eliminating
the deprecation warning while keeping `InsecureTrustDelegate` injection.

Verified constraints:

- The init throws `TUSClientError.customURLSessionWithBackgroundConfigurationNotSupported` if
  `session.configuration.sessionSendsLaunchEvents == true`. `ephemeral` configuration returns
  `false` — safe.
- `sessionIdentifier` is derived from `session.configuration.identifier ?? ""`. `identifier`
  is a get-only property on `URLSessionConfiguration`, so the identifier becomes `""` for the
  ephemeral session. Harmless: nothing in the app reads `tusClient.sessionIdentifier` or calls
  `registerBackgroundHandler(_:forSession:)` (its only consumer inside TUSKit).
- Requires iOS 15+; the app floor is iOS 17.

---

## Current Implementation (as of Dec 2026)

```swift
if allowInsecure {
    // session: init required (not sessionConfiguration:): the sessionConfiguration: init
    // constructs its own URLSession internally and cannot accept InsecureTrustDelegate.
    let session = URLSession(configuration: cfg,
                             delegate: InsecureTrustDelegate.shared,
                             delegateQueue: nil)
    self.tusClient = try TUSClient(
        server: tusBaseURL,
        storageDirectory: URL(string: "TUS"),
        session: session,           // non-deprecated session: overload
        ...
    )
} else {
    // Production path: uses the preferred sessionConfiguration: init.
    self.tusClient = try TUSClient(
        server: tusBaseURL,
        sessionIdentifier: "GigHiveTUS",
        sessionConfiguration: cfg,
        storageDirectory: URL(string: "TUS"),
        ...
    )
}
```

---

## Remaining Refactor Triggers

`InsecureTrustDelegate` and the entire `allowInsecure` TUSKit path can be removed when:

1. **Local dev servers get a trusted certificate** — if `*.gighive.internal` is signed by a CA
   that is trusted by dev devices (see `refactor_iphone_security_insecure_tls_breaks_on_names.md`
   Option 3), the delegate bypass becomes unnecessary and the insecure branch can be deleted,
   leaving only the preferred `sessionConfiguration:` init.
2. **TUSKit is replaced** — if the upload library changes, redesign without the custom session.

---

## Files Involved

- `GigHive/Sources/App/TUSUploadClient.swift` — contains the conditional init; `allowInsecure`
  branch uses the non-deprecated `session:` overload
- `GigHive/Sources/App/UploadClient.swift` — `InsecureTrustDelegate` definition

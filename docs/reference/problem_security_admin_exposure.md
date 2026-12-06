---
description: RCA for cross-site request exposure of Basic Auth-protected /admin and /db POST endpoints, and the Apache Origin/Sec-Fetch-Site fix
---

# Problem: Admin and DB POST Endpoints Exposed to Cross-Site Requests

**Status:** Fix implemented in this PR; pending rollout (gighive2 → staging → prod)
**Date:** 2026-12-06
**Environments examined:** gighive2 (`https://192.168.1.50`, public `https://dev.gighive.app`), gighive (`https://192.168.1.130`, public `https://staging.gighive.app`)
**Related:** Devin Review finding on gighive PR #51 (Phase 10, media library delete / clear media files)

## Summary

The state-changing endpoints under `/admin/` and `/db/` are protected only by HTTP Basic Auth. Browsers cache Basic Auth credentials for a site and re-send them automatically, so a page on any other site that the logged-in admin visits can submit a POST to these endpoints and have it run with the admin's privileges (cross-site request forgery, CSRF).

No endpoint checks the request `Origin`, `Sec-Fetch-Site`, or a CSRF token today.

The fix is one Apache rule in `ansible/roles/docker/templates/default-ssl.conf.j2`. Before Basic Auth and PHP run, it rejects (403) unsafe-method requests to `/admin/` and `/db/` that a browser marks as cross-site, or whose `Origin` does not match the request's own host.

Before writing this, we checked the main deployment risk: that Cloudflare Tunnel rewrites the `Host` header, which would make valid same-origin POSTs fail the check. Evidence from Apache's audit log and from the tunnel's configuration shows it does not happen in the current setup.

## Impact

- **Destructive admin actions can be triggered by another site.** Examples: "Clear All Media Data" (`admin/clear_media.php`), which truncates every content table except `users` and `tenants`; "Delete All Media Files" (`admin/clear_media_files.php`); database restore (`admin/restore_database.php`); and the import endpoints that truncate `events` (`admin/import_database.php`, `admin/import_normalized.php`).
- **Media can be deleted through `db/delete_media_files.php`**, using the cached credentials of any admin or uploader.
- **What the attacker needs:** a logged-in admin's browser visiting an attacker-controlled page (or any page that can inject a form or script). The attacker never learns the password and never sees the response; the damage is the side effect.
- **Not affected:** `/api/*` and `/files/*` uploads that use QR upload tokens rather than Basic Auth, and attacks by anyone who already holds the password. Basic Auth alone governs the latter.

## Symptoms

There is no runtime symptom; this is an exposure, not an outage. These observations establish it:

- **Basic Auth protects the paths** (`default-ssl.conf.j2`):
  - `<Location "/admin/">` … `Require user admin`
  - `<LocationMatch "^/(?:app/…|api|db/(?!health\.php$).*|…)">` … `Require valid-user`
- **31 PHP files under `admin/` and `db/` accept POST.** They were found by grepping `REQUEST_METHOD … 'POST'` and `$_POST[`:
  - `admin/`: `admin.php`, `catalog_promote_start.php`, `catalog_promote_writeback.php`, `catalog_scan_start.php`, `clear_media.php`, `clear_media_files.php`, `event_qr.php`, `export_media.php`, `import_database.php`, `import_manifest_add.php`, `import_manifest_add_async.php`, `import_manifest_cancel.php`, `import_manifest_finalize.php`, `import_manifest_prepare.php`, `import_manifest_reload.php`, `import_manifest_reload_async.php`, `import_manifest_replay.php`, `import_manifest_upload_finalize.php`, `import_manifest_upload_start.php`, `import_media_zip.php`, `import_normalized.php`, `iphone_import_clear_staging.php`, `iphone_import_server_scan.php`, `restore_database.php`, `run_backup.php`, `upload_restore_backup.php`, `write_resize_request.php`
  - `db/`: `catalog_entry_save.php`, `database_edit_musicians_preview.php`, `database_edit_save.php`, `delete_media_files.php`
- **No request-origin checks exist.** `grep -rli "HTTP_ORIGIN\|csrf\|HTTP_SEC_FETCH"` over `admin/`, `db/` and `src/` returns nothing.
- **Cookies don't help.** Admin auth uses Basic Auth, not a session cookie, so `SameSite` cookie protection does not apply. `admin/event_qr.php` is the only `session_start()` caller under `admin/` or `db/`.

## Problems Encountered

### 1. Initial finding (Devin Review on PR #51)

Devin Review flagged that `admin/clear_media_files.php` and `db/delete_media_files.php` accept cross-site POSTs. It was escalated rather than fixed in the Phase 10 PRs, because the gap is cross-cutting: no admin endpoint has origin validation, so a fix belongs in one place for all of them.

### 2. Checking that an Origin check would work behind Cloudflare Tunnel

**Risk:** the check compares `Origin` with `https://` + `Host`. If the tunnel rewrote `Host` (cloudflared's `originRequest.httpHostHeader`, e.g. to `192.168.1.50`), every valid admin POST via `dev.gighive.app` would get 403.

**Diagnostics:**

1. **Probe through each public hostname.** One unauthenticated POST to a harmless endpoint per host. Basic Auth rejected both with 401, so no PHP ran:
   ```
   curl -X POST -H "Origin: https://devin-probe.example" -H "Sec-Fetch-Site: cross-site" \
        -H "X-Devin-Probe: probe-1796565140-<host>" -d mode=x https://<host>/admin/export_media.php
   ```
   Both returned `401`.

2. **What Apache received.** ModSecurity logs request headers for 4xx (except 404) responses (`SecAuditLogRelevantStatus "^(?:5|4(?!04))"`, `SecAuditLogParts ABIJDEFHZ`). Read with `docker exec apacheWebServer grep … /var/log/apache2/modsec_audit.log` on each VM:

   | Header Apache received | dev.gighive.app → gighive2 (192.168.1.50) | staging.gighive.app → gighive (192.168.1.130) |
   |---|---|---|
   | `Host` | `dev.gighive.app` | `staging.gighive.app` |
   | `Origin` | `https://devin-probe.example` (unchanged) | `https://devin-probe.example` (unchanged) |
   | `Sec-Fetch-Site` | `cross-site` (unchanged) | `cross-site` (unchanged) |
   | `X-Forwarded-Host` | absent | absent |
   | `X-Forwarded-Proto` | `https` | `https` |
   | `Cf-Warp-Tag-Id` | `5ecc0562-…` | same id |

3. **Host-dependent behaviour.** `https://staging.gighive.app/db/database.php` returns `200` without credentials. Only `<If "%{HTTP_HOST} == 'staging.gighive.app'"> Require all granted` allows that, so Apache matches on the public hostname. `https://dev.gighive.app/db/database.php` returns `401`.

4. **Tunnel source code.** cloudflared `ingress/origin_proxy.go` replaces `req.Host` only `if o.hostHeader != ""`, and then also sets `X-Forwarded-Host`. Cloudflare's docs give `httpHostHeader` the default `""`.

5. **Tunnel configuration.** On `access-gateway.gighive.internal` (192.168.1.245), read-only, with no credentials read:
   - cloudflared runs in Docker (`cloudflare/cloudflared:latest`, systemd unit `cloudflared`, `tunnel --no-autoupdate run`).
   - `/etc/cloudflared/config.yml` contains only `tunnel:` and `credentials-file:`. Ingress is managed from the Cloudflare dashboard.
   - The last pushed configuration in `docker logs cloudflared` (`version=108`) maps `dev.gighive.app` → `https://192.168.1.50` and `staging.gighive.app` → `https://192.168.1.130`. Both have `connectTimeout 120`, `http2Origin`, `keepAliveConnections 200`, `noTLSVerify`. No hostname sets `httpHostHeader`.
   - Recent log lines show traffic on `ingressRule=6 originService=https://192.168.1.50` (2026-12-05 23:55).

**Result:** `Host`, `Origin` and `Sec-Fetch-Site` reach Apache unchanged through the tunnel, so the check works as designed.

**Side finding (fixed):** the same config had a second `staging.gighive.app` rule pointing at `https://192.168.1.248`. Cloudflared uses the first match, so it never applied. Scott removed it on 2026-12-06.

### 3. Prod not yet examined

Prod's public path (Cloudflare proxy or tunnel) was not probed. Cloudflare keeps `Host` unless an Origin Rule "Host header override" is configured (Cloudflare Origin Rules docs). The verification checks below run on every deploy, so they will catch a Host rewrite on prod.

## Request / Response Examples

The rule (Resolution, step 1) applies to POST, PUT, PATCH and DELETE under `/admin/` and `/db/`.

### Local instance: `https://192.168.1.50`

**Valid: admin clicks "Clear All Media Data" on `https://192.168.1.50/admin/admin_system.php`**
```
Browser → Apache
  POST /admin/clear_media.php
  Host: 192.168.1.50
  Origin: https://192.168.1.50
  Sec-Fetch-Site: same-origin
  Authorization: Basic …            (cached by the browser)
Apache: same-origin; Origin == "https://" + Host → pass → Basic Auth → PHP
Apache → Browser   200 {"success":true,…}
```

**Valid: Ansible `upload_tests` / curl**
```
curl -u admin:… -F mode=prepare … https://192.168.1.50/admin/import_media_zip.php
  Host: 192.168.1.50                (no Origin, no Sec-Fetch-Site)
Apache: neither header present → pass → Basic Auth → PHP → 200
```

**Bad actor: the admin visits `https://evil.example`, which auto-submits a hidden form**
```
Browser → Apache
  POST /admin/clear_media.php
  Host: 192.168.1.50
  Origin: https://evil.example
  Sec-Fetch-Site: cross-site
  Authorization: Basic …            (browser attaches the cached login)
Apache: cross-site → 403 before auth and before PHP
Apache → Browser   403 Forbidden    (database untouched)
```
Without the rule, this request reaches PHP and clears the tables.

**Bad actor: another LAN device, `http://192.168.1.60/x.html`**
```
  Origin: http://192.168.1.60
  Sec-Fetch-Site: cross-site        (an IP address is only same-site with itself)
Apache → 403
```

### Same server behind Cloudflare Tunnel: `https://dev.gighive.app`

**Valid**
```
Browser → Cloudflare edge (TLS) → cloudflared (192.168.1.245) → Apache (https://192.168.1.50)
  POST /admin/clear_media.php
  Host: dev.gighive.app             (preserved — verified, see Problems Encountered 2)
  Origin: https://dev.gighive.app
  Sec-Fetch-Site: same-origin
Apache: Origin == "https://dev.gighive.app" → pass → Basic Auth → PHP → 200
```

**Bad actor: `https://evil.example`**
```
  Host: dev.gighive.app
  Origin: https://evil.example
  Sec-Fetch-Site: cross-site
Apache → 403
```

**Bad actor: a page on another gighive.app subdomain (e.g. a compromised `staging.gighive.app`)**
```
  Host: dev.gighive.app
  Origin: https://staging.gighive.app
  Sec-Fetch-Site: same-site         (same registrable domain, different host)
Apache → 403                        (same-site is blocked, and Origin ≠ Host)
```

**Not in scope: a script holding a stolen password**
```
curl -u admin:stolen … https://dev.gighive.app/admin/clear_media.php   (no Origin)
Apache: pass → Basic Auth OK → 200
```
Only Basic Auth protects against this.

## Root Cause

### Direct cause

State-changing `/admin/` and `/db/` endpoints rely only on HTTP Basic Auth and do not check where a request came from.

### Why Basic Auth alone is not enough

Browsers attach cached Basic Auth credentials to later requests to the same site, including requests started by other sites (form submissions, `fetch` without CORS preflight for "simple" requests). The response is hidden from the attacker, but the side effect (truncate, delete, restore) still happens. Cookie defences such as `SameSite` don't apply because no session cookie is involved.

*Assumption to verify:* that current Chrome/Safari attach cached Basic Auth credentials to a cross-site form POST is general browser behaviour, not tested here. The verification below includes a browser-driven check.

## Resolution

1. **Apache rule** in `ansible/roles/docker/templates/default-ssl.conf.j2`, at VirtualHost level so it runs before the `<Location>` auth blocks. For `REQUEST_METHOD` in `POST, PUT, PATCH, DELETE` and `REQUEST_URI` matching `^/(admin|db)/`, return `403` when:
   - `Sec-Fetch-Site` is `cross-site` or `same-site`, **or**
   - `Origin` is present (including `null`) and is not `https://` + `%{HTTP_HOST}`.

   Requests with neither header (curl, Ansible, scripts) pass unchanged. Non-default ports work because both `Origin` and `Host` include the port.

   Implemented as two `RewriteCond`/`RewriteRule … [F]` blocks directly after `RewriteEngine On`. The Host comparison uses a back-reference, `"%{HTTP:Origin}#https://%{HTTP_HOST}" "!^(.+)#\1$" [NC]`, so it needs no per-host configuration.

2. **GET audit (done, no changes needed).** Every `admin/*.php` and `db/*.php` file that writes to the database or filesystem either requires POST, is a CLI-only worker (`PHP_SAPI` check, or started by `exec` with `--job_id`), or is a library. The only writes reachable by GET are in `export_media_status.php`, `export_media_download.php`, `import_media_zip_status.php` and `import_media_zip_scan_status.php`: each removes its own temp job directory under `/tmp` once the job is finished or stale, keyed by a random `job_id` that an attacker can't guess. None changes media, the database or settings.

3. **Out of scope:**
   - `/api/*` and `/files/*` (iPhone app and guest uploads, upload-token auth);
   - credential theft;
   - the tunnel's `noTLSVerify` on the cloudflared → origin hop.

## Verification

- **New `post_build_checks` tasks T-169–T-172.** They send a harmless POST (`/admin/export_media.php` with `mode=build`, which changes nothing and returns 410, or 404 when there's no media yet) to `gighive_base_url`. They also go through `gighive_public_base_url` when it's set (e.g. `https://dev.gighive.app`):

  | Task | Request | Expected |
  |---|---|---|
  | T-169 | `/admin/`, `Origin: https://gighive-origin-probe.invalid`, `Sec-Fetch-Site: cross-site`, no credentials | 403 (before auth) |
  | T-170 | `/db/delete_media_files.php`, `Origin` only, no credentials | 403 |
  | T-171 | `/admin/`, `Origin: https://<host>`, `Sec-Fetch-Site: same-origin`, Basic Auth | 410 or 404 |
  | T-172 | `/admin/`, no `Origin`/`Sec-Fetch-Site`, Basic Auth | 410 or 404 |

- **Rule test (before merge).** The two rule blocks were run in a stock `httpd:2.4` (2.4.71) container, with `/admin/` and `/db/` Basic Auth matching production:

  | Request | Result |
  |---|---|
  | same-origin `Origin` + `Sec-Fetch-Site: same-origin`, with auth | 200 |
  | same-origin, no auth | 401 |
  | no `Origin`/`Sec-Fetch-Site`, with auth | 200 |
  | `Origin: https://evil.example` + `cross-site`, with or without auth | 403 |
  | `Origin` mismatch only / `Sec-Fetch-Site: same-site` only | 403 |
  | `Origin: https://staging.gighive.app` → Host `dev.gighive.app` | 403 |
  | `Origin: null` | 403 |
  | `Origin: http://192.168.1.50` (scheme mismatch) | 403 |
  | `Origin: https://dev.gighive.app.evil` / `https://dev` | 403 |
  | Host `192.168.1.50:8443`, `Origin: https://192.168.1.50:8443` | 200 |
  | Host `DEV.gighive.app`, `Origin: https://dev.gighive.app` | 200 |
  | DELETE cross-site | 403 |
  | GET cross-site / POST `/api/` cross-site | 200 (not covered, by design) |

- **gighive2 regression:** the normal playbook plus `playwright_admin_tests` and `upload_tests`. Admin pages work at both `https://192.168.1.50` and `https://dev.gighive.app`.
- **Browser check:** a page served from another origin auto-submits a form to `/admin/export_media.php` while logged in. Expect 403 in the Network tab and no PHP execution.
- **Rollout order:** gighive2 → staging → prod. Prod is verified by the same `post_build_checks` on its first deploy.

## Preventative Actions

- **Keep the public-hostname Origin checks in `post_build_checks`,** so a future tunnel "HTTP Host Header" setting or Cloudflare Origin Rule shows up at deploy time instead of breaking admin pages.
- **New admin/db endpoints that change state must use POST** (or PUT/PATCH/DELETE) so the rule covers them.
- **Keep the tunnel ingress list free of duplicate hostnames** (one was found and removed on 2026-12-06).

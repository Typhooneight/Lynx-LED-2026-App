# Google OAuth + Apple Sign In — setup for Ace Host

**App URL:** `https://www.typhooneight.com/lynxdevices`  
**Secrets:** only in `config/config.local.php` (mode 600) or env — **never commit**.  
Until credentials are present, providers stay **gated** (`enabled: false`, start URLs return **501**). Local email/password auth keeps working.

### Path cutover — register these redirect URIs

Public path moved from `/lynx_led` → `/lynxdevices`. Andrew owns Google/Apple Console updates and issues **new** client keys for the new redirect URIs. Do not invent secrets; leave `client_id` / `client_secret` / Apple key material empty in examples until Console values exist.

Paste **exactly** (no trailing slash):

| Provider | Redirect / Return URI |
|----------|------------------------|
| Google (www) | `https://www.typhooneight.com/lynxdevices/api/auth/oauth/google/callback` |
| Google (apex, optional) | `https://typhooneight.com/lynxdevices/api/auth/oauth/google/callback` |
| Apple Services ID Return URL | `https://www.typhooneight.com/lynxdevices/api/auth/oauth/apple/callback` |

Ace Host deploy + redirect stub: [`docs/path-cutover.md`](path-cutover.md).

---

## Exact credentials Andrew must create

### A. Google Cloud — OAuth 2.0 Web client

1. Open [Google Cloud Console](https://console.cloud.google.com/) → select or create a project (e.g. **Lynx LED**).
2. **APIs & Services → OAuth consent screen**
   - User type: **External** (or Internal if Workspace-only).
   - App name: **Lynx LED**
   - Support email: yours
   - Authorized domains: add **`typhooneight.com`**
   - Scopes: `openid`, `email`, `profile` (default for this app)
   - Test users: add yourself while the app is in Testing
3. **APIs & Services → Credentials → Create credentials → OAuth client ID**
   - Application type: **Web application**
   - Name: `Lynx LED Ace Host`
   - **Authorized JavaScript origins:**
     - `https://www.typhooneight.com`
     - `https://typhooneight.com` (optional)
   - **Authorized redirect URIs** — paste **exactly** (must match live `redirect_uri`; no trailing slash):
     - `https://www.typhooneight.com/lynxdevices/api/auth/oauth/google/callback`
     - Optional apex: `https://typhooneight.com/lynxdevices/api/auth/oauth/google/callback`  
     Live Ace Host currently sends the **www** URI only (`app_base` + `/api/auth/oauth/google/callback`).  
     Common mismatches: omitting `/lynxdevices`, registering the start path `/oauth/google`, `http://`, or a trailing `/`.
4. Copy:
   - **Client ID** → `oauth.google.client_id`
   - **Client secret** → `oauth.google.client_secret`

### B. Apple Developer — Sign in with Apple (Services ID + key)

Requires an [Apple Developer Program](https://developer.apple.com/) membership.

1. **Certificates, Identifiers & Profiles → Identifiers → App IDs**
   - Register an App ID (e.g. `com.typhooneight.lynxled`) if you do not already have one.
   - Enable capability **Sign In with Apple**.
2. **Identifiers → Services IDs → (+)**
   - Description: `Lynx LED Web`
   - Identifier (this is the OAuth **client_id**), e.g. `com.typhooneight.lynxled.web`
   - Enable **Sign In with Apple** → Configure:
     - Primary App ID: the App ID from step 1
     - **Domains and Subdomains:** `www.typhooneight.com`
     - **Return URLs:**  
       `https://www.typhooneight.com/lynxdevices/api/auth/oauth/apple/callback`
   - Save / Continue / Done, then **Save** the Services ID.
3. **Keys → (+)**
   - Name: `Lynx LED Sign In`
   - Enable **Sign In with Apple** → Configure → select the primary App ID
   - Register → **download the `.p8` once** (cannot re-download)
   - Note **Key ID**
4. Membership → note **Team ID** (10 characters)
5. Collect for config:
   - **Services ID** → `oauth.apple.client_id`
   - **Team ID** → `oauth.apple.team_id`
   - **Key ID** → `oauth.apple.key_id`
   - **`.p8` private key** → path or inline PEM (`oauth.apple.private_key_path` preferred)

### Apple checklist when Console shows `invalid_client`

Ace Host start URL sends `client_id` = Services ID. Apple’s authorize page returns **`invalid_client`** when that identifier is missing or not a configured **Services ID** (not an App ID / bundle ID).

Confirm in [Apple Developer → Identifiers](https://developer.apple.com/account/resources/identifiers/list):

1. Type filter **Services IDs** — open the exact ID string used in config (copy/paste; watch typos like `lynxked` vs `lynxled`).
2. **Sign In with Apple** is enabled on that Services ID → Configure:
   - Domains: `www.typhooneight.com` (and apex if used)
   - Return URL (exact):  
     `https://www.typhooneight.com/lynxdevices/api/auth/oauth/apple/callback`
3. Click **Save** on the configure sheet **and** **Save** on the Services ID itself.
4. Primary App ID (used by the Services ID) also has **Sign In with Apple** enabled.
5. Key `QWT2MGVCQV` (or your Key ID) has **Sign In with Apple** and is linked to that same primary App ID / team `4GQ5ZNT242`.
6. Wait a few minutes after saving; retry `/lynxdevices/login` → Continue with Apple.

JWT `client_secret` (Team ID + Key ID + `.p8`) is only used on **token exchange after** authorize succeeds. If Apple already shows `invalid_client` on the sign-in page, fix the Services ID / return URL first — the Ace Host `.p8` path is not the cause of that screen.

---

## What to put in `config.local.php`

On Ace Host: `/home/typhoone/lynx-led-2026-app/config/config.local.php` (mode **600**).  
Merge into the existing file — **do not** wipe DB or bootstrap keys.

```php
'oauth' => [
    'google' => [
        'enabled' => true,
        'client_id' => '….apps.googleusercontent.com',
        'client_secret' => 'GOCSPX-…',
        // optional override; default is app_base + /api/auth/oauth/google/callback
        // 'redirect_uri' => 'https://www.typhooneight.com/lynxdevices/api/auth/oauth/google/callback',
        // Native iOS OAuth client (optional if the app sets GID serverClientID = web client_id)
        // 'ios_client_id' => '….apps.googleusercontent.com',
    ],
    'apple' => [
        'enabled' => true,
        'client_id' => 'com.typhooneight.lynxled', // Services ID (web)
        'team_id' => 'XXXXXXXXXX',
        'key_id' => 'YYYYYYYYYY',
        // Prefer a file outside public_html:
        'private_key_path' => '/home/typhoone/lynx-led-2026-app/config/AuthKey_YYYYYYYYYY.p8',
        // Or inline PEM with escaped newlines (still never commit):
        // 'private_key' => "-----BEGIN PRIVATE KEY-----\\n…\\n-----END PRIVATE KEY-----\\n",
        // Native Lynx Devices iOS (identity_token aud = App ID / bundle id)
        'ios_bundle_id' => 'com.typhooneight.lynxdevices',
    ],
],
```

Env alternatives (same names as `config/config.example.php`):  
`LYNX_GOOGLE_CLIENT_ID`, `LYNX_GOOGLE_CLIENT_SECRET`, `LYNX_GOOGLE_IOS_CLIENT_ID`,  
`LYNX_APPLE_CLIENT_ID`, `LYNX_APPLE_TEAM_ID`, `LYNX_APPLE_KEY_ID`,  
`LYNX_APPLE_PRIVATE_KEY` or `LYNX_APPLE_PRIVATE_KEY_PATH`.

Optional: `oauth.state_secret` / `LYNX_OAUTH_STATE_SECRET` for CSRF state HMAC (auto-derived if empty).

---

## C. Native iOS — Lynx Devices (`com.typhooneight.lynxdevices`)

### C1. Sign in with Apple

Web OAuth uses the **Services ID**. Native Sign in with Apple uses the **App ID / bundle ID** as `aud` on the identity token.

1. **Identifiers → App IDs → (+)** (or edit existing)
   - Bundle ID: **`com.typhooneight.lynxdevices`** (exact match to the iOS app)
   - Enable capability **Sign In with Apple** → Save
2. In Xcode / entitlements the app already declares Sign In with Apple for that bundle ID (Team **`4GQ5ZNT242`**).
3. Ace Host `config.local.php` — add (or confirm):
   ```php
   'ios_bundle_id' => 'com.typhooneight.lynxdevices',
   ```
   Redeploy is **not** required for this key if you only edit `config.local.php` on the server (leave other keys alone).
4. iOS app calls:
   `POST /lynxdevices/api/auth/oauth/apple/native`  
   Body: `{ "identity_token": "<JWT>", "email": optional, "full_name": optional }`  
   Response: `{ "token", "user" }` (same shape as email login).

**Do not** put the iOS bundle ID in the Services ID Return URL list — that is web-only.  
**Do** enable Sign In with Apple on **both** the primary App ID used by the Services ID (web) **and** `com.typhooneight.lynxdevices` (native).

### Simulator “Apple Account Verification” prompt

The system sheet asking for `appleid@…` password is **Settings → Apple ID** re-auth on the simulator, **not** the Lynx Devices OAuth button. Fix by signing into an Apple ID under Simulator Settings, or test Sign in with Apple on a **physical iPhone**. Email/password login is unaffected.

### C2. Google Sign-In (native)

Web Google OAuth already uses the **Web application** client. Native iOS needs a separate **iOS** OAuth client in the **same Google Cloud project** as that web client.

**Same-project rule (required):** `GIDClientID` (iOS) and `GIDServerClientID` (web / audience) must share the same GCP project number (the digits before the first `-` in the client ID). Mixing clients from different projects fails in the Google SDK with:

`invalid_audience: The audience client and the client need to be in the same project.`

1. [Google Cloud Console](https://console.cloud.google.com/) → open the project that owns the **Web** client used for Ace Host (or the project that owns the existing iOS client — they must become the same).
2. **APIs & Services → Credentials → Create credentials → OAuth client ID**
   - Application type: **iOS**
   - Name: `Lynx Devices iOS`
   - Bundle ID: **`com.typhooneight.lynxdevices`** (exact)
3. Copy the **iOS Client ID** (`….apps.googleusercontent.com`).
4. Reversed client ID URL scheme (for Info.plist / `project.yml`):
   - From `906342917965-xxxxx.apps.googleusercontent.com`
   - Scheme = `com.googleusercontent.apps.906342917965-xxxxx`
5. In the Lynx Devices iOS repo:
   - Set `GIDClientID` to the **iOS** client ID
   - Set `GIDServerClientID` to a **Web** client ID from the **same** project (audience)
   - Ensure `CFBundleURLSchemes` includes the reversed iOS client ID
6. Ace Host `config.local.php` — inside `oauth.google` (surgical edit; do **not** replace the whole file):
   ```php
   // Preferred: Ace Host web client_id == iOS GIDServerClientID (same project).
   // 'client_id' => '….apps.googleusercontent.com',  // that web client
   // 'client_secret' => '…',                         // secret for that same web client
   'ios_client_id' => 'YOUR_IOS_CLIENT_ID.apps.googleusercontent.com',
   // If Ace Host must keep a different web client_id for browser OAuth, also accept the
   // iOS serverClientID audience:
   // 'native_client_ids' => ['SAME_PROJECT_WEB_CLIENT_ID.apps.googleusercontent.com'],
   ```
7. iOS app calls:
   `POST /lynxdevices/api/auth/oauth/google/native`  
   Body: `{ "id_token": "<JWT>", "email": optional, "display_name": optional }`  
   Response: `{ "token", "user" }` (same shape as email login).

Prefer testing Google Sign-In on a **physical iPhone**.

---

## How the app behaves

| Condition | Behavior |
|-----------|----------|
| Secrets missing | `GET /api/auth/oauth/status` → `enabled: false`; start URLs **501**; SPA hides buttons |
| Secrets present | SPA shows **Continue with Google / Apple**; real redirect → provider → callback → session |
| Native iOS Apple | `POST /api/auth/oauth/apple/native` with Apple identity token → session JSON |
| Native iOS Google | `POST /api/auth/oauth/google/native` with Google id_token → session JSON |
| Account linking | Match `user_oauth_accounts (provider, provider_subject)`; else link by verified email; else create OAuth-only `users` row (`password_hash` null) |

Redirect URIs used by PHP (defaults):

- Google web: `{app_base}/api/auth/oauth/google/callback`
- Google native: `{app_base}/api/auth/oauth/google/native` (JSON POST — no redirect)
- Apple web: `{app_base}/api/auth/oauth/apple/callback` (Apple **form_post**)
- Apple native: `{app_base}/api/auth/oauth/apple/native` (JSON POST — no redirect)

SPA finish URL: `{app_base}/oauth/callback?token=…`

---

## Smoke after credentials

1. `GET /lynxdevices/api/health` → `auth.oauth.google.enabled` / `apple.enabled` true when configured  
2. `GET /lynxdevices/api/auth/oauth/status` → same  
3. Open `/lynxdevices/login` → buttons visible → complete one provider → land signed in  
4. iOS: Sign in with Apple → `POST …/apple/native` → home screen  
5. iOS: Continue with Google → `POST …/google/native` → home screen  
6. Confirm row in `user_oauth_accounts` and session cookie / Bearer token  

Without credentials, only step 1–2 with `enabled: false` and 501 on start URLs is expected.

Empty native body checks (after Ace Host redeploy):

```bash
curl -sS -X POST https://www.typhooneight.com/lynxdevices/api/auth/oauth/google/native \
  -H 'Content-Type: application/json' -d '{}'
# 400 missing_id_token
```

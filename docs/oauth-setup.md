# Google OAuth + Apple Sign In — setup for Ace Host

**App URL:** `https://www.typhooneight.com/lynx_led`  
**Secrets:** only in `config/config.local.php` (mode 600) or env — **never commit**.  
Until credentials are present, providers stay **gated** (`enabled: false`, start URLs return **501**). Local email/password auth keeps working.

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
     - `https://www.typhooneight.com/lynx_led/api/auth/oauth/google/callback`
     - Optional apex: `https://typhooneight.com/lynx_led/api/auth/oauth/google/callback`  
     Live Ace Host currently sends the **www** URI only (`app_base` + `/api/auth/oauth/google/callback`).  
     Common mismatches: omitting `/lynx_led`, registering the start path `/oauth/google`, `http://`, or a trailing `/`.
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
       `https://www.typhooneight.com/lynx_led/api/auth/oauth/apple/callback`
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
     `https://www.typhooneight.com/lynx_led/api/auth/oauth/apple/callback`
3. Click **Save** on the configure sheet **and** **Save** on the Services ID itself.
4. Primary App ID (used by the Services ID) also has **Sign In with Apple** enabled.
5. Key `QWT2MGVCQV` (or your Key ID) has **Sign In with Apple** and is linked to that same primary App ID / team `4GQ5ZNT242`.
6. Wait a few minutes after saving; retry `/lynx_led/login` → Continue with Apple.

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
        // 'redirect_uri' => 'https://www.typhooneight.com/lynx_led/api/auth/oauth/google/callback',
    ],
    'apple' => [
        'enabled' => true,
        'client_id' => 'com.typhooneight.lynxled.web', // Services ID
        'team_id' => 'XXXXXXXXXX',
        'key_id' => 'YYYYYYYYYY',
        // Prefer a file outside public_html:
        'private_key_path' => '/home/typhoone/lynx-led-2026-app/config/AuthKey_YYYYYYYYYY.p8',
        // Or inline PEM with escaped newlines (still never commit):
        // 'private_key' => "-----BEGIN PRIVATE KEY-----\\n…\\n-----END PRIVATE KEY-----\\n",
    ],
],
```

Env alternatives (same names as `config/config.example.php`):  
`LYNX_GOOGLE_CLIENT_ID`, `LYNX_GOOGLE_CLIENT_SECRET`,  
`LYNX_APPLE_CLIENT_ID`, `LYNX_APPLE_TEAM_ID`, `LYNX_APPLE_KEY_ID`,  
`LYNX_APPLE_PRIVATE_KEY` or `LYNX_APPLE_PRIVATE_KEY_PATH`.

Optional: `oauth.state_secret` / `LYNX_OAUTH_STATE_SECRET` for CSRF state HMAC (auto-derived if empty).

---

## How the app behaves

| Condition | Behavior |
|-----------|----------|
| Secrets missing | `GET /api/auth/oauth/status` → `enabled: false`; start URLs **501**; SPA hides buttons |
| Secrets present | SPA shows **Continue with Google / Apple**; real redirect → provider → callback → session |
| Account linking | Match `user_oauth_accounts (provider, provider_subject)`; else link by verified email; else create OAuth-only `users` row (`password_hash` null) |

Redirect URIs used by PHP (defaults):

- Google: `{app_base}/api/auth/oauth/google/callback`
- Apple: `{app_base}/api/auth/oauth/apple/callback` (Apple **form_post**)

SPA finish URL: `{app_base}/oauth/callback?token=…`

---

## Smoke after credentials

1. `GET /lynx_led/api/health` → `auth.oauth.google.enabled` / `apple.enabled` true when configured  
2. `GET /lynx_led/api/auth/oauth/status` → same  
3. Open `/lynx_led/login` → buttons visible → complete one provider → land signed in  
4. Confirm row in `user_oauth_accounts` and session cookie / Bearer token  

Without credentials, only step 1–2 with `enabled: false` and 501 on start URLs is expected.

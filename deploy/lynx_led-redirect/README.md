# Legacy `/lynx_led` → `/lynxdevices` redirect

After the app is live under `public_html/lynxdevices`, replace the old
`public_html/lynx_led` app symlink with this directory (or copy `.htaccess` into
an empty `public_html/lynx_led/`).

```
public_html/lynxdevices  →  ~/lynx-led-2026-app/public   (new app root)
public_html/lynx_led/     →  this redirect stub only
```

Requests to `https://www.typhooneight.com/lynx_led/...` receive **308** to
`/lynxdevices/...` (method + query preserved).

Do **not** deploy until Andrew has:

1. Created the `lynxdevices` symlink / sync
2. Updated `config.local.php` `app_base` + `session.cookie_path`
3. Registered new OAuth redirect URIs (see `docs/oauth-setup.md`)

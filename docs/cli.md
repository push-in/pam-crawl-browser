# CLI: builtin browser, CDP and profiles

[← Back to README](../README.md)

The plugin implements crwl's browser commands; they run through the core CLI
(`pam crawl ...`, `vendor/bin/crawl ...`):

```bash
pam crawl browser start [--port 9222] [--no-headless]     # persistent builtin Chrome with CDP
pam crawl browser status [--json]                         # PID, port, ws:// URL, profile dir
pam crawl browser view [--url URL] [--open]               # CDP + DevTools URLs, tabs; --open = viewer window
pam crawl browser restart [--port N] | stop
pam crawl https://example.com --cdp builtin                # crawl through it (-b browser_mode=builtin)
pam crawl cdp [--port 9222] [-d DIR] [--headless] [--incognito]   # standalone CDP browser until q / Ctrl-C
pam crawl profiles create work [--url https://login.example.com]  # visible Chrome: log in, press Enter
pam crawl profiles list | delete work [--force]
pam crawl https://example.com/account --profile work      # RenderOptions::$userDataDir
pam crawl shrink work --level aggressive --dry-run        # light | medium | aggressive | minimal
```

- The builtin browser runs detached (its own session) with the profile
  `~/.local/share/pam-crawl/builtin-browser/user-data` and records PID, port and
  websocket URL in `state.json` next to it. `stop` closes it over CDP and, if needed,
  signals only that saved PID, after checking `/proc/PID/cmdline` still is Chrome on
  that profile (a stale or reused PID is never signalled).
- `crawl cdp` and `profiles create` stay in the foreground and stop exactly the Chrome
  they launched when you press Enter/`q`, on Ctrl-C/SIGTERM, or when the window closes.
- Profiles live in `~/.local/share/pam-crawl/profiles/<name>` (`$XDG_DATA_HOME`
  respected). `create` also saves a portable `storage_state.json` (cookies), like
  crawl4ai. Open profiles (Chrome's `SingletonLock`) are never deleted or shrunk.
- `shrink` keeps exactly crawl4ai's `KEEP_PATTERNS` per level (cookies, local storage,
  IndexedDB, preferences...) and deletes caches, history and the rest; `--dry-run`
  only reports.

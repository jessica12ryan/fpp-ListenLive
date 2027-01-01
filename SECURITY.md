# Security Policy

## Supported Versions

Only the `main` branch is supported on FPP 10.x (10.0–10.99). Please update to the latest commit before reporting.

## Reporting a Vulnerability

Open a private issue via [GitHub Security Advisories](https://github.com/jessica12ryan/fpp-ListenLive/security/advisories/new) or email the maintainer. Do not open a public issue for sensitive reports.

## Notes

- The audio stream (`api/plugin/fpp-ListenLive/stream`) and media/API endpoints are **same-origin**: the browser talks only to the FPP host that serves the UI. No cross-origin headers are set, and the plugin opens no listening ports of its own.
- Audio is captured on the FPP host and streamed to the browser **on the LAN only**. The plugin sends nothing off-box itself; it only queries localhost FPP and optional local plugin APIs. Exact sync streams media files from FPP's media tree to browsers on the LAN; the live fallback captures FPP's audio output. Captured audio is not stored, and there is no telemetry, advertising, or donation tracking. The browser stores only its volume and Exact-sync toggle preferences in `localStorage`, plus an ephemeral listener-slot ID in `sessionStorage` for the open tab; mute is never persisted. Volatile runtime state (leases, locks, capture metadata, short-lived caches) is kept in RAM under `/dev/shm/fpp-listenlive-<uid>` or `/run/user/<uid>/fpp-listenlive`; only durable duration metadata, settings, and logs are kept on disk.
- Auto capture uses only PipeWire/PulseAudio monitor sources or an ALSA loopback. Explicitly selecting a PulseAudio source or ALSA device in Config can capture a physical microphone or line-in input, so the plugin declares a microphone sensor (`stored: false`). Save validates explicit device names against devices detected on the host and rejects unknown names; every detected name (including ALSA names with `=`) can be saved, control/NUL bytes and overlong values are rejected, and `auto`/`default` remain valid if detection is momentarily unavailable.
- Up to four active listeners are allowed globally. Each page holds one slot shared by `/stream` and `/media` (released on pause/stop/page hide or a short inactivity lease); direct clients without a listener ID receive one slot per request. Stale listener leases expire after 45 seconds.
- There is no authentication beyond the FPP UI session. Do not expose the FPP UI (or this stream) to the public internet without a reverse proxy or VPN.
- FFmpeg commands are built with `escapeshellarg` and a fixed allow-list; user-controlled values (source, bitrate, device names) are validated server-side before use, including checking explicit PulseAudio/ALSA devices against detected hardware. Capture processes run in their own process group at low priority and are torn down by PGID with start-time verification.
- Media requests are confined to FPP's media tree; paths outside it are rejected, `.fseq` and other non-audio/video files are refused, and seek/range requests are bounded at the file duration.
- Plugin management and FPPD controls are handled by FPP's own UI (Plugin Manager / FPP Settings).

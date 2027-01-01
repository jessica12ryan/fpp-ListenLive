# <img src="icon.png" alt="icon" width="32" style="vertical-align: middle;"> Listen Live Plugin for FPP (fpp-ListenLive)

> **Hear your show in the FPP UI — frame-locked to FPP's clock with Web Audio when MultiSync is available, with a clearly labeled best-effort live-stream fallback.**

## What It Does

Listen Live lets you monitor your show from the FPP UI (Status/Control → Listen Live for the player, Content Setup → Listen Live for configuration), without extra hardware or an external server. Exact sync plays the current media file timed to FPP's clock; it does not prove audio is coming out of FPP.

- **Exact frame sync (primary path):** Web Audio is on by default on the first visit. The player reads FPP's native MultiSync clock, estimates its offset with a monotonic round-trip measurement (never by comparing browser and server wall clocks), and anchors a Web Audio timeline so each chunk's content time equals the FPP master position at the moment it is scheduled to sound. It fetches **multi-second raw PCM blocks** from `api/plugin/fpp-ListenLive/media?file=...&seek=...&duration=4&format=pcm` and slices them into 0.5 s `AudioBuffer`s in the browser — one ffmpeg process per block instead of per chunk. No MP3 encoder/decoder priming. About **0.5 s** of audible latency is queued (more when the tab is hidden); chunks may be *scheduled* further ahead to ride out slow fetches, but that prefetch depth never delays what you hear. Drift is measured against the master clock and corrected with small nudges or a hard resync; the live value is shown in `#ll_exact_status`.
- **MultiSync:** the native plugin hooks both **media** and **sequence** sync packets, so a playlist of `.fseq` sequences is timed from the same master clock as an MP3. Enable **MultiSync** in FPP Settings for exact timing across players and remotes. "Exact" is only claimed when the API reports `source: c++` and `confidence: exact`; otherwise the status is explicitly labeled **NOT frame-exact** even though audio keeps playing.
- **Automatic live-stream fallback:** if Web Audio cannot fetch or decode media blocks (for example, no media file or a decode failure), after repeated failures the player switches to `api/plugin/fpp-ListenLive/stream` (`audio/mpeg`), clearly labels it **best-effort / NOT frame-exact**, and retries exact sync slowly in the background. Failed exact requests use bounded timeouts and back off rather than repeating silently forever. That endpoint captures FPP's live audio output from the configured capture source (monitor/loopback by default; explicit PulseAudio/ALSA selections may target a physical input); it never streams media files or seeks within them. Browser buffering adds unmeasured latency, so it cannot be frame-locked to MultiSync.
- **FPP drives the transport:** `/sync` also carries a compact `transport` block from a cached fppd status read. Opening the page while a show is on air attempts to start automatically: Web Audio is tried first, then the native stream. If the browser blocks audible autoplay, a **Tap to start audio** button appears and stays visible until sound is actually audible (any first click on the page also works). An explicit Pause is in-memory only for the current page. When FPP pauses, playback stops and resumes when FPP resumes. Track/sequence changes bridge with the native stream and cut over once the clocks agree; when MultiSync is off, the player still changes tracks promptly using FPP's reported position and labels timing **NOT frame-exact**. Same-file repeats and seeks are followed within a second or two, and requests never seek past the end of the file. An ended playlist goes idle (with no background music) and the player clears its stream cleanly instead of reporting errors; a new playlist auto-starts again.
- **Listener limit:** up to four active listener pages (or direct clients such as VLC) can play at once. A page holds one global slot shared by its exact `/media` block fetches and `/stream` fallback; the slot is released on Pause, Stop, page hide/unload, after a short inactivity lease, or when FPP goes idle/paused. Direct clients that omit a listener ID receive a per-request slot. A fifth listener receives a clear "limit reached" message.
- Live status shows the current playlist, sequence/song, and elapsed time; the Listen page polls status every **1 s** (the exact clock polls `/sync` at 4 Hz independently).
- Volume is saved per browser in `localStorage`. **Mute is never persisted** — every page load starts unmuted. The native `<audio>` controls appear only for the native stream (Exact sync off, fallback, or blocked Web Audio); while Web Audio owns playback the native element is a hidden bridge and is parked, not muted.

## Requirements

- **FPP 10.x** (10.0–10.99 is the only supported range declared in `pluginInfo.json`).
- **ffmpeg** on the FPP host. It is declared as a dependency in `pluginInfo.json`, so FPP Plugin Manager installs it automatically. If it is missing, reinstall the plugin via FPP Plugin Manager to install the declared dependency.
- **MultiSync enabled** (FPP Settings → MultiSync) for exact frame sync across players/remotes. Without it the player still works using the PHP status-poll fallback.
- A capture backend for the live stream: PipeWire/PulseAudio monitor sources are preferred, or an ALSA loopback device (`snd-aloop`). Auto mode uses only monitors/loopbacks. Explicitly selecting PulseAudio or ALSA uses the source/device you choose, which may capture a physical microphone or line-in input. Save validates explicit device names against the devices detected on this host (every listed name can be saved, including ALSA names containing `=`, such as `hw:CARD=Loopback,DEV=0`); `auto`/`default` are always accepted, and an unrecognized explicit name is rejected with guidance to pick a device from Diagnostics.
- Volatile runtime state (listener leases, locks, capture process metadata, and short-lived status/transport/probe caches) lives in RAM under `/dev/shm/fpp-listenlive-<uid>` (or `/run/user/<uid>/fpp-listenlive`), not on the SD card. Duration metadata alone is cached in `plugindata/fpp-ListenLive`; if that directory is root-owned, the duration cache falls back to a writable sibling under `plugindata`, then a namespaced temp directory.
- A modern browser with Web Audio support, on the same LAN as FPP.

## Installation

1. In the FPP UI, go to **Content Setup → Plugin Manager**.
2. Find **Listen Live** in the available plugins list and click **Install**.
3. FPP runs the installer as root and installs declared dependencies (ffmpeg).

For development builds or installing from a local checkout, see [Development](#development). Do not paste repository/JSON URLs into Plugin Manager on a production FPP host; listing-policy installs use the Plugin Manager list.

## Usage

1. In FPP Settings → MultiSync, **enable MultiSync** if you want exact sync across players/remotes.
2. Start a playlist or schedule so audio is playing.
3. Open **Status/Control → Listen Live** for the player (or **Content Setup → Listen Live** for configuration). If FPP is already playing, playback starts automatically (click **Tap to start audio** if the browser blocks autoplay). Exact frame sync is on by default on the first visit.
4. The **Exact frame sync** checkbox on the Listen page turns Web Audio scheduling on or off. While it is active, `#ll_exact_status` shows the sync state and drift. If chunk playback fails a few times, the status text shows the best-effort / NOT frame-exact fallback label.
5. Adjust **Volume** with the slider — it is stored in `localStorage` per browser. **Mute is not stored**; every page load starts unmuted.
6. The header shows **● LIVE** while audio is streaming, and the **Now Playing** line shows the current media. Status is polled every **1 s**; the exact clock polls `/sync` independently at 4 Hz.

The raw stream can also be opened directly in VLC or another player:

```
http://<fpp-host>/api/plugin/fpp-ListenLive/stream
```

Treat this URL as best-effort monitoring: it is not frame-exact and has unmeasured browser/network buffering.

## Configuration

Open **Content Setup → Listen Live → Config**:

| Setting | Description |
|---------|-------------|
| **Enable Live Streaming** | Master on/off. When off, `/stream` and `/media` return HTTP 503. |
| **Audio Source** | `Auto`, `PulseAudio`, or `ALSA`. `Auto` uses only monitor/loopback sources (prefers the FPP PipeWire/Pulse monitor for the full show mix) and never physical inputs. Explicit PulseAudio/ALSA honors the entered source or device, which may be a microphone or line-in input. |
| **Pulse Source / ALSA Device** | `auto` / `default` is usually correct; override only with a source/device from the Diagnostics list. Save rejects names not detected on this host (and still accepts `auto`/`default` if detection is unavailable). Explicit selections may capture physical inputs. |
| **Bitrate / Sample Rate / Channels** | Defaults: `128k`, `44100 Hz`, stereo — a good quality/CPU balance. Lower the bitrate if CPU load is a problem. |

Click **Save Settings**, then **Test Capture** to verify that ffmpeg can open the selected source (a ~3-second low-priority, in-memory capture probe).

The **Exact frame sync** toggle lives on the **Listen** page, next to the player, not in Config.

## How It Works

```
Web Audio (exact, default)                      Raw stream (best-effort fallback)
--------------------------------                ------------------------------------
/sync -> native MultiSync media/sequence clock  /stream -> ffmpeg captures the
   |      master_seconds at response time                  FPP live audio output
   |      + RTT/2 (monotonic), no wall clocks              (monitor/loopback default)
   |                                                       |
/media?file=...&seek=...&duration=4&format=pcm           |
   |  Int16Array -> AudioBuffer (no decoding)              v
   v                                            audio/mpeg (live capture)
AudioBufferSourceNode at master-anchored time
   |  0.5 s audible latency, ~4-5 s prefetch; drift in #ll_exact_status
   v
Speakers / headphones
```

- The PHP `/sync` and `/clock` endpoints are wrappers around the native plugin routes (`/api/plugin-apis/ListenLive/sync` and `/api/plugin-apis/ListenLive/clock`). They prefer the native MultiSync clock and degrade to a PHP status-poll fallback (or PHP clocks) when the native library is unavailable. The wrapper re-anchors the snapshot to its response time exactly once; the browser adds only its measured RTT/2.
- Chunks are cut on demand from the media file inside FPP's media tree as raw signed 16-bit PCM (no encoder priming, so sample 0 is exactly the requested seek); media paths are validated so files outside that tree cannot be served.
- If Web Audio chunk fetch/decode fails repeatedly, playback switches to `/stream` and is labeled as best-effort, not frame-exact; the player keeps retrying exact sync slowly and does not leave stale LIVE state.
- `/sync` detects track changes, same-file repeats, seeks, and FPP pauses from fppd transport plus the native position epoch. `/media` bounds requests at the file duration (HTTP 204 for an empty PCM tail, 416 otherwise) and reports `X-Media-Duration` on PCM responses; decoded audio often ends 20–150 ms before the container duration, so an empty/short final block near the end is treated as natural EOF without clearing already-queued tail audio or counting a failure.
- BackgroundMusic and AfterHours are only probed when installed, with a shared short-TTL cache, so an idle FPP is not polled constantly by open pages. After Hours playback is recognized from `data.musicIsRunning` (and legacy playing flags), so pages auto-start and do not treat it as FPP idle.

See [apiDocs.json](apiDocs.json) for the native sync/clock route schemas.

## Privacy

Audio is captured on the FPP host and streamed to your browser **on your LAN**. The browser never requests camera or microphone permission, and no camera is used. Auto capture uses only PipeWire/PulseAudio monitor sources or an ALSA loopback. Explicitly selecting a PulseAudio source or ALSA device in Config can capture a physical microphone or line-in input, so the plugin declares microphone access with no storage. Captured audio is streamed only to browsers on your LAN and is never written to disk. The plugin has no telemetry, advertising, or donations, and sends nothing off-box itself (it only queries localhost FPP and optional plugin APIs). Exact sync streams media files from FPP's media tree only to browsers on your LAN; the live fallback captures FPP's audio output. Your browser keeps its volume and Exact-sync toggle preferences in `localStorage` (mute is never saved) and an ephemeral listener-slot ID in `sessionStorage` for the open tab. Volatile runtime state is kept in RAM; durable duration metadata, settings, and logs stay on the FPP host.

## API Endpoints

All endpoints are under `api/plugin/fpp-ListenLive/`:

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `status` | Plugin settings, FPP status, capture detection, timing |
| GET | `diagnostics` | ffmpeg / audio device checks and candidate capture commands |
| GET | `nowplaying` | Raw `/api/fppd/status` proxy |
| GET | `stream` | Best-effort live MP3 fallback capture stream (not frame-exact) |
| GET | `media?file=...&seek=...&duration=...&format=pcm` | Raw PCM block for Web Audio exact scheduling (also supports MP3/Range) |
| GET | `sync` | PHP wrapper for the native MultiSync clock / status-poll fallback |
| GET | `clock` | PHP wrapper for the native monotonic/wall clock |
| GET | `icon` | Serves the bundled `icon.png` (used by the menu entry) |
| POST | `save` | Save configuration (validates explicit capture devices against detected hardware) |
| POST | `test` | Short in-memory ffmpeg capture probe (Test Capture) |
| POST | `listener` | Heartbeat/release this page's shared listener slot (`listener=<id>&action=heartbeat|release`) |
| GET | `logs` | Last 100 plugin log lines |

`/stream` and `/media` accept an optional `listener=<id>` query parameter so all requests from one page share a single listener slot. Requests without it get a per-request slot. When the four-listener limit is reached, the endpoints return HTTP 503 with an explanatory JSON error.

Use FPP's Plugin Manager for plugin management and FPP's own UI for FPPD controls.

## Development

### Development install build

These steps are for developers testing their own checkout, not for listed-plugin users:

```bash
cd /home/fpp/media/plugins
git clone https://github.com/jessica12ryan/fpp-ListenLive.git fpp-ListenLive
bash fpp-ListenLive/scripts/fpp_install.sh
```

For a local build, you can also add the plugin's `pluginInfo.json` URL (for example `https://raw.githubusercontent.com/jessica12ryan/fpp-ListenLive/<branch>/pluginInfo.json`) through Plugin Manager's developer install field if your FPP version exposes one. Do **not** use `sudo`: FPP runs its plugin installer as root already. If you install by hand over SSH, run the installer while logged in as root.

See [CONTRIBUTING.md](CONTRIBUTING.md) for the full host-side check list (`php -l`, `test/timing_test.php`, `test/glue_runtime_test.php`, `test/exact_audio_test.js`, `scripts/lint_glue.py`, and JSON validation), the fpp-tests web suite (Docker required), and the native build.

## Troubleshooting

- **Not frame-exact / players or remotes drift:** enable MultiSync in FPP Settings → MultiSync and check `#ll_exact_status` on the Listen page; `source: fallback` means the PHP status poll is in use.
- **"best-effort / NOT frame-exact" label:** Web Audio could not fetch/decode media chunks; the raw `/stream` fallback is active. Check that media is actually playing and that the media file can be decoded.
- **No audio / stream error:** confirm a playlist is playing, verify ffmpeg capture with **Config → Test Capture**, and check **Status → Diagnostics** for capture devices.
- **Choppy audio:** confirm `#ll_exact_status` says `exact` and MultiSync is enabled; the exact PCM path does not use the bitrate setting. Bitrate/channel changes only affect the live MP3 stream. Check FPP CPU load if that path is active.
- **Logs:** `tail -50 <mediadir>/logs/plugin-fpp-ListenLive.log` (default: `/home/fpp/media/logs/plugin-fpp-ListenLive.log`).

## License

MIT — see [LICENSE.md](LICENSE.md). FPP is © Falcon Christmas. This plugin is not affiliated with or endorsed by the Falcon Christmas project.

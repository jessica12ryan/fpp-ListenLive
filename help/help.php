<h3>Listen Live — Help &amp; Usage Guide</h3>
<p>This is the browsable help index for the plugin (also reachable via the <b>Help</b> tab). Press <b>F1</b> on any plugin page to see page-specific help for that page — the same content appears in the F1 modal.</p>

<h4>What This Plugin Does</h4>
<p><b>Listen Live</b> lets you hear your show's audio directly in the FPP web UI. Its primary path is Web Audio <b>Exact frame sync</b>: FPP's native MultiSync media/sequence clock is estimated with a monotonic round-trip measurement (never a wall-clock difference), and multi-second raw-PCM blocks are sliced into 0.5 s AudioBuffers and scheduled sample-accurately with ~0.5 s audible latency plus a deeper prefetch. Enable <b>MultiSync</b> in FPP Settings → MultiSync for exact timing across players and remotes. If blocks cannot be fetched/decoded, playback falls back to the live MP3 stream (configured capture source; monitor/loopback by default), clearly labeled <b>best-effort / NOT frame-exact</b>.</p>

<h4>Quick Start</h4>
<ol>
    <li>Install from <b>Content Setup → Plugin Manager</b> by finding <b>Listen Live</b> in the available plugins list.</li>
    <li>Enable <b>MultiSync</b> in FPP Settings → MultiSync for exact sync across players/remotes.</li>
    <li>Open <b>Status/Control → Listen Live</b> for the player (or <b>Content Setup → Listen Live</b> for Config).</li>
    <li>Start a playlist/schedule so audio is playing.</li>
    <li>Playback starts automatically when FPP is playing (tap <b>Tap to start audio</b> if blocked). Exact frame sync is on by default on the first visit; the status beside the player shows sync state and drift.</li>
    <li>Adjust <b>Volume</b> — stored per browser in <code>localStorage</code>. Mute is never persisted; each page load starts unmuted.</li>
</ol>

<h4>Tabs</h4>
<ul>
    <li><b>Listen</b> — Player, timing bar, volume, Exact sync toggle, and stream diagnostics. Press <b>F1</b> for player help.</li>
    <li><b>Status</b> — Live config, FPP playback state, and capture diagnostics. Refreshes every 5 s. Press <b>F1</b> for status help.</li>
    <li><b>Config</b> — Capture/encoding settings with <b>?</b> icons. Press <b>F1</b> for field-by-field help.</li>
    <li><b>Logs</b> — Tail of <code>plugin-fpp-ListenLive.log</code>. Press <b>F1</b> for log help.</li>
    <li><b>Developer</b> (Developer UI Level) — Diagnostics.</li>
    <li><b>Help</b> — This page.</li>
    <li><b>About</b> — Features, privacy, and links. Press <b>F1</b> for about help.</li>
</ul>

<h4>How It Works</h4>
<p>The Listen page reads <code>api/plugin/fpp-ListenLive/sync</code> (a PHP wrapper around the native MultiSync clock at <code>/api/plugin-apis/ListenLive/sync</code>, with a PHP status-poll fallback), fetches raw PCM blocks from <code>api/plugin/fpp-ListenLive/media?file=...&amp;seek=...&amp;duration=4&amp;format=pcm</code>, slices them into 0.5 s AudioBuffers, and schedules them with Web Audio. A decoded tail that ends slightly before the reported duration is treated as natural EOF (queued tail audio is kept), and BackgroundMusic/AfterHours playback (including After Hours <code>data.musicIsRunning</code>) is recognized for auto-start. If block playback fails repeatedly, it switches to <code>api/plugin/fpp-ListenLive/stream</code>, which captures FPP's live audio output (the best-effort live fallback), with unmeasured browser buffering, so it is not frame-locked.</p>

<h4>Requirements</h4>
<ul>
    <li>FPP 10.x; MultiSync enabled for exact timing; a modern Web Audio browser on the same LAN.</li>
    <li><b>FFmpeg</b> on the FPP host — declared as a dependency in <code>pluginInfo.json</code> and installed by FPP 10's Plugin Manager. If missing, reinstall the plugin via Plugin Manager (or install ffmpeg on the host).</li>
    <li>For the live stream: a PipeWire/PulseAudio monitor or ALSA loopback source. Auto mode excludes physical inputs; explicit PulseAudio/ALSA selection may target a microphone or line-in input.</li>
</ul>

<h4>Troubleshooting</h4>
<ul>
    <li><b>Not frame-exact:</b> enable MultiSync and check <code>#ll_exact_status</code> on the Listen page; <code>source: fallback</code> means the PHP status poll is in use; the status text is then labeled <b>NOT frame-exact</b>.</li>
    <li><b>"best-effort / NOT frame-exact" label:</b> chunk fetch/decode failed repeatedly; ensure media is playing, then press <b>↻ Reconnect</b>.</li>
    <li><b>No audio:</b> check <b>Status → Diagnostics</b>, run <b>Config → Test Capture</b>, confirm a playlist is playing, and inspect <code>tail -50 &lt;mediadir&gt;/logs/plugin-fpp-ListenLive.log</code>. A fifth listener receives a "limit reached" message; close another Listen Live tab or direct stream client.</li>
    <li><b>Choppy:</b> confirm <code>#ll_exact_status</code> says <code>exact</code> and MultiSync is enabled. Bitrate changes affect only the fallback stream; check FPP CPU load if that path is active. Exact sync retries slowly after failures and labels the live fallback <b>best-effort / NOT frame-exact</b>.</li>
</ul>

<h4>Privacy</h4>
<p>Audio is captured on the FPP host and streamed to your browser on the LAN. The browser never requests camera or microphone permission, and no camera is used. Auto capture uses only a PipeWire/PulseAudio monitor or an ALSA loopback; explicitly selecting PulseAudio/ALSA in Config can capture a physical microphone or line-in input, so the plugin declares microphone access with no storage. Save validates explicit device names against detected hardware. Captured audio is streamed only to browsers on your LAN and is never written to disk. The plugin has no telemetry, advertising, or donations and sends nothing off-box itself (only localhost FPP and optional plugin APIs are queried). Exact sync streams media files from FPP's media tree to browsers on your LAN; the live fallback captures FPP's audio output. Volatile runtime state lives in RAM; duration metadata, settings, and logs stay on the FPP host. Your browser stores volume and Exact-sync preferences in localStorage, plus an ephemeral listener-slot ID in sessionStorage; mute is never saved.</p>

<p>Press <b>F1</b> again to close. Each page's <b>?</b> icons give field-level help; F1 gives page-level help.</p>

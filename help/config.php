<h3>Listen Live — Configuration</h3>
<p>Tune how FPP's audio is captured and encoded. Settings are stored in FPP's plugin configuration and apply to the live MP3 stream right away; no FPPD restart is needed. The exact Web Audio path uses raw PCM at 44.1 kHz stereo and is not affected by these encoding settings. The <b>Exact frame sync</b> toggle is on the <b>Listen</b> page, next to the player. After saving, use <b>Test Capture</b> to verify FFmpeg can open the source.</p>

<h4>Fields (each value has ? help to its right, matching FPP Settings)</h4>
<ul>
    <li><b>Enable Live Streaming</b> (checkbox) — Master on/off. When disabled, <code>api/plugin/fpp-ListenLive/stream</code> and <code>/media</code> return HTTP 503.</li>
    <li><b>Audio Source</b> (select) — How the live MP3 stream obtains audio. <b>Auto</b> (recommended) uses only monitor/loopback sources: PipeWire/PulseAudio monitor first, then ALSA loopback. Choose <b>PulseAudio</b> or <b>ALSA</b> to force a backend and honor the source/device below — those explicit choices can capture a physical microphone or line-in input. This does not affect the exact Web Audio path.</li>
    <li><b>Pulse Source</b> (text) — PipeWire/PulseAudio source to capture. Use <code>auto</code> with Auto mode to select only monitors (prefers the FPP group monitor, which carries the full show mix). Entering a specific source with PulseAudio mode selects it explicitly and may capture a physical mic or line input. Save validates an explicit name against the sources detected on this host and rejects unknown names; <code>auto</code> always remains valid. Detected sources are listed below the form.</li>
    <li><b>ALSA Device</b> (text) — ALSA capture device. Auto mode uses ALSA loopback only (<code>hw:Loopback,1,0</code>). Explicit ALSA mode honors this device, e.g. <code>default</code>, <code>hw:0,0</code>, <code>plughw:0,0</code>, or <code>hw:CARD=Loopback,DEV=0</code>, which may be a physical microphone or line input. Save validates an explicit device against the devices detected on this host and accepts every detected name (including names containing <code>=</code>); <code>default</code> remains valid even if detection is unavailable. Detected devices are listed below.</li>
    <li><b>Bitrate</b> (select) — MP3 encoding bitrate for the live stream only. Higher = better quality but more CPU/bandwidth; <code>128k</code> is the default. The exact PCM path ignores this setting.</li>
    <li><b>Sample Rate</b> (select) — Audio sample rate; <code>44100 Hz</code> matches most media. Use <code>48000 Hz</code> for 48 kHz media or <code>22050 Hz</code> for low bandwidth.</li>
    <li><b>Channels</b> (select) — <b>Stereo (2)</b> preserves left/right; <b>Mono (1)</b> halves bandwidth.</li>
</ul>

<h4>Actions</h4>
<ul>
    <li><b>Save Settings</b> — Writes the configuration via <code>api/plugin/fpp-ListenLive/save</code>. Shows "Saved!" or an error.</li>
    <li><b>Test Capture</b> — POSTs to <code>api/plugin/fpp-ListenLive/test</code>, which runs a ~3-second low-priority, in-memory ffmpeg probe to verify the selected source and reports FFmpeg, capture backends, FPPD reachability, and detected media (display only).</li>
</ul>

<h4>Exact sync, the raw stream, and listener limit</h4>
<p>Enable <b>MultiSync</b> in FPP Settings → MultiSync for exact timing across players and remotes. The Listen page fetches multi-second raw PCM blocks and slices them into 0.5 s AudioBuffers scheduled with Web Audio; if that fails repeatedly it falls back to the live <code>audio/mpeg</code> stream, clearly labeled <b>best-effort / NOT frame-exact</b>, while retrying exact sync slowly. When FPP pauses, playback stops and resumes when FPP resumes. Decoded audio can end shortly before the reported file duration; an empty or short final PCM block is treated as natural EOF and already-queued audio is allowed to finish. After Hours playback reported via <code>data.musicIsRunning</code> is recognized so pages auto-start and do not report FPP idle. Up to 4 active listeners are allowed globally; a page shares one slot across exact <code>/media</code> fetches and <code>/stream</code>, released on pause/stop/page close or after a short inactivity lease. Audio and media are streamed on the LAN only and are never stored. The live fallback captures audio on the FPP host; exact sync streams FPP's current media file. The plugin sends nothing off-box itself; only localhost FPP/plugin APIs are queried. Volatile runtime state is kept in RAM, not on the SD card.</p>

<p>Press <b>F1</b> again to close. See also the tabs <b>Listen</b> (player), <b>Status</b> (live diagnostics), and <b>Help</b> for the full guide.</p>

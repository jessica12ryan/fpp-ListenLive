<h3>Listen Live — Status</h3>
<p>Live overview of the plugin's configuration, FPP playback state, and capture diagnostics. This tab refreshes every 5 seconds (the Listen page polls playback status every 1 s; the exact clock polls <code>/sync</code> at 4 Hz). All values have <span style="display:inline-block; vertical-align:middle;"><img src="images/redesign/help-icon.svg" class="icon-help" alt="help" style="width:16px;height:16px;"></span> help to the right of the field.</p>

<h4>Status Table (top fieldset)</h4>
<ul>
    <li><b>Plugin Enabled</b> — Master on/off from Config. <b>Yes</b> (green) or <b>No</b> (red). When <b>No</b>, <code>/stream</code> and <code>/media</code> return HTTP 503.</li>
    <li><b>Audio Source</b> — Configured live-capture backend: <code>auto</code>, <code>pulse</code>, or <code>alsa</code>. Auto uses monitors/loopbacks only; explicit PulseAudio/ALSA may target a physical input. Does not affect exact Web Audio playback.</li>
    <li><b>Bitrate</b> — Encoding as <code>128k / 44100 Hz / Stereo</code>, from Config.</li>
    <li><b>FPP Status</b> — Playback state from <code>/api/fppd/status</code> (<code>status_name</code> or <code>status</code>): <code>playing</code>, <code>paused</code>, <code>idle</code>, <code>stopped</code>, or <code>unreachable</code>. A paused FPP is shown as paused, not idle.</li>
    <li><b>Current Playlist / Sequence / Song</b> — Names from FPP status; exact sync plays the current media file timed to FPP's clock, while the live fallback captures FPP's audio output.</li>
    <li><b>Elapsed</b> — Playback position from FPP status with total duration and remaining time when known; used by the Listen page progress bar and chunk scheduling.</li>
    <li><b>Detected media (display only)</b> — Media found when FPP is idle (e.g. from BackgroundMusic or AfterHours); informational only.</li>
    <li><b>BackgroundMusic / AfterHours</b> — Whether those optional plugins are installed and responding. Probing is skipped when they are not installed and cached briefly when installed, so an idle FPP is not polled heavily. Their audio appears in the live fallback capture when routed through the FPP mix.</li>
    <li><b>Stream URL</b> — Best-effort live fallback endpoint <code>api/plugin/fpp-ListenLive/stream</code> with a <b>Test</b> link. It captures FPP's audio output from the configured capture source, is not frame-exact; the Listen page uses Web Audio exact scheduling with <code>/media</code> PCM chunks first.</li>
</ul>

<h4>Diagnostics Table (bottom fieldset)</h4>
<ul>
    <li><b>FFmpeg</b> — Whether the <code>ffmpeg</code> binary was found, its path, and capture backend support. Required for live fallback capture and for exact-sync PCM chunk transcodes.</li>
    <li><b>PipeWire / PulseAudio</b> — Availability and detected sources; the FPP 10 group monitor carries the full show mix and is preferred for Auto capture.</li>
    <li><b>ALSA</b> — Availability and devices (<code>default, hw:0,0, plughw:0,0 …</code>). Auto mode uses ALSA loopback only; explicit ALSA selection may use a physical input.</li>
    <li><b>Detected media (display only)</b> — Media reported by FPP status, BackgroundMusic, or AfterHours plus <code>(found)</code>, <code>(stream URL)</code>, or <code>(not found)</code>. Display/diagnostics only; exact sync plays FPP's current media file when available, and the live fallback captures FPP's audio output. If Web Audio chunk playback fails repeatedly, the player switches to the live stream and labels it <b>best-effort / NOT frame-exact</b>.</li>
    <li><b>BackgroundMusic / AfterHours</b> (diagnostics) — Whether each plugin responded to its own status API. Green = responding.</li>
</ul>

<p><b>Actions:</b> <b>▶ Listen Now</b> and <b>Configure</b> navigate to those tabs. <b>↻ Refresh</b> re-polls <code>api/plugin/fpp-ListenLive/status</code> and <code>diagnostics</code>. If timing is not exact, enable MultiSync in FPP Settings → MultiSync and check <code>#ll_exact_status</code> on the Listen page; log details are in <code>&lt;mediadir&gt;/logs/plugin-fpp-ListenLive.log</code>.</p>
<p>Press <b>F1</b> again to close. The <b>Config</b> tab's ? icons describe how to change each setting.</p>

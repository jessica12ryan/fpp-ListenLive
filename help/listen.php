<h3>Listen Live — Listen</h3>
<p>Play FPP's audio in your browser. If a show is already on air when you open the page, playback starts automatically; if your browser blocks autoplay, tap the <b>Tap to start audio</b> button that appears and stays visible until sound is audible. An explicit Pause applies only to the current page load. When FPP pauses, playback stops and resumes when FPP resumes.</p>
<p>The primary path is Web Audio <b>Exact frame sync</b>: multi-second raw-PCM blocks are sliced into 0.5 s AudioBuffers and scheduled sample-accurately against FPP's native MultiSync clock. Audible latency is ~0.5 s; a deeper prefetch keeps audio playing through slow fetches without delaying what you hear. If block fetch/decode fails repeatedly, the player shows the failure, backs off, switches to the MP3 fallback stream labeled <b>best-effort / NOT frame-exact</b>, and retries exact sync slowly — browser buffering adds unmeasured latency, so the fallback cannot be frame-locked to MultiSync. Requests are bounded at the media duration; decoded audio often ends slightly early, so an empty/short final block is treated as natural EOF without clearing queued tail audio or counting a failure, and same-file repeats and seeks are followed within a second or two.</p>
<p>BackgroundMusic and AfterHours playback is recognized (including After Hours <code>data.musicIsRunning</code>), so the page can auto-start and is not stopped as “FPP is idle” while those plugins are playing.</p>

When FPP finishes and no background music is playing, the player stops cleanly; starting a new playlist resumes automatically. Track changes bridge with the native stream and cut over promptly using FPP's reported position (labeled NOT frame-exact when MultiSync is off). Up to four active listeners can play at once; each page holds one slot shared across exact <code>/media</code> and <code>/stream</code>, released on Pause/Stop/page close/idle or after a short inactivity lease.

<h4>Player</h4>
<ul>
    <li><b>Idle / Live badge</b> — <b>● LIVE</b> (red, pulsing) means audio is streaming. <b>Idle</b> (grey) means no stream. <b>Warn</b> (amber) indicates an error — see the status text.</li>
    <li><b>Now Playing</b> — Current media from <code>/api/fppd/status</code> (<code>current_song</code> or <code>current_sequence</code>). Shows "Nothing playing — FPP is idle" when no media is active; status is polled every 1 s (the exact clock polls <code>/sync</code> at 4 Hz).</li>
    <li><b>Wave animation</b> — Visual feedback that the page is live. Animated while playing, paused when stopped.</li>
    <li><b>&lt;audio&gt; element</b> — Native HTML5 controls for the best-effort live stream. They are shown when Exact sync is off, when it has fallen back, or when the browser blocks Web Audio; while Web Audio exact sync owns playback the native element is used only as a hidden startup/track bridge, so the visible player is never left muted. <b>Mute</b> is always your explicit choice.</li>
    <li><b>Timing bar</b> — Shows elapsed / duration and remaining time. Duration comes from FPP status or BackgroundMusic track length.</li>
</ul>

<h4>Controls</h4>
<ul>
    <li><b>▶ Play / ❚❚ Pause</b> — Starts playback; explicit Play opens a fresh stream even after a failure. With Exact sync active this anchors the Web Audio schedule to the FPP clock.</li>
    <li><b>■ Stop</b> — Stops playback, clears the source, resets the badge to <b>Stopped</b>, and hides the timing bar.</li>
    <li><b>↻ Reconnect</b> — Forces a fresh connection and re-syncs the audio graph — useful after a network drop or when recovering from a fallback. Normal track changes are handled automatically.</li>
    <li><b>Volume slider</b> — Sets volume 0–100%. Stored per browser in <code>localStorage</code> (<code>fpp-ListenLive-volume</code>).</li>
    <li><b>Mute / Unmute</b> — Mutes output but is <b>never persisted</b>: every page load starts unmuted.</li>
    <li><b>Exact frame sync</b> (checkbox) — Web Audio chunk scheduling, <b>on by default on the first visit</b>. Needs MultiSync enabled (FPP Settings → MultiSync) for exact timing across players/remotes. The status text <code>#ll_exact_status</code> shows <code>source</code>, RTT, prefetch, measured drift, and the <code>rs</code>/<code>n</code>/<code>ca</code>/<code>late</code> counters. "Exact" is shown only when the native clock is in use; otherwise it is labeled <b>NOT frame-exact</b>. Unchecking it immediately starts the best-effort native stream, even if the stream previously failed; re-checking resets fallback and tries Web Audio from the current position.</li>
</ul>

<h4>Status Grid (read-only info)</h4>
<ul>
    <li><b>Source</b> — Configured live-capture source (<code>auto</code>, <code>pulse</code>, <code>alsa</code>); it does not affect exact Web Audio playback. Auto uses monitors/loopbacks only; explicit PulseAudio/ALSA may target a physical input.</li>
    <li><b>Bitrate</b> — Encoding setting (<code>128k / 44100 Hz / Stereo</code>, etc.) from Config.</li>
    <li><b>Elapsed</b> — Playback position from FPP status (with total/remaining when known); paused FPP is shown as paused rather than idle.</li>
    <li><b>Playlist / Sequence</b> — Current playlist and sequence names from FPP status.</li>
</ul>

<h4>Stream Info (diagnostics table)</h4>
<ul>
    <li><b>FFmpeg</b> — Whether FFmpeg was found and its path, plus capture backend support.</li>
    <li><b>PipeWire / PulseAudio / ALSA</b> — Availability and detected sources/devices; the FPP group monitor is preferred for full-show capture.</li>
    <li><b>Detected media</b> — Media found when FPP is idle; display only.</li>
    <li><b>BackgroundMusic / AfterHours</b> — Whether those optional plugins are responding.</li>
    <li><b>Stream URL</b> — <code>api/plugin/fpp-ListenLive/stream</code> with an "Open directly" link. This raw stream is best-effort, not frame-exact.</li>
</ul>

<p><b>Tip:</b> Keep this tab open on the same LAN as FPP. For exact timing, enable MultiSync, watch <code>#ll_exact_status</code>, and if you see the best-effort / NOT frame-exact label, verify media is playing and run <b>Test Capture</b> on the <b>Config</b> tab. Logs: <code>&lt;mediadir&gt;/logs/plugin-fpp-ListenLive.log</code>.</p>
<p>Press <b>F1</b> again to close this help. The detailed guide is also on the <b>Help</b> tab.</p>

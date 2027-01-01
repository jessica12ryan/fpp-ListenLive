<?php
/**
 * #############################################################
 * ## Listen Live Plugin for FPP (fpp-ListenLive)             ##
 * ## Author: jessica12ryan                                   ##
 * ## URL: https://github.com/jessica12ryan/fpp-ListenLive    ##
 * #############################################################
 * ## help.php                                                ##
 * #############################################################
 */
$uiLevel = (int)($settings['uiLevel'] ?? 0);
$showLogsTab = $uiLevel >= 1;
$showDevTab = $uiLevel >= 3;
?>
<style>
.tab-bar { display: flex; flex-wrap: wrap; gap: 0; margin-bottom: 12px; border-bottom: 2px solid var(--bs-border-color); }
.tab-bar a { display: block; padding: 8px 18px; text-decoration: none; color: var(--bs-body-color); background: var(--bs-tertiary-bg); border: 1px solid var(--bs-border-color); border-bottom: none; border-radius: 4px 4px 0 0; margin-bottom: -2px; margin-right: 3px; font-size: 14px; }
.tab-bar a.active { background: var(--bs-body-bg); color: var(--bs-body-color); border-color: var(--bs-border-color); border-bottom-color: var(--bs-body-bg); font-weight: 600; }
.tab-bar a:hover:not(.active) { background: var(--bs-secondary-bg); }
</style>

<?php include __DIR__ . '/tabs.inc'; ?>

<div style="margin:0 auto;">
    <fieldset class="border p-3">
        <legend>Listen Live — Help &amp; Usage Guide</legend>
        <div class="p-3">

            <h3>What This Plugin Does</h3>
            <p>
                <b>Listen Live</b> lets you hear your show's audio directly in the FPP web UI. Its primary playback path is
                <b>Web Audio "Exact frame sync"</b>: FPP's native MultiSync clock is anchored with a monotonic RTT
                measurement (never a wall-clock difference); multi-second raw-PCM blocks are sliced into 0.5 s AudioBuffers and scheduled sample-accurately.
                Audible latency is about 0.5 seconds; additional prefetch keeps the queue full without delaying what you hear.
                Enable <b>MultiSync</b> (FPP Settings → MultiSync) for exact timing across players and remotes.
            </p>
            <p>
                If blocks cannot be fetched or decoded, the player falls back after repeated failures to the live MP3 stream
                (<code>audio/mpeg</code>), which captures FPP's live audio output from the configured capture source (monitor/loopback by default). That path is clearly labeled
                <b>best-effort / NOT frame-exact</b>: browser buffering adds unmeasured latency, so it cannot be
                frame-locked to MultiSync.
            </p>

            <hr>

            <h3>Quick Start</h3>
            <ol>
                <li>Install the plugin from <b>Content Setup → Plugin Manager</b> by finding <b>Listen Live</b> in the available plugins list.</li>
                <li>Enable <b>MultiSync</b> under FPP Settings → MultiSync if you want exact sync across players/remotes.</li>
                <li>Open <b>Status/Control → Listen Live</b> for the player (or <b>Content Setup → Listen Live</b> for Config).</li>
                <li>Start a playlist / schedule so audio is playing (or let BackgroundMusic / After Hours play).</li>
                <li>Playback starts automatically when FPP is playing (tap <b>Tap to start audio</b> if the browser blocks autoplay; the prompt stays visible until sound is audible). Exact frame sync is on by default on your first visit; the status beside the player shows sync state and drift. When FPP pauses, playback stops and resumes when FPP resumes.</li>
                <li>Adjust <b>Volume</b> with the slider. It is remembered per browser in <code>localStorage</code>; <b>mute is never remembered</b> — every page load starts unmuted. Up to four active listeners can play at once; a page shares one slot across exact <code>/media</code> chunks and <code>/stream</code>.</li>
            </ol>

            <hr>

            <h3>Configuration</h3>
            <p>Open the <b>Config</b> tab to tune capture and encoding:</p>
            <ul>
                <li><b>Enable Live Streaming</b> — turn the stream on/off. When off, <code>/stream</code> and <code>/media</code> return HTTP 503.</li>
                <li><b>Audio Source</b> — <code>Auto</code> (default) uses only PipeWire/PulseAudio monitor sources or ALSA loopback; <code>PulseAudio</code> or <code>ALSA</code> uses the source/device entered below, which may be a physical microphone or line-in input. These options affect the live MP3 stream, not the exact Web Audio path.</li>
                <li><b>Pulse Source / ALSA Device</b> — leave as <code>auto</code>/<code>default</code> unless you know the exact source or device name; explicit selections can target a physical input. Save validates explicit names against the devices detected on this host and rejects unknown names; every detected name (including ALSA names containing <code>=</code>, such as <code>hw:CARD=Loopback,DEV=0</code>) can be saved, and <code>auto</code>/<code>default</code> remain valid if detection is unavailable.</li>
                <li><b>Bitrate / Sample Rate / Channels</b> — defaults <code>128k / 44100 Hz / Stereo</code> balance quality and CPU.</li>
            </ul>
            <p>Click <b>Save Settings</b>, then <b>Test Capture</b> to verify FFmpeg can open the chosen source (a ~3-second low-priority, in-memory probe). The <b>Exact frame sync</b> toggle is on the <b>Listen</b> page next to the player.</p>

            <hr>

            <h3>How It Works</h3>
            <p>
                The Listen page reads <code>api/plugin/fpp-ListenLive/sync</code>, a PHP wrapper around the native
                MultiSync clock (<code>/api/plugin-apis/ListenLive/sync</code>). It anchors <code>master_seconds</code> with a monotonic
                RTT measurement — never a browser/server wall-clock difference — fetches raw PCM blocks from
                <code>api/plugin/fpp-ListenLive/media?file=...&amp;seek=...&amp;duration=4&amp;format=pcm</code>, slices them into 0.5 s AudioBuffers, and
                starts each <code>AudioBufferSourceNode</code> at the sample-accurate scheduled time. Audible latency is ~0.5 s while
                several seconds are prefetched; drift, RTT, and catch-up counters appear in <code>#ll_exact_status</code>.
            </p>
            <p>
                If the native sync library or MultiSync is unavailable, a PHP status-poll fallback keeps playback working but is
                labeled not frame-exact; track changes still follow FPP's reported position promptly. If Web Audio cannot fetch/decode
                blocks (no media file, decode failures), after repeated failures the player switches to
                <code>api/plugin/fpp-ListenLive/stream</code>, which captures live audio (PipeWire/PulseAudio monitor or ALSA loopback
                by default, or the explicitly selected device) as MP3, shows what went wrong, retries exact sync slowly, and labels the
                live stream <b>best-effort / NOT frame-exact</b> because browser buffering adds unmeasured latency. Requests never seek
                past the end of a repeated song; an empty/short decoded final block near the end is treated as natural EOF and
                already-queued tail audio is kept, while same-file repeats and seeks are followed within a second or two. When FPP pauses,
                playback stops and resumes when FPP resumes. Up to four active listeners can play at once (one slot per page shared by
                <code>/media</code> and <code>/stream</code>; direct clients like VLC get a per-request slot). Volatile runtime state is
                kept in RAM rather than on the SD card.
            </p>

            <hr>

            <h3>Requirements</h3>
            <ul>
                <li>FPP 10.x.</li>
                <li><b>FFmpeg</b> on the FPP host — declared as a dependency in <code>pluginInfo.json</code> and installed by FPP 10's Plugin Manager. If missing, reinstall the plugin via Plugin Manager (or install ffmpeg on the host).</li>
                <li><b>MultiSync</b> enabled in FPP Settings → MultiSync for exact timing across players/remotes; a PHP status-poll fallback is used otherwise.</li>
                <li>For the live stream: a PipeWire/PulseAudio monitor or ALSA loopback source. Auto mode excludes physical inputs; explicitly choosing PulseAudio/ALSA can target a microphone or line-in input.</li>
                <li>A modern browser with Web Audio, on the same LAN as FPP.</li>
            </ul>

            <hr>

            <h3>Troubleshooting</h3>

            <h4>Not frame-exact / drift between players</h4>
            <ul>
                <li>Enable <b>MultiSync</b> in FPP Settings → MultiSync; check <code>#ll_exact_status</code> beside the player.</li>
                <li><code>source: fallback</code> means the PHP status poll is in use rather than the native clock.</li>
            </ul>

            <h4>"best-effort / NOT frame-exact" label</h4>
            <ul>
                <li>Web Audio could not fetch/decode media chunks; the raw live stream is now active. Ensure media is playing and the media file is decodable, then press <b>↻ Reconnect</b>.</li>
            </ul>

            <h4>No audio / Stream error</h4>
            <ul>
                <li>Check <b>Status → Diagnostics</b>: is FFmpeg found? Is a capture source detected?</li>
                <li>Click <b>Test Capture</b> in Config — it probes whether FFmpeg can open the selected source.</li>
                <li>Ensure a playlist is actually <b>playing</b> (FPP Status/Control page). No media = no chunks to schedule.</li>
                <li>Check the plugin log: <code>tail -50 &lt;mediadir&gt;/logs/plugin-fpp-ListenLive.log</code>.</li>
            </ul>

            <h4>Choppy or stuttering</h4>
            <ul>
                <li>Confirm <code>#ll_exact_status</code> says <code>exact</code> and MultiSync is enabled; the exact PCM path does not use the bitrate setting.</li>
                <li>Bitrate/channel changes affect only the best-effort fallback stream. Check FPP CPU (Status page) if that path is active.</li>
            </ul>

            <h4>Stream URL for external players</h4>
            <p>You can open the raw stream in VLC: <code>http://&lt;fpp-host&gt;/api/plugin/fpp-ListenLive/stream</code>. Remember: best-effort monitoring, not frame-locked.</p>

            <h4>Privacy</h4>
            <p>Audio is captured on the FPP host and streamed to your browser on the LAN. The browser never requests camera or microphone permission, and no camera is used. Auto capture uses only a PipeWire/PulseAudio monitor or an ALSA loopback; explicitly selecting PulseAudio/ALSA in Config can capture a physical microphone or line-in input, so the plugin declares microphone access with no storage. Save validates explicit device names against detected hardware. Captured audio is streamed only to browsers on your LAN and is never written to disk. The plugin has no telemetry, advertising, or donations and sends nothing off-box itself (only localhost FPP and optional plugin APIs are queried). Exact sync streams media files from FPP's media tree to browsers on your LAN; the live fallback captures FPP's audio output. Volatile runtime state lives in RAM; duration metadata, settings, and logs stay on the FPP host. Your browser stores volume and Exact-sync preferences in localStorage, plus an ephemeral listener-slot ID in sessionStorage; mute is never saved.</p>

            <hr>

            <h3>Links</h3>
            <p>
                <a href="https://github.com/jessica12ryan/fpp-ListenLive" target="_blank">GitHub Repository</a><br>
                <a href="https://github.com/jessica12ryan/fpp-ListenLive/issues" target="_blank">Issue Tracker</a>
            </p>
        </div>
    </fieldset>
</div>

<?php include __DIR__ . '/footer.inc'; ?>

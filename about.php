<?php
/**
 * #############################################################
 * ## Listen Live Plugin for FPP (fpp-ListenLive)             ##
 * ## Author: jessica12ryan                                   ##
 * ## URL: https://github.com/jessica12ryan/fpp-ListenLive    ##
 * #############################################################
 * ## about.php                                               ##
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

<div style="margin:0 auto;"> <br />
    <fieldset class="border p-3">
        <legend>About Listen Live Plugin</legend>
        <div class="p-3">
            <div id='credits'>
                <h3 style="margin-top:0;">Listen Live Plugin for FPP</h3>

                <p>
                    Monitor your show in the FPP web UI. Exact sync plays the current media file timed to FPP's MultiSync clock (MultiSync must be enabled); the live fallback captures audio output. This does not prove sound is coming out of FPP.
                </p>

                <h4>Features</h4>
                <ul>
                    <li>Web Audio <b>Exact frame sync</b>, on by default on first visit: FPP's native MultiSync clock is anchored with a monotonic RTT measurement, and raw PCM blocks are sliced into 0.5 s buffers and scheduled sample-accurately.</li>
                    <li>~0.5 s audible latency with a deeper prefetch that keeps playback gapless; live drift, RTT, and catch-up counters appear beside the player (<code>#ll_exact_status</code>).</li>
                    <li>PHP status-poll fallback when the native sync library or MultiSync is unavailable.</li>
                    <li>Auto-play with FPP, one-cutover track changes, and a clean idle stop when a playlist ends with no background music.</li>
                    <li>Automatic fallback to the live MP3 stream (<code>/stream</code> captures FPP's live audio output) after repeated block failures, clearly labeled <b>best-effort / NOT frame-exact</b>, with a slow exact-sync retry and error/backoff display instead of silent loops.</li>
                    <li>FPP pause/resume, prompt track changes with or without MultiSync, same-file repeat/seek tracking, and media requests bounded at end of file.</li>
                    <li>One listener slot per page shared across exact <code>/media</code> and <code>/stream</code>; up to four active listeners globally, with one slot per request for direct clients like VLC.</li>
                    <li>Volatile runtime state in RAM (<code>/dev/shm</code> or <code>/run/user</code>) rather than SD-card plugindata; durable duration cache only in plugindata.</li>
                    <li>Live fallback capture via PipeWire/PulseAudio monitor or ALSA loopback using FFmpeg → MP3. Auto mode excludes physical inputs; explicitly selecting PulseAudio/ALSA may target a microphone or line-in input.</li>
                    <li>Live status: playlist, sequence, song, and elapsed time from <code>/api/fppd/status</code>, polled every 1 s on the Listen page (exact clock at 4 Hz).</li>
                    <li>Volume is stored per browser in <code>localStorage</code>; mute is never persisted — every page load starts unmuted.</li>
                    <li>Works with FPP 10.x.</li>
                </ul>

                <h4>How It Works</h4>
                <ol>
                    <li>The Listen page reads <code>api/plugin/fpp-ListenLive/sync</code>, which wraps the native MultiSync clock (or the PHP status-poll fallback).</li>
                    <li>It fetches multi-second raw PCM blocks from <code>api/plugin/fpp-ListenLive/media?file=...&amp;seek=...&amp;duration=4&amp;format=pcm</code>, slices them into 0.5 s AudioBuffers, and schedules them against the master clock.</li>
                    <li>If block fetch/decode fails repeatedly, the player switches to <code>api/plugin/fpp-ListenLive/stream</code>, which captures live audio from its configured capture source (monitor/loopback by default). Browser buffering makes this path best-effort, not frame-exact.</li>
                    <li>Enable MultiSync in FPP Settings → MultiSync for exact timing across players and remotes; status and diagnostics are served as JSON via the plugin API.</li>
                </ol>

                <h4>Privacy</h4>
                <p>Audio is captured on the FPP host and streamed to your browser on the LAN. The browser never requests camera or microphone permission, and no camera is used. Auto capture uses only a PipeWire/PulseAudio monitor or an ALSA loopback. Explicitly selecting a PulseAudio source or ALSA device in Config can capture a physical microphone or line-in input, so the plugin declares microphone access with no storage; Save validates explicit device names against detected hardware. Captured audio is streamed only to browsers on your LAN and is never written to disk. The plugin has no telemetry, advertising, or donations and sends nothing off-box itself (only localhost FPP and optional plugin APIs are queried). Exact sync streams media files from FPP's media tree to browsers on your LAN; the live fallback captures FPP's audio output. Volatile runtime state lives in RAM; duration metadata, settings, and logs stay on the FPP host. Your browser stores volume and Exact-sync preferences in localStorage, plus an ephemeral listener-slot ID in sessionStorage; mute is never saved.</p>

                <h4>Links</h4>
                <p>
                    <a href="https://github.com/jessica12ryan/fpp-ListenLive" target="_blank">GitHub Repository</a><br>
                    <a href="https://github.com/jessica12ryan/fpp-ListenLive/issues" target="_blank">Issue Tracker &amp; Feature Requests</a><br>
                    <a href="https://github.com/jessica12ryan/fpp-ListenLive/blob/main/README.md" target="_blank">README &amp; Installation Guide</a>
                </p>

                <h4>Plugin Info</h4>
                <p>
                    Name: <b>Listen Live Plugin for FPP</b><br>
                    Author: <b>jessica12ryan</b><br>
                    License: <b>MIT</b><br>
                </p>
            </div>
        </div>
    </fieldset>
</div>

<?php include __DIR__ . '/footer.inc'; ?>

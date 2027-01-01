<?php
/**
 * #############################################################
 * ## Listen Live Plugin for FPP (fpp-ListenLive)             ##
 * ## Author: jessica12ryan                                   ##
 * ## URL: https://github.com/jessica12ryan/fpp-ListenLive    ##
 * #############################################################
 * ## listen.php - Main player page                           ##
 * #############################################################
 */
$llPluginDir = __DIR__;
require_once $llPluginDir . '/ui_settings.php';
$llSettings = fppListenLiveUISettings();
$enabled = !empty($llSettings['enabled']) ? 1 : 0;
// Preserve FPP global $settings for UI level detection — do not overwrite it
// FPP sets $settings from the media directory settings; use that for tab visibility
$_fppUiLevel = (int)($settings['uiLevel'] ?? $GLOBALS['settings']['uiLevel'] ?? 0);
$uiLevel = $_fppUiLevel;
$showLogsTab = $uiLevel >= 1;
$showDevTab = $uiLevel >= 3;
?>
<style>
@media only screen and (max-width: 480px) {
    fieldset { padding: 5px !important; }
    table { width: 100%; table-layout: fixed; word-wrap: break-word; }
    td { display: block; width: 100% !important; box-sizing: border-box; }
    input[type="text"], select { width: 100% !important; box-sizing: border-box; }
    input.buttons { width: 100%; margin-bottom: 4px; box-sizing: border-box; }
}
.ll-player-wrap { background: var(--bs-tertiary-bg); border: 1px solid var(--bs-border-color); border-radius: 8px; padding: 16px; text-align: center; }
.ll-player-wrap audio { width: 100%; max-width: 560px; margin: 12px auto; display: block; }
.ll-player-wrap audio.ll-native-hidden { display: none; }
.ll-controls { display: flex; gap: 8px; justify-content: center; flex-wrap: wrap; align-items: center; margin: 12px 0; }
.ll-controls .buttons { min-width: 110px; }
.ll-volume { display: flex; align-items: center; gap: 6px; justify-content: center; margin: 8px 0; }
.ll-volume input[type=range] { width: 160px; }
.ll-status-grid { display: grid; grid-template-columns: auto 1fr; gap: 4px 12px; text-align: left; max-width: 560px; margin: 12px auto; font-size: 14px; }
.ll-status-grid b { white-space: nowrap; }
.ll-badge { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 12px; font-weight: 600; }
.ll-badge-live { background: var(--bs-danger); color: var(--bs-white); animation: llpulse 1.5s infinite; }
.ll-badge-idle { background: var(--bs-secondary); color: var(--bs-white); }
.ll-badge-warn { background: var(--bs-warning); color: var(--bs-dark); }
@keyframes llpulse { 0% { opacity: 1; } 50% { opacity: 0.6; } 100% { opacity: 1; } }
.ll-nowplaying { font-size: 16px; font-weight: 600; margin: 8px 0; min-height: 24px; }
.ll-wave { height: 40px; display: flex; align-items: center; justify-content: center; gap: 3px; margin: 10px 0; }
.ll-wave span { display: inline-block; width: 4px; height: 12px; background: var(--bs-primary); border-radius: 2px; animation: llwave 0.8s ease-in-out infinite; }
.ll-wave span:nth-child(2) { animation-delay: 0.1s; }
.ll-wave span:nth-child(3) { animation-delay: 0.2s; }
.ll-wave span:nth-child(4) { animation-delay: 0.3s; }
.ll-wave span:nth-child(5) { animation-delay: 0.4s; }
@keyframes llwave { 0%,100% { height: 10px; } 50% { height: 30px; } }
.ll-wave.paused span { animation-play-state: paused; opacity: 0.3; }
</style>

<?php include __DIR__ . '/tabs.inc'; ?>

<div style="margin:0 auto;">
    <fieldset class="border p-3">
        <legend>Listen Live</legend>
        <div class="p-3">
            <div class="ll-player-wrap">
                <div style="display:flex; align-items:center; justify-content:center; gap:10px; flex-wrap:wrap;">
                    <span id="ll_badge" class="ll-badge ll-badge-idle">Idle</span>
                    <span id="ll_status_text" class="text-secondary" style="font-size:14px;">Loading...</span>
                </div>

                <div id="ll_nowplaying" class="ll-nowplaying text-secondary">—</div>

                <div id="ll_wave" class="ll-wave paused">
                    <span></span><span></span><span></span><span></span><span></span>
                </div>

                <audio id="ll_audio" controls autoplay preload="none" playsinline></audio>
                <div id="ll_timing" class="ll-timing" style="max-width:560px;margin:8px auto 4px auto;text-align:center;display:none;">
                    <div style="display:flex;justify-content:space-between;font-size:12px;color:var(--bs-secondary-color);margin-bottom:4px;">
                        <span id="ll_time_elapsed">00:00</span>
                        <span id="ll_time_duration">--:--</span>
                    </div>
                    <div style="height:6px;background:var(--bs-secondary-bg);border-radius:3px;overflow:hidden;">
                        <div id="ll_progress" style="height:100%;width:0%;background:var(--bs-primary);transition:width 0.3s linear;"></div>
                    </div>
                    <div id="ll_time_remaining" style="font-size:11px;color:var(--bs-secondary-color);margin-top:2px;"></div>
                </div>

                <div class="ll-controls">
                    <input type="button" class="buttons" id="ll_btn_play" value="▶ Play" onclick="llPlayer.play();">
                    <input type="button" class="buttons" id="ll_btn_stop" value="■ Stop" onclick="llPlayer.stop();">
                    <input type="button" class="buttons" value="↻ Reconnect" onclick="llPlayer.reconnect(true);">
                </div>

                <div class="ll-volume">
                    <label for="ll_vol"><b>Volume:</b></label>
                    <input type="range" id="ll_vol" min="0" max="100" value="80" oninput="llPlayer.setVolume(this.value);">
                    <span id="ll_vol_label">80%</span>
                    <input type="button" class="buttons" style="padding:4px 10px; margin-left:8px;" value="Mute" id="ll_mute_btn" onclick="llPlayer.toggleMute();">
                </div>
                <div style="margin:8px auto;max-width:560px;text-align:center;">
                    <label style="font-size:12px;color:var(--bs-secondary-color);"><input type="checkbox" id="ll_exact_toggle" onchange="llExactAudio.toggleAudio(this.checked);" style="vertical-align:middle;margin-right:4px;"> Exact frame sync (Web Audio, versatile)</label>
                    <span id="ll_exact_status" style="font-size:11px;color:var(--bs-secondary-color);margin-left:8px;"></span>
                    <button type="button" id="ll_enable_audio" class="buttons" style="display:none;padding:2px 8px;margin-left:6px;font-size:11px;" onclick="llPlayer.enableAudioFromGesture();">Tap to start audio</button>
                    <div id="ll_exact_info" class="alert alert-info py-1 px-2 small" style="font-size:11px;margin-top:6px;display:none;" role="alert"></div>
                </div>
                <div class="ll-status-grid" id="ll_details">
                    <b>Source:</b> <span id="ll_src">—</span>
                    <b>Bitrate:</b> <span id="ll_bitrate">—</span>
                    <b>Elapsed:</b> <span id="ll_elapsed">—</span>
                    <b>Playlist:</b> <span id="ll_playlist">—</span>
                    <b>Sequence:</b> <span id="ll_sequence">—</span>
                </div>

                <p class="text-secondary" style="font-size:12px; margin-top:10px;">
                    Tip: Keep this tab open to monitor your show. Exact sync plays the current media file timed to FPP's clock; the live fallback captures FPP's audio output. This does not prove sound is coming out of FPP.
                </p>
            </div>
        </div>
    </fieldset>

    <fieldset class="border p-3" style="margin-top:12px;">
        <legend>Stream Info</legend>
        <div class="p-3" id="ll_stream_info">
            <span class="text-secondary">Loading diagnostics...</span>
        </div>
    </fieldset>
</div>

<script>
// Monotonic vs wall split — mirrors PulseMesh PendingInsertMirror discipline
// performance.now() is CLOCK_MONOTONIC; Date.now() jumps on NTP, performance.now() does not
var llClock = {
    monotonicMs: function() {
        if (window.performance && performance.now) return performance.now();
        return Date.now();
    }
};
// One global playback slot per browser page. All /stream and /media requests
// from this page carry the same listener id; pause/stop/pagehide releases it.
var llListener = {
    id: null,
    endpoint: 'api/plugin/fpp-ListenLive/listener',
    init: function() {
        var id = null;
        try { id = sessionStorage.getItem('fpp-ListenLive-listener'); } catch (e) {}
        if (!id || !/^[A-Za-z0-9_-]{16,96}$/.test(id)) {
            var bytes = new Uint8Array(18);
            try {
                if (window.crypto && crypto.getRandomValues) crypto.getRandomValues(bytes);
                else for (var i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256);
            } catch (e) {
                for (var j = 0; j < bytes.length; j++) bytes[j] = Math.floor(Math.random() * 256);
            }
            id = 'll';
            for (var k = 0; k < bytes.length; k++) id += ('0' + bytes[k].toString(16)).slice(-2);
            try { sessionStorage.setItem('fpp-ListenLive-listener', id); } catch (e) {}
        }
        this.id = id;
    },
    url: function(url) {
        if (!this.id) this.init();
        return url + (url.indexOf('?') >= 0 ? '&' : '?') + 'listener=' + encodeURIComponent(this.id);
    },
    notify: function(action) {
        if (!this.id) return;
        try {
            if (navigator.sendBeacon) {
                var form = new FormData();
                form.append('listener', this.id);
                form.append('action', action || 'release');
                navigator.sendBeacon(this.endpoint, form);
                return;
            }
        } catch (e) {}
        try {
            var x = new XMLHttpRequest();
            x.open('POST', this.endpoint, true);
            x.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
            x.send('listener=' + encodeURIComponent(this.id) + '&action=' + encodeURIComponent(action || 'release'));
        } catch (e) {}
    },
    release: function() { this.notify('release'); }
};

// Master clock from FPP's native MultiSync position.
// Never compare two machines' wall clocks: Date.now() - d.wall_ms is clock
// skew, not latency. We measure RTT with a monotonic clock and advance the
// server's master position by half that RTT, then extrapolate from there.
var llMasterClock = {
    samples: [],
    offset: null,          // master_seconds - performance.now()/1000
    offsetRtt: 0,          // RTT of the sample that produced offset
    bestSample: null,
    rtt: 0,
    source: '?',
    confidence: 'unresolved',
    transport: null,
    epoch: null,
    acquiredAt: 0,
    jumpEpoch: 0,
    lastPosition: null,
    lastPositionAt: 0,
    reset: function() {
        this.samples = [];
        this.offset = null;
        this.offsetRtt = 0;
        this.bestSample = null;
        this.rtt = 0;
        this.source = '?';
        this.confidence = 'unresolved';
        this.transport = null;
        this.epoch = null;
        this.acquiredAt = 0;
        this.jumpEpoch = 0;
        this.lastPosition = null;
        this.lastPositionAt = 0;
    },
    observe: function(d, t0, t1) {
        if (!d) return false;
        // Track, sequence, repeat and seek changes are all clock epochs.
        var epoch = d.playback_epoch || (d.transport && d.transport.clock_epoch) || d.clock_epoch || '';
        if (epoch && this.epoch && epoch !== this.epoch) {
            this.samples = [];
            this.bestSample = null;
            this.offset = null;          // snap on the next line, never slew across an epoch
            this.acquiredAt = t1;        // brief fast-acquisition window after a track change
        }
        if (epoch && !this.epoch) this.acquiredAt = t1;
        if (epoch) this.epoch = epoch;
        if (d.transport) this.transport = d.transport;
        if (typeof d.master_seconds !== 'number' || d.master_seconds < 0) return false;
        var rtt = Math.max(0, t1 - t0);
        // master_seconds is taken at server response time; add half the RTT.
        var masterAtRecv = d.master_seconds + rtt / 2000;
        // Last-resort detection for an older native clock that does not send
        // playback_epoch: a repeat/seek makes the master lurch away from the
        // position predicted by monotonic local time.
        if (this.lastPosition !== null && this.lastPositionAt > 0) {
            var expected = this.lastPosition + (t1 - this.lastPositionAt) / 1000;
            if (Math.abs(masterAtRecv - expected) > 1.0) {
                this.jumpEpoch++;
                this.samples = [];
                this.bestSample = null;
                this.offset = null;
                this.acquiredAt = t1;
            }
        }
        this.lastPosition = masterAtRecv;
        this.lastPositionAt = t1;
        var offset = masterAtRecv - t1 / 1000;
        this.samples.push({ offset: offset, rtt: rtt, at: t1 });
        if (this.samples.length > 40) this.samples.shift();
        // NTP-style: the lowest-RTT sample has the least queueing delay. Keep
        // the chosen sample with hysteresis — swapping to a marginally faster
        // sample changes its offset and shows up as an audible content skip.
        var fresh = null;
        for (var i = 0; i < this.samples.length; i++) {
            var s = this.samples[i];
            if (t1 - s.at > 10000) continue;
            if (!fresh || s.rtt < fresh.rtt) fresh = s;
        }
        if (!fresh) fresh = this.samples[this.samples.length - 1];
        var best = this.bestSample;
        if (!best || (t1 - best.at) > 10000) {
            best = fresh;
        } else if (fresh && fresh !== best && fresh.rtt < best.rtt * 0.8 &&
                   Math.abs(fresh.offset - best.offset) < 0.02) {
            best = fresh;
        }
        this.bestSample = best;
        if (this.offset === null) {
            this.offset = best.offset;
            this.offsetRtt = best.rtt;
        } else {
            var delta = best.offset - this.offset;
            // Slew, never step. A 100 ms step here becomes a 100 ms content
            // nudge in correct(), which is the recurring chop.
            if (Math.abs(delta) > 0.003) {
                var acquiring = this.acquiredAt && (t1 - this.acquiredAt) < 2000;
                var maxStep = acquiring ? 0.02 : 0.005;
                var fraction = acquiring ? 0.5 : 0.25;
                var step = Math.min(maxStep, Math.abs(delta) * fraction);
                this.offset += delta > 0 ? step : -step;
                this.offsetRtt = best.rtt;
            } else if (best.rtt < this.offsetRtt * 0.8) {
                this.offsetRtt = best.rtt;
            }
        }
        this.rtt = rtt;
        this.source = d.source || '?';
        this.confidence = d.confidence || 'unresolved';
        return true;
    },
    masterNow: function() {
        if (this.offset === null) return -1;
        return this.offset + performance.now() / 1000;
    },
    fetch: function() {
        var self = this, t0 = performance.now();
        var jq = $.ajax({
            url: 'api/plugin/fpp-ListenLive/sync',
            type: 'GET', dataType: 'json', cache: false,
            timeout: 2000
        });
        jq.done(function(d) { self.observe(d, t0, performance.now()); });
        return jq;
    }
};

// Native <audio> path (live capture): best-effort only, never frame-exact.
// Web Audio owns exact timing when enabled; this just reports clock state.
var llExact = {
    useExact: false,
    pollTimer: null,
    init: function() {
        var v = null;
        try { v = localStorage.getItem('fpp-ListenLive-useExact'); } catch (e) {}
        this.useExact = (v === '1');
        if (llExactAudio.useAudio) this.useExact = false;
    },
    start: function() {
        this.stop();
        if (!this.useExact || !llPlayer.isPlaying) return;
        var self = this;
        this.poll();
        this.pollTimer = setInterval(function() { self.poll(); }, 250);
    },
    stop: function() {
        if (this.pollTimer) { clearInterval(this.pollTimer); this.pollTimer = null; }
    },
    poll: function() {
        if (!llPlayer.isPlaying) return;
        llMasterClock.fetch().done(function(d) {
            if (!d || !d.has_media) {
                $('#ll_exact_status').text('best-effort • native stream • idle');
                return;
            }
            var exact = (d.source === 'c++' && d.confidence === 'exact');
            $('#ll_exact_status').text((exact ? 'exact clock • ' : 'NOT frame-exact • native stream • ') +
                'source ' + (d.source || '?') + ' • ' + (d.confidence || '?'));
        });
    }
};

// Exact frame sync: master-anchored Web Audio chunk scheduling.
// Each chunk's content time equals the FPP master clock at the moment it is
// scheduled to sound. Audible latency is targetLatency (0.5 s); prefetchDepth
// only controls how far ahead chunks are *scheduled* and never adds delay.
var llExactAudio = {
    ctx: null,
    gain: null,
    useAudio: false,
    active: false,
    audible: false,
    blocked: false,
    fallbackActive: false,
    failCount: 0,
    retryAt: 0,
    lastError: '',
    idleCount: 0,
    endedState: false,
    chunkSeconds: 0.5,
    blockSeconds: 4.0,
    targetLatency: 0.5,
    prefetchDepth: 5.0,
    nextSeek: -1,
    nextWhen: 0,
    transitionUntil: 0,
    driftCount: 0,
    needPrime: true,
    lastFallbackAt: 0,
    fallbackRetryTimer: null,
    pendingCutover: false,
    mediaEnded: false,
    effectiveEnd: -1,
    scheduled: [],
    generation: 0,
    fetching: 0,
    fetchStartedAt: 0,
    fetchController: null,
    playbackEpoch: null,
    lastJumpEpoch: 0,
    anchored: false,
    mediaName: null,
    mediaKey: null,
    lastSync: null,
    drift: 0,
    driftHist: [],
    resyncs: 0,
    nudges: 0,
    late: 0,
    nudgeThreshold: 0.02,
    acquireNudgeThreshold: 0.012,
    maxNudge: 0.008,
    catchups: 0,
    resyncThreshold: 0.15,
    syncTimer: null,
    visHandler: null,
    polling: false,
    startedAt: 0,

    init: function() {
        window.AudioContext = window.AudioContext || window.webkitAudioContext;
        if (!window.AudioContext) {
            $('#ll_exact_status').text('exact • AudioContext not supported — using native');
            return;
        }
        this.useAudio = true;
        try {
            var v = localStorage.getItem('fpp-ListenLive-useExactAudio');
            if (v !== null) this.useAudio = (v === '1');
            else {
                localStorage.setItem('fpp-ListenLive-useExactAudio', '1');
                localStorage.setItem('fpp-ListenLive-useExact', '1');
            }
        } catch (e) {}
        try { $('#ll_exact_toggle').prop('checked', this.useAudio); } catch (e) {}
        if (this.useAudio) {
            $('#ll_exact_status').text('exact • AudioContext • default on');
            $('#ll_exact_info').text('Web Audio schedules short chunks against FPP\'s MultiSync clock. If chunks cannot be decoded, playback falls back to the live stream.').show();
            setTimeout(function() { $('#ll_exact_info').fadeOut(4000); }, 4000);
        }
    },

    toggleAudio: function(enabled) {
        this.useAudio = !!enabled;
        try {
            localStorage.setItem('fpp-ListenLive-useExactAudio', this.useAudio ? '1' : '0');
            localStorage.setItem('fpp-ListenLive-useExact', this.useAudio ? '1' : '0');
        } catch (e) {}
        $('#ll_exact_toggle').prop('checked', this.useAudio);
        if (this.useAudio) {
            this.lastFallbackAt = 0;
            this.blocked = false;
            try { llExact.useExact = false; llExact.stop(); } catch (e) {}
            llPlayer.updateNativePlayerVisibility();
            if (llPlayer.isPlaying) this.start(true);
        } else {
            this.stop();
            llExact.useExact = true;
            try { if (llPlayer.audio) llPlayer.audio.playbackRate = 1.0; } catch (e) {}
            llPlayer.syncNativeMute();
            // Exact off must make the native stream audible immediately, even
            // if /stream previously failed and the element is in an error state.
            if (llPlayer.isPlaying) {
                if (llExactAudio.fallbackActive) llExactAudio.fallbackActive = false;
                llPlayer.play();
            } else {
                llPlayer.refreshStatus();
            }
        }
    },

    start: function(force) {
        if (!this.useAudio || !llPlayer.isPlaying || !window.AudioContext) return;
        var self = this;
        if (this.active && this.ctx && this.ctx.state !== 'closed') {
            // Idempotent: native <audio> 'playing' events must never tear down
            // and rebuild the exact engine. A user gesture may be resuming a
            // previously blocked AudioContext, so clear the blocked state and
            // let the scheduler prime again.
            if (this.ctx.state === 'suspended') { try { this.ctx.resume(); } catch (e) {} }
            if (this.blocked) {
                this.clearBlocked();
                this.retryAt = 0;
                this.needPrime = true;
                setTimeout(function() { self.fill(); }, 0);
            }
            return;
        }
        if (force) this.lastFallbackAt = 0;
        // After a fallback, the native stream's 'playing' event must not
        // immediately restart the exact engine and create a 2-3 s loop.
        if (this.lastFallbackAt && (Date.now() - this.lastFallbackAt) < 10000) return;
        this.stop();
        this.startedAt = Date.now();
        try { this.ctx = new (window.AudioContext || window.webkitAudioContext)({ latencyHint: 'interactive' }); }
        catch (e) { this.fallBackToNative('AudioContext unavailable'); return; }
        this.gain = this.ctx.createGain();
        this.gain.connect(this.ctx.destination);
        this.applyGain();
        this.active = true;
        this.audible = false;
        this.blocked = false;
        this.fallbackActive = false;
        this.abortFetch();
        this.fetching = 0;
        this.fetchStartedAt = 0;
        this.playbackEpoch = null;
        this.lastJumpEpoch = 0;
        this.anchored = false;
        this.mediaName = null;
        this.mediaKey = null;
        this.lastSync = null;
        this.drift = 0;
        this.driftHist = [];
        this.resyncs = 0;
        this.nudges = 0;
        this.catchups = 0;
        this.late = 0;
        this.failCount = 0;
        this.retryAt = 0;
        this.lastError = '';
        this.idleCount = 0;
        this.endedState = false;
        this.mediaEnded = false;
        this.effectiveEnd = -1;
        this.polling = false;
        this.nextSeek = -1;
        this.nextWhen = 0;
        this.transitionUntil = 0;
        this.driftCount = 0;
        this.needPrime = true;
        this.pendingCutover = false;
        this.scheduled = [];
        this.generation++;
        llMasterClock.reset();
        llPlayer.syncNativeMute();
        if (this.ctx.state === 'suspended') { try { this.ctx.resume(); } catch (e) {} }
        this.syncTimer = setInterval(function() { self.pollSync(); }, 250);
        // Hidden tabs throttle timers to ~1s. fill() pre-schedules further
        // ahead when hidden; refill immediately on the transition.
        this.visHandler = function() {
            if (self.active && llPlayer.isPlaying) setTimeout(function() { self.fill(); }, 0);
        };
        document.addEventListener('visibilitychange', this.visHandler);
        this.pollSync();
    },

    applyGain: function() {
        if (!this.gain || !this.ctx) return;
        try {
            var v = parseInt(document.getElementById('ll_vol').value, 10);
            if (isNaN(v)) v = 80;
            this.gain.gain.setTargetAtTime(llPlayer.isMuted ? 0 : v / 100, this.ctx.currentTime, 0.02);
        } catch (e) {}
    },
    abortFetch: function() {
        var c = this.fetchController;
        this.fetchController = null;
        if (c) { try { c.abort(); } catch (e) {} }
    },
    requestBlock: function(gen, url, timeoutMs) {
        var self = this;
        this.abortFetch();
        var controller = (window.AbortController && !this.fallbackActive) ? new AbortController() : null;
        this.fetchController = controller;
        var timedOut = false;
        var timer = setTimeout(function() {
            timedOut = true;
            if (controller) { try { controller.abort(); } catch (e) {} }
        }, timeoutMs || 4000);
        var opts = { cache: 'no-store' };
        if (controller) opts.signal = controller.signal;
        return fetch(url, opts).then(function(resp) {
            if (resp.status === 204) {
                var dur = parseFloat(resp.headers.get('X-Media-Duration'));
                return { empty: true, duration: isNaN(dur) ? 0 : dur };
            }
            if (!resp.ok) {
                // Preserve the server's error text (for example the listener
                // limit message) so the page can tell the listener why it
                // stopped instead of showing a generic media-fetch failure.
                return resp.text().then(function(body) {
                    var detail = '';
                    try {
                        var j = JSON.parse(body);
                        if (j && j.error) detail = String(j.error);
                    } catch (e) {}
                    throw new Error(detail || ('media fetch ' + resp.status));
                });
            }
            var info = {
                sr: parseInt(resp.headers.get('X-Sample-Rate'), 10) || 44100,
                ch: parseInt(resp.headers.get('X-Channels'), 10) || 2
            };
            var mediaDur = parseFloat(resp.headers.get('X-Media-Duration'));
            return resp.arrayBuffer().then(function(buf) {
                var out = { buf: buf, info: info };
                if (!isNaN(mediaDur) && mediaDur > 0) out.duration = mediaDur;
                return out;
            });
        }).then(function(res) {
            clearTimeout(timer);
            if (self.fetchController === controller) self.fetchController = null;
            return res;
        }, function(err) {
            clearTimeout(timer);
            if (self.fetchController === controller) self.fetchController = null;
            if (timedOut) throw new Error('media fetch timeout');
            throw err;
        });
    },

    stop: function() {
        this.generation++;
        this.abortFetch();
        if (this.fallbackRetryTimer) { clearTimeout(this.fallbackRetryTimer); this.fallbackRetryTimer = null; }
        if (this.syncTimer) { clearInterval(this.syncTimer); this.syncTimer = null; }
        if (this.visHandler) { try { document.removeEventListener('visibilitychange', this.visHandler); } catch (e) {} this.visHandler = null; }
        this.fetching = 0;
        this.polling = false;
        var srcs = this.scheduled.slice();
        this.scheduled = [];
        srcs.forEach(function(s) { try { s.src.stop(); } catch (e) {} });
        if (this.ctx) { try { this.ctx.close(); } catch (e) {} this.ctx = null; }
        this.gain = null;
        this.active = false;
        this.audible = false;
        this.blocked = false;
        this.anchored = false;
        this.pendingCutover = false;
        this.mediaName = null;
        this.mediaKey = null;
        this.endedState = false;
        this.mediaEnded = false;
        this.effectiveEnd = -1;
        this.fallbackActive = false;
        this.retryAt = 0;
        llPlayer.syncNativeMute();
        try { if (llPlayer.audio) llPlayer.audio.playbackRate = 1.0; } catch (e) {}
    },

    blockExact: function(reason) {
        if (this.ctx && this.ctx.state === 'running') return;
        if (!this.blocked) {
            this.blocked = true;
            this.audible = false;
            this.clearQueue(true);
            this.status('AudioContext blocked');
            if (typeof llPlayer !== 'undefined' && llPlayer.handleExactBlocked) {
                llPlayer.handleExactBlocked(reason || 'AudioContext suspended');
            }
        }
    },
    clearBlocked: function() {
        if (!this.blocked) return;
        this.blocked = false;
        this.lastError = '';
        if (typeof llPlayer !== 'undefined' && llPlayer.updateNativePlayerVisibility) {
            llPlayer.updateNativePlayerVisibility();
        }
    },

    fallBackToNative: function(reason) {
        if (this.fallbackActive) return;
        var failure = reason || this.lastError || 'no chunks';
        this.lastError = failure;
        this.lastFallbackAt = Date.now();
        this.stop();
        this.fallbackActive = true;
        llPlayer.updateNativePlayerVisibility();
        llPlayer.resumeNative();
        $('#ll_exact_status').text('exact • fallback: live stream (not frame-exact)');
        $('#ll_exact_info').text('Web Audio could not supply audio (' + failure + '). The live stream is playing instead — it is not frame-locked to MultiSync.').show();
        setTimeout(function() { $('#ll_exact_info').fadeOut(6000); }, 6000);
        console.warn('ListenLive: Web Audio fallback to native stream:', failure);
        var self = this;
        this.fallbackRetryTimer = setTimeout(function() {
            self.fallbackRetryTimer = null;
            if (llPlayer.isPlaying && self.fallbackActive) {
                self.fallbackActive = false;
                self.start(true);
            }
        }, 10500);
    },

    pollSync: function() {
        if (!this.active || !this.ctx || this.fallbackActive || this.polling) return;
        var self = this;
        this.polling = true;
        llMasterClock.fetch()
            .done(function(d) {
                self.polling = false;
                if (self.active && !self.fallbackActive) {
                    self.onSync(d);
                    // Watchdog: a lost timer chain must never leave needPrime
                    // unconsumed with an empty queue. Respect failure backoff so
                    // the 4 Hz /sync poll cannot defeat bounded slow retries.
                    if (self.needPrime && !self.fetching && self.anchored && !self.pendingCutover &&
                        performance.now() >= self.retryAt) {
                        self.fill();
                    }
                }
            })
            .fail(function() { self.polling = false; });
    },

    onSync: function(d) {
        var t = (d && d.transport) ? d.transport : null;
        var inTransition = performance.now() < this.transitionUntil;
        var key = (t && t.media_key) ? t.media_key : (d ? d.media : '');

        // A cutover must not wait seconds for a clock-settle flag. The server
        // seeds master_seconds from fppd's elapsed time when the native clock
        // is still catching up; prime now, then re-anchor immediately if a
        // later playback epoch reports the clock jump.
        if (this.pendingCutover) {
            if (!d || !d.has_media || !d.media) {
                this.status('cutover • waiting for media');
                return;
            }
            this.lastSync = d;
            this.pendingCutover = false;
            this.transitionUntil = performance.now() + 1500;
            if (typeof llPlayer !== 'undefined') llPlayer.endTrackChange();
            this.resetMediaEnd();
            this.hardResync(llMasterClock.masterNow(), 'new track', this.targetLatency);
            this.fill();
            return;
        }

        if (t && t.available && t.paused) {
            // Paused is a transport state, not the end of the show. Do not let
            // already-prefetched exact chunks keep playing while FPP is paused.
            this.idleCount = 0;
            if (typeof llListener !== 'undefined') llListener.release();
            if (this.anchored) {
                this.anchored = false;
                this.audible = false;
                llPlayer.syncNativeMute();
                this.clearQueue(true);
            }
            this.status('paused');
            return;
        }
        if (t && t.available && t.playing === false) {
            // Confirm over >=1 s (4 polls). A gap between playlist items must
            // never look like the end of the show, especially in a cutover.
            if (++this.idleCount >= 4) {
                if (this.anchored && !inTransition) this.ended(t.status_name || 'stopped');
            }
            return;
        }
        if (!d || !d.has_media || !d.media) {
            if (t && t.available && t.playing) {
                // A sequence with no song can be a transient handoff state.
                // Wait 2 s and never end while a cutover is in progress.
                if (++this.idleCount >= 8 && this.anchored && !inTransition) this.ended('sequence (no audio)');
                return;
            }
            if (++this.idleCount >= 8) {
                if (this.anchored && !inTransition) this.ended('no media');
                else $('#ll_exact_status').text('exact • idle • waiting for next track');
            }
            return;
        }
        this.idleCount = 0;
        this.endedState = false;
        this.lastSync = d;
        var key = (t && t.media_key) ? t.media_key : d.media;
        var playbackEpoch = d.playback_epoch || (t && t.clock_epoch) || '';
        if (!this.anchored) {
            this.mediaKey = key;
            this.mediaName = d.media;
            this.playbackEpoch = playbackEpoch;
            this.lastJumpEpoch = llMasterClock.jumpEpoch;
            this.resetMediaEnd();
            this.reanchor();
            this.fill();
            return;
        }
        if (this.mediaKey !== null && key !== this.mediaKey) {
            // Update the key BEFORE resyncing: otherwise every 250 ms poll sees
            // the same "new" track and tears the queue down forever.
            this.mediaKey = key;
            this.mediaName = d.media;
            this.playbackEpoch = playbackEpoch;
            this.lastJumpEpoch = llMasterClock.jumpEpoch;
            this.transitionUntil = performance.now() + 1500;
            this.driftCount = 0;
            this.failCount = 0;
            this.retryAt = 0;
            this.lastError = '';
            if (typeof llPlayer !== 'undefined') llPlayer.markTrackChange();
            // Bridge the switch with a fresh hidden native stream, then stop
            // scheduling old content. armAudible() parks the bridge as soon as
            // the first exact chunk actually sounds.
            this.audible = false;
            if (typeof llPlayer !== 'undefined' && llPlayer.resumeNative) llPlayer.resumeNative();
            else if (typeof llPlayer !== 'undefined') llPlayer.syncNativeMute();
            this.clearQueue(true);
            if (typeof llPlayer !== 'undefined') llPlayer.endTrackChange();
            this.resetMediaEnd();
            this.hardResync(llMasterClock.masterNow(), 'new track', this.targetLatency);
            this.fill();
            return;
        }
        // Same file repeated or seeked: playback_epoch bumps on the server, or
        // the client clock notices the positional lurch. Re-anchor promptly.
        var epochChanged = !!(playbackEpoch && this.playbackEpoch && playbackEpoch !== this.playbackEpoch);
        var jumped = llMasterClock.jumpEpoch !== this.lastJumpEpoch;
        if (epochChanged || jumped) {
            this.playbackEpoch = playbackEpoch || this.playbackEpoch;
            this.lastJumpEpoch = llMasterClock.jumpEpoch;
            this.failCount = 0;
            this.retryAt = 0;
            this.lastError = '';
            this.driftCount = 0;
            this.transitionUntil = performance.now() + 1500;
            this.audible = false;
            if (typeof llPlayer !== 'undefined' && llPlayer.resumeNative) llPlayer.resumeNative();
            else if (typeof llPlayer !== 'undefined') llPlayer.syncNativeMute();
            this.clearQueue(true);
            this.resetMediaEnd();
            this.hardResync(llMasterClock.masterNow(), 'repeat/seek', this.targetLatency);
            this.fill();
            return;
        }
        this.playbackEpoch = playbackEpoch || this.playbackEpoch;
        this.lastJumpEpoch = llMasterClock.jumpEpoch;
    },

    reanchor: function() {
        var m = llMasterClock.masterNow();
        var d = this.lastSync;
        if (m < 0) m = (d && typeof d.master_seconds === 'number' ? d.master_seconds : 0) + 0.05;
        this.clearQueue(true);
        this.nextSeek = m + this.targetLatency;
        this.nextWhen = this.ctx.currentTime + this.targetLatency;
        this.anchored = true;
        this.drift = 0;
        this.driftCount = 0;
        this.driftHist = [];
        this.needPrime = true;
    },

    activeSource: function(now) {
        var found = null;
        for (var i = 0; i < this.scheduled.length; i++) {
            var s = this.scheduled[i];
            if (s.when <= now && s.end > now) found = s;
        }
        return found;
    },

    correct: function(now) {
        var m = llMasterClock.masterNow();
        if (m < 0 || !this.anchored) return false;
        var active = this.activeSource(now);
        // Drift of what the listener is actually hearing right now.
        var audible = active ? (active.seek + (now - active.when)) - m : 0;
        this.drift = audible;
        var acquiring = llMasterClock.acquiredAt && (performance.now() - llMasterClock.acquiredAt) < 2000;
        // During the 2 s acquisition window after a track change, absorb small
        // clock errors with bounded nudges instead of a hard-resync gap.
        var hardThreshold = acquiring ? 0.4 : this.resyncThreshold;
        if (active && Math.abs(audible) >= hardThreshold) {
            // Require a persistent error. One noisy clock sample must never
            // trigger a 150 ms fade/tear-down (that was the ~3 s chop).
            if (++this.driftCount >= 3) {
                this.hardResync(m, 'drift ' + audible.toFixed(2) + 's', this.targetLatency);
                this.driftCount = 0;
                return true;
            }
        } else {
            this.driftCount = 0;
        }
        // Frontier drift is what the next chunk would play. Median-filter it so
        // one noisy clock sample cannot cause an audible content skip.
        var frontier = (this.nextSeek - (this.nextWhen - now)) - m;
        this.driftHist.push(frontier);
        if (this.driftHist.length > 3) this.driftHist.shift();
        if (this.driftHist.length < 2) return false;
        var sorted = this.driftHist.slice().sort(function(a, b) { return a - b; });
        var med = sorted[Math.floor(sorted.length / 2)];
        var threshold = acquiring ? this.acquireNudgeThreshold : this.nudgeThreshold;
        if (Math.abs(med) >= threshold) {
            // Cap the step: trim small errors over a few polls instead of one
            // audible content jump.
            var nudge = Math.max(-this.maxNudge, Math.min(this.maxNudge, med));
            this.nextSeek -= nudge;
            this.nudges++;
            this.catchups++;
            this.driftHist = [];
        }
        return false;
    },

    hardResync: function(m, reason, lead) {
        if (!this.ctx) return;
        if (m < 0) m = llMasterClock.masterNow();
        if (m < 0) return;
        if (typeof lead !== 'number') lead = this.targetLatency;
        var now = this.ctx.currentTime;
        this.generation++;
        this.abortFetch();
        this.fetching = 0;
        this.clearQueue(true);
        this.nextSeek = m + lead;
        this.nextWhen = now + lead;
        this.anchored = true;
        this.resyncs++;
        this.drift = 0;
        this.driftCount = 0;
        this.driftHist = [];
        this.needPrime = true;
        this.status('resync ' + reason);
        // A drift-triggered resync happens inside fill()'s correct() guard,
        // which returns immediately. Schedule the refill explicitly or the
        // engine sits with an empty queue until a manual Stop/Play.
        var self = this;
        setTimeout(function() { self.fill(); }, 0);
    },

    clearQueue: function(fade) {
        var now = this.ctx ? this.ctx.currentTime : 0;
        var old = this.scheduled.slice();
        this.scheduled = [];
        if (!old.length) return;
        if (!fade) {
            old.forEach(function(s) { try { s.src.stop(); } catch (e) {} });
            return;
        }
        old.forEach(function(s) {
            try {
                s.gain.gain.cancelScheduledValues(now);
                s.gain.gain.setValueAtTime(1, now);
                s.gain.gain.linearRampToValueAtTime(0, now + 0.03);
            } catch (e) {}
        });
        setTimeout(function() {
            old.forEach(function(s) { try { s.src.stop(); } catch (e) {} });
        }, 60);
    },

    ended: function(reason) {
        if (this.pendingCutover) return;
        this.anchored = false;
        this.mediaKey = null;
        this.mediaName = null;
        this.audible = false;
        this.drift = 0;
        this.driftHist = [];
        this.endedState = true;
        // Keep the AudioContext and poller alive so the next show resumes
        // automatically. Already-scheduled chunks are the correct tail of the
        // track and are allowed to finish.
        $('#ll_exact_status').text('exact • idle • ' + (reason || 'stopped'));
        if (typeof llPlayer !== 'undefined' && llPlayer.onExactEnded) llPlayer.onExactEnded(reason);
    },

    // Keep the native stream audible until the first scheduled sample actually
    // sounds. Muting at schedule time opens a targetLatency-sized hole.
    armAudible: function(firstWhen) {
        if (this.audible || !this.ctx || this.ctx.state !== 'running') return;
        var self = this, gen = this.generation;
        var delay = Math.max(0, (firstWhen - this.ctx.currentTime) * 1000);
        setTimeout(function() {
            if (!self.ctx || gen !== self.generation || self.audible) return;
            if (self.ctx.state !== 'running') {
                self.blockExact('AudioContext suspended');
                return;
            }
            self.audible = true;
            llPlayer.syncNativeMute();
            // Exact Web Audio is now audible even if /stream is unavailable;
            // update the player UI without waiting for a native 'playing' event.
            if (typeof llPlayer !== 'undefined' && llPlayer.markLive) llPlayer.markLive();
        }, delay);
    },

    resetMediaEnd: function() {
        this.mediaEnded = false;
        this.effectiveEnd = -1;
    },

    // Mark the current media/epoch as finished. Keep the AudioContext and the
    // sync poller alive, and never clear already-scheduled audio: the queue is
    // the correct tail of the song and must be allowed to finish. onSync resets
    // this state when the next track/repeat/seek arrives.
    markMediaEnded: function(endSeek) {
        this.mediaEnded = true;
        this.effectiveEnd = (typeof endSeek === 'number' && endSeek > 0) ? endSeek : 0;
        this.needPrime = false;
        this.failCount = 0;
        this.retryAt = 0;
        this.lastError = '';
    },

    // Decoded audio often ends 20-150 ms before ffprobe's reported duration.
    // A 204 (empty) or short positive PCM tail near the end of the file is a
    // clean EOF, not a failed request. Returns the effective end position, or
    // -1 when this is a normal block / real mid-song failure.
    detectTailEnd: function(seek, want, duration, res, sr, ch) {
        if (!res) return -1;
        var known = (res.duration > 0) ? res.duration :
            ((typeof duration === 'number' && duration > 0) ? duration : 0);
        if (res.empty) {
            return known > 0 ? known : Math.max(0, seek);
        }
        if (!res.buf) return -1;
        var totalFrames = Math.floor(res.buf.byteLength / (2 * (ch || 2)));
        var actual = totalFrames / (sr || 44100);
        if (!(known > 0)) return -1;
        var requestedEnd = seek + (want || 0);
        var nearEnd = requestedEnd >= known - 0.1 || (seek + actual) >= known - 0.5;
        if (!nearEnd) return -1;
        if (totalFrames === 0 || actual < (want || 0) - 0.05) {
            return Math.max(seek, Math.min(known, seek + actual));
        }
        return -1;
    },

    // Slice a decoded PCM block into contiguous AudioBuffers. Kept as a method
    // (not an inline promise callback) so `this` is always the exact engine.
    scheduleBlock: function(pcm, sr, ch, baseWhen, baseSeek) {
        var totalFrames = Math.floor(pcm.length / ch);
        if (totalFrames <= 0) throw new Error('empty PCM chunk');
        var stepFrames = Math.max(1, Math.floor(this.chunkSeconds * sr));
        var now2 = this.ctx.currentTime;
        var frame = 0, cursorWhen = baseWhen, cursorSeek = baseSeek;
        var scheduledAny = false, firstWhen = -1;
        while (frame < totalFrames) {
            var frames = Math.min(stepFrames, totalFrames - frame);
            var dur = frames / sr;
            var lateSlice = cursorWhen < now2 + 0.005;
            frame += frames;
            cursorWhen += dur;
            cursorSeek += dur;
            if (lateSlice) { this.late++; continue; }
            var ab = this.ctx.createBuffer(ch, frames, sr);
            for (var c = 0; c < ch; c++) {
                var out = ab.getChannelData(c);
                for (var i = 0; i < frames; i++) out[i] = pcm[(frame - frames + i) * ch + c] / 32768;
            }
            var src = this.ctx.createBufferSource();
            src.buffer = ab;
            var g = this.ctx.createGain();
            g.gain.value = 1;
            src.connect(g);
            g.connect(this.gain || this.ctx.destination);
            var startAt = cursorWhen - dur;
            src.start(startAt);
            this.scheduled.push({ when: startAt, end: cursorWhen, seek: cursorSeek - dur, src: src, gain: g });
            if (firstWhen < 0) firstWhen = startAt;
            scheduledAny = true;
        }
        if (scheduledAny) {
            this.nextSeek = cursorSeek;
            this.nextWhen = cursorWhen;
            this.armAudible(firstWhen);
        }
        return scheduledAny;
    },

    // First block (or recovery from an empty queue): do not compute a deadline
    // before the fetch. Anchor the block to the master AFTER it arrives so a
    // slow RTT cannot make it late. Steady-state offset stays targetLatency.
    primeFill: function() {
        if (!this.active || !this.ctx || !this.anchored || this.fallbackActive || this.blocked) return;
        if (this.mediaEnded) return;
        if (this.fetching === this.generation) return;
        if (performance.now() < this.retryAt) return;
        var self = this;
        if (this.ctx.state === 'suspended') { try { this.ctx.resume(); } catch (e) {} }
        var d = this.lastSync;
        if (!d || !d.media) { return setTimeout(function() { self.fill(); }, 200); }
        var m = llMasterClock.masterNow();
        if (m < 0 && d && typeof d.master_seconds === 'number') m = d.master_seconds;
        if (m < 0) return setTimeout(function() { self.fill(); }, 250);
        var seek = Math.max(0, Math.round((m + this.targetLatency) * 1000) / 1000);
        var duration = (d.has_duration && typeof d.duration === 'number') ? d.duration : 0;
        if (duration > 0 && seek >= duration - 0.02) {
            this.markMediaEnded(duration);
            this.status('end of media');
            return;
        }
        var want = this.blockSeconds;
        if (duration > 0 && seek + want > duration) want = Math.max(0.02, duration - seek + 0.03);
        var gen = this.generation;
        var primeEpoch = d.playback_epoch || llMasterClock.epoch || '';
        var primeMedia = d.media;
        this.fetching = gen;
        this.fetchStartedAt = performance.now();
        var url = llListener.url('api/plugin/fpp-ListenLive/media?file=' + encodeURIComponent(d.media) +
                  '&seek=' + seek + '&duration=' + want + '&format=pcm');
        this.status('prime');
        self.requestBlock(gen, url, 4000).then(function(res) {
            if (gen !== self.generation || !self.ctx) {
                if (self.fetching === gen) self.fetching = 0;
                return;
            }
            if (res.empty) {
                self.fetching = 0;
                self.markMediaEnded(res.duration > 0 ? res.duration : duration);
                self.status('end of media');
                return;
            }
            var sr = res.info.sr, ch = res.info.ch;
            if (ch < 1 || ch > 2 || sr < 8000) throw new Error('bad PCM headers');
            var currentEpoch = (self.lastSync && (self.lastSync.playback_epoch || llMasterClock.epoch)) || '';
            if ((primeEpoch && currentEpoch && currentEpoch !== primeEpoch) ||
                (self.lastSync && self.lastSync.media !== primeMedia)) {
                // Media changed while the block was decoding: discard it and
                // re-prime from the current master instead of scheduling stale
                // content from the previous track.
                self.fetching = 0;
                self.needPrime = true;
                self.status('cutover • re-prime');
                setTimeout(function() { self.fill(); }, 10);
                return;
            }
            // Anchor at read time and discard the prefix that elapsed while the
            // request was in flight, so content time matches master time.
            var m2 = llMasterClock.masterNow();
            if (m2 < 0) m2 = m;
            var targetSeek = Math.max(0, m2 + self.targetLatency);
            var skip = targetSeek - seek;
            var pcm = new Int16Array(res.buf);
            var totalFrames = Math.floor(pcm.length / ch);
            var skipFrames = Math.max(0, Math.round(skip * sr));
            var tailEnd = self.detectTailEnd(seek, want, duration, res, sr, ch);
            if (tailEnd >= 0) {
                self.fetching = 0;
                if (self.ctx.state !== 'running') {
                    self.markMediaEnded(tailEnd);
                    self.blockExact('AudioContext suspended');
                    return;
                }
                if (totalFrames > 0 && skipFrames < totalFrames && skip >= -0.02) {
                    if (skipFrames > 0) pcm = pcm.subarray(skipFrames * ch);
                    if (pcm.length >= ch) {
                        self.scheduleBlock(pcm, sr, ch, self.ctx.currentTime + self.targetLatency, Math.max(seek, targetSeek));
                    }
                }
                self.markMediaEnded(tailEnd);
                self.status('end of media');
                return;
            }
            if (skip < -0.02 || skipFrames >= totalFrames - 64) {
                self.fetching = 0;
                self.needPrime = true;
                self.status('re-prime');
                setTimeout(function() { self.fill(); }, 10);
                return;
            }
            if (skipFrames > 0) pcm = pcm.subarray(skipFrames * ch);
            if (self.ctx.state !== 'running') {
                self.fetching = 0;
                self.needPrime = true;
                self.blockExact('AudioContext suspended');
                return;
            }
            self.clearQueue(true);
            var startWhen = self.ctx.currentTime + self.targetLatency;
            if (!self.scheduleBlock(pcm, sr, ch, startWhen, targetSeek)) {
                throw new Error('prime returned no slices');
            }
            self.fetching = 0;
            self.failCount = 0;
            self.retryAt = 0;
            self.lastError = '';
            self.needPrime = false;
            self.status();
            setTimeout(function() { self.fill(); }, 30);
        }).catch(function(e) {
            if (self.fetching === gen) self.fetching = 0;
            if (gen !== self.generation || !self.ctx) return;
            self.failCount++;
            self.lastError = e && e.message ? e.message : 'prime failed';
            console.warn('ListenLive: PCM prime failed', self.lastError);
            if (self.failCount >= 5) { self.fallBackToNative(self.lastError); return; }
            var delay = Math.min(3000, 300 * self.failCount);
            self.retryAt = performance.now() + delay;
            setTimeout(function() { self.retryAt = 0; self.fill(); }, delay);
        });
    },

    fill: function() {
        if (!this.active || !this.ctx || !this.anchored || this.fallbackActive || this.blocked) return;
        if (this.mediaEnded) return;
        if (this.pendingCutover) return;
        if (performance.now() < this.retryAt) return;
        if (this.needPrime) { this.primeFill(); return; }
        // Watchdog first: a hung fetch must not stall the scheduler forever.
        if (this.fetching && this.fetchStartedAt && (performance.now() - this.fetchStartedAt) > 4000) {
            this.abortFetch();
            this.generation++;
            this.fetching = 0;
        }
        if (this.fetching === this.generation) return;
        var self = this;
        if (this.ctx.state === 'suspended') { try { this.ctx.resume(); } catch (e) {} }
        var now = this.ctx.currentTime;
        this.scheduled = this.scheduled.filter(function(s) { return s.end > now - 0.05; });
        if (this.correct(now)) return;

        var ceiling = document.hidden ? this.prefetchDepth + 1.5 : this.prefetchDepth;
        if (this.nextWhen - now > ceiling) {
            return setTimeout(function() { self.fill(); }, 120);
        }
        var d = this.lastSync;
        if (!d || !d.media) {
            return setTimeout(function() { self.fill(); }, 200);
        }
        var duration = (d.has_duration && typeof d.duration === 'number') ? d.duration : 0;
        if (duration > 0 && this.nextSeek >= duration - 0.02) {
            this.markMediaEnded(duration);
            this.status('end of media');
            return;
        }
        var seek = Math.max(0, Math.round(this.nextSeek * 1000) / 1000);
        // One ffmpeg process decodes a multi-second block; the browser slices
        // it into sample-contiguous 0.5 s AudioBuffers. This removes the
        // per-chunk process-start jitter that caused ~3 s choppiness, without
        // changing when the first sample becomes audible.
        var want = this.blockSeconds;
        if (duration > 0 && seek + want > duration) want = Math.max(0.02, duration - seek + 0.03);
        var when = this.nextWhen;
        var gen = this.generation;
        this.fetching = gen;
        this.fetchStartedAt = performance.now();
        var url = llListener.url('api/plugin/fpp-ListenLive/media?file=' + encodeURIComponent(d.media) +
                  '&seek=' + seek + '&duration=' + want + '&format=pcm');
        self.requestBlock(gen, url, 4000).then(function(res) {
            if (gen !== self.generation || !self.ctx) {
                if (self.fetching === gen) self.fetching = 0;
                return;
            }
            if (res.empty) {
                self.fetching = 0;
                self.markMediaEnded(res.duration > 0 ? res.duration : duration);
                self.status('end of media');
                return;
            }
            var sr = res.info.sr, ch = res.info.ch;
            if (ch < 1 || ch > 2 || sr < 8000) throw new Error('bad PCM headers');
            var pcm = new Int16Array(res.buf);
            var now2 = self.ctx.currentTime;
            if (self.ctx.state !== 'running') {
                self.fetching = 0;
                self.needPrime = true;
                self.blockExact('AudioContext suspended');
                return;
            }
            var tailEnd = self.detectTailEnd(seek, want, duration, res, sr, ch);
            if (tailEnd >= 0) {
                self.fetching = 0;
                if (pcm.length >= ch) {
                    self.scheduleBlock(pcm, sr, ch, when, seek);
                }
                self.markMediaEnded(tailEnd);
                self.status('end of media');
                return;
            }
            if (!self.scheduleBlock(pcm, sr, ch, when, seek)) {
                // Whole block arrived too late. Re-prime from the current
                // master rather than playing stale content or falling back.
                self.fetching = 0;
                self.late++;
                self.needPrime = true;
                self.status('late +' + ((now2 - when) * 1000).toFixed(0) + 'ms');
                setTimeout(function() { self.fill(); }, 10);
                return;
            }
            self.fetching = 0;
            self.failCount = 0;
            self.retryAt = 0;
            self.lastError = '';
            self.status();
            setTimeout(function() { self.fill(); }, 30);
        }).catch(function(e) {
            if (self.fetching === gen) self.fetching = 0;
            if (gen !== self.generation || !self.ctx) return;
            self.failCount++;
            self.lastError = e && e.message ? e.message : 'chunk failed';
            console.warn('ListenLive: PCM chunk failed', self.lastError);
            if (self.failCount >= 5) { self.fallBackToNative(self.lastError); return; }
            self.needPrime = true;
            var delay = Math.min(3000, 300 * self.failCount);
            self.retryAt = performance.now() + delay;
            setTimeout(function() { self.retryAt = 0; self.fill(); }, delay);
        });
    },

    status: function(extra) {
        if (!this.ctx) return;
        var exact = (llMasterClock.source === 'c++' &&
                     llMasterClock.confidence === 'exact');
        var txt = (exact ? 'exact' : 'NOT frame-exact') +
            ' • ' + (extra || '') +
            ' src ' + llMasterClock.source +
            ' drift ' + (isFinite(this.drift) ? this.drift.toFixed(3) : '?') + 's' +
            ' lat ' + this.targetLatency.toFixed(2) + 's' +
            ' pre ' + Math.max(0, this.nextWhen - this.ctx.currentTime).toFixed(2) + 's' +
            ' rtt ' + llMasterClock.rtt.toFixed(0) + 'ms' +
            (this.resyncs ? ' rs ' + this.resyncs : '') +
            (this.nudges ? ' n ' + this.nudges : '') +
            (this.catchups ? ' ca ' + this.catchups : '') +
            (this.late ? ' late ' + this.late : '');
        $('#ll_exact_status').text(txt);
    }
};

var llPlayer = {
    audio: null,
    isPlaying: false,
    isMuted: false,
    preMuteVol: 80,
    lastMedia: null,
    streamStartElapsed: null,
    streamStartTime: null,
    driftChecks: 0,
    reconnectAttempts: 0,
    stalledTimer: null,
    waitingTimer: null,
    trackChangePending: false,
    trackChangeTimeout: null,
    initialConnect: false,
    initialConnectTimer: null,
    streamUrl: 'api/plugin/fpp-ListenLive/stream',
    // Guards for the native pause/suspend handlers. The bridge is parked
    // (paused while hidden) when Web Audio owns output; nativeSuspended stays
    // false and is reset on every (re)start for the legacy handlers.
    nativeSuspended: false,
    nativeParked: false,
    reconnecting: false,
    suppressNativePause: false,
    // Explicit user Pause: poll-driven auto-play must not undo it.
    userPaused: false,
    autoPlayBlocked: false,
    gestureRetryAdded: false,
    lastGestureStart: 0,
    autoplayPolicy: '',
    ignoringStreamErrors: false,
    fppIdle: false,
    idleStatusCount: 0,
    // Deadline-at-read: monotonic timestamp of last media change for confidence
    lastMediaAnnouncedAtMono: null,
    lastElapsedHalf: null,
    lastDuHalf: null,
    // Append cache buster and this page's shared listener lease id.
    buildUrl: function() {
        return llListener.url(llPlayer.streamUrl + '?t=' + Date.now());
    },
    // Exact Web Audio is the primary transport whenever it is selected and has
    // not fallen back. In that mode the native <audio> stream is only a warm
    // bridge/fallback: a 503/non-audio /stream response is expected when live
    // capture is unavailable and must not tear down exact playback or show an
    // error badge.
    exactAudioPrimary: function() {
        return !!(llExactAudio.useAudio && !llExactAudio.fallbackActive && !llExactAudio.blocked);
    },
    // Exact Web Audio owns the output only while its context is running and it
    // has actually scheduled a chunk. While it owns playback the hidden native
    // element is parked rather than muted, so audio.muted remains strictly the
    // user's Mute choice.
    exactOwnsOutput: function() {
        return !!(llExactAudio.useAudio && llExactAudio.active && llExactAudio.audible &&
                  !llExactAudio.fallbackActive && !llExactAudio.blocked &&
                  llExactAudio.ctx && llExactAudio.ctx.state === 'running' &&
                  llPlayer.isPlaying);
    },
    updateNativePlayerVisibility: function() {
        var a = llPlayer.audio;
        if (!a) return;
        // The visible native controls only belong to the native transport.
        // Exact Web Audio uses the hidden element solely as a startup/track
        // bridge; showing it there produced a misleading muted player and let
        // the native unmute button start a second overlapping stream.
        var showNative = !llExactAudio.useAudio || llExactAudio.fallbackActive || llExactAudio.blocked;
        if (showNative) a.classList.remove('ll-native-hidden');
        else a.classList.add('ll-native-hidden');
    },
    nativeIsBridge: function() {
        // The native stream is only a startup/transition bridge while exact
        // stays selected. Its events must never tear down the exact engine,
        // including during the brief exact-engine restart after a reconnect.
        return !!(llPlayer.isPlaying && llPlayer.exactAudioPrimary() &&
                  !llPlayer.ignoringStreamErrors);
    },
    // Dynamic LIVE status: Exact sync plays the current media file; the native
    // <audio> path is the best-effort live fallback capture.
    streamingStatusHtml: function() {
        if (llPlayer.exactAudioPrimary()) {
            return '<span class="text-success">● Streaming media (exact sync)</span>';
        }
        return '<span class="text-success">● Streaming live audio (best-effort fallback)</span>';
    },
    // Single UI transition to LIVE, shared by native playback events and the
    // Web Audio engine when its first scheduled chunk becomes audible.
    markLive: function() {
        var exactBlocked = !!(typeof llExactAudio !== 'undefined' && llExactAudio.blocked);
        llPlayer.isPlaying = true;
        llPlayer.nativeSuspended = false;
        llPlayer.reconnecting = false;
        clearTimeout(llPlayer.reconnectTimer);
        llPlayer.setUserPaused(false);
        if (!exactBlocked) llPlayer.autoPlayBlocked = false;
        if (typeof llExactAudio !== 'undefined' && !exactBlocked) llExactAudio.lastError = '';
        if (!exactBlocked) $('#ll_enable_audio').hide();
        llPlayer.reconnectAttempts = 0;
        llPlayer.trackChangePending = false;
        llPlayer.initialConnect = false;
        clearTimeout(llPlayer.trackChangeTimeout);
        clearTimeout(llPlayer.stalledTimer);
        clearTimeout(llPlayer.waitingTimer);
        // Reset sync tracking — will be set on next status poll with current elapsed (monotonic)
        llPlayer.streamStartElapsed = null;
        llPlayer.streamStartTime = llClock.monotonicMs();
        llPlayer.driftChecks = 0;
        $('#ll_badge').removeClass('ll-badge-idle ll-badge-warn').addClass('ll-badge-live').text('● LIVE');
        $('#ll_wave').removeClass('paused');
        $('#ll_btn_play').val('❚❚ Pause');
        $('#ll_btn_play').attr('onclick', 'llPlayer.pause();');
        if (exactBlocked) {
            $('#ll_status_text').html('<span class="text-warning">Live stream playing — tap to start exact sync</span>');
        } else {
            $('#ll_status_text').html(llPlayer.streamingStatusHtml());
        }
    },
    parkNativeAudio: function() {
        if (!llPlayer.audio) return;
        llPlayer.nativeParked = true;
        llPlayer.suppressNativePause = true;
        if (!llPlayer.audio.paused) {
            try { llPlayer.audio.pause(); } catch(e) {}
        }
    },
    unparkNativeAudio: function() {
        llPlayer.nativeParked = false;
    },
    syncNativeMute: function() {
        if (!llPlayer.audio) return;
        var v = parseInt(document.getElementById('ll_vol') ? document.getElementById('ll_vol').value : 80, 10);
        if (isNaN(v)) v = 80;
        // Single source of truth for volume/mute across both transports.
        // audio.muted is ONLY the user's explicit Mute choice; internal
        // exact/native arbitration parks the hidden native element instead.
        try { llPlayer.audio.volume = v / 100; } catch(e) {}
        try { llPlayer.audio.muted = llPlayer.isMuted; } catch(e) {}
        if (llPlayer.exactOwnsOutput()) llPlayer.parkNativeAudio();
        else llPlayer.unparkNativeAudio();
        try { if (llExactAudio.gain) llExactAudio.applyGain(); } catch(e) {}
        llPlayer.updateNativePlayerVisibility();
    },
    onNativeVolumeChange: function() {
        var a = llPlayer.audio;
        if (!a || a.classList.contains('ll-native-hidden')) return;
        var slider = document.getElementById('ll_vol');
        var v = Math.round(a.volume * 100);
        if (isNaN(v)) v = 80;
        var changed = false;
        if (!!a.muted !== !!llPlayer.isMuted) {
            llPlayer.isMuted = !!a.muted;
            $('#ll_mute_btn').val(llPlayer.isMuted ? 'Unmute' : 'Mute');
            changed = true;
        }
        if (slider && v !== parseInt(slider.value, 10)) {
            slider.value = v;
            document.getElementById('ll_vol_label').textContent = v + '%';
            try { localStorage.setItem('fpp-ListenLive-volume', v); } catch(e) {}
            changed = true;
        }
        if (changed) {
            try { if (llExactAudio.gain) llExactAudio.applyGain(); } catch(e) {}
        }
    },
    resumeNative: function() {
        // Start/open the native stream as the active audible transport or as a
        // hidden startup/track bridge. The element may have been parked while
        // exact owned playback, so always open a fresh stream.
        if (!llPlayer.audio || !llPlayer.isPlaying) return;
        llPlayer.unparkNativeAudio();
        llPlayer.updateNativePlayerVisibility();
        llPlayer.reconnecting = true;
        llPlayer.suppressNativePause = true;
        try {
            llPlayer.audio.src = llPlayer.buildUrl();
            llPlayer.audio.load();
            llPlayer.audio.muted = llPlayer.isMuted;
            llPlayer.reconnectAttempts = 0;
            var p = llPlayer.audio.play();
            if (p && p.catch) p.catch(function(e) { llPlayer.handleNativeStreamError(e); });
        } catch(e) {}
        setTimeout(function(){
            llPlayer.reconnecting = false;
            llPlayer.suppressNativePause = false;
        }, 0);
    },
    setUserPaused: function(paused) {
        // In-memory only: an explicit Pause suppresses polling-driven restarts
        // while this page is open, but must not block auto-play on a later
        // page load.
        llPlayer.userPaused = !!paused;
        if (paused) llPlayer.autoPlayBlocked = false;
    },
    markTrackChange: function() {
        llPlayer.trackChangePending = true;
        clearTimeout(llPlayer.trackChangeTimeout);
        llPlayer.trackChangeTimeout = setTimeout(function(){ llPlayer.trackChangePending = false; }, 6000);
    },
    endTrackChange: function() {
        // Keep the idle guard up for a few seconds after the cutover commits:
        // FPP can still report idle/no-media while finishing the transition.
        clearTimeout(llPlayer.trackChangeTimeout);
        llPlayer.trackChangeTimeout = setTimeout(function(){ llPlayer.trackChangePending = false; }, 6000);
    },
    onFppPaused: function() {
        // FPP paused the show, not the user. Stop our output but leave
        // userPaused false so resuming FPP auto-starts listening again.
        llPlayer.isPlaying = false;
        llPlayer.suppressNativePause = true;
        try { llExactAudio.stop(); } catch(e) {}
        try { llExact.stop(); } catch(e) {}
        llListener.release();
        try { llPlayer.audio.pause(); } catch(e) {}
        setTimeout(function(){ llPlayer.suppressNativePause = false; }, 250);
        $('#ll_badge').removeClass('ll-badge-live ll-badge-warn').addClass('ll-badge-idle').text('Paused');
        $('#ll_wave').addClass('paused');
        $('#ll_btn_play').val('▶ Play');
        $('#ll_btn_play').attr('onclick', 'llPlayer.play();');
        $('#ll_status_text').html('<span class="text-secondary">FPP playback paused</span>');
    },
    // FPP reports the show ended. Stop everything cleanly so the native stream
    // cannot fire reconnect/error events while there is nothing to play. A new
    // playlist still auto-starts because userPaused/autoPlayBlocked are cleared.
    onFppIdle: function(reason) {
        if (!llPlayer.isPlaying && !llPlayer.audio.src) {
            llPlayer.fppIdle = true;
            return;
        }
        llPlayer.isPlaying = false;
        llPlayer.setUserPaused(false);
        llPlayer.autoPlayBlocked = false;
        llPlayer.nativeSuspended = false;
        llPlayer.suppressNativePause = true;
        llPlayer.ignoringStreamErrors = true;
        clearTimeout(llPlayer.reconnectTimer);
        llPlayer.reconnecting = false;
        clearTimeout(llPlayer.trackChangeTimeout);
        clearTimeout(llPlayer.stalledTimer);
        clearTimeout(llPlayer.waitingTimer);
        llPlayer.reconnectAttempts = 0;
        llPlayer.trackChangePending = false;
        llPlayer.idleStatusCount = 0;
        clearTimeout(llPlayer.trackChangeTimeout);
        try { llExactAudio.lastFallbackAt = 0; } catch(e) {}
        try { llExactAudio.stop(); } catch(e) {}
        try { llExact.stop(); } catch(e) {}
        llListener.release();
        try {
            llPlayer.audio.pause();
            llPlayer.audio.removeAttribute('src');
            llPlayer.audio.load();
        } catch(e) {}
        setTimeout(function(){
            llPlayer.suppressNativePause = false;
            llPlayer.ignoringStreamErrors = false;
        }, 200);
        llPlayer.fppIdle = true;
        $('#ll_badge').removeClass('ll-badge-live ll-badge-warn').addClass('ll-badge-idle').text('Idle');
        $('#ll_wave').addClass('paused');
        $('#ll_status_text').html('<span class="text-secondary">' +
            escHtml('Playlist ended' + (reason ? ' — ' + reason : '')) + '</span>');
        $('#ll_btn_play').val('▶ Play');
        $('#ll_btn_play').attr('onclick', 'llPlayer.play();');
        $('#ll_timing').hide();
        $('#ll_enable_audio').hide();
    },
    onExactEnded: function(reason) {
        llPlayer.onFppIdle(reason);
    },

    init: function() {
        llListener.init();
        llPlayer.audio = document.getElementById('ll_audio');
        // Mute is never persisted: every page load starts audible.
        llPlayer.isMuted = false;
        llPlayer.audio.muted = false;
        // Autoplay: a persisted flag from an earlier page load must never
        // suppress the FPP-status-driven start.
        llPlayer.userPaused = false;
        // Load saved volume
        var savedVol = localStorage.getItem('fpp-ListenLive-volume');
        if (savedVol !== null) {
            var v = parseInt(savedVol, 10);
            if (!isNaN(v) && v >= 0 && v <= 100) {
                document.getElementById('ll_vol').value = v;
                document.getElementById('ll_vol_label').textContent = v + '%';
                llPlayer.audio.volume = v / 100;
            }
        } else {
            llPlayer.audio.volume = 0.8;
        }
        try { llExact.init(); } catch(e) { console.warn('Exact init error', e); }
        try { llExactAudio.init(); } catch(e) { console.warn('ExactAudio init error', e); }
        // Only one sync engine at a time: Web Audio owns exact timing when on,
        // otherwise the native playbackRate poller takes over.
        llExact.useExact = !llExactAudio.useAudio;
        $('#ll_exact_toggle').prop('checked', llExactAudio.useAudio);
        llPlayer.syncNativeMute();
        llPlayer.audio.addEventListener('playing', function() {
            // The hidden bridge is not the active player while exact owns
            // output; LIVE is set by the exact engine when its first Web Audio
            // block actually sounds. In blocked/fallback/native mode the
            // visible native stream does mark live.
            if (!llPlayer.audio.muted && !llPlayer.audio.paused && llPlayer.audio.readyState >= 2 &&
                !llPlayer.nativeIsBridge()) {
                llPlayer.markLive();
            }
            try { if (llExact.useExact) llExact.start(); } catch(e) {}
            try { if (llExactAudio.useAudio) llExactAudio.start(); } catch(e) {}
        });
        llPlayer.audio.addEventListener('play', function() {
            // Native controls are hidden while exact owns output, but a script
            // or media key could still call play(). Never allow both paths to
            // be audible at once.
            if (llPlayer.exactOwnsOutput()) llPlayer.parkNativeAudio();
        });
        llPlayer.audio.addEventListener('volumechange', function() {
            llPlayer.onNativeVolumeChange();
        });
        llPlayer.audio.addEventListener('pause', function() {
            // Parked because Web Audio is audible, or this is a reconnect/seek
            // bridge, not a user Pause.
            if (llPlayer.nativeSuspended || llPlayer.suppressNativePause || llPlayer.nativeParked ||
                llPlayer.nativeIsBridge()) return;
            // Only mark as paused if not ended and not seeking reconnect
            if (!llPlayer.audio.ended && !llPlayer.reconnecting) {
                llPlayer.isPlaying = false;
                llPlayer.setUserPaused(true);
                llPlayer.trackChangePending = false;
                clearTimeout(llPlayer.trackChangeTimeout);
                clearTimeout(llPlayer.stalledTimer);
                clearTimeout(llPlayer.waitingTimer);
                try { llExact.stop(); } catch(e) {}
                try { llExactAudio.stop(); } catch(e) {}
                try { if (llPlayer.audio) llPlayer.audio.playbackRate = 1.0; } catch(e) {}
                llListener.release();
                $('#ll_timing').hide();
                if ('mediaSession' in navigator) { try { navigator.mediaSession.metadata = null; } catch(e) {} }
                $('#ll_badge').removeClass('ll-badge-live').addClass('ll-badge-idle').text('Paused');
                $('#ll_wave').addClass('paused');
                $('#ll_btn_play').val('▶ Play');
                $('#ll_btn_play').attr('onclick', 'llPlayer.play();');
            }
        });
        llPlayer.audio.addEventListener('ended', function() {
            // The native bridge ends at every file boundary by design. Never
            // reconnect it while exact audio is running.
            if (llPlayer.nativeIsBridge()) return;
            // The live capture stream can end at a track boundary or capture
            // gap. Let the status poll update display; reconnect only if the
            // stream is still ended after 2s and nothing re-opened it.
            if (llPlayer.isPlaying) {
                $('#ll_status_text').html('<span class="text-secondary">Live stream ended — waiting for next audio...</span>');
                setTimeout(function(){
                    if (llPlayer.isPlaying && llPlayer.audio.ended) {
                        llPlayer.reconnect();
                    }
                }, 2000);
            }
        });
        llPlayer.audio.addEventListener('suspend', function() {
            if (llPlayer.nativeIsBridge() || llPlayer.nativeSuspended) return;
            if (llPlayer.isPlaying && !llPlayer.trackChangePending && !llPlayer.initialConnect) {
                // Browser suspended download (e.g. tab throttled) — try to resume
                setTimeout(function(){
                    if (llPlayer.isPlaying && llPlayer.audio.paused && !llPlayer.audio.ended) {
                        var p = llPlayer.audio.play();
                        if (p && p.catch) p.catch(function(){});
                    }
                }, 1000);
            }
        });
        llPlayer.audio.addEventListener('error', function() {
            // Idle is not an error: the /stream endpoint has nothing to serve.
            // Do not diagnose or reconnect while FPP is idle or while we are
            // deliberately tearing the stream down.
            if (llPlayer.ignoringStreamErrors || llPlayer.fppIdle || !llPlayer.isPlaying) return;
            if (llPlayer.nativeIsBridge()) return;
            var err = llPlayer.audio.error;
            var code = err ? err.code : 0;
            var msg = 'Stream error (code ' + code + ')';
            if (code === 4) msg += ' — source returned no audio or unsupported format';
            if (code === 2) msg += ' — network error';
            if (code === 3) msg += ' — decoding failed';
            llPlayer.reconnectAttempts = (llPlayer.reconnectAttempts || 0) + 1;
            $('#ll_badge').removeClass('ll-badge-live ll-badge-idle').addClass('ll-badge-warn').text('Error');
            $('#ll_status_text').html('<span class="text-danger">' + escHtml(msg) + ' (attempt ' + llPlayer.reconnectAttempts + '). Checking diagnostics...</span>');
            // Fetch diagnostics to show helpful hint — distinguish idle (no file) from capture failure
            $.ajax({
                url: 'api/plugin/fpp-ListenLive/diagnostics',
                type: 'GET',
                dataType: 'json',
                success: function(d) {
                    var hint = '';
                    var isIdle = !d.fallback_media || (!d.fallback_media.path && !d.fallback_media.streamUrl);
                    if (isIdle) {
                        hint = ' — FPP is idle (no media playing). Start a playlist — playback will be available when audio is playing.';
                    } else if (!d.detection || !d.detection.ffmpeg) {
                        hint = ' — ffmpeg missing';
                    } else if (!d.detection.pipewire && !d.detection.pulse && !d.detection.alsa) {
                        hint = ' — no capture devices detected. Check Diagnostics and FPP Audio settings (PipeWire/Pulse).';
                    } else if (d.detection && !d.detection.liveAvailable) {
                        hint = ' — live fallback not available. Ensure FPP audio is playing and the PipeWire/Pulse monitor is accessible.';
                    } else {
                        hint = ' — live fallback capture failed, check logs for ffmpeg stderr';
                    }
                    $('#ll_status_text').html('<span class="text-danger">' + escHtml(msg) + hint + '</span> <span class="text-secondary" style="font-size:12px;">Check Diagnostics & Logs tabs. Will retry...</span>');
                },
                error: function() {
                    $('#ll_status_text').html('<span class="text-danger">' + escHtml(msg) + '</span> <span class="text-secondary">Could not load diagnostics — will retry...</span>');
                }
            });
            // Auto reconnect with backoff if we were playing (max 5 attempts, then pause)
            if (llPlayer.isPlaying) {
                if (llPlayer.reconnectAttempts > 8) {
                    $('#ll_status_text').html('<span class="text-danger">Gave up after multiple errors — click Play to retry</span>');
                    llPlayer.isPlaying = false;
                    $('#ll_badge').removeClass('ll-badge-live ll-badge-idle').addClass('ll-badge-warn').text('Error');
                    $('#ll_wave').addClass('paused');
                    $('#ll_btn_play').val('▶ Play');
                    $('#ll_btn_play').attr('onclick', 'llPlayer.play();');
                    return;
                }
                var backoff = Math.min(8000, 1000 * Math.pow(1.5, llPlayer.reconnectAttempts - 1));
                // If track just changed, wait a bit longer
                if (llPlayer.lastMedia && llPlayer.reconnectAttempts === 1) backoff = Math.max(backoff, 1500);
                setTimeout(function() { if (llPlayer.isPlaying) llPlayer.reconnect(); }, backoff);
            }
        });
        llPlayer.audio.addEventListener('stalled', function() {
            if (llPlayer.nativeIsBridge() || llPlayer.trackChangePending || llPlayer.initialConnect) return;
            clearTimeout(llPlayer.stalledTimer);
            var isLongPlayStalled = llPlayer.audio.currentTime > 50;
            llPlayer.stalledTimer = setTimeout(function(){
                if (llPlayer.audio.readyState < 2 && llPlayer.isPlaying && !llPlayer.audio.paused && !llPlayer.trackChangePending && !llPlayer.initialConnect) {
                    var played = llPlayer.audio.currentTime;
                    var isLongPlay = played > 50;
                    $('#ll_status_text').html('<span class="text-warning">Buffering' + (isLongPlay ? ' (long play)': '') + '...</span>');
                    clearTimeout(llPlayer.stalledTimer);
                    llPlayer.stalledTimer = setTimeout(function(){
                        if (llPlayer.audio.readyState < 2 && llPlayer.isPlaying && !llPlayer.trackChangePending) {
                            $('#ll_status_text').html('<span class="text-warning">Buffering timeout — re-syncing...</span>');
                            llPlayer.reconnect();
                        }
                    }, isLongPlay ? 2000 : 4000);
                }
            }, isLongPlayStalled ? 800 : 1500);
        });
        llPlayer.audio.addEventListener('waiting', function() {
            if (llPlayer.nativeIsBridge() || llPlayer.trackChangePending || llPlayer.initialConnect) return;
            clearTimeout(llPlayer.waitingTimer);
            llPlayer.waitingTimer = setTimeout(function(){
                if (llPlayer.audio.readyState < 3 && llPlayer.isPlaying && !llPlayer.audio.paused && !llPlayer.trackChangePending && !llPlayer.initialConnect) {
                    $('#ll_status_text').html('<span class="text-warning">Buffering...</span>');
                }
            }, 1500);
        });
        llPlayer.audio.addEventListener('canplay', function() {
            clearTimeout(llPlayer.stalledTimer);
            clearTimeout(llPlayer.waitingTimer);
            if ($('#ll_status_text').text().indexOf('Buffering') !== -1 && llPlayer.isPlaying) {
                $('#ll_status_text').html(llPlayer.streamingStatusHtml());
            }
        });
        llPlayer.audio.addEventListener('progress', function() {
            if (llPlayer.audio.readyState >= 3) {
                clearTimeout(llPlayer.stalledTimer);
                clearTimeout(llPlayer.waitingTimer);
            }
        });
        document.addEventListener('visibilitychange', function() {
            if (!document.hidden && !llPlayer.nativeSuspended && llPlayer.isPlaying && llPlayer.audio.paused && !llPlayer.audio.ended) {
                var p = llPlayer.audio.play();
                if (p && p.catch) p.catch(function(){});
            }
        });
        llPlayer.installGestureRetry();
        window.addEventListener('pagehide', function() { llListener.release(); });
        window.addEventListener('beforeunload', function() { llListener.release(); });
        llPlayer.refreshStatus();
        // 1 Hz: /status is only display state. The exact clock polls /sync at
        // 4 Hz on its own; doubling up on status was pure CPU load.
        setInterval(llPlayer.refreshStatus, 1000);
        llPlayer.refreshDiagnostics();
    },

    play: function() {
        var a = llPlayer.audio;
        llPlayer.isPlaying = true;
        llPlayer.setUserPaused(false);
        llPlayer.autoPlayBlocked = false;
        llPlayer.nativeSuspended = false;
        // This runs from a user click, so record the fresh activation state.
        llPlayer.autoplayPolicy = llPlayer.describeAutoplayPolicy();
        $('#ll_status_text').html('<span class="text-success">Connecting...</span>');
        // If exact Web Audio is enabled, start it immediately from this
        // gesture instead of waiting for the native stream's 'playing' event.
        // That way playback still works if live capture is temporarily down.
        if (llExactAudio.useAudio) {
            try { llExactAudio.start(true); } catch(e) { console.warn('exact start failed', e); }
        }
        // Web Audio takes over when it actually schedules a chunk; until then
        // the native stream stays audible as a hidden startup bridge. Start/
        // reuse Web Audio from this play path too (Pause → Play, or live
        // stream temporarily down). Explicit Play always opens a fresh live
        // stream. Reusing a failed or paused element keeps its old error/buffer
        // and makes recovery appear to do nothing.
        a.src = llPlayer.buildUrl();
        a.load();
        if (llExactAudio.useAudio) {
            llPlayer.updateNativePlayerVisibility();
            llPlayer.syncNativeMute();
            a.muted = llPlayer.isMuted;
            var p2 = a.play(); if (p2 && p2.catch) p2.catch(function(e){ llPlayer.handleNativeStreamError(e); });
            llPlayer.initialConnect = true;
            clearTimeout(llPlayer.initialConnectTimer);
            llPlayer.initialConnectTimer = setTimeout(function(){ llPlayer.initialConnect = false; }, 5000);
            return;
        }
        llPlayer.initialConnect = true;
        clearTimeout(llPlayer.initialConnectTimer);
        llPlayer.initialConnectTimer = setTimeout(function(){ llPlayer.initialConnect = false; }, 5000);
        var p = a.play();
        if (p && p.catch) {
            p.catch(function(e) { llPlayer.handleNativeStreamError(e); });
        }
    },

    // Attempt auto-start on page load. Web Audio is tried first: some browsers
    // allow an AudioContext even when they block <audio> autoplay. The native
    // stream is still requested as the fallback transport.
    autoPlay: function() {
        var a = llPlayer.audio;
        llPlayer.isPlaying = true;
        llPlayer.setUserPaused(false);
        llPlayer.autoPlayBlocked = false;
        llPlayer.nativeSuspended = false;
        $('#ll_status_text').html('<span class="text-success">Connecting...</span>');
        if (llExactAudio.useAudio && window.AudioContext) {
            try { llExactAudio.start(); } catch(e) { console.warn('exact autoStart failed', e); }
        }
        llPlayer.updateNativePlayerVisibility();
        llPlayer.syncNativeMute();
        // Record why a browser might refuse: an FPP iframe without
        // allow="autoplay" or a page with no prior user activation.
        llPlayer.autoplayPolicy = llPlayer.describeAutoplayPolicy();
        if (llExactAudio.ctx && llExactAudio.ctx.state === 'suspended') {
            try { var r = llExactAudio.ctx.resume(); if (r && r.catch) r.catch(function(){}); } catch(e) {}
        }
        if (!a.src || a.src === window.location.href) {
            a.src = llPlayer.buildUrl();
            a.load();
        }
        var p = a.play();
        if (p && p.catch) {
            p.catch(function(e) {
                // Exact engine primary: the native stream is only a bridge, so
                // an unavailable /stream must not show a tap prompt.
                llPlayer.handleNativeStreamError(e);
            });
        }
        llPlayer.initialConnect = true;
        clearTimeout(llPlayer.initialConnectTimer);
        llPlayer.initialConnectTimer = setTimeout(function(){ llPlayer.initialConnect = false; }, 5000);
    },

    // Browser policy fallback: resume on the user's first interaction anywhere
    // on the page, not just on the small button.
    installGestureRetry: function() {
        if (llPlayer.gestureRetryAdded) return;
        llPlayer.gestureRetryAdded = true;
        var retry = function() {
            if (!llPlayer.autoPlayBlocked) return;
            llPlayer.enableAudioFromGesture();
        };
        document.addEventListener('pointerdown', retry);
        document.addEventListener('keydown', retry);
    },

    describeAutoplayPolicy: function() {
        var activated = navigator.userActivation ? navigator.userActivation.hasBeenActive : null;
        var allowed = null;
        try {
            if (document.permissionsPolicy && document.permissionsPolicy.allowsFeature) {
                allowed = document.permissionsPolicy.allowsFeature('autoplay');
            }
        } catch(e) {}
        return 'activation=' + (activated === null ? '?' : activated) +
            ' autoplay=' + (allowed === null ? '?' : allowed);
    },

    handleNativeStreamError: function(e) {
        // When Exact Web Audio is primary, /stream is only a warm fallback/
        // bridge. If live capture is unavailable the native element rejects
        // with NotSupportedError or a media error; ignore it and let the exact
        // engine own playback/state (it reports its own fallback failures).
        if (llPlayer.exactAudioPrimary()) {
            console.warn('ListenLive: native stream unavailable; Exact Web Audio remains primary',
                e && e.name ? e.name : 'error', e && e.message ? e.message : '');
            return;
        }
        llPlayer.handlePlayError(e);
    },

    handleExactBlocked: function(reason) {
        // The browser refused to run AudioContext without a user gesture. Do
        // not tear down or mute the native stream: if it is already audible,
        // keep it playing and show the native controls while asking for a tap
        // to start exact sync. If native is blocked too, show the same tap
        // prompt as a normal autoplay block.
        llPlayer.initialConnect = false;
        llPlayer.autoPlayBlocked = true;
        var a = llPlayer.audio;
        var nativeAudible = !!(a && !a.paused && !a.ended && a.readyState >= 2 && !llPlayer.nativeParked);
        llPlayer.updateNativePlayerVisibility();
        $('#ll_enable_audio').show();
        if (nativeAudible) {
            llPlayer.isPlaying = true;
            $('#ll_badge').removeClass('ll-badge-idle ll-badge-warn').addClass('ll-badge-live').text('● LIVE');
            $('#ll_wave').removeClass('paused');
            $('#ll_btn_play').val('❚❚ Pause');
            $('#ll_btn_play').attr('onclick', 'llPlayer.pause();');
            $('#ll_status_text').html('<span class="text-warning">Live stream playing — tap to start exact sync</span>');
        } else {
            llPlayer.isPlaying = false;
            var msg = 'Audio is blocked until you tap Play (browser autoplay policy).';
            if (llPlayer.autoplayPolicy) msg += ' [' + llPlayer.autoplayPolicy + ']';
            $('#ll_status_text').html('<span class="text-danger">' + escHtml(msg) + '</span>');
            $('#ll_badge').removeClass('ll-badge-live ll-badge-warn').addClass('ll-badge-idle').text('Tap Play');
            $('#ll_btn_play').val('▶ Play');
            $('#ll_btn_play').attr('onclick', 'llPlayer.play();');
        }
    },

    handlePlayError: function(e) {
        llPlayer.initialConnect = false;
        llPlayer.isPlaying = false;
        llPlayer.autoPlayBlocked = true;
        llPlayer.updateNativePlayerVisibility();
        var name = e && e.name ? e.name : '';
        var blocked = !!(name === 'NotAllowedError' || name === 'SecurityError');
        var msg;
        var prior = (typeof llExactAudio !== 'undefined' && llExactAudio.lastError) ? String(llExactAudio.lastError) : '';
        if (blocked) {
            msg = 'Audio is blocked until you tap Play (browser autoplay policy).';
        } else if (name === 'NotSupportedError' || prior) {
            msg = 'Live stream unavailable (' + (prior || (e && e.message ? e.message : 'unsupported source')) +
                ') — check Diagnostics/Logs, enable Exact sync if available, then click Play again.';
        } else {
            msg = 'Playback failed: ' + (e && e.message ? e.message : 'unknown error') + ' — click Play again.';
        }
        if (llPlayer.autoplayPolicy) msg += ' [' + llPlayer.autoplayPolicy + ']';
        console.warn('ListenLive: autoplay blocked', e && e.name ? e.name : 'unknown', llPlayer.autoplayPolicy);
        $('#ll_status_text').html('<span class="text-danger">' + escHtml(msg) + '</span>');
        $('#ll_badge').removeClass('ll-badge-live ll-badge-warn').addClass('ll-badge-idle').text('Tap Play');
        $('#ll_btn_play').val('▶ Play');
        $('#ll_btn_play').attr('onclick', 'llPlayer.play();');
        $('#ll_enable_audio').show();
        llPlayer.updateNativePlayerVisibility();
    },

    enableAudioFromGesture: function() {
        if (Date.now() - llPlayer.lastGestureStart < 500) return;
        llPlayer.lastGestureStart = Date.now();
        // Keep the prompt visible until markLive() confirms audible output.
        llPlayer.autoPlayBlocked = false;
        llPlayer.setUserPaused(false);
        if (llExactAudio.ctx && llExactAudio.ctx.state === 'suspended') {
            try { llExactAudio.ctx.resume(); } catch(e) {}
        }
        llPlayer.play();
    },

    pause: function() {
        // Set state first: llExactAudio.stop() re-evaluates native muting and
        // must leave the native stream paused along with the rest of playback.
        llPlayer.isPlaying = false;
        llPlayer.setUserPaused(true);
        try { llExact.stop(); } catch(e) {}
        try { llExactAudio.stop(); } catch(e) {}
        llListener.release();
        llPlayer.audio.pause();
        llPlayer.trackChangePending = false;
        clearTimeout(llPlayer.trackChangeTimeout);
        clearTimeout(llPlayer.stalledTimer);
        clearTimeout(llPlayer.waitingTimer);
        $('#ll_badge').removeClass('ll-badge-live ll-badge-warn').addClass('ll-badge-idle').text('Paused');
        $('#ll_wave').addClass('paused');
        $('#ll_btn_play').val('▶ Play');
        $('#ll_btn_play').attr('onclick', 'llPlayer.play();');
        $('#ll_status_text').html('<span class="text-secondary">Paused</span>');
        $('#ll_timing').hide();
        $('#ll_enable_audio').hide();
        if ('mediaSession' in navigator) { try { navigator.mediaSession.metadata = null; } catch(e) {} }
    },

    stop: function() {
        llPlayer.isPlaying = false;
        llPlayer.setUserPaused(true);
        try { llExact.stop(); } catch(e) {}
        try { llExactAudio.stop(); } catch(e) {}
        llListener.release();
        try { if (llPlayer.audio) llPlayer.audio.playbackRate = 1.0; } catch(e) {}
        llPlayer.audio.pause();
        try { llPlayer.audio.removeAttribute('src'); } catch(e) {}
        try { llPlayer.audio.load(); } catch(e) {}
        llPlayer.trackChangePending = false;
        clearTimeout(llPlayer.trackChangeTimeout);
        clearTimeout(llPlayer.stalledTimer);
        clearTimeout(llPlayer.waitingTimer);
        $('#ll_timing').hide();
        if ('mediaSession' in navigator) { try { navigator.mediaSession.metadata = null; } catch(e) {} }
        $('#ll_badge').removeClass('ll-badge-live ll-badge-warn').addClass('ll-badge-idle').text('Stopped');
        $('#ll_wave').addClass('paused');
        $('#ll_status_text').html('<span class="text-secondary">Stopped</span>');
        $('#ll_btn_play').val('▶ Play');
        $('#ll_btn_play').attr('onclick', 'llPlayer.play();');
        $('#ll_enable_audio').hide();
    },

    reconnect: function(force) {
        // Native bridge events are not a reason to restart the exact engine.
        if (!force && llPlayer.nativeIsBridge()) return;
        llPlayer.reconnecting = true;
        clearTimeout(llPlayer.reconnectTimer);
        llPlayer.reconnectTimer = setTimeout(function(){ llPlayer.reconnecting = false; }, 8000);
        try { llExact.stop(); } catch(e) {}
        if (llExactAudio.useAudio && llExactAudio.blocked) {
            // Exact is selected but its AudioContext is blocked; the visible
            // native stream is the current audible transport, so reconnect it
            // without discarding the blocked exact state needed by the prompt.
            llPlayer.audio.src = llPlayer.buildUrl();
            llPlayer.audio.load();
            llPlayer.audio.muted = llPlayer.isMuted;
            var pb = llPlayer.audio.play();
            if (pb && pb.catch) pb.catch(function(){});
            $('#ll_status_text').html('<span class="text-warning">Reconnecting live stream...</span>');
            llPlayer.isPlaying = true;
            return;
        }
        if (llExactAudio.useAudio) {
            // Exact Web Audio owns playback: restart only the chunk engine.
            // Do not reload /stream here — an unavailable capture source would
            // burn the bounded probe budget and its error would fight exact
            // playback. Keep any working native bridge as-is for the gap.
            llPlayer.isPlaying = true;
            llExactAudio.lastFallbackAt = 0;
            try { llExactAudio.stop(); } catch(e) {}
            llPlayer.updateNativePlayerVisibility();
            llPlayer.resumeNative();
            $('#ll_status_text').html('<span class="text-warning">Re-syncing (AudioContext)...</span>');
            setTimeout(function(){ if (llPlayer.isPlaying) llExactAudio.start(true); }, 300);
            return;
        }
        try { llExactAudio.stop(); } catch(e) {}
        llPlayer.audio.pause();
        llPlayer.audio.src = llPlayer.buildUrl();
        llPlayer.audio.load();
        var p = llPlayer.audio.play();
        if (p && p.catch) p.catch(function(){});
        $('#ll_status_text').html('<span class="text-warning">Reconnecting...</span>');
        llPlayer.isPlaying = true;
        try { if (llExact.useExact) setTimeout(function(){ if (llPlayer.isPlaying) llExact.start(); }, 500); } catch(e) {}
    },

    setVolume: function(v) {
        v = parseInt(v, 10);
        if (isNaN(v)) return;
        v = Math.max(0, Math.min(100, v));
        document.getElementById('ll_vol_label').textContent = v + '%';
        localStorage.setItem('fpp-ListenLive-volume', v);
        if (v > 0 && llPlayer.isMuted) {
            llPlayer.isMuted = false;
            $('#ll_mute_btn').val('Mute');
        }
        llPlayer.syncNativeMute();
    },

    toggleMute: function() {
        llPlayer.isMuted = !llPlayer.isMuted;
        $('#ll_mute_btn').val(llPlayer.isMuted ? 'Unmute' : 'Mute');
        // Unmute keeps the slider value and never resets it to a stale
        // pre-mute value; syncNativeMute applies both native and exact gains.
        llPlayer.syncNativeMute();
    },

    formatTime: function(sec) {
        sec = Math.max(0, Math.floor(sec));
        var m = Math.floor(sec / 60), s = sec % 60;
        return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
    },
    updateTiming: function(elapsed, duration, media, isBackground) {
        if (!llPlayer.isPlaying) {
            $('#ll_timing').hide();
            return;
        }
        var el = elapsed || 0, du = duration || 0;
        $('#ll_time_elapsed').text(llPlayer.formatTime(el));
        if (du > 0) {
            $('#ll_time_duration').text(llPlayer.formatTime(du));
            $('#ll_time_remaining').text('-' + llPlayer.formatTime(Math.max(0, du - el)) + ' remaining');
            $('#ll_progress').css('width', Math.min(100, (el/du)*100) + '%');
        } else {
            $('#ll_time_duration').text(du ? llPlayer.formatTime(du) : 'Live');
            $('#ll_time_remaining').text(du ? '' : 'Live • chunked');
            $('#ll_progress').css('width', el > 0 ? '100%' : '0%');
        }
        $('#ll_timing').show();
        // Media Session for lock-screen
        if ('mediaSession' in navigator && media) {
            try {
                navigator.mediaSession.metadata = new MediaMetadata({
                    title: media.split('/').pop().split('.')[0] || 'Listen Live',
                    artist: 'FPP • ' + (isBackground ? 'Background' : 'Show'),
                    album: 'FPP Listen Live'
                });
                if (du > 0 && 'setPositionState' in navigator.mediaSession) {
                    navigator.mediaSession.setPositionState({duration: du, playbackRate: 1, position: Math.min(el, du)});
                }
            } catch(e) {}
        }
    },
    refreshStatus: function() {
        $.ajax({
            url: 'api/plugin/fpp-ListenLive/status',
            type: 'GET',
            dataType: 'json',
            success: function(d) {
                if (!d.success) {
                    $('#ll_status_text').html('<span class="text-danger">' + (d.error || 'Unknown error') + '</span>');
                    return;
                }
                var s = d.fpp_status || {};
                var np = d.now_playing || {};
                var settings = d.settings || {};
                var fppdReachable = !!d.fpp_status;
                var bgPlaying = !!(d.background_status && (d.background_status.backgroundMusicRunning ||
                    d.background_status.isPlaying || d.background_status.playing));
                var isBackgroundPlaying = bgPlaying || !!d.afterhours_playing;

                // Badge based on FPP status + background/after-hours
                var statusName = (s.status_name || s.status || '').toString().toLowerCase();
                var fppPlaying = statusName.indexOf('playing') !== -1 || statusName.indexOf('active') !== -1;
                var fppPaused = statusName === 'paused' || statusName === 'pause';
                var isPlaying = fppPlaying || isBackgroundPlaying;
                if (!settings.enabled) isPlaying = false;
                if (fppPaused && llPlayer.isPlaying && llPlayer.onFppPaused) {
                    llPlayer.onFppPaused();
                }

                // Clean shutdown when FPP finishes and there is no background
                // music. Three consecutive 1 Hz polls avoid stopping during the
                // gap between playlist items; a reported media key also counts
                // as "not idle" even if status_name briefly flips.
                var rawPl = s.current_playlist;
                var plName = typeof rawPl === 'string' ? rawPl : (rawPl && rawPl.playlist ? rawPl.playlist : '');
                var hasMediaNow = !!((s.current_song && s.current_song !== 'false') ||
                    (s.current_sequence && s.current_sequence !== 'false') || plName);
                var isFppIdle = !fppPlaying && !fppPaused && !isBackgroundPlaying && !hasMediaNow;
                llPlayer.fppIdle = isFppIdle;
                if (isFppIdle) {
                    if (++llPlayer.idleStatusCount >= 3 && llPlayer.isPlaying &&
                        !llPlayer.reconnecting && !llPlayer.trackChangePending) {
                        llPlayer.onFppIdle('FPP is idle');
                    }
                } else {
                    llPlayer.idleStatusCount = 0;
                }
                if (!llPlayer.isPlaying) {
                    if (fppPaused) {
                        $('#ll_badge').removeClass('ll-badge-live ll-badge-idle ll-badge-warn').addClass('ll-badge-idle').text('Paused');
                    } else if (isPlaying) {
                        var label = isBackgroundPlaying && !s.current_song ? 'Background Playing' : 'FPP Playing';
                        $('#ll_badge').removeClass('ll-badge-idle ll-badge-live ll-badge-warn').addClass('ll-badge-warn').text(label);
                    } else {
                        $('#ll_badge').removeClass('ll-badge-live ll-badge-warn').addClass('ll-badge-idle').text('Idle');
                    }
                }
                // Now playing — also check background/after-hours when FPP idle for display only
                // (exact sync plays FPP's current media; the live fallback captures FPP's output)
                var rawPlaylist = s.current_playlist;
                var playlistStr = '';
                if (typeof rawPlaylist === 'string') playlistStr = rawPlaylist;
                else if (rawPlaylist && typeof rawPlaylist === 'object' && rawPlaylist.playlist) playlistStr = rawPlaylist.playlist;
                var media = s.current_song || s.current_sequence || playlistStr || '';
                if (typeof media === 'object') {
                    if (media.playlist || media.count !== "0") media = JSON.stringify(media);
                    else media = '';
                }
                // When FPP itself is idle but BackgroundMusic/AfterHours is
                // driving audio, use the detected media so the page can
                // auto-start and show what is playing.
                if ((!media || media === 'false' || media === '') && isBackgroundPlaying &&
                    d.fallback_media && d.fallback_media.media) {
                    media = d.fallback_media.media;
                }
                // Media key is needed by the timing dedup below as well as by
                // track-change detection later in this poll, so compute it once
                // here before either use (var hoisting made it undefined below).
                var currentMediaKey = (media || '') + '|' + (s.current_playlist || '') + '|' + (isBackgroundPlaying ? 'background' : 'fpp') + '|' + (media || '');
                // Auto-play: FPP is the transport authority. If a show is
                // already on air when the page opens (or starts later), begin
                // listening without a click. An explicit Pause and a browser
                // autoplay block both suppress further attempts.
                if (settings.enabled && isPlaying && !fppPaused && media && media !== 'false' &&
                    !llPlayer.isPlaying && !llPlayer.userPaused &&
                    !llPlayer.autoPlayBlocked && !llPlayer.reconnecting) {
                    llPlayer.autoPlay();
                }
                // Background/after-hours for UI badge/display (exact sync uses FPP media; live fallback captures output)
                // isBackgroundPlaying already set from background_status/afterhours_status above
                if (!media || media === 'false' || media === '') {
                    $('#ll_nowplaying').html('<span class="text-secondary">Nothing playing — FPP is idle</span>');
                    $('#ll_elapsed').text('—');
                    $('#ll_timing').hide();
                } else {
                    var elapsed = s.seconds_elapsed || s.time_elapsed || np.seconds_elapsed || 0;
                    var remaining = s.seconds_remaining || s.time_remaining || '';
                    var durationForBar = 0;
                    // For background/after-hours, use direct background status for display
                    if (isBackgroundPlaying) {
                        if (d.background_status && typeof d.background_status.trackElapsed === 'number') {
                            elapsed = d.background_status.trackElapsed;
                            if (typeof d.background_status.trackDuration === 'number' && d.background_status.trackDuration > 0) {
                                durationForBar = d.background_status.trackDuration;
                                remaining = Math.max(0, durationForBar - elapsed);
                            }
                        } else if (d.fallback_media && typeof d.fallback_media.elapsed === 'number' && d.fallback_media.elapsed > 0) {
                            elapsed = d.fallback_media.elapsed;
                            if (typeof d.fallback_media.duration === 'number' && d.fallback_media.duration > 0) {
                                durationForBar = d.fallback_media.duration;
                                remaining = Math.max(0, durationForBar - elapsed);
                            }
                        }
                    } else {
                        // For FPP, derive duration from status when available
                        if (typeof s.seconds_remaining === 'number' && typeof s.seconds_elapsed === 'number') {
                            durationForBar = s.seconds_elapsed + s.seconds_remaining;
                        }
                    }
                    $('#ll_nowplaying').text(media);
                    var shownTotal = durationForBar || (typeof remaining === 'number' ? (parseFloat(elapsed) || 0) + remaining : 0);
                    $('#ll_elapsed').text(llPlayer.formatTime(parseFloat(elapsed) || 0) +
                        (shownTotal > 0 ? ' / ' + llPlayer.formatTime(shownTotal) : ''));
                    // Update custom timing bar + Media Session only when playing
                    var displayElapsed = elapsed;
                    var displayDuration = durationForBar;
                    if (llPlayer.isPlaying) {
                        var duNum = displayDuration;
                        if (!duNum) {
                            if (isBackgroundPlaying && d.background_status && typeof d.background_status.trackDuration === 'number') duNum = d.background_status.trackDuration;
                            else if (typeof s.seconds_remaining === 'number' && typeof s.seconds_elapsed === 'number') duNum = s.seconds_elapsed + s.seconds_remaining;
                            else if (remaining && !isNaN(parseInt(remaining))) duNum = parseInt(displayElapsed) + parseInt(remaining);
                        }
                        // Half-second dedup — mirrors PulseMesh SendMediaSyncPacket curTS
                        var curHalf = Math.floor((parseFloat(displayElapsed)||0) * 2);
                        var duHalf = duNum ? Math.floor(duNum * 2) : -1;
                        var lastDuHalf = llPlayer.lastDuHalf;
                        if (curHalf !== llPlayer.lastElapsedHalf || duHalf !== lastDuHalf || llPlayer.lastMedia !== currentMediaKey) {
                            llPlayer.updateTiming(parseInt(displayElapsed)||0, duNum, media, isBackgroundPlaying);
                            llPlayer.lastElapsedHalf = curHalf;
                            llPlayer.lastDuHalf = duHalf;
                        }
                        // Confidence at read time (250ms settle window) — like PendingInsertMirror view(now)
                        var conf = 'exact';
                        if (llPlayer.lastMediaAnnouncedAtMono !== null) {
                            var age = llClock.monotonicMs() - llPlayer.lastMediaAnnouncedAtMono;
                            if (age < 250) conf = 'unresolved';
                        }
                        // Prefer server confidence if fresher (server monotonic vs client mono not comparable, but server knows announce)
                        if (d.timing && d.timing.confidence === 'unresolved') conf = 'unresolved';
                        if (conf === 'unresolved' && llPlayer.isPlaying) {
                            $('#ll_time_remaining').text($('#ll_time_remaining').text() + ' • syncing');
                        }
                    } else {
                        $('#ll_timing').hide();
                        if ('mediaSession' in navigator) {
                            try { navigator.mediaSession.metadata = null; } catch(e) {}
                        }
                    }
                    if (isBackgroundPlaying && !s.current_song && (bgPlaying || d.afterhours_playing)) {
                        var bgType = bgPlaying ? 'background' : 'afterhours';
                        $('#ll_nowplaying').html(escHtml(media) + ' <span class="ll-badge" style="background:var(--bs-success);color:var(--bs-white);font-size:11px;">via ' + escHtml(bgType) + '</span>');
                    }
                }
                // Also show background status in playlist/sequence when idle
                var bgPlaylist = (d.background_status && (d.background_status.playlist || d.background_status.backgroundMusicPlaylist || d.background_status.currentTrack)) || '';
                // Handle s.current_playlist being object like {"playlist":"Ghostbusters...","count":"1"} vs string
                var curPlaylistStr = '';
                if (typeof s.current_playlist === 'string') curPlaylistStr = s.current_playlist;
                else if (s.current_playlist && typeof s.current_playlist === 'object' && s.current_playlist.playlist) curPlaylistStr = s.current_playlist.playlist;
                else if (np.current_playlist && typeof np.current_playlist === 'string') curPlaylistStr = np.current_playlist;
                if (!curPlaylistStr && bgPlaylist) {
                    $('#ll_playlist').text(bgPlaylist + ' (BackgroundMusic)');
                } else {
                    $('#ll_playlist').text(curPlaylistStr || (fppdReachable ? '—' : '— (FPPD not reachable)'));
                }
                if (!s.current_sequence && isBackgroundPlaying) {
                    $('#ll_sequence').text('— (background active)');
                } else {
                    $('#ll_sequence').text(s.current_sequence || (fppdReachable ? '—' : '— (FPPD not reachable)'));
                }
                $('#ll_src').text(settings.source || 'auto');
                $('#ll_bitrate').text(settings.bitrate || '128k');

                // Track change — deadline-at-read confidence (mirrors PendingInsertMirror settle)
                var mediaChanged = llPlayer.lastMedia !== currentMediaKey && currentMediaKey;
                if (mediaChanged) {
                    llPlayer.lastMediaAnnouncedAtMono = llClock.monotonicMs();
                    if (llExact.useExact && llPlayer.isPlaying) {
                        // Reset exact anchors on track change (exact media playback)
                        llExact.stop();
                        setTimeout(function(){ if (llPlayer.isPlaying) llExact.start(); }, 250);
                    }
                }
                // Track the media key so the next poll can detect a track change.
                llPlayer.lastMedia = currentMediaKey;

                // Drift correction is disabled — exact scheduling and live fallback are gapless.
                // Clear the display drift trackers whenever playback stops.
                if (!llPlayer.isPlaying) {
                    llPlayer.streamStartElapsed = null;
                    llPlayer.streamStartTime = null;
                    llPlayer.driftChecks = 0;
                }

                if (!fppdReachable && !llPlayer.isPlaying && !isBackgroundPlaying) {
                    $('#ll_nowplaying').html('<span class="text-warning">FPPD not reachable — live fallback may still work, but Now Playing and exact sync are unavailable. Check FPPD is running.</span>');
                }

                if (llPlayer.trackChangePending) {
                    // Keep "Track changed — re-syncing..." until new stream starts
                } else if (!settings.enabled) {
                    $('#ll_status_text').html('<span class="text-danger">Plugin disabled — enable in Config tab</span>');
                } else if (fppPaused) {
                    $('#ll_status_text').html('<span class="text-secondary">FPP playback paused</span>');
                } else if (llPlayer.isPlaying) {
                    $('#ll_status_text').html(llPlayer.streamingStatusHtml() + (fppdReachable ? '' : ' <span class="text-warning" style="font-size:12px;">(FPPD unreachable)</span>') + (isBackgroundPlaying ? ' <span class="text-secondary" style="font-size:12px;">(background)</span>' : ''));
                } else {
                    if (!fppdReachable && !isBackgroundPlaying) {
                        $('#ll_status_text').html('<span class="text-warning">FPPD not reachable — click Play to try the live fallback anyway (Now Playing unavailable)</span>');
                    } else if (isBackgroundPlaying) {
                        $('#ll_status_text').html('<span class="text-success">Background music or AfterHours active — click Play to listen</span>');
                    } else if (isPlaying) {
                        $('#ll_status_text').html('<span class="text-warning">FPP is playing — click Play to listen</span>');
                    } else {
                        $('#ll_status_text').html('<span class="text-secondary">FPP is idle — start a playlist or background music to hear audio</span>');
                    }
                }
            },
            error: function(xhr) {
                var msg = 'Could not reach plugin API';
                try {
                    var r = JSON.parse(xhr.responseText);
                    if (r.error) msg += ': ' + r.error;
                    else if (xhr.status) msg += ' (HTTP ' + xhr.status + ')';
                } catch(e) {
                    if (xhr.status) msg += ' (HTTP ' + xhr.status + ')';
                }
                $('#ll_status_text').html('<span class="text-danger">' + escHtml(msg) + ' — check FPP logs at &lt;mediadir&gt;/logs/plugin-fpp-ListenLive.log</span>');
                $('#ll_stream_info').html('<span class="text-danger">' + escHtml(msg) + '</span>');
            }
        });
    },

    refreshDiagnostics: function() {
        $.ajax({
            url: 'api/plugin/fpp-ListenLive/diagnostics',
            type: 'GET',
            dataType: 'json',
            success: function(d) {
                var det = d.detection || {};
                var html = '<table class="fppTable" style="width:auto;">';
                html += '<tr><td style="padding:4px;"><b>FFmpeg:</b></td><td style="padding:4px;">' + (det.ffmpeg ? '<span class="text-success">Yes</span> (' + escHtml(det.ffmpeg_path) + (det.ffmpeg_pipewire ? ', pipewire demuxer' : '') + ')' : '<span class="text-danger">Not found</span> — install ffmpeg') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Whether FFmpeg binary was found and its path. Required for live fallback capture and exact-sync PCM chunk transcodes."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html += '<tr><td style="padding:4px;"><b>PipeWire:</b></td><td style="padding:4px;">' + (det.pipewire ? '<span class="text-success">Available</span>' : '<span class="text-secondary">Not detected</span>') + (det.pipewire_sources && det.pipewire_sources.length ? ' <span class="text-secondary">(' + escHtml(det.pipewire_sources.slice(0,2).join(', ')) + ')</span>' : '') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="PipeWire availability on FPP 10. Used for live fallback capture; Auto prefers fpp_group_default.monitor. Lists detected monitor sources."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html += '<tr><td style="padding:4px;"><b>PulseAudio:</b></td><td style="padding:4px;">' + (det.pulse ? '<span class="text-success">Available</span> <span class="text-secondary">(pipewire-pulse compat)</span>' : '<span class="text-secondary">Not detected</span>') + (det.pulse_sources && det.pulse_sources.length ? ' <span class="text-secondary">(' + escHtml(det.pulse_sources.slice(0,2).join(', ')) + ')</span>' : '') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="PulseAudio (pipewire-pulse compatibility) availability and detected sources. Auto mode uses .monitor sources for exact copy of output."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html += '<tr><td style="padding:4px;"><b>ALSA:</b></td><td style="padding:4px;">' + (det.alsa ? '<span class="text-success">Available</span>' : '<span class="text-secondary">Not detected</span>') + (det.alsa_devices && det.alsa_devices.length ? ' <span class="text-secondary">(' + escHtml(det.alsa_devices.slice(0,2).join(', ')) + ')</span>' : '') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="ALSA availability and devices (default, hw:0,0 etc). Used when Pulse not available or for direct hardware capture."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                // Detected media is reported for display/diagnostics only; Exact
                // sync uses FPP's current media file, and /stream is the live fallback.
                if (d.fallback_media) {
                    var fm = d.fallback_media;
                    html += '<tr><td style="padding:4px;"><b>Detected media (display only):</b></td><td style="padding:4px;">' + escHtml(fm.type + ': ' + fm.media) + (fm.path ? ' <span class="text-secondary">(' + escHtml(fm.path) + ')</span>' : ' <span class="text-secondary">(file not found for exact sync; live fallback available)</span>') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Detected media from FPP status, BackgroundMusic, or AfterHours. Display only — exact sync plays FPP\'s current media when available; the live fallback captures FPP\'s audio output."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                }
                if (d.background_installed) html += '<tr><td style="padding:4px;"><b>BackgroundMusic:</b></td><td style="padding:4px;">' + (d.background_responding ? '<span class="text-success">Plugin responding</span>' : '<span class="text-warning">Installed, not responding</span>') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="BackgroundMusic plugin status. Plays during idle and is included in live fallback capture via PipeWire."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                if (d.afterhours_installed) html += '<tr><td style="padding:4px;"><b>AfterHours:</b></td><td style="padding:4px;">' + (d.afterhours_responding ? '<span class="text-success">Plugin responding</span>' : '<span class="text-warning">Installed, not responding</span>') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="AfterHours plugin status. Its stream metadata is shown for status display when FPP is idle; the live fallback streams FPP audio output."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html += '<tr><td style="padding:4px;"><b>Stream URL:</b></td><td style="padding:4px;"><code>api/plugin/fpp-ListenLive/stream</code> <a href="api/plugin/fpp-ListenLive/stream" target="_blank" style="margin-left:8px;">Open directly</a></td></tr>';
                if (!det.ffmpeg) {
                    html += '<tr><td colspan="2" style="padding:8px;"><span class="text-warning">FFmpeg is required for live fallback capture and exact-sync chunk transcodes. Reinstall the plugin via the FPP Plugin Manager to install its declared ffmpeg dependency.</span></td></tr>';
                }
                if (d.fpp_reachable === false) {
                    html += '<tr><td colspan="2" style="padding:8px;"><span class="text-warning">FPPD not reachable — live Now Playing and exact sync unavailable, but live fallback may still work if audio is being produced.</span></td></tr>';
                }
                html += '</table>';
                $('#ll_stream_info').html(html);
                if (typeof SetupToolTips === 'function') SetupToolTips();
            },
            error: function() {
                $('#ll_stream_info').html('<span class="text-danger">Could not load diagnostics</span>');
            }
        });
    }
};

function escHtml(s) { if (s==null) return ''; return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

$(document).ready(function() { llPlayer.init(); });
</script>

<?php include __DIR__ . '/footer.inc'; ?>

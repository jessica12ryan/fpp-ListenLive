#!/usr/bin/env python3
"""
Structural checks on Listen Live plugin glue — mirrors PulseMesh test/glue_lint.py.

The Timing helper is unit-tested (test/timing_test.php); the ~30 lines that
wire it into api.php/listen.php are not, because exercising them needs a real
fppd+PULSE mixer. These properties are SILENT and TOTAL if broken — the UI
keeps answering, it just answers from the wrong clock — so they are asserted
structurally.

Run:  python3 scripts/lint_glue.py
"""

import json
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
API = ROOT / "api.php"
LISTEN = ROOT / "listen.php"
TIMING = ROOT / "src" / "Timing.php"
CPP = ROOT / "src" / "FPPListenLiveSync.cpp"
PLUGIN_INFO = ROOT / "pluginInfo.json"

failures = []

def fail(msg):
    failures.append(msg)

def read(p):
    return p.read_text() if p.exists() else ""

api = read(API)
listen = read(LISTEN)
timing = read(TIMING)
cpp = read(CPP)

# 1. Timing helper is required early in api.php, not inside a function
if "require_once __DIR__ . '/src/Timing.php'" not in api and "src/Timing.php" not in api:
    fail("api.php does not require src/Timing.php at top-level")
else:
    # must appear before first function definition
    req_pos = api.find("Timing.php")
    first_fn = api.find("function fppListenLiveLog")
    if req_pos > first_fn:
        fail("api.php requires Timing.php AFTER first function — early require needed so helper is available to all endpoints")

# 2. Plugin-global timing helper uses the FPP-prefixed symbols; removed
#    file-sync seek helpers must not return.
if "FPPListenLiveTiming::confidence" not in api:
    fail("api.php never calls FPPListenLiveTiming::confidence — confidence not computed via helper")
if "FPPListenLiveTiming::monotonicMs" not in api:
    fail("api.php never calls FPPListenLiveTiming::monotonicMs — server not using monotonic clock")
if "FPPListenLiveTiming::wallClockMs" not in api:
    fail("api.php never calls FPPListenLiveTiming::wallClockMs — server wall clock split missing")
for removed in ("seekPosition", "byteOffset", "ffmpegSeekArgs", "LLSyncTiming"):
    if removed in api or removed in timing:
        fail("removed file-sync timing symbol '%s' is still present in api.php or Timing.php" % removed)
for removed in ("llUISettings", "ll_tab_active"):
    for path in sorted(ROOT.glob("*.php")) + sorted(ROOT.glob("*.inc")):
        if removed in read(path):
            fail("old plugin-global symbol '%s' still present in %s" % (removed, path.name))
for old_const in ("LL_PLUGIN_DIR", "LL_PLUGIN_NAME", "LL_SETTINGS_FILE"):
    if re.search(r"\b%s\b" % old_const, api):
        fail("legacy plugin constant '%s' is still present in api.php" % old_const)

# 3. fppListenLiveStatusEndpoint exposes monotonic timing split (deadline-at-read)
if "monotonic_ms" not in api or "wall_ms" not in api or "epoch_ms" not in api:
    fail("api.php fppListenLiveStatusEndpoint does not expose monotonic_ms/wall_ms/epoch_ms — monotonic vs wall split missing")
if "timing" not in api or "confidence" not in api:
    fail("api.php does not expose timing.confidence — server-side settle window not exported")

# 4. listen.php defines llClock.monotonic before llPlayer and uses performance.now
if "llClock" not in listen or "monotonicMs" not in listen:
    fail("listen.php does not define llClock.monotonicMs — monotonic vs wall split missing on client")
if "performance.now" not in listen:
    fail("listen.php does not use performance.now — should use monotonic clock, not Date.now")
clock_pos = listen.find("llClock")
player_pos = listen.find("var llPlayer")
if clock_pos >= 0 and player_pos >= 0 and clock_pos > player_pos:
    fail("listen.php defines llClock AFTER llPlayer — must be before so playing handler can use llClock.monotonicMs()")
if re.search(r"streamStartTime\s*=\s*Date\.now\(\)", listen):
    fail("listen.php still assigns streamStartTime = Date.now() — should be fppListenLiveClock.monotonicMs()")
if "llMSE" in listen or "MSE gapless" in listen:
    fail("listen.php still contains MSE prototype — should be removed, native gapless + Exact is the path")

# 5. Half-second dedup — mirrors FPPPulseMesh.cpp:131 curTS = seconds*2
if "lastElapsedHalf" not in listen or "curHalf" not in listen:
    fail("listen.php does not implement half-second dedup (lastElapsedHalf/curHalf) — should mirror PulseMesh curTS*2")
if "* 2" not in listen or "Math.floor" not in listen:
    fail("listen.php dedup does not use *2 half-second quantization (needs both * 2 and Math.floor)")
if "setInterval(llPlayer.refreshStatus, 2000)" in listen:
    fail("listen.php still polls at 2000ms")
if "setInterval(llPlayer.refreshStatus, 500)" in listen:
    fail("listen.php still polls /status at 500ms — 1 Hz is enough for display")
if "setInterval(llPlayer.refreshStatus, 1000)" not in listen:
    fail("listen.php does not poll /status at 1000ms")

# 6. Track-change announced timestamp for confidence (deadline-at-read)
if "lastMediaAnnouncedAtMono" not in listen:
    fail("listen.php does not track lastMediaAnnouncedAtMono — confidence deadline cannot be evaluated at read time")
if "IDLE_SETTLE_MS" not in timing or "250" not in timing:
    fail("src/Timing.php does not define IDLE_SETTLE_MS 250 — settle window missing")

# 7. Log throttle like PulseMesh m_sendErrorCount
if "Stream probe no data" not in api or "errCount" not in api:
    fail("api.php does not throttle probe log spam — should mirror PulseMesh m_sendErrorCount>10 suppress")

# 7b. Promise callbacks are unbound: `this` inside them is window/undefined,
#     not llExactAudio. The block slicer must be a method called on `self`.
_in_then = False
for _ln in listen.splitlines():
    if '.then(function' in _ln:
        _in_then = True
    if _in_then and re.search(r'\bthis\.', _ln):
        fail("listen.php uses `this.` inside a .then(function) callback — use the captured `self`/method instead")
    if _in_then and '})' in _ln:
        _in_then = False

# 7c. A hard resync happens inside fill()'s correct() guard, so it must
# schedule a refill itself or the engine deadlocks with an empty queue.
_hr = re.search(r'hardResync: function.*?\n    \},', listen, re.S)
if not _hr or '.fill()' not in _hr.group(0):
    fail("listen.php hardResync() must call fill() to consume needPrime after a drift resync")

# 7d. Native bridge events must never tear down exact playback.
if listen.count('nativeIsBridge()') < 6:
    fail("listen.php native event handlers must guard with nativeIsBridge() so bridge events cannot reconnect")

# 7e. A Web Audio fallback must actually revive the native stream.
_fb = re.search(r'fallBackToNative: function.*?\n    \},', listen, re.S)
if not _fb or 'resumeNative()' not in _fb.group(0):
    fail("listen.php fallBackToNative() must restart the native stream via resumeNative()")
_rn = re.search(r'resumeNative: function.*?\n    \},', listen, re.S)
if not _rn:
    fail("listen.php defines no resumeNative() — fallback cannot revive native audio")
else:
    rn_body = _rn.group(0)
    if re.search(r'if\s*\(\s*[^)]*!\s*fppListenLivePlayer\.nativeSuspended', rn_body):
        fail("listen.php resumeNative() must not be gated on nativeSuspended (never set true) — fallback would stay silent")
    if not all(x in rn_body for x in ('buildUrl()', '.load()', '.play()')):
        fail("listen.php resumeNative() must open a fresh cache-busted src, load and play it")
if 'suspendNative' in listen:
    fail("listen.php still references suspendNative() — the native bridge is no longer suspended")

# 8. Timing helper is dependency-free (no curl/file reads) — structural
if "curl_init" in timing.lower() or "curl_exec" in timing.lower() or "file_get_contents(" in timing.lower():
    fail("src/Timing.php must be dependency-free (no curl/file reads) so it stays host-testable")
if "fppd" in timing.lower() and "no fpp" not in timing.lower():
    fail("src/Timing.php must not reference fppd — that binds it to a Pi")

# 9. Host test exists and exercises the retained scheduling helpers.
test_file = ROOT / "test" / "timing_test.php"
if not test_file.exists():
    fail("test/timing_test.php missing — host test for Timing helper required")
else:
    t = test_file.read_text()
    for symbol in ("shouldSend", "confidence", "masterAt", "planChunk", "pcmFrames"):
        if symbol not in t:
            fail("test/timing_test.php does not exercise %s" % symbol)
    for removed in ("seekPosition", "byteOffset", "ffmpegSeekArgs", "LLSyncTiming"):
        if removed in t:
            fail("test/timing_test.php still references removed timing symbol %s" % removed)

# 10. Native clock C++ must include fpp-json.h (it reads JSON from FPP without
# pulling in a second JSON implementation).
if 'fpp-json.h' not in cpp:
    fail('src/FPPListenLiveSync.cpp does not include "fpp-json.h" — native clock JSON glue missing')
if "ll_sync.json" in cpp or "persistSync" in cpp:
    fail("src/FPPListenLiveSync.cpp still persists ll_sync.json — native status route is authoritative")

# 11. Hardening: no permissive CORS header and no destructive plugin endpoints.
if "Access-Control-Allow-Origin" in api:
    fail("api.php still emits Access-Control-Allow-Origin — plugin API must not opt into cross-origin reads")
registered = re.findall(r"['\"]endpoint['\"]\s*=>\s*['\"]([^'\"]+)['\"]", api)
destructive = {"update", "reinstall", "uninstall", "restart-fppd", "restartfppd",
               "restart_fppd", "restart", "install"}
for ep in registered:
    if ep.strip().lower() in destructive:
        fail("api.php exposes destructive endpoint '%s' — Plugin Manager owns install/update/restart" % ep)
if "check-updates" in registered or "check-updates" in api or "fppListenLiveCheckUpdatesEndpoint" in api:
    fail("check-updates endpoint or handler remains — updates belong to FPP Plugin Manager")

# 12. Live-capture-only and FPP 10 hardening.
if "fppListenLiveStreamFileSync" in api or "ll_sync.json" in api:
    fail("api.php still contains removed file-sync implementation")
if not re.search(r"validSources\s*=\s*\[\s*'auto'\s*,\s*'pulse'\s*,\s*'alsa'\s*\]", api):
    fail("api.php source allow-list must be exactly auto/pulse/alsa")
if "$source === 'auto'" not in api or "$isMonitor" not in api or "loopback" not in api:
    fail("api.php Auto capture must restrict candidates to monitor/loopback sources")
if not re.search(r"function fppListenLiveStreamSessionLimit\(\)\s*\{\s*return 4;", api):
    fail("api.php global stream session limit must be 4")
for token in ("ll_stream_sessions.json", "fppListenLiveStreamSessionAcquire", "fppListenLiveStreamSessionRelease", "register_shutdown_function"):
    if token not in api:
        fail("api.php missing stream session cap component: %s" % token)
if "-n 19" not in api or "proc_terminate" not in api:
    fail("live stream capture must run low-priority and terminate probes/processes")
if "capture-probe" in api or "parecord" in api:
    fail("api.php still references removed capture-probe file or parecord capture")
build_start = api.find("function fppListenLiveBuildFfmpegCommand(")
build_end = api.find("\nfunction fppListenLiveHasMp3Data", build_start)
build_body = api[build_start:build_end] if build_start >= 0 and build_end > build_start else ""
wrap_start = api.find("function fppListenLiveWrapCaptureCommand(")
wrap_end = api.find("\nfunction fppListenLiveStartCapture", wrap_start)
wrap_body = api[wrap_start:wrap_end] if wrap_start >= 0 and wrap_end > wrap_start else ""
if "fppListenLiveWrapCaptureCommand" not in build_body:
    fail("fppListenLiveBuildFfmpegCommand() must wrap capture commands with fppListenLiveWrapCaptureCommand()")
if "pw-record" in build_body or "parec" not in build_body:
    fail("fppListenLiveBuildFfmpegCommand() must use parec for PipeWire monitors (no pw-record capture)")
if "setsid" not in wrap_body or "nice" not in wrap_body or "-n 19" not in wrap_body:
    fail("fppListenLiveWrapCaptureCommand() must run captures low-priority in their own process group")
if "fppListenLiveAudioEnvPrefix()" not in wrap_body or "fppListenLiveSudoPrefix" not in wrap_body:
    fail("fppListenLiveWrapCaptureCommand() must use the shared PipeWire/Pulse env and $SUDO helpers")
if "function fppListenLiveHasMp3Data" not in api:
    fail("api.php missing fppListenLiveHasMp3Data() probe helper")
if "function fppListenLiveProbeCapture" not in api or "fppListenLiveCleanupCapture" not in api:
    fail("api.php missing shared probe/cleanup helpers")
if "function fppListenLiveAudioEnvPrefix" not in api or "function fppListenLiveCaptureSummary" not in api:
    fail("api.php missing PipeWire env/capture-summary helpers")
det_start = api.find("function fppListenLiveDetectAudioSources(")
det_end = api.find("\nfunction fppListenLiveGetFppStatus", det_start)
det_body = api[det_start:det_end] if det_start >= 0 and det_end > det_start else ""
if "$audioEnv" not in det_body or "pactl list short sources" not in det_body or "pactl list short sinks" not in det_body:
    fail("fppListenLiveDetectAudioSources() must run pactl detection with the shared PipeWire/Pulse env")
probe_start = api.find("function fppListenLiveProbeCapture(")
probe_end = api.find("\n// ---------------- Playback session cap", probe_start)
probe_body = api[probe_start:probe_end] if probe_start >= 0 and probe_end > probe_start else ""
if "fppListenLiveHasMp3Data" not in probe_body or "connection_aborted()" not in probe_body or "fppListenLiveCleanupCapture" not in probe_body:
    fail("fppListenLiveProbeCapture() must use shared MP3 probe checks, abort handling and capture cleanup")
cleanup_start = api.find("function fppListenLiveCleanupCapture(")
cleanup_end = api.find("\n}", cleanup_start)
cleanup_body = api[cleanup_start:cleanup_end] if cleanup_start >= 0 and cleanup_end > cleanup_start else ""
if "fppListenLiveKillProcessGroup" not in cleanup_body:
    fail("fppListenLiveCleanupCapture() must kill the whole process group (sudo-aware)")
if "pw-record" in api:
    fail("api.php must not use pw-record capture (PipeWire can target the default input)")
if "Stream live capture failed for all candidates" not in api or "summary=" not in api:
    fail("api.php stream failure log must include capture diagnostics summary")
if not any(x in listen for x in ("exactAudioPrimary", "handleNativeStreamError", "markLive")):
    fail("listen.php missing exact-primary native-stream error suppression helpers")
if "llPlayer.exactAudioPrimary()" not in listen or "llPlayer.handleNativeStreamError" not in listen:
    fail("listen.php must keep exact Web Audio primary over native /stream failures")
if "llPlayer.markLive()" not in listen:
    fail("listen.php exact engine must update player LIVE state when its first chunk is audible")
test_start = api.find("function fppListenLiveTestEndpoint()")
test_end = api.find("\nfunction fppListenLiveIconEndpoint", test_start)
test_body = api[test_start:test_end] if test_start >= 0 and test_end > test_start else ""
if "fppListenLiveProbeCapture" not in test_body or "fppListenLiveCleanupCapture" not in test_body:
    fail("fppListenLiveTestEndpoint() must use the shared probe helper and capture cleanup")
if "3.0" not in test_body or "Audio capture probe (3s)" not in test_body:
    fail("fppListenLiveTestEndpoint() must enforce the ~3 second in-memory probe deadline")
if "REMOTE_ADDR" in api:
    fail("api.php logs or reads REMOTE_ADDR — do not record listener IP addresses")
if "function fppListenLiveGetDetectedMedia" not in api or "function fppListenLiveGetFallbackMedia" in api:
    fail("api.php must use fppListenLiveGetDetectedMedia() for display-only detected media")
media_fn = re.search(r"function fppListenLiveGetMediaPath\(.*?\n\}", api, re.S)
if not media_fn:
    fail("api.php missing fppListenLiveGetMediaPath()")
else:
    mb = media_fn.group(0)
    for required in ("fppListenLivePathInAllowedMediaRoots", "fppListenLiveIsAllowedMediaFile", "\\0", "/music/", "/videos/"):
        if required not in mb:
            fail("fppListenLiveGetMediaPath() missing required containment guard: %s" % required)
    if "/home/fpp/media" in mb or "shell_exec" in mb or "find " in mb:
        fail("fppListenLiveGetMediaPath() still uses hardcoded media bases or broad find")
if "function fppListenLiveMediaStreamEndpoint" not in api:
    fail("api.php missing fppListenLiveMediaStreamEndpoint()")
media_ep = re.search(r"function fppListenLiveMediaStreamEndpoint\(.*?\nfunction fppListenLiveSaveEndpoint", api, re.S)
if not media_ep:
    fail("api.php missing fppListenLiveMediaStreamEndpoint() bounds")
else:
    me = media_ep.group(0)
    for required in ("fppListenLiveLoadSettings()", "Listen Live is disabled", "fppListenLivePathInAllowedMediaRoots($path)", "fppListenLiveIsAllowedMediaFile($path)", "'Media not found'"):
        if required not in me:
            fail("fppListenLiveMediaStreamEndpoint() missing required guard: %s" % required)
if "/home/fpp/media/music" in api or "/home/fpp/media/videos" in api:
    fail("api.php still contains hardcoded /home/fpp/media music/videos bases")
if "ll_sync.json" in listen or "capture-probe" in listen:
    fail("listen.php still references removed persistence/probe file")
if "/home/fpp/media/logs" in listen:
    fail("listen.php still hardcodes a /home/fpp/media log path in UI text")

# 13. Metadata, privacy and FPP 10 support declarations.
allowed_platforms = {
    "Raspberry Pi", "BeagleBone Black", "BeagleBone 64",
    "Armbian", "Debian", "Ubuntu",
}
info = {}
privacy = {}
try:
    info = json.loads(read(PLUGIN_INFO))
    privacy = info.get("privacy", {})
    if info.get("minCpuCores") != 2:
        fail("pluginInfo.json minCpuCores must be 2")
    if info.get("minMemoryMB") != 512:
        fail("pluginInfo.json minMemoryMB must remain 512")
    versions = info.get("versions", [])
    if not isinstance(versions, list) or len(versions) != 1:
        fail("pluginInfo.json must declare exactly one FPP 10 version entry")
    else:
        v = versions[0]
        if v.get("minFPPVersion") != "10.0" or v.get("maxFPPVersion") != "10.99":
            fail("pluginInfo.json version range must be 10.0–10.99")
        if v.get("allowUpdates") != 1:
            fail("pluginInfo.json must keep allowUpdates enabled for Plugin Manager")
        platforms = set(v.get("platforms", []))
        if platforms != allowed_platforms:
            fail("pluginInfo.json platforms must be the 6 supported FPP 10 platforms (no MacOS/UNKNOWN/Fedora)")
        deps = v.get("dependencies", {})
        if "ffmpeg" not in deps.get("packages", []):
            fail("pluginInfo.json must declare ffmpeg dependency")
        for sh in ("scripts/fpp_install.sh", "scripts/fpp_uninstall.sh"):
            if re.search(r"\bapt(?:-get)?\s+(?:install|remove|purge|update|upgrade)\b", read(ROOT / sh)):
                fail("%s must not call apt/apt-get directly; use pluginInfo.json dependencies.packages" % sh)
    if privacy.get("remoteAccess") != "none":
        fail("pluginInfo.json privacy.remoteAccess must remain none")
    sends = privacy.get("sends", [])
    radio_send = any(
        isinstance(s, dict) and
        any(k.lower() in (str(s.get("to", "")) + " " + str(s.get("what", ""))).lower()
            for k in ("BackgroundMusic", "AfterHours", "internet-radio"))
        for s in sends
    )
    if radio_send:
        fail("pluginInfo.json must not declare BackgroundMusic/AfterHours internet-radio fetch/proxy; /stream is live capture only")
    kinds = {s.get("kind") for s in privacy.get("systemChanges", []) if isinstance(s, dict)}
    if "core-settings" not in kinds:
        fail("pluginInfo.json systemChanges must declare core-settings")
    if "download" in kinds:
        fail("pluginInfo.json must not declare a download systemChange (FPP Plugin Manager handles ffmpeg)")
    sensors = privacy.get("sensors", [])
    if not any(isinstance(s, dict) and s.get("type") == "microphone" and s.get("stored") is False for s in sensors):
        fail("pluginInfo.json must declare a microphone sensor with stored:false")
except ValueError:
    fail("pluginInfo.json is not valid JSON")
except (AttributeError, TypeError):
    fail("pluginInfo.json privacy/versions have unexpected shape")

# 14. Documentation must not drift back to the pre-block/pre-autoplay wording
#     or removed FPP versions/update/file-sync features.
DOC_FILES = [
    "README.md", "CONTRIBUTING.md", "SECURITY.md", "pluginInfo.json",
    "apiDocs.json", "help.php", "about.php", "config.php", "developer.php",
    "status.php", "listen.php", "logs.php",
] + [str(p.relative_to(ROOT)) for p in sorted((ROOT / "help").glob("*.php"))]
STALE_DOC_TEXT = [
    "duration=0.5", "duration=1.5", "every 500 ms", "500 ms on the Listen page",
    "~0.6–1.5 s", "0.6-1.5 s", "only its volume preference",
    "volume choice in localStorage", "wall-clock reference",
    "Click <b>▶ Play</b>", "click **▶ Play**",
    "File Sync", "file-sync", "file sync", "ll_sync.json", "check-updates",
    "FPP 8", "FPP 9", "FPP 11", "8.x", "9.x", "11.x", "older release",
    "streams the current media", "Check for Updates",
]
for doc in DOC_FILES:
    text = read(ROOT / doc)
    for stale in STALE_DOC_TEXT:
        if stale in text:
            fail("documentation '%s' still contains stale text: %s" % (doc, stale))

# 14b. Uninstall removes disposable caches outside plugindata.
uninstall = read(ROOT / "scripts/fpp_uninstall.sh")
for required in ("fpp-ListenLive-cache", "/tmp/fpp-listenlive-*"):
    if required not in uninstall:
        fail("fpp_uninstall.sh must remove disposable cache: %s" % required)

# 15. The privacy disclosure and the docs must agree about microphone access:
#     Auto mode excludes physical inputs, while explicit Pulse/ALSA selection
#     may capture one, so the manifest declares a microphone sensor (no storage).
declares_mic = any(isinstance(s, dict) and s.get("type") == "microphone"
                   for s in privacy.get("sensors", []))
if not declares_mic:
    fail("pluginInfo.json privacy.sensors must declare microphone access")
mic_denials = (
    "No microphone or camera is accessed",
    "not a mic input",
    "Camera and microphone access: none",
)
mic_claims = ("may be a mic input", "can be a microphone", "on some hardware is a microphone")
for doc in DOC_FILES:
    text = read(ROOT / doc)
    if declares_mic and any(s in text for s in mic_denials):
        fail("documentation '%s' denies microphone access but pluginInfo.json declares a microphone sensor" % doc)
    if not declares_mic and any(s in text for s in mic_claims):
        fail("documentation '%s' claims microphone capture but pluginInfo.json declares no microphone sensor" % doc)
MIC_DOCS = [
    "README.md", "SECURITY.md", "about.php", "help.php",
    "help/about.php", "help/config.php", "help/help.php", "pluginInfo.json",
]
for doc in MIC_DOCS:
    if "microphone" not in read(ROOT / doc).lower():
        fail("documentation '%s' does not disclose microphone access" % doc)


# 16. Volatile runtime state stays in RAM; durable duration cache only in
#     plugindata. Also keep same-name duration entries bounded.
for token in ("function fppListenLiveGetRuntimeDir", "function fppListenLiveGetStateDir",
              "/dev/shm/fpp-listenlive-", "/run/user/", "function fppListenLiveGetStatusCacheFile"):
    if token not in api:
        fail("api.php missing RAM runtime-state component: %s" % token)
for token in (
    "fppListenLiveGetStateDir() . '/ll_stream_sessions.json'",
    "fppListenLiveGetStateDir() . '/ll_detection.json'",
    "fppListenLiveGetStateDir() . '/ll_transport.json'",
    "fppListenLiveGetStateDir() . '/ll_plugin_probes.json'",
    "fppListenLiveGetStateDir() . '/ll_media_announce.json'",
    "fppListenLiveGetStateDir() . '/ll_capture_pgid_",
    "fppListenLiveGetStateDir() . '/capture_",
):
    if token not in api:
        fail("volatile runtime file is not under the RAM state directory: %s" % token)
if "fppListenLiveGetCacheDir() . '/ll_durations.json'" not in api:
    fail("durable duration cache must use plugindata cache dir")
if "filesize($path)" not in api or "filemtime($path)" not in api:
    fail("duration cache key must include file size and mtime")
if "strpos((string)$k, $media . '|')" not in api:
    fail("duration cache must prune stale entries for the same media name")
if "return $dir !== null ? $dir . '/ll_fpp_status.json' : null;" not in api:
    fail("fppd status cache must be RAM-only, never writing plugindata")

# 17. Uninstall tears down verified capture process groups and RAM state while
#     preserving config/durable data on reinstall.
for token in ("/dev/shm/fpp-listenlive-*", "/run/user/*/fpp-listenlive",
              "FPP_LISTENLIVE_CAPTURE=1", "start_ticks", "FPP_PLUGIN_REINSTALL",
              "kill -TERM", "capture_*.json"):
    if token not in uninstall:
        fail("fpp_uninstall.sh missing safe cleanup component: %s" % token)
if any("pkill " in ln and not ln.lstrip().startswith("#") for ln in uninstall.splitlines()):
    fail("fpp_uninstall.sh must not use broad pkill patterns")

# 18. Explicit capture device names are validated server-side.
save_ep = re.search(r"function fppListenLiveSaveEndpoint\(.*?\nfunction fppListenLiveTestEndpoint", api, re.S)
if not save_ep:
    fail("api.php missing fppListenLiveSaveEndpoint() bounds")
else:
    se = save_ep.group(0)
    for required in ("Invalid capture device name", "Pulse source is not a detected capture device",
                     "ALSA device is not a detected capture device", "allowedPulse", "allowedAlsa",
                     "strlen($devVal) > 256", "x00-\\x1F"):
        if required not in se:
            fail("fppListenLiveSaveEndpoint() missing device validation: %s" % required)
    if "A-Za-z0-9_.:,-" in se:
        fail("fppListenLiveSaveEndpoint() must accept every detected device name (including '=')")

# 19. Chromium pause bridge events must not tear down exact Web Audio.
pause_ev = re.search(r"addEventListener\('pause', function\(\) \{.*?\n        \}\);", listen, re.S)
if not pause_ev:
    fail("listen.php missing native pause handler")
else:
    pb = pause_ev.group(0)
    for required in ("nativeIsBridge()", "suppressNativePause", "nativeSuspended"):
        if required not in pb:
            fail("native pause handler must guard with %s" % required)
if "syncNativeMute: function()" not in listen or "exactOwnsOutput()" not in listen:
    fail("listen.php must route native/Web Audio output arbitration through syncNativeMute")
sync_mute = re.search(r"syncNativeMute: function\(\) \{.*?\n    \},", listen, re.S)
if not sync_mute:
    fail("listen.php missing syncNativeMute()")
else:
    sm = sync_mute.group(0)
    if "audio.muted = llPlayer.isMuted;" not in sm:
        fail("audio.muted must reflect only the user's explicit Mute choice")
    if "parkNativeAudio()" not in sm or "unparkNativeAudio()" not in sm:
        fail("syncNativeMute() must park/unpark the hidden native bridge instead of muting it")
if "updateNativePlayerVisibility: function()" not in listen or "ll-native-hidden" not in listen:
    fail("listen.php must hide native controls while exact Web Audio owns output")
for token in ("addEventListener('play'", "addEventListener('volumechange'", "onNativeVolumeChange",
              "handleExactBlocked: function(reason)", "blockExact: function(reason)",
              "this.ctx.state !== 'running'", "this.ctx.state === 'running'"):
    if token not in listen:
        fail("listen.php missing exact/native output arbitration guard: %s" % token)
if "webAudioAudible" in listen:
    fail("native audio must not be muted via the old webAudioAudible fallback state")

# 20. Autoplay prompt stays visible until audible output (markLive).
if "#ll_enable_audio').show()" not in listen or "#ll_enable_audio').hide()" not in listen:
    fail("listen.php missing autoplay prompt show/hide lifecycle")
ml = re.search(r"markLive: function\(\) \{.*?\n    \},", listen, re.S)
if not ml or "#ll_enable_audio').hide()" not in ml.group(0):
    fail("markLive() must hide the autoplay prompt only when audio is live")

# 21. Track changes, seeks/repeats and cutover use explicit epochs/transitions.
for token in ("pendingCutover", "hardResync", "endTrackChange", "transitionUntil",
              "playback_epoch", "jumpEpoch"):
    if token not in listen:
        fail("listen.php missing track-change/seek handling component: %s" % token)
for token in ("playback_epoch", "position_epoch", "fppListenLiveTransportGate",
              "fppListenLiveConsumeFreshTransportStatus"):
    if token not in api:
        fail("api.php missing transport/epoch component: %s" % token)

# 22. Paused transport and controls stay in sync.
if "onFppPaused: function()" not in listen or "llPlayer.onFppPaused()" not in listen:
    fail("listen.php must handle FPP pause as a transport state")
paused_fn = re.search(r"onFppPaused: function\(\) \{.*?\n    \},", listen, re.S)
if not paused_fn:
    fail("listen.php missing onFppPaused()")
else:
    body = paused_fn.group(0)
    for token in ("#ll_btn_play", "#ll_status_text", "llListener.release()"):
        if token not in body:
            fail("onFppPaused() missing %s" % token)
toggle_fn = re.search(r"toggleAudio: function\(enabled\) \{.*?\n    \},", listen, re.S)
if not toggle_fn or "llPlayer.play()" not in toggle_fn.group(0):
    fail("exact toggle off must open a fresh native stream via llPlayer.play()")
pause_fn = re.search(r"pause: function\(\) \{.*?\n    \},", listen, re.S)
if not pause_fn or "#ll_btn_play" not in pause_fn.group(0):
    fail("pause() must restore controls explicitly so they cannot stick")
if "Gave up after multiple errors" in listen:
    gaveup = listen[listen.find("Gave up after multiple errors"):]
    gaveup = gaveup[:gaveup.find("return;")]
    if "#ll_btn_play" not in gaveup:
        fail("gave-up error path must restore the Play button")

# 23. First block anchors after arrival, drops stale prefix, respects EOF and
#     bounds failed-request retries.
if "skipFrames" not in listen or "targetSeek" not in listen:
    fail("primeFill() must anchor after fetch and discard elapsed PCM prefix")
if "lateSlice" not in listen:
    fail("scheduleBlock() must skip late slices instead of scheduling in the past")
if "AbortController" not in listen or "media fetch timeout" not in listen:
    fail("requestBlock() must bound fetches with AbortController and timeout")
if "end of media" not in listen or "duration - 0.02" not in listen:
    fail("listen.php missing EOF guard for repeat/seek scheduling")
if "HTTP/1.1 204 No Content" not in api or "HTTP/1.1 416 Range Not Satisfiable" not in api:
    fail("api.php /media must bound EOF with 204 (PCM) / 416 (other)")
for token in ("detectTailEnd", "markMediaEnded", "mediaEnded", "effectiveEnd", "totalFrames <= 0"):
    if token not in listen:
        fail("listen.php missing early-EOF/short-tail handling component: %s" % token)
if "totalFrames < 256" in listen:
    fail("listen.php must accept positive short tail blocks instead of rejecting <256 frames")
ended_fn = re.search(r"markMediaEnded: function\(endSeek\) \{.*?\n    \},", listen, re.S)
if not ended_fn or "clearQueue" in ended_fn.group(0):
    fail("markMediaEnded() must not clear already-queued tail audio")
if "X-Media-Duration" not in api:
    fail("api.php /media must report X-Media-Duration for PCM responses")
if "resp.headers.get('X-Media-Duration')" not in listen:
    fail("listen.php requestBlock() must read X-Media-Duration")
if "retryAt" not in listen or "performance.now() >= self.retryAt" not in listen:
    fail("listen.php retry backoff must be respected by the /sync watchdog")
if "self.retryAt = performance.now() + delay" not in listen:
    fail("listen.php failed PCM requests must set bounded retry backoff")
if "fallbackRetryTimer" not in listen or "10500" not in listen:
    fail("listen.php fallback must keep a single cancellable slow exact retry timer")
if "handleNativeStreamError: function(e)" not in listen or "lastError" not in listen:
    fail("listen.php must preserve and display server failure details")

# 24. Native plugin unload is safe during active sequence/MultiSync traffic and
#     no FPP callback can wait for an HTTP reader.
for token in ("shutdown() override", "m_shutdown.exchange(true)", "removeMultiSyncPlugin(this)",
              "std::atomic<bool> m_shutdown", "FPP_PLUGIN_SUPPORTS_UNLOAD()",
              "std::shared_ptr<const Snapshot> snapshot() const", "position_epoch",
              "try_to_lock", "std::atomic_store_explicit", "std::atomic_load_explicit",
              "m_writeMutex"):
    if token not in cpp:
        fail("src/FPPListenLiveSync.cpp missing safe unload/snapshot component: %s" % token)
if re.search(r"~FPPListenLiveSyncPlugin\(\)\s*\{[^{}]*removeMultiSyncPlugin", cpp, re.S):
    fail("destructor must not unregister MultiSync; shutdown() owns idempotent unload")
if "m_mutex" in cpp:
    fail("FPPListenLiveSync.cpp must not share a mutex between HTTP handlers and FPP callbacks")
record_fn = cpp[cpp.find("void recordSync("):cpp.find("// Returns the state to report")]
if "try_to_lock" not in record_fn or "lock_guard" in record_fn:
    fail("recordSync() must try_lock and skip rather than waiting on FPP's output thread")
snap_fn = cpp[cpp.find("std::shared_ptr<const Snapshot> snapshot() const"):cpp.find("std::string syncJson()")]
if "atomic_load" not in snap_fn or "m_writeMutex" in snap_fn or "lock_guard" in snap_fn:
    fail("snapshot() must load the published state atomically without producer locks")
sync_fn = cpp[cpp.find("std::string syncJson()"):cpp.find("std::string clockJson()")]
if any(tok in sync_fn for tok in ("m_writeMutex", "lock_guard", "unique_lock")):
    fail("syncJson() must serialize without taking the producer lock")

# 25. Optional plugin probing/AfterHours handling and listener/status details.
for token in ("fppListenLiveOptionalPluginInstalled", "fppListenLivePluginProbeState",
              "fppListenLiveProbeBackgroundMusicStatus", "fppListenLiveProbeAfterHoursStatus",
              "fppListenLiveAfterHoursIsPlaying", "musicIsRunning",
              "background_installed", "afterhours_playing"):
    if token not in api:
        fail("api.php missing optional plugin/AfterHours handling: %s" % token)
for token in ("background_installed", "afterhours_installed", "afterhours_responding"):
    if token not in read(ROOT / "status.php"):
        fail("status.php must show installed/responding optional plugin state: %s" % token)

# 26. README Installation is Plugin Manager list-only; manual/dev steps live
#     under Development.
readme = read(ROOT / "README.md")
inst_pos = readme.find("## Installation")
dev_pos = readme.find("## Development")
if inst_pos < 0 or dev_pos < 0 or dev_pos < inst_pos:
    fail("README.md must have Installation followed by Development sections")
else:
    install_sec = readme[inst_pos:dev_pos]
    dev_sec = readme[dev_pos:]
    if "raw.githubusercontent" in install_sec or "git clone" in install_sec or "pluginInfo.json" in install_sec:
        fail("README Installation section must be Plugin Manager list-only (no JSON URL/git clone)")
    if "available plugins" not in install_sec or "Plugin Manager" not in install_sec:
        fail("README Installation must direct users to the Plugin Manager available plugins list")
    if "git clone" not in dev_sec:
        fail("README Development section should keep manual checkout instructions")

# 27. Listener leases: page-shared slot, per-request anonymous fallback, and
#     pageheartbeat/release lifecycle.
for token in ("fppListenLiveNormalizeListenerId", "fppListenLiveStreamSessionAcquire",
              "fppListenLiveAcquireRequestLease", "fppListenLiveReleaseRequestLease",
              "fppListenLiveListenerLeaseActive", "fppListenLiveListenerEndpoint",
              "fppListenLiveListenerLeaseSeconds", "shared"):
    if token not in api:
        fail("api.php missing listener lease component: %s" % token)
for token in ("llListener", "sessionStorage", "sendBeacon", "llListener.url(",
              "llListener.release()"):
    if token not in listen:
        fail("listen.php missing page listener lease lifecycle: %s" % token)
if listen.count("llListener.url('api/plugin/fpp-ListenLive/media?file=") < 2:
    fail("both exact media fetch paths must append the shared listener id")
if "llListener.url(llPlayer.streamUrl" not in listen:
    fail("native stream URL must append the shared listener id")
if listen.count("window.addEventListener('pagehide'") < 1 or "beforeunload" not in listen:
    fail("listen.php must release listener slot on page hide/unload")

# JSON schemas must parse even if no full JSON-schema library is installed.
for jf in ("pluginInfo.json", "apiDocs.json"):
    try:
        json.loads(read(ROOT / jf))
    except ValueError:
        fail("%s is not valid JSON" % jf)

if failures:
    print("glue lint FAILED:")
    for f in failures:
        print("  - %s" % f)
    sys.exit(1)
else:
    print("glue lint: all checks passed")
    sys.exit(0)

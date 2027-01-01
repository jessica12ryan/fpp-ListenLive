#!/usr/bin/env php
<?php
/**
 * Host runtime test for the api.php glue — no FPP tree, no fppd, no network.
 *
 * api.php normally relies on FPP's common.php (ReadSettingFromFile,
 * WriteSettingToFile, getSetting, ...) and on header()/json() ending the
 * request. Under plain CLI none of that exists. This harness supplies those
 * stubs, includes api.php, and asserts the security-sensitive surface:
 *   - only read-only endpoints are registered (no update/reinstall/uninstall/
 *     restart-fppd over HTTP),
 *   - settings defaults carry no allow_remote escape hatch,
 *   - saving with enabled=0 makes the stream endpoint answer 503.
 *
 * Run:  php test/glue_runtime_test.php
 *
 * Two harness tricks make this work under plain CLI:
 *  1. A namespaced COPY of api.php is written to a temp dir and included.
 *     Included files do not inherit the includer's namespace, so this is the
 *     only way to make api.php's unqualified header() calls resolve to the
 *     LLRuntimeTest\header() stub (CLI's global header() is a no-op).
 *     __DIR__ in the copy is rewritten to the real plugin directory so the
 *     settings/log paths and the Timing.php require still point at the tree.
 *  2. FPP stubs live in the GLOBAL namespace because api.php probes them with
 *     function_exists('Name') string lookups. Its FPPListenLiveTiming::* calls
 *     are aliased by an LLRuntimeTest\FPPListenLiveTiming subclass of the
 *     global helper.
 */

namespace LLRuntimeTest {
    // Capture headers instead of sending them (CLI header() is a no-op).
    function header($header, $replace = true, $http_response_code = 0) {
        $GLOBALS['ll_headers'][] = $header;
    }

    // Timing.php has no namespace, so it defines the GLOBAL FPPListenLiveTiming.
    // Load it here, before the alias, so the parent class exists when declared.
    require_once dirname(__DIR__) . '/src/Timing.php';
    // api.php's in-namespace FPPListenLiveTiming::* calls resolve to this subclass.
    class FPPListenLiveTiming extends \FPPListenLiveTiming {}
}

namespace {
    $PLUGIN_DIR = dirname(__DIR__);

    // ---------------- build a namespaced copy of api.php ----------------
    $source = file_get_contents($PLUGIN_DIR . '/api.php');
    if ($source === false) {
        echo "glue_runtime_test: cannot read api.php\n";
        exit(1);
    }
    // Strip the opening PHP tag, rewrite __DIR__, and declare the namespace.
    $source = preg_replace('/^(\xEF\xBB\xBF)?<\?php\s*/', '', $source, 1);
    $source = str_replace('__DIR__', var_export($PLUGIN_DIR, true), $source);
    $tmpdir = '/private/var/folders/jb/lpqbm1_s0ql_0693mn49kkf80000gn/T/opencode';
    if (!is_dir($tmpdir)) $tmpdir = sys_get_temp_dir();
    $tmpApi = $tmpdir . '/ll_api_runtime_' . getmypid() . '.php';
    file_put_contents($tmpApi, "<?php\nnamespace LLRuntimeTest;\n" . $source);
    register_shutdown_function(function () use ($tmpApi) { @unlink($tmpApi); });

    // api.php's alias guard calls function_exists('getEndpointsfpplistenlive'),
    // which checks the GLOBAL namespace. PHP function names are case-insensitive,
    // so without this global shim the guard misses the namespaced canonical
    // function and then fatals trying to redeclare it. With the shim, the guard
    // is skipped; the assertion below can still call the namespaced spelling.
    function getEndpointsfpplistenlive() {
        return \LLRuntimeTest\getEndpointsfppListenLive();
    }

    require_once $tmpApi;

    // ---------------- FPP stubs (global namespace) ----------------
    $GLOBALS['ll_settings'] = [];
    $GLOBALS['ll_writes'] = [];
    $GLOBALS['ll_headers'] = [];
    $GLOBALS['ll_json'] = [];

    function ReadSettingFromFile($name, $plugin = '') {
        return array_key_exists($name, $GLOBALS['ll_settings'])
            ? $GLOBALS['ll_settings'][$name]
            : false;
    }

    function WriteSettingToFile($name, $value, $plugin = '') {
        $GLOBALS['ll_settings'][$name] = (string)$value;
        $GLOBALS['ll_writes'][(string)$name] = (string)$value;
        return true;
    }

    function getSetting($name, $default = '') {
        return array_key_exists($name, $GLOBALS['ll_settings'])
            ? $GLOBALS['ll_settings'][$name]
            : $default;
    }

    // fppListenLiveJson() prefers FPP's native json(); our stub records the payload and
    // returns it instead of echoing + exit, so the test keeps running.
    function json($data) {
        $GLOBALS['ll_json'][] = $data;
        return $data;
    }

    // ---------------- tiny assertion helpers ----------------
    $rt_failures = 0;
    $rt_case = '';
    function rt_check($ok, $what) {
        global $rt_failures, $rt_case;
        if (!$ok) {
            echo "  FAIL  $rt_case: $what\n";
            $rt_failures++;
        }
    }
    function rt_case($name) { global $rt_case; $rt_case = $name; }

    $stateDir = \LLRuntimeTest\fppListenLiveGetStateDir();
    if (!is_dir($stateDir)) @mkdir($stateDir, 0700, true);

    // ---------------- 1. registered endpoints ----------------
    rt_case('endpoints');
    $endpoints = \LLRuntimeTest\getEndpointsfppListenLive();
    rt_check(is_array($endpoints) && count($endpoints) > 0, 'getEndpointsfppListenLive() returns a list');
    $names = [];
    foreach ($endpoints as $ep) {
        rt_check(isset($ep['endpoint'], $ep['method'], $ep['callback']), 'endpoint entry has method/endpoint/callback');
        $names[] = isset($ep['endpoint']) ? (string)$ep['endpoint'] : '';
    }
    foreach (['status', 'diagnostics', 'nowplaying', 'stream', 'media', 'save',
              'test', 'icon', 'logs', 'sync', 'clock', 'listener'] as $expected) {
        rt_check(in_array($expected, $names, true), "endpoint '$expected' is registered");
    }
    rt_check(!in_array('check-updates', $names, true),
             'removed update-check endpoint is not registered');
    foreach (['fppListenLiveStreamFileSync', 'fppListenLiveCheckUpdatesEndpoint', 'fppListenLiveGetFallbackMedia'] as $removed) {
        rt_check(!function_exists('LLRuntimeTest\\' . $removed),
                 "removed symbol '$removed' is not defined");
    }
    $forbidden = ['update', 'reinstall', 'uninstall', 'restart-fppd', 'restartfppd',
                  'restart_fppd', 'restart', 'install'];
    foreach ($names as $name) {
        rt_check(!in_array(strtolower($name), $forbidden, true),
                 "endpoint '$name' is not a destructive update/reinstall/uninstall/restart endpoint");
    }
    rt_check(\LLRuntimeTest\getEndpointsfpplistenlive() === $endpoints,
             'case-insensitive alias returns the same endpoint list');

    // ---------------- 2. settings defaults ----------------
    rt_case('settings defaults');
    $GLOBALS['ll_settings'] = []; // pristine store — no settings written yet
    $defaults = \LLRuntimeTest\fppListenLiveLoadSettings();
    rt_check(is_array($defaults), 'fppListenLiveLoadSettings() returns an array');
    rt_check(!array_key_exists('allow_remote', $defaults),
             'fppListenLiveLoadSettings() defaults contain no allow_remote key');
    rt_check(!array_key_exists('cors', $defaults), 'fppListenLiveLoadSettings() defaults contain no cors key');
    rt_check(isset($defaults['enabled']) && (int)$defaults['enabled'] === 1,
             'enabled defaults to 1');
    rt_check(isset($defaults['source']) && $defaults['source'] === 'auto',
             'source defaults to auto');
    rt_check(isset($defaults['volume']) && (int)$defaults['volume'] === 100,
             'volume defaults to 100');

    // ---------------- 2b. explicit capture devices are validated ----------------
    rt_case('device validation');
    @mkdir($stateDir, 0700, true);
    $detFile = $stateDir . '/ll_detection.json';
    file_put_contents($detFile, json_encode([
        '_cache_v' => 6,
        'ffmpeg' => true, 'ffmpeg_path' => '/usr/bin/ffmpeg', 'ffmpeg_pipewire' => true,
        'parec' => true, 'pulse' => true, 'pulse_sources' => ['good.monitor'],
        'active_monitors' => ['good.monitor'], 'pipewire' => true,
        'pipewire_sources' => ['fpp_group_default.monitor'],
        'alsa' => true, 'alsa_devices' => ['default', 'hw:1,0', 'hw:CARD=Loopback,DEV=0'],
        'has_fpp_group' => true, 'liveAvailable' => true, 'exactAvailable' => true,
        'pipewire_required' => false, 'runtime_env' => '',
    ]));
    $_POST = ['pulse_source' => 'bad source!', 'alsa_device' => 'default'];
    $GLOBALS['ll_json'] = [];
    $r = \LLRuntimeTest\fppListenLiveSaveEndpoint();
    rt_check(is_array($r) && empty($r['success']) && stripos((string)($r['error'] ?? ''), 'device') !== false,
             'unknown/invalid Pulse source is rejected');
    $_POST = ['pulse_source' => 'good.monitor', 'alsa_device' => "de\x00fault"];
    $GLOBALS['ll_json'] = [];
    $r = \LLRuntimeTest\fppListenLiveSaveEndpoint();
    rt_check(is_array($r) && empty($r['success']) && stripos((string)($r['error'] ?? ''), 'Invalid') !== false,
             'control characters in capture device names are rejected');
    $_POST = ['pulse_source' => 'missing.monitor', 'alsa_device' => 'default'];
    $GLOBALS['ll_json'] = [];
    $r = \LLRuntimeTest\fppListenLiveSaveEndpoint();
    rt_check(is_array($r) && empty($r['success']) && stripos((string)($r['error'] ?? ''), 'not a detected') !== false,
             'unknown Pulse source is rejected');
    $_POST = ['pulse_source' => 'good.monitor', 'alsa_device' => 'default'];
    $GLOBALS['ll_json'] = [];
    $r = \LLRuntimeTest\fppListenLiveSaveEndpoint();
    rt_check(is_array($r) && !empty($r['success']), 'detected Pulse source is accepted');
    $_POST = ['pulse_source' => 'auto', 'alsa_device' => 'hw:9,9'];
    $GLOBALS['ll_json'] = [];
    $r = \LLRuntimeTest\fppListenLiveSaveEndpoint();
    rt_check(is_array($r) && empty($r['success']) && stripos((string)($r['error'] ?? ''), 'not a detected') !== false,
             'unknown ALSA device is rejected');
    $_POST = ['pulse_source' => 'auto', 'alsa_device' => 'hw:1,0'];
    $GLOBALS['ll_json'] = [];
    $r = \LLRuntimeTest\fppListenLiveSaveEndpoint();
    rt_check(is_array($r) && !empty($r['success']), 'detected ALSA device is accepted');
    $_POST = ['pulse_source' => 'auto', 'alsa_device' => 'hw:CARD=Loopback,DEV=0'];
    $GLOBALS['ll_json'] = [];
    $r = \LLRuntimeTest\fppListenLiveSaveEndpoint();
    rt_check(is_array($r) && !empty($r['success']), 'detected ALSA device containing = is accepted');
    $_POST = ['pulse_source' => 'auto', 'alsa_device' => 'default'];
    $GLOBALS['ll_json'] = [];
    $r = \LLRuntimeTest\fppListenLiveSaveEndpoint();
    rt_check(is_array($r) && !empty($r['success']), 'auto/default remain valid');
    @unlink($detFile);
    $_POST = [];
    $_GET = [];

    // ---------------- 3. save enabled=0 -> stream/media 503 ----------------
    rt_case('disabled stream');
    $_POST = ['enabled' => 0];
    $GLOBALS['ll_headers'] = [];
    $GLOBALS['ll_json'] = [];
    $saved = \LLRuntimeTest\fppListenLiveSaveEndpoint();
    rt_check(is_array($saved) && !empty($saved['success']), 'save accepted enabled=0');
    rt_check(isset($GLOBALS['ll_writes']['enabled']) && (string)$GLOBALS['ll_writes']['enabled'] === '0',
             'enabled=0 was persisted through WriteSettingToFile');
    rt_check(!array_key_exists('allow_remote', $GLOBALS['ll_writes']),
             'no allow_remote setting was written');

    $GLOBALS['ll_headers'] = [];
    $GLOBALS['ll_json'] = [];
    $response = \LLRuntimeTest\fppListenLiveStreamEndpoint();
    rt_check(in_array('HTTP/1.1 503 Service Unavailable', $GLOBALS['ll_headers'], true),
             'fppListenLiveStreamEndpoint() emits a 503 header when disabled');
    rt_check(is_array($response) && empty($response['success']),
             'disabled stream returns a JSON error payload');
    rt_check(isset($response['error']) && stripos($response['error'], 'disabled') !== false,
             'error message explains that Listen Live is disabled');

    $GLOBALS['ll_headers'] = [];
    $GLOBALS['ll_json'] = [];
    $_GET = ['file' => 'music/test.mp3'];
    $media = \LLRuntimeTest\fppListenLiveMediaStreamEndpoint();
    rt_check(in_array('HTTP/1.1 503 Service Unavailable', $GLOBALS['ll_headers'], true),
             'fppListenLiveMediaStreamEndpoint() emits a 503 header when disabled');
    rt_check(is_array($media) && empty($media['success']),
             'disabled media endpoint returns a JSON error payload');
    $_GET = [];
    $_POST = [];

    // ---------------- 4. sync/clock never 503 and fill duration ----------------
    rt_case('sync/clock shape');
    $GLOBALS['ll_headers'] = [];
    $GLOBALS['ll_json'] = [];
    $sync = \LLRuntimeTest\fppListenLiveSyncEndpoint();
    rt_check(is_array($sync), 'fppListenLiveSyncEndpoint() returns an array');
    $allowedSources = ['c++', 'fallback'];
    rt_check(isset($sync['source']) && in_array($sync['source'], $allowedSources, true),
             'sync source is c++ or fallback (no file source)');
    rt_check(array_key_exists('duration', $sync), 'sync always has duration');
    rt_check(array_key_exists('has_duration', $sync), 'sync always has has_duration');
    rt_check(array_key_exists('has_media', $sync), 'sync always has has_media');
    rt_check(array_key_exists('media', $sync), 'sync always has media');
    rt_check(!in_array('HTTP/1.1 503 Service Unavailable', $GLOBALS['ll_headers'], true),
             'sync never emits 503');

    $GLOBALS['ll_headers'] = [];
    $GLOBALS['ll_json'] = [];
    $clock = \LLRuntimeTest\fppListenLiveClockEndpoint();
    rt_check(is_array($clock), 'fppListenLiveClockEndpoint() returns an array');
    foreach (['monotonic_ms', 'wall_ms', 'epoch_ms'] as $field) {
        rt_check(isset($clock[$field]) && is_int($clock[$field]), "clock.$field is an int");
    }
    rt_check(!in_array('HTTP/1.1 503 Service Unavailable', $GLOBALS['ll_headers'], true),
             'clock never emits 503');

    // ---------------- 5. FPP transport mapping (auto-play / switching / end) ----------------
    rt_case('sync transport');
    $t = \LLRuntimeTest\fppListenLiveSyncTransport([
        'status_name' => 'playing',
        'current_song' => 'song.mp3',
        'current_sequence' => 'show.fseq',
        'current_playlist' => 'Saturday',
        'milliseconds_elapsed' => 12345,
        'seconds_remaining' => 45,
    ], ['duration' => 0, 'playlist_item' => 2, 'playlist_action' => 'start']);
    rt_check($t['available'] === true, 'transport available from fppd status');
    rt_check($t['playing'] === true, 'transport playing');
    rt_check($t['current_song'] === 'song.mp3' && $t['current_sequence'] === 'show.fseq',
             'transport exposes song and sequence');
    rt_check($t['media_key'] === 'song.mp3|show.fseq|Saturday|2',
             'media_key includes song, sequence, playlist and item');
    rt_check(!empty($t['clock_epoch']), 'transport exposes a clock epoch for track changes');
    rt_check(abs((float)$t['elapsed'] - 12.345) < 0.001, 'elapsed uses milliseconds_elapsed');
    rt_check(abs((float)$t['duration'] - 57.345) < 0.001, 'duration derived from elapsed + remaining');

    $idle = \LLRuntimeTest\fppListenLiveSyncTransport(['status_name' => 'idle', 'current_song' => 'false', 'current_sequence' => 'false'], []);
    rt_check($idle['available'] === true && $idle['playing'] === false, 'idle status detected');
    $unknown = \LLRuntimeTest\fppListenLiveSyncTransport(null, []);
    rt_check($unknown['available'] === false && $unknown['playing'] === false, 'unknown transport when fppd unreachable');
    $paused = \LLRuntimeTest\fppListenLiveSyncTransport(['status_name' => 'paused', 'current_song' => 'song.mp3', 'current_sequence' => 'show.fseq'], []);
    rt_check($paused['playing'] === false, 'paused FPP is not treated as playing even with media fields');
    rt_check($paused['paused'] === true, 'paused FPP is exposed as a distinct paused transport state');
    $pausedSync = \LLRuntimeTest\fppListenLiveApplyTransportToSync([
        'has_media' => true, 'media' => 'song.mp3', 'seconds' => 5, 'extrapolated_seconds' => 5,
        'file_type' => 'media', 'duration' => 30,
    ], ['status_name' => 'paused', 'current_song' => 'song.mp3', 'current_sequence' => 'show.fseq'], 1000);
    rt_check(!empty($pausedSync['transport']['paused']), 'mapped sync carries transport.paused');

    rt_case('afterhours playing detection');
    rt_check(\LLRuntimeTest\fppListenLiveAfterHoursIsPlaying(['isPlaying' => true]), 'explicit AfterHours playing flag is recognized');
    rt_check(!\LLRuntimeTest\fppListenLiveAfterHoursIsPlaying(['status' => true, 'isPlaying' => false]), 'paused AfterHours is not treated as playing');
    rt_check(!\LLRuntimeTest\fppListenLiveAfterHoursIsPlaying(['status' => true, 'data' => [['status' => 'paused', 'url' => 'x']]]),
             'paused AfterHours data items are not treated as playing');
    rt_check(\LLRuntimeTest\fppListenLiveAfterHoursIsPlaying(['data' => [['status' => 'playing', 'url' => 'x']]]),
             'playing AfterHours data items are recognized');
    rt_check(\LLRuntimeTest\fppListenLiveAfterHoursIsPlaying(['status' => true, 'data' => ['musicIsRunning' => true, 'url' => 'x']]),
             'AfterHours data.musicIsRunning is recognized');
    rt_check(!\LLRuntimeTest\fppListenLiveAfterHoursIsPlaying(['status' => true, 'data' => ['musicIsRunning' => false, 'url' => 'x']]),
             'paused AfterHours data.musicIsRunning is not treated as playing');

    rt_case('clock gate release');
    $gateT = ['elapsed' => 12.0, 'current_song' => 'song.mp3', 'current_sequence' => 'show.fseq'];
    rt_check(\LLRuntimeTest\fppListenLiveGateClockReset($gateT, ['media' => 'song.mp3', 'extrapolated_seconds' => 12.3, 'file_type' => 'media'], 1),
             'gate releases when native and fppd agree for the same song');
    rt_check(!\LLRuntimeTest\fppListenLiveGateClockReset($gateT, ['media' => 'song.mp3', 'extrapolated_seconds' => 95.0, 'file_type' => 'media'], 1),
             'gate stays closed while the native clock is stale');
    rt_check(!\LLRuntimeTest\fppListenLiveGateClockReset($gateT, ['media' => 'old.mp3', 'extrapolated_seconds' => 12.1, 'file_type' => 'media'], 1),
             'gate stays closed while native media does not match');
    rt_check(\LLRuntimeTest\fppListenLiveGateClockReset($gateT, ['media' => 'old.mp3', 'extrapolated_seconds' => 95.0, 'file_type' => 'media'], 11),
             'gate times out rather than hanging forever');

    rt_case('apply transport to sync');
    $base = [
        'has_media' => true, 'media' => 'show.fseq', 'file_type' => 'sequence',
        'seconds' => 7, 'extrapolated_seconds' => 7, 'duration' => 300,
    ];
    $mapped = \LLRuntimeTest\fppListenLiveApplyTransportToSync($base, [
        'status_name' => 'playing', 'current_song' => 'song.mp3',
        'current_sequence' => 'show.fseq', 'current_playlist' => 'Saturday',
    ], 1000);
    rt_check($mapped['media'] === 'song.mp3' && $mapped['sync_media'] === 'show.fseq',
             'sequence clock is mapped to the current_song audio');
    rt_check($mapped['has_media'] === true && is_array($mapped['transport']),
             'mapped sync carries transport');

    $silent = \LLRuntimeTest\fppListenLiveApplyTransportToSync($base, [
        'status_name' => 'playing', 'current_song' => '', 'current_sequence' => 'show.fseq',
    ], 1000);
    rt_check($silent['has_media'] === false && $silent['file_type'] === 'sequence-silent',
             'sequence without audio goes idle instead of decoding .fseq');

    rt_case('reanchor master');
    $re = \LLRuntimeTest\fppListenLiveReanchorMaster([
        'extrapolated_seconds' => 10.0,
        'snapshot_wall_ms' => 99000,
    ], 99250);
    rt_check(abs((float)$re['master_seconds'] - 10.25) < 0.001 && $re['sync_age_ms'] === 250,
             'master_seconds advanced by response age');

    rt_case('transport gate');
    $gated = \LLRuntimeTest\fppListenLiveApplyTransportGate([
        'has_media' => true, 'media' => 'old.mp3',
        'seconds' => 95.0, 'extrapolated_seconds' => 95.0, 'master_seconds' => 95.0,
    ], ['elapsed' => 12.5], true, 1000);
    rt_check(!empty($gated['clock_reset_pending']) && $gated['confidence'] === 'unresolved',
             'pending transition is not claimed exact');
    rt_check(abs((float)$gated['master_seconds'] - 12.5) < 0.001,
             'transition master is seeded from fppd elapsed, not the stale native clock');
    $cacheDir = \LLRuntimeTest\fppListenLiveGetCacheDir();
    rt_check(is_string($cacheDir) && is_dir($cacheDir) && is_writable($cacheDir),
             'cache directory is writable even when plugindata is root-owned');

    rt_case('transport position epoch');
    $transportFile = $stateDir . '/ll_transport.json';
    @unlink($transportFile);
    $baseStatus = [
        'status_name' => 'playing', 'current_song' => 'loop.mp3',
        'current_sequence' => 'show.fseq', 'current_playlist' => 'pl',
        'seconds_remaining' => 2,
    ];
    $nowMs = 1000000.0;
    $rawSync = ['has_media' => true, 'media' => 'loop.mp3', 'file_type' => 'media',
                'seconds' => 30.0, 'extrapolated_seconds' => 30.0, 'duration' => 32,
                'snapshot_wall_ms' => $nowMs];
    list($gt1, $pend1) = \LLRuntimeTest\fppListenLiveTransportGate(
        array_merge($baseStatus, ['milliseconds_elapsed' => 30000]), $rawSync, $nowMs);
    rt_check((int)($gt1['position_epoch'] ?? 0) === 1 && $pend1 === false,
             'initial transport state seeds position epoch');
    $repeated = \LLRuntimeTest\fppListenLiveSyncTransport(
        array_merge($baseStatus, ['milliseconds_elapsed' => 400]), $rawSync);
    rt_check($repeated['media_key'] === $gt1['media_key'], 'same-file repeat keeps the same media key');
    list($gt2, $pend2) = \LLRuntimeTest\fppListenLiveTransportGate(
        array_merge($baseStatus, ['milliseconds_elapsed' => 400]), $rawSync, $nowMs + 500);
    rt_check((int)($gt2['position_epoch'] ?? 0) === 2 && $pend2 === false,
             'same-file repeat bumps position epoch from elapsed reset');
    $rawSync2 = $rawSync;
    $rawSync2['seconds'] = 0.4;
    $rawSync2['extrapolated_seconds'] = 0.4;
    $rawSync2['snapshot_wall_ms'] = $nowMs + 500;
    $fin = \LLRuntimeTest\fppListenLiveFinishSync(
        array_merge($rawSync2, ['position_epoch' => 7]),
        array_merge($baseStatus, ['milliseconds_elapsed' => 400]), $nowMs + 500, 'c++');
    rt_check(isset($fin['playback_epoch']) && substr_count((string)$fin['playback_epoch'], ':') === 2,
             'finish sync exposes a composite playback_epoch');
    rt_check(strpos((string)$fin['playback_epoch'], ':7') !== false,
             'playback_epoch includes the native position epoch');
    rt_check(isset($fin['transport']['position_epoch']),
             'sync transport exposes position_epoch for repeat/seek detection');
    @unlink($transportFile);

    rt_case('runtime state helpers');
    rt_check(function_exists('LLRuntimeTest\\fppListenLiveGetRuntimeDir'),
             'fppListenLiveGetRuntimeDir() helper exists');
    rt_check(is_string($stateDir) && is_dir($stateDir) && is_writable($stateDir),
             'state directory is writable');
    rt_check(strpos(\LLRuntimeTest\fppListenLiveStreamSessionRegistryFile(), $stateDir) === 0,
             'session registry lives in the runtime state directory');
    rt_check(function_exists('LLRuntimeTest\\fppListenLiveProcessStartTicks'),
             'capture process start-time guard helper exists');
    if (is_dir('/proc')) {
        $ticks = \LLRuntimeTest\fppListenLiveProcessStartTicks(getmypid());
        rt_check(is_string($ticks) && $ticks !== '' && ctype_digit($ticks),
                 'process start ticks are readable on /proc hosts');
    }
    $wrapped = \LLRuntimeTest\fppListenLiveWrapCaptureCommand('true', false, false);
    rt_check(strpos($wrapped, 'FPP_LISTENLIVE_CAPTURE=1') !== false,
             'capture commands carry the uninstall process marker');
    if (isset($GLOBALS['fppListenLiveCapturePgidFiles'][$wrapped])) {
        rt_check(strpos((string)$GLOBALS['fppListenLiveCapturePgidFiles'][$wrapped], $stateDir) === 0,
                 'capture PGID scratch file lives in the RAM state directory');
    }
    $probeRoot = $tmpdir . '/ll_probe_root_' . getmypid();
    @mkdir($probeRoot . '/plugins/fpp-plugin-BackgroundMusic', 0700, true);
    @mkdir($probeRoot . '/plugins/fpp-after-hours', 0700, true);
    putenv('MEDIADIR=' . $probeRoot);
    $GLOBALS['settings']['mediaDirectory'] = $probeRoot;
    rt_check(\LLRuntimeTest\fppListenLiveOptionalPluginInstalled('background') === true,
             'installed BackgroundMusic plugin is detected from the plugins tree');
    rt_check(\LLRuntimeTest\fppListenLiveOptionalPluginInstalled('afterhours') === true,
             'installed AfterHours plugin is detected from the plugins tree');
    @rmdir($probeRoot . '/plugins/fpp-plugin-BackgroundMusic');
    @rmdir($probeRoot . '/plugins/fpp-after-hours');
    $probeEmpty = \LLRuntimeTest\fppListenLivePluginProbeState('background', true);
    rt_check(empty($probeEmpty['installed']) && empty($probeEmpty['responding']),
             'absent optional plugin is reported not installed without probing');
    $probeCache = $stateDir . '/ll_plugin_probes.json';
    $probeData = is_readable($probeCache) ? @json_decode(@file_get_contents($probeCache), true) : null;
    rt_check(is_array($probeData) && isset($probeData['background']) && empty($probeData['background']['installed']),
             'optional plugin probe cache is written in the RAM state directory');
    @rmdir($probeRoot . '/plugins');
    @rmdir($probeRoot);
    putenv('MEDIADIR');
    unset($GLOBALS['settings']['mediaDirectory']);
    @unlink($probeCache);

    rt_case('capture probe helpers');
    rt_check(function_exists('LLRuntimeTest\\fppListenLiveHasMp3Data'),
             'fppListenLiveHasMp3Data() helper exists');
    $mp3Frame = str_repeat("\xFF\xFB\x90\x00", 160);
    rt_check(\LLRuntimeTest\fppListenLiveHasMp3Data($mp3Frame),
             'probe recognizes raw MP3 frame sync data');
    rt_check(!\LLRuntimeTest\fppListenLiveHasMp3Data('{"success":false,"error":"Stream unavailable"}'),
             'probe rejects JSON error bodies');
    rt_check(!\LLRuntimeTest\fppListenLiveHasMp3Data(str_repeat("\xFF\xFB", 100)),
             'probe requires at least 512 bytes before declaring success');

    rt_case('capture diagnostics summary');
    rt_check(function_exists('LLRuntimeTest\\fppListenLiveAudioEnvPrefix'),
             'fppListenLiveAudioEnvPrefix() helper exists');
    $envPrefix = (string)\LLRuntimeTest\fppListenLiveAudioEnvPrefix();
    rt_check(strpos($envPrefix, 'sudo') === false,
             'audio env helper never escalates privileges');
    $summary = \LLRuntimeTest\fppListenLiveCaptureSummary(
        ['source' => 'auto'],
        [
            'ffmpeg' => true, 'pipewire' => true, 'pulse' => true, 'alsa' => false,
            'pipewire_sources' => ['a.monitor', 'b.monitor'], 'pulse_sources' => ['a.monitor'],
            'active_monitors' => ['a.monitor'], 'alsa_devices' => [],
            'runtime_env' => "XDG_RUNTIME_DIR='/run/pipewire-fpp'",
        ],
        [['cmd1', 'pipewire-pulse:a.monitor'], ['cmd2', 'alsa:hw:Loopback,1,0']]
    );
    rt_check($summary['source'] === 'auto' && $summary['pipewire'] === true &&
             $summary['pipewire_sources'] === 2 && $summary['active_monitors'] === 1,
             'capture summary reports backend counts');
    rt_check($summary['candidates'] === ['pipewire-pulse:a.monitor', 'alsa:hw:Loopback,1,0'],
             'capture summary preserves candidate labels');
    rt_check(strpos($summary['runtime_env'], 'XDG_RUNTIME_DIR') !== false,
             'capture summary includes runtime env for diagnostics');

    rt_case('shared listener leases');
    $registry = \LLRuntimeTest\fppListenLiveStreamSessionRegistryFile();
    $lock = $stateDir . '/ll_stream_sessions.lock';
    @unlink($registry);
    $listenerKeys = [];
    for ($i = 0; $i < 4; $i++) {
        $lid = 'lltest_shared_listener_' . $i;
        $k = \LLRuntimeTest\fppListenLiveStreamSessionAcquire(null, $lid);
        rt_check($k === 'listener:' . $lid, "shared listener $i acquired one lease");
        if (is_string($k)) $listenerKeys[] = $k;
        // Repeated requests from the same page share the same slot.
        $again = \LLRuntimeTest\fppListenLiveStreamSessionAcquire(null, $lid);
        rt_check($again === $k, "shared listener $i reuses its slot across requests");
    }
    rt_check(count(\LLRuntimeTest\fppListenLiveStreamSessionsLoadClean()) === 4,
             'four distinct listener pages occupy all four global slots');
    rt_check(\LLRuntimeTest\fppListenLiveStreamSessionAcquire(null, 'lltest_shared_listener_4') === null,
             'a fifth distinct listener page is rejected');
    \LLRuntimeTest\fppListenLiveStreamSessionHeartbeat($listenerKeys[0]);
    rt_check(\LLRuntimeTest\fppListenLiveListenerLeaseActive('lltest_shared_listener_0'),
             'listener heartbeat keeps the shared lease active');
    $_POST = ['listener' => 'lltest_shared_listener_0', 'action' => 'release'];
    $rel = \LLRuntimeTest\fppListenLiveListenerEndpoint();
    rt_check(is_array($rel) && !empty($rel['released']), 'listener endpoint releases a page lease');
    rt_check(!\LLRuntimeTest\fppListenLiveListenerLeaseActive('lltest_shared_listener_0'),
             'released listener lease is no longer active');
    $fifth = \LLRuntimeTest\fppListenLiveStreamSessionAcquire(null, 'lltest_shared_listener_4');
    rt_check($fifth === 'listener:lltest_shared_listener_4', 'released page slot can be reacquired');
    $_POST = ['listener' => 'bad id', 'action' => 'release'];
    $bad = \LLRuntimeTest\fppListenLiveListenerEndpoint();
    rt_check(is_array($bad) && empty($bad['success']), 'invalid listener id is rejected');
    $_POST = [];
    foreach (array_merge($listenerKeys, is_string($fifth) ? [$fifth] : []) as $k) {
        \LLRuntimeTest\fppListenLiveStreamSessionRelease($k);
    }

    rt_case('global stream session cap');
    $registry = \LLRuntimeTest\fppListenLiveStreamSessionRegistryFile();
    $lock = $stateDir . '/ll_stream_sessions.lock';
    @unlink($registry);
    $ids = [];
    for ($i = 0; $i < 4; $i++) {
        $id = \LLRuntimeTest\fppListenLiveStreamSessionAcquire();
        rt_check(is_string($id) && $id !== '', "stream session $i acquired");
        if (is_string($id)) $ids[] = $id;
    }
    rt_check(\LLRuntimeTest\fppListenLiveStreamSessionAcquire() === null,
             'fifth concurrent stream session is rejected');
    if (isset($ids[0])) {
        \LLRuntimeTest\fppListenLiveStreamSessionHeartbeat($ids[0]);
        \LLRuntimeTest\fppListenLiveStreamSessionRelease($ids[0]);
    }
    $replacement = \LLRuntimeTest\fppListenLiveStreamSessionAcquire();
    rt_check(is_string($replacement) && $replacement !== '',
             'released stream slot can be reacquired');
    foreach (array_merge(array_slice($ids, 1), is_string($replacement) ? [$replacement] : []) as $id) {
        \LLRuntimeTest\fppListenLiveStreamSessionRelease($id);
    }
    @unlink($registry);
    @unlink($lock);

    rt_case('one-shot fresh status');
    $tf = $stateDir . '/ll_transport.json';
    @file_put_contents($tf, json_encode(['key' => 'x', 'fresh' => true]));
    rt_check(\LLRuntimeTest\fppListenLiveConsumeFreshTransportStatus() === true,
             'a media-key change requests one fresh fppd status');
    $after = @json_decode(@file_get_contents($tf), true);
    rt_check(is_array($after) && empty($after['fresh']),
             'fresh-status flag is consumed after one request');

    rt_case('media EOF bounds and duration cache');
    $mediaDir = $tmpdir . '/ll_media_eof_' . getmypid();
    @mkdir($mediaDir . '/music', 0700, true);
    $mediaPath = $mediaDir . '/music/eof.mp3';
    file_put_contents($mediaPath, str_repeat("\xFF\xFB\x90\x00", 64));
    clearstatcache(true, $mediaPath);
    $durationKey = 'eof.mp3|' . filesize($mediaPath) . '|' . filemtime($mediaPath);
    $durationFile = $cacheDir . '/ll_durations.json';
    $oldDurations = @file_get_contents($durationFile);
    file_put_contents($durationFile, json_encode([$durationKey => 10.0]));
    putenv('MEDIADIR=' . $mediaDir);
    $GLOBALS['settings']['mediaDirectory'] = $mediaDir;
    $GLOBALS['ll_settings']['enabled'] = '1';
    $_GET = ['file' => 'eof.mp3', 'seek' => '10.5', 'duration' => '0.5', 'format' => 'pcm'];
    $GLOBALS['ll_headers'] = [];
    $GLOBALS['ll_json'] = [];
    $eofPcm = \LLRuntimeTest\fppListenLiveMediaStreamEndpoint();
    rt_check(in_array('HTTP/1.1 204 No Content', $GLOBALS['ll_headers'], true),
             'PCM request at EOF returns 204 instead of launching ffmpeg');
    rt_check($eofPcm === '', 'EOF PCM response is an empty body');
    $_GET = ['file' => 'eof.mp3', 'seek' => '10.5'];
    $GLOBALS['ll_headers'] = [];
    $GLOBALS['ll_json'] = [];
    $eofMp3 = \LLRuntimeTest\fppListenLiveMediaStreamEndpoint();
    rt_check(in_array('HTTP/1.1 416 Range Not Satisfiable', $GLOBALS['ll_headers'], true),
             'non-PCM request beyond duration returns 416');
    rt_check(is_array($eofMp3) && empty($eofMp3['success']), '416 returns a JSON error payload');
    $_GET = [];
    putenv('MEDIADIR');
    unset($GLOBALS['settings']['mediaDirectory']);
    if ($oldDurations === false) @unlink($durationFile); else file_put_contents($durationFile, $oldDurations);
    @unlink($mediaPath); @rmdir($mediaDir . '/music'); @rmdir($mediaDir);
    @unlink($stateDir . '/ll_stream_sessions.json');
    @unlink($stateDir . '/ll_stream_sessions.lock');
    @unlink($stateDir . '/ll_transport.json');
    @unlink($stateDir . '/ll_plugin_probes.json');
    @unlink($stateDir . '/ll_media_announce.json');
    @unlink($stateDir . '/ll_detection.json');

    if ($rt_failures === 0) {
        echo "glue_runtime_test: all checks passed\n";
        exit(0);
    }
    echo "glue_runtime_test: $rt_failures failure(s)\n";
    exit(1);
}

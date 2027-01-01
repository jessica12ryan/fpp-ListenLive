<?php
/**
 * #############################################################
 * ## Listen Live Plugin for FPP (fpp-ListenLive)             ##
 * ## Author: jessica12ryan                                   ##
 * ## URL: https://github.com/jessica12ryan/fpp-ListenLive    ##
 * #############################################################
 * ## api.php                                                 ##
 * #############################################################
 */

define('FPP_LISTENLIVE_PLUGIN_DIR', __DIR__);
define('FPP_LISTENLIVE_PLUGIN_NAME', 'fpp-ListenLive');
define('FPP_LISTENLIVE_LEGACY_SETTINGS_FILE', FPP_LISTENLIVE_PLUGIN_DIR . '/config/settings.json'); // legacy fallback
// Single canonical log: <logdir>/plugin-fpp-ListenLive.log (§1)
function fppListenLiveGetLogFile() {
    // Prefer FPP's own logDirectory (§1 snippet) — falls back to daemon LOGDIR
    if (isset($GLOBALS['settings']['logDirectory']) && is_string($GLOBALS['settings']['logDirectory']) && $GLOBALS['settings']['logDirectory'] !== '') {
        return rtrim($GLOBALS['settings']['logDirectory'], '/') . '/plugin-' . FPP_LISTENLIVE_PLUGIN_NAME . '.log';
    }
    $ld = getenv('LOGDIR');
    if (is_string($ld) && $ld !== '') return rtrim($ld, '/') . '/plugin-' . FPP_LISTENLIVE_PLUGIN_NAME . '.log';
    if (isset($GLOBALS['settings']['mediaDirectory']) && is_string($GLOBALS['settings']['mediaDirectory']) && $GLOBALS['settings']['mediaDirectory'] !== '') {
        return rtrim($GLOBALS['settings']['mediaDirectory'], '/') . '/logs/plugin-' . FPP_LISTENLIVE_PLUGIN_NAME . '.log';
    }
    return '/home/fpp/media/logs/plugin-' . FPP_LISTENLIVE_PLUGIN_NAME . '.log';
}
function fppListenLiveGetPlugindataDir() {
    if (isset($GLOBALS['settings']['mediaDirectory']) && is_string($GLOBALS['settings']['mediaDirectory']) && $GLOBALS['settings']['mediaDirectory'] !== '') {
        return rtrim($GLOBALS['settings']['mediaDirectory'], '/') . '/plugindata/' . FPP_LISTENLIVE_PLUGIN_NAME;
    }
    $md = getenv('MEDIADIR');
    if (is_string($md) && $md !== '') return rtrim($md, '/') . '/plugindata/' . FPP_LISTENLIVE_PLUGIN_NAME;
    return '/home/fpp/media/plugindata/' . FPP_LISTENLIVE_PLUGIN_NAME;
}

// Host-testable timing helper (no FPP deps) — mirrors PulseMesh discipline
require_once __DIR__ . '/src/Timing.php';

function fppListenLiveLog($msg) {
    static $errCount = 0;
    // Throttle probe failures like PulseMesh m_sendErrorCount (suppress after 10)
    if (strpos($msg, 'Stream probe no data') !== false) {
        $errCount++;
        if ($errCount > 10 && $errCount < 11) {
            @file_put_contents(fppListenLiveGetLogFile(), date('Y-m-d H:i:s') . ' fpp-ListenLive api: further probe errors suppressed' . "\n", FILE_APPEND | LOCK_EX);
        }
        if ($errCount > 10) return;
    } else {
        $errCount = 0;
    }
    @file_put_contents(fppListenLiveGetLogFile(), date('Y-m-d H:i:s') . ' fpp-ListenLive api: ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

// Atomic small-JSON write. Readers may run concurrently with the writer, so
// never expose a partially written file (temp + rename).
function fppListenLiveAtomicJsonWrite($path, array $data) {
    $dir = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $tmp = $path . '.tmp.' . getmypid() . '.' . mt_rand(1000, 9999);
    if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES), LOCK_EX) === false) return false;
    if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
    return true;
}

// Writable location for internal caches. The native build creates the plugin's
// plugindata directory as root:root 0755 on some FPP images, while PHP-FPM runs
// as the FPP user and cannot write there. Try a sibling under plugindata first
// (parent is normally FPP-owned), then a namespaced temp dir. Only internal
// caches live here.
function fppListenLiveGetCacheDir() {
    static $dir = null;
    if ($dir !== null) return $dir;
    $primary = fppListenLiveGetPlugindataDir();
    if (is_dir($primary) && is_writable($primary)) return $dir = $primary;
    $parent = dirname($primary);
    $fallback = $parent . '/fpp-ListenLive-cache';
    if (!is_dir($fallback)) @mkdir($fallback, 0775, true);
    if (is_dir($fallback) && is_writable($fallback)) return $dir = $fallback;
    $uid = function_exists('posix_geteuid') ? posix_geteuid() : (int)getmyuid();
    $tmp = rtrim(sys_get_temp_dir(), '/') . '/fpp-listenlive-' . $uid;
    if (!is_dir($tmp)) @mkdir($tmp, 0700, true);
    if (is_dir($tmp) && is_writable($tmp)) return $dir = $tmp;
    return $dir = $primary;
}

// Volatile runtime state (session leases, locks, PGID records, short-lived
// status/transport caches) must live in RAM, never in plugindata on the SD
// card. Prefer /dev/shm and fall back to the user's tmpfs runtime directory.
function fppListenLiveGetRuntimeDir() {
    static $dir = null, $resolved = false;
    if ($resolved) return $dir;
    $resolved = true;
    $uid = function_exists('posix_geteuid') ? posix_geteuid() : (int)getmyuid();
    $candidates = [
        '/dev/shm/fpp-listenlive-' . $uid,
        '/run/user/' . $uid . '/fpp-listenlive',
    ];
    foreach ($candidates as $candidate) {
        if (!is_dir($candidate)) @mkdir($candidate, 0700, true);
        if (is_dir($candidate) && is_writable($candidate)) {
            // Tighten permissions if an older install created it with a umask.
            @chmod($candidate, 0700);
            return $dir = rtrim($candidate, '/');
        }
    }
    return $dir = null;
}

// Durable, low-frequency caches (durations) may use plugindata; all state that
// is rewritten while playing must use the RAM runtime directory.
function fppListenLiveGetStateDir() {
    $runtime = fppListenLiveGetRuntimeDir();
    return $runtime !== null ? $runtime : fppListenLiveGetCacheDir();
}

// Short-lived fppd status cache belongs in RAM, not on the SD card. /status
// and /sync poll at up to 4 Hz per listener; writing ll_fpp_status.json into
// plugindata caused constant SD writes.
function fppListenLiveGetStatusCacheFile() {
    $dir = fppListenLiveGetRuntimeDir();
    return $dir !== null ? $dir . '/ll_fpp_status.json' : null;
}

function fppListenLiveEnsureCommonLoaded() {
    if (function_exists('ReadSettingFromFile') && function_exists('WriteSettingToFile')) return true;
    // api.php runs outside the FPP page include — pull in common.php for the stable settings API (§3.1)
    $candidates = ['/opt/fpp/www/common.php', __DIR__ . '/../www/common.php'];
    foreach ($candidates as $c) {
        if (is_readable($c)) { @include_once($c); break; }
    }
    return function_exists('ReadSettingFromFile') && function_exists('WriteSettingToFile');
}

function fppListenLiveLoadSettings() {
    $defaults = [
        'enabled' => 1,
        'source' => 'auto',
        'bitrate' => '128k',
        'sample_rate' => 44100,
        'channels' => 2,
        'alsa_device' => 'default',
        'pulse_source' => 'auto',
        'volume' => 100
    ];
    // Preferred: FPP's plugin config store config/plugin.fpp-ListenLive (§3.5)
    if (fppListenLiveEnsureCommonLoaded()) {
        $found = false;
        $loaded = [];
        foreach (array_keys($defaults) as $k) {
            $v = @ReadSettingFromFile($k, FPP_LISTENLIVE_PLUGIN_NAME);
            if ($v !== false && $v !== null && $v !== '') {
                // Values are stored as strings; cast back to expected types
                if (in_array($k, ['enabled','sample_rate','channels','volume'], true)) {
                    $loaded[$k] = is_numeric($v) ? (int)$v : $v;
                } else {
                    $loaded[$k] = $v;
                }
                $found = true;
            }
        }
        if ($found) {
            return array_merge($defaults, $loaded);
        }
    }
    // Migration: the installer moves a legacy plugin-dir settings.json into
    // plugindata. Import it into FPP's config store once, then it is canonical.
    $migrated = fppListenLiveGetPlugindataDir() . '/settings.json';
    $legacy = file_exists(FPP_LISTENLIVE_LEGACY_SETTINGS_FILE) ? FPP_LISTENLIVE_LEGACY_SETTINGS_FILE : $migrated;
    if (file_exists($legacy)) {
        $s = json_decode(@file_get_contents($legacy), true);
        if (is_array($s)) {
            $s = array_intersect_key($s, $defaults);
            if (fppListenLiveEnsureCommonLoaded() && !empty($s)) {
                foreach ($s as $k => $v) @WriteSettingToFile($k, (string)$v, FPP_LISTENLIVE_PLUGIN_NAME);
                // Mark as imported so we don't rewrite the same values on every
                // request; keep the original data in plugindata for reference.
                if ($legacy === $migrated) @rename($migrated, $migrated . '.imported');
            }
            if ($legacy !== $migrated) {
                @unlink($legacy);
                if (file_exists($migrated)) @rename($migrated, $migrated . '.imported');
            }
            return array_merge($defaults, $s);
        }
    }
    return $defaults;
}

function fppListenLiveSaveSettings($s) {
    // Preferred: FPP's plugin config store (§3.5)
    if (fppListenLiveEnsureCommonLoaded()) {
        $ok = true;
        foreach ($s as $k => $v) {
            // WriteSettingToFile expects string; it handles quoting
            $str = is_bool($v) ? ($v ? '1' : '0') : (string)$v;
            $res = @WriteSettingToFile($k, $str, FPP_LISTENLIVE_PLUGIN_NAME);
            if ($res === false) $ok = false;
        }
        return $ok;
    }
    // Common.php unavailable (e.g. host test harness): report failure rather than
    // silently writing an unmanaged file inside the plugin directory (§3.5, §5).
    fppListenLiveLog('Cannot save settings: FPP settings API unavailable');
    return false;
}

function fppListenLiveFindFfmpeg() {
    $candidates = ['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/opt/fpp/bin/ffmpeg'];
    foreach ($candidates as $c) {
        if (is_executable($c)) return $c;
    }
    $which = trim(@shell_exec('which ffmpeg 2>/dev/null') ?? '');
    if ($which && is_executable($which)) return $which;
    return 'ffmpeg';
}

function fppListenLiveFindFfprobe() {
    $candidates = ['/usr/bin/ffprobe', '/usr/local/bin/ffprobe', '/opt/fpp/bin/ffprobe'];
    foreach ($candidates as $c) {
        if (is_executable($c)) return $c;
    }
    $which = trim(@shell_exec('which ffprobe 2>/dev/null') ?? '');
    return ($which && is_executable($which)) ? $which : '';
}

function fppListenLiveFindParec() {
    $candidates = ['/usr/bin/parec', '/usr/local/bin/parec', '/opt/fpp/bin/parec'];
    foreach ($candidates as $c) {
        if (is_executable($c)) return $c;
    }
    $which = trim(@shell_exec('command -v parec 2>/dev/null') ?? '');
    return ($which && is_executable($which)) ? $which : '';
}

// Duration of the audio file being fetched. fppd's seconds_elapsed +
// seconds_remaining is the *sequence* length, which is wrong for the separate
// song during an fseq show. ffprobe once per file, cached by path plus file
// size/mtime so replacing a file with a longer one of the same name is seen.
function fppListenLiveMediaDuration($media) {
    static $memo = [];
    if (!is_string($media) || $media === '' || $media === 'false') return 0.0;
    $path = fppListenLiveGetMediaPath($media);
    if (!$path || !file_exists($path)) return $memo[$media . '|missing'] ?? 0.0;
    clearstatcache(true, $path);
    $key = $media . '|' . (string)@filesize($path) . '|' . (string)@filemtime($path);
    if (array_key_exists($key, $memo)) return $memo[$key];
    $cacheFile = fppListenLiveGetCacheDir() . '/ll_durations.json';
    $cache = is_readable($cacheFile) ? @json_decode(@file_get_contents($cacheFile), true) : [];
    if (!is_array($cache)) $cache = [];
    if (isset($cache[$key]) && is_numeric($cache[$key])) {
        return $memo[$key] = (float)$cache[$key];
    }
    $ffprobe = fppListenLiveFindFfprobe();
    if ($ffprobe === '') return $memo[$key] = 0.0;
    $out = @shell_exec(escapeshellarg($ffprobe) . ' -v error -show_entries format=duration -of default=nw=1:nk=1 ' . escapeshellarg($path) . ' 2>/dev/null');
    $dur = is_numeric(trim((string)$out)) ? (float)trim((string)$out) : 0.0;
    if ($dur > 0) {
        $cache[$key] = $dur;
        // Drop stale entries for the same media name so the file does not grow
        // forever as songs are replaced.
        foreach (array_keys($cache) as $k) {
            if ($k !== $key && strpos((string)$k, $media . '|') === 0) unset($cache[$k]);
        }
        fppListenLiveAtomicJsonWrite($cacheFile, $cache);
    }
    return $memo[$key] = $dur;
}

// Environment for PipeWire/PulseAudio capture and detection clients.
// PHP-FPM workers often inherit no XDG_RUNTIME_DIR, so pactl/pw-* looked at
// the wrong runtime and Auto capture found no monitors on FPP 10. Point every
// client at the same PipeWire/Pulse socket the services use. This helper
// contains only env assignments; privileged client commands are prefixed with
// FPP's $SUDO separately via fppListenLiveSudoPrefix().
function fppListenLiveAudioEnvPrefix() {
    static $prefix = null;
    if ($prefix !== null) return $prefix;
    $prefix = '';
    $runtime = '';
    if (is_dir('/run/pipewire-fpp') || file_exists('/run/pipewire-fpp/pipewire-0')) {
        $runtime = '/run/pipewire-fpp';
    } else {
        $envXdg = trim((string)@shell_exec('echo $XDG_RUNTIME_DIR 2>/dev/null'));
        if ($envXdg !== '' && (is_dir($envXdg) || file_exists($envXdg))) {
            $runtime = rtrim($envXdg, '/');
        } elseif (is_dir('/run/user/1000')) {
            $runtime = '/run/user/1000';
        } elseif (is_dir('/run/user/512')) {
            $runtime = '/run/user/512';
        }
    }
    if ($runtime === '' || !preg_match('#^/[A-Za-z0-9._/-]+$#', $runtime)) return $prefix;
    $prefix .= 'XDG_RUNTIME_DIR=' . escapeshellarg($runtime) . ' ';
    $prefix .= 'PIPEWIRE_RUNTIME_DIR=' . escapeshellarg($runtime) . ' ';
    if (file_exists($runtime . '/pipewire-0')) {
        $prefix .= 'PIPEWIRE_REMOTE=' . escapeshellarg($runtime . '/pipewire-0') . ' ';
    }
    // FPP 10 runs PipeWire/Pulse sockets under /run/pipewire-fpp. Its own
    // pipewire.php client pattern sets PULSE_RUNTIME_PATH too; without it
    // parec/pactl look in the per-user runtime instead of the FPP socket.
    $prefix .= 'PULSE_RUNTIME_PATH=' . escapeshellarg($runtime . '/pulse') . ' ';
    $pulseSock = $runtime . '/pulse/native';
    if (file_exists($pulseSock)) {
        $prefix .= 'PULSE_SERVER=' . escapeshellarg('unix:' . $pulseSock) . ' ';
    } elseif (file_exists('/run/pulse/native')) {
        $prefix .= 'PULSE_SERVER=' . escapeshellarg('unix:/run/pulse/native') . ' ';
    }
    return $prefix;
}

// FPP's web UI runs as the unprivileged fpp user, while the FPP 10 PipeWire
// socket under /run/pipewire-fpp is only reachable by root. FPP's own
// PipeWire API/controllers run clients through the global $SUDO set by
// www/config.php (empty on desktop/dev hosts). Return a validated command
// prefix ending in a space, or '' when unavailable.
function fppListenLiveSudoPrefix() {
    $sudo = '';
    if (isset($GLOBALS['SUDO'])) $sudo = trim((string)$GLOBALS['SUDO']);
    if ($sudo === '') return '';
    if (!preg_match('#^[A-Za-z0-9_./-]+$#', $sudo)) return '';
    return $sudo . ' ';
}

// Wrap a capture pipeline so it runs at low priority, in its own session when
// setsid is available, and with access to FPP's PipeWire sockets when needed.
// The inner shell records its actual PGID to a short-lived file: on FPP,
// proc_get_status() can report the setsid wrapper (which may fork when its
// caller is already a process-group leader), so its PID is not a reliable
// process-group id. The trailing body is built from strictly escaped
// arguments by the caller.
function fppListenLiveWrapCaptureCommand($body, $withEnv = true, $withSudo = true) {
    static $tools = null;
    if ($tools === null) {
        $setsid = trim((string)@shell_exec('command -v setsid 2>/dev/null'));
        if ($setsid === '' && is_executable('/usr/bin/setsid')) $setsid = '/usr/bin/setsid';
        if (!preg_match('#^[A-Za-z0-9_./-]+$#', $setsid)) $setsid = '';
        $nice = trim((string)@shell_exec('command -v nice 2>/dev/null'));
        if ($nice === '' && is_executable('/usr/bin/nice')) $nice = '/usr/bin/nice';
        if (!preg_match('#^[A-Za-z0-9_./-]+$#', $nice)) $nice = '';
        $tools = ['setsid' => $setsid, 'nice' => $nice];
    }
    $prefix = 'exec ';
    if ($tools['setsid'] !== '') $prefix .= escapeshellarg($tools['setsid']) . ' ';
    if ($tools['nice'] !== '') $prefix .= escapeshellarg($tools['nice']) . ' -n 19 ';
    else $prefix .= 'nice -n 19 ';
    // nice runs as the web user before sudo so it does not depend on sudoers
    // allowing the nice binary; child capture processes inherit the priority.
    $sudoPrefix = $withSudo ? fppListenLiveSudoPrefix() : '';
    $env = $withEnv ? fppListenLiveAudioEnvPrefix() : '';
    // Mark every capture process (including children and sudo wrappers) so
    // uninstall can identify our exact process groups without broad pkill
    // patterns that could hit unrelated FPP audio jobs.
    $marker = 'FPP_LISTENLIVE_CAPTURE=1 ';
    if ($sudoPrefix !== '') {
        // Match FPP's own pipewire.php pattern: pass env assignments to sudo
        // alongside the command rather than requiring sudo to run `env`.
        $prefix .= $sudoPrefix . $marker;
        if ($env !== '') $prefix .= $env;
    } else {
        $prefix .= 'env ' . $marker . $env;
    }
    $pgidFile = null;
    $wrappedBody = $body;
    if ($tools['setsid'] !== '') {
        $rand = function_exists('random_bytes') ? bin2hex(random_bytes(4)) : uniqid('', true);
        $pgidFile = fppListenLiveGetStateDir() . '/ll_capture_pgid_' . getmypid() . '_' . $rand;
        $record = 'echo "$$ $(ps -o pgid= -p $$ | tr -d \' \')" > ' . escapeshellarg($pgidFile) . '; ';
        $wrappedBody = 'sh -c ' . escapeshellarg($record . $body);
    }
    $cmd = $prefix . $wrappedBody;
    if ($pgidFile !== null) {
        if (!isset($GLOBALS['fppListenLiveCapturePgidFiles'])) $GLOBALS['fppListenLiveCapturePgidFiles'] = [];
        $GLOBALS['fppListenLiveCapturePgidFiles'][$cmd] = $pgidFile;
    }
    return $cmd;
}

// Process start time (field 22 of /proc/<pid>/stat) guards against signalling
// an unrelated process if a recorded PGID is later reused.
function fppListenLiveProcessStartTicks($pid) {
    $pid = (int)$pid;
    if ($pid <= 1) return '';
    $stat = @file_get_contents('/proc/' . $pid . '/stat');
    if (!is_string($stat) || $stat === '') return '';
    $pos = strrpos($stat, ')');
    if ($pos === false) return '';
    $fields = preg_split('/\s+/', trim(substr($stat, $pos + 1)));
    // After ") " field 3 is index 0; starttime is field 22 -> index 19.
    return isset($fields[19]) && ctype_digit($fields[19]) ? $fields[19] : '';
}

// Start a capture command via proc_open. stdout/stderr are non-blocking so the
// probe loop can poll for MP3 data within a bounded deadline. The returned pid
// is the capture pipeline's process-group id when the inner shell recorded it.
function fppListenLiveStartCapture($cmd) {
    $pgidFile = $GLOBALS['fppListenLiveCapturePgidFiles'][$cmd] ?? null;
    if ($pgidFile !== null) @unlink($pgidFile);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($cmd, $descriptors, $pipes, null, null);
    if (!is_resource($proc)) {
        if ($pgidFile !== null) @unlink($pgidFile);
        return null;
    }
    @fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $st = @proc_get_status($proc);
    $pid = (int)($st['pid'] ?? 0);
    $metaFile = null;
    if ($pgidFile !== null) {
        $deadline = microtime(true) + 0.5;
        $pgid = 0;
        $leader = 0;
        while (microtime(true) < $deadline) {
            $raw = @file_get_contents($pgidFile);
            if (is_string($raw) && trim($raw) !== '') {
                $parts = preg_split('/\s+/', trim($raw));
                if (count($parts) >= 2) {
                    $leader = (int)$parts[0];
                    $pgid = (int)$parts[1];
                } else {
                    $pgid = (int)$parts[0];
                    $leader = $pgid;
                }
                if ($pgid > 1) break;
            }
            $st2 = @proc_get_status($proc);
            if (is_array($st2) && empty($st2['running'])) {
                $raw = @file_get_contents($pgidFile);
                if (is_string($raw) && trim($raw) !== '') {
                    $parts = preg_split('/\s+/', trim($raw));
                    if (count($parts) >= 2) {
                        $leader = (int)$parts[0];
                        $pgid = (int)$parts[1];
                    } else {
                        $pgid = (int)$parts[0];
                        $leader = $pgid;
                    }
                }
                break;
            }
            usleep(10000);
        }
        @unlink($pgidFile);
        unset($GLOBALS['fppListenLiveCapturePgidFiles'][$cmd]);
        if ($pgid > 1) {
            $pid = $pgid;
            if ($leader <= 1) $leader = $pgid;
            // Record the actual process-group leader (the inner shell that
            // reported its PGID), not proc_open's outer shell PID.
            $startTicks = fppListenLiveProcessStartTicks($leader);
            if ($startTicks === '' && $leader !== $pgid) {
                $leader = $pgid;
                $startTicks = fppListenLiveProcessStartTicks($pgid);
            }
            $rand = function_exists('random_bytes') ? bin2hex(random_bytes(3)) : uniqid('', true);
            $metaFile = fppListenLiveGetStateDir() . '/capture_' . $pgid . '_' . $rand . '.json';
            fppListenLiveAtomicJsonWrite($metaFile, [
                'pgid' => $pgid,
                'leader' => $leader,
                'start_ticks' => $startTicks,
                'at' => time(),
                'command' => $cmd,
            ]);
        }
    }
    if (!isset($GLOBALS['fppListenLiveCaptureMeta']) || !is_array($GLOBALS['fppListenLiveCaptureMeta'])) {
        $GLOBALS['fppListenLiveCaptureMeta'] = [];
    }
    if ($metaFile !== null) $GLOBALS['fppListenLiveCaptureMeta'][$pid] = $metaFile;
    return ['proc' => $proc, 'pipes' => $pipes, 'pid' => $pid, 'meta' => $metaFile];
}

// Signal the capture's whole process group. FPP's $SUDO is required for
// root-owned parec/ffmpeg processes started through sudo; calling plain
// posix_kill() on them fails with EPERM. The PGID comes from the inner shell
// (fppListenLiveWrapCaptureCommand); never signal PHP-FPM's own group.
function fppListenLiveKillProcessGroup($pid, $signal = 9, $useSudo = true) {
    $pid = (int)$pid;
    if ($pid <= 1) return;
    $ownPgrp = function_exists('posix_getpgrp') ? (int)@posix_getpgrp() : 0;
    $sudo = $useSudo ? fppListenLiveSudoPrefix() : '';
    if ($pid !== $ownPgrp) {
        if ($sudo !== '') {
            $out = [];
            $rc = 0;
            @exec($sudo . 'kill -' . (int)$signal . ' -' . $pid . ' 2>/dev/null', $out, $rc);
            if ($rc !== 0) {
                @exec($sudo . 'kill -' . (int)$signal . ' ' . $pid . ' 2>/dev/null');
            }
        }
        if (function_exists('posix_kill')) @posix_kill(-$pid, $signal);
    }
    if (function_exists('posix_kill') && $pid !== getmypid()) {
        @posix_kill($pid, $signal);
    }
}

// Tear down a capture process/group and close its pipes. Used on probe
// failures, client aborts, stream end/error paths, and test probes.
function fppListenLiveCleanupCapture($proc, $pipes, $pid, $useSudo = true) {
    $pid = (int)$pid;
    if ($pid > 1) fppListenLiveKillProcessGroup($pid, 9, $useSudo);
    if (is_resource($proc)) {
        $st = @proc_get_status($proc);
        if (is_array($st) && !empty($st['running'])) {
            $stPid = (int)($st['pid'] ?? 0);
            if ($stPid > 1 && $stPid !== $pid) fppListenLiveKillProcessGroup($stPid, 9, $useSudo);
            @proc_terminate($proc, 9);
        }
    }
    if (is_array($pipes)) {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) @fclose($pipe);
        }
    }
    if (is_resource($proc)) @proc_close($proc);
    if (isset($GLOBALS['fppListenLiveCaptureMeta'][$pid])) {
        @unlink($GLOBALS['fppListenLiveCaptureMeta'][$pid]);
        unset($GLOBALS['fppListenLiveCaptureMeta'][$pid]);
    }
}

function fppListenLiveDetectAudioSources($forceRefresh = false) {
    // Memoized per request: detection shells out ~10x (ffmpeg, pactl,
    // arecord, pw-cli...) plus up to 6 HTTP probes. /stream calls it 3x and
    // /sync-status paths call it alongside slow fppd polls — without caching
    // that adds seconds to stream start. Pass true to force a fresh probe.
    static $cache = null;
    if ($cache !== null && !$forceRefresh) return $cache;

    // Cross-request cache. /status is polled about twice a second and this
    // function runs ffmpeg/pactl/arecord probes each time; re-running it on
    // every poll starves the PCM chunk ffmpeg processes on a Pi. A short TTL
    // keeps the UI honest without the constant shell-out storm.
    $cacheFile = fppListenLiveGetStateDir() . '/ll_detection.json';
    $cacheVersion = 6;
    if (!$forceRefresh && is_readable($cacheFile)) {
        $age = time() - (int)@filemtime($cacheFile);
        if ($age >= 0 && $age < 60) {
            $cached = @json_decode(@file_get_contents($cacheFile), true);
            if (is_array($cached) && ($cached['_cache_v'] ?? 0) === $cacheVersion && isset($cached['ffmpeg'])) {
                unset($cached['_cache_v']);
                $cache = $cached;
                return $cache;
            }
        }
    }
    $audioEnv = fppListenLiveAudioEnvPrefix();
    // FPP 10's PipeWire/Pulse sockets live under /run/pipewire-fpp and are
    // root-owned, so detection clients use FPP's $SUDO just like its own
    // pipewire.php controller does.
    $audioCmd = fppListenLiveSudoPrefix() . $audioEnv;
    $result = [
        'ffmpeg' => false,
        'ffmpeg_path' => '',
        'ffmpeg_pipewire' => false,
        'parec' => fppListenLiveFindParec() !== '',
        'pulse' => false,
        'pulse_sources' => [],
        'active_monitors' => [],
        'pipewire' => false,
        'pipewire_sources' => [],
        'alsa' => false,
        'alsa_devices' => [],
        'runtime_env' => trim($audioEnv),
        'liveAvailable' => false
    ];
    $ffmpeg = fppListenLiveFindFfmpeg();
    $result['ffmpeg_path'] = $ffmpeg;
    $ver = @shell_exec(escapeshellarg($ffmpeg) . ' -version 2>&1 | head -1');
    if ($ver && stripos($ver, 'ffmpeg version') !== false) {
        $result['ffmpeg'] = true;
    }
    // Check ffmpeg pipewire demuxer support
    $fmts = @shell_exec(escapeshellarg($ffmpeg) . ' -formats 2>&1 | grep -i pipewire');
    if ($fmts && stripos($fmts, 'pipewire') !== false) {
        $result['ffmpeg_pipewire'] = true;
    }
    // PipeWire detection on FPP 10 — pactl is the pipewire-pulse compat layer.
    // Try FPP's own PipeWire API first (most reliable on FPP).
    // Real FPP 10 routes (www/api/controllers/pipewire.php): groups, sinks,
    // cards. There is no /audio/sources or /audio/plugin-sources route.
    $pipewireApiUrls = [
        'http://localhost/api/pipewire/audio/sinks',
        'http://127.0.0.1/api/pipewire/audio/sinks',
        'http://localhost/api/pipewire/audio/cards',
        'http://127.0.0.1/api/pipewire/audio/cards',
        'http://localhost/api/pipewire/audio/groups',
        'http://127.0.0.1/api/pipewire/audio/groups',
    ];
    foreach ($pipewireApiUrls as $url) {
        $json = null;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 2);
            $tmp = @curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($tmp !== false && $code === 200 && $tmp !== '') {
                $json = $tmp;
            }
        } else {
            $ctx = stream_context_create(['http' => ['timeout' => 2]]);
            $tmp = @file_get_contents($url, false, $ctx);
            if ($tmp !== false && $tmp !== '') $json = $tmp;
        }
        if ($json) {
            $data = json_decode($json, true);
            if (is_array($data) && !empty($data)) {
                $result['pipewire'] = true;
                // Sinks: [{name:...}] — monitor source is <sink>.monitor
                // Cards: [{id/name/...}] — informational only
                // Groups: {"groups":[{name,...}]} — FPP10 combine sinks fpp_group_*
                $items = $data;
                if (isset($data['groups']) && is_array($data['groups'])) {
                    $items = $data['groups'];
                }
                foreach ($items as $item) {
                    if (is_string($item)) $result['pipewire_sources'][] = $item;
                    elseif (is_array($item) && isset($item['name'])) {
                        $result['pipewire_sources'][] = $item['name'];
                        // Sinks and FPP combine groups imply their .monitor
                        // source for capture (fpp_group_default.monitor).
                        if ((strpos($url, '/sinks') !== false || strpos($url, '/groups') !== false) &&
                            strpos($item['name'], '.monitor') === false) {
                            $result['pipewire_sources'][] = $item['name'] . '.monitor';
                        }
                    }
                    elseif (is_array($item) && isset($item['nodeName'])) $result['pipewire_sources'][] = $item['nodeName'];
                }
                if (!empty($result['pipewire_sources'])) break;
            }
        }
    }
    // Fallback: check pipewire runtime / tools (FPP10 socket lives at /run/pipewire-fpp)
    if (!$result['pipewire']) {
        $pwCheck = @shell_exec('which pw-cli 2>/dev/null; which wpctl 2>/dev/null; ' . $audioCmd . 'ls /run/pipewire-fpp/pipewire-0 /run/user/*/pipewire-0 2>/dev/null | head -2');
        if ($pwCheck && (strpos($pwCheck, 'pw-cli') !== false || strpos($pwCheck, 'wpctl') !== false || strpos($pwCheck, 'pipewire-0') !== false)) {
            $result['pipewire'] = true;
        }
        // pactl info will say PipeWire when pipewire-pulse is active
        $info = @shell_exec($audioCmd . 'pactl info 2>&1');
        if ($info && stripos($info, 'PipeWire') !== false) {
            $result['pipewire'] = true;
            $result['pulse'] = true; // pipewire-pulse provides pulse compat
        }
        // wpctl status or pw-cli
        $wpctl = trim(@shell_exec($audioCmd . 'wpctl status 2>&1 | head -20') ?? '');
        if ($wpctl && stripos($wpctl, 'PipeWire') !== false) {
            $result['pipewire'] = true;
        }
    }
    // Pulse (pipewire-pulse or real pulse)
    $pactl = trim(@shell_exec($audioCmd . 'pactl list short sources 2>/dev/null') ?? '');
    if ($pactl !== '') {
        $result['pulse'] = true;
        foreach (explode("\n", $pactl) as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (!empty($parts[1])) {
                $result['pulse_sources'][] = $parts[1];
                // Also consider pulse monitor sources as pipewire sources when pipewire is active
                if ($result['pipewire'] && strpos($parts[1], '.monitor') !== false && !in_array($parts[1], $result['pipewire_sources'])) {
                    $result['pipewire_sources'][] = $parts[1];
                }
            }
        }
        // Prefer monitors of sinks that are currently RUNNING, then the
        // default sink's monitor. This keeps the bounded probe from spending
        // its budget on dead sinks before reaching the live output.
        $sinks = trim(@shell_exec($audioCmd . 'pactl list short sinks 2>/dev/null') ?? '');
        if ($sinks !== '') {
            foreach (explode("\n", $sinks) as $line) {
                $parts = preg_split('/\s+/', trim($line));
                if (count($parts) < 2 || empty($parts[1])) continue;
                $state = strtoupper((string)end($parts));
                if ($state === 'RUNNING') $result['active_monitors'][] = $parts[1] . '.monitor';
            }
        }
        $defaultSink = trim(@shell_exec($audioCmd . 'pactl get-default-sink 2>/dev/null') ?? '');
        if ($defaultSink !== '') $result['active_monitors'][] = $defaultSink . '.monitor';
        $result['active_monitors'] = array_values(array_unique($result['active_monitors']));
    } else {
        // Check if pulse is running via pactl info
        $info = @shell_exec($audioCmd . 'pactl info 2>&1');
        if ($info && strpos($info, 'Server String') !== false) {
            $result['pulse'] = true;
        }
    }
    // Also try pw-cli dump for pipewire sources if still empty
    if ($result['pipewire'] && empty($result['pipewire_sources'])) {
        $dump = @shell_exec($audioCmd . 'pw-dump 2>/dev/null | grep -o "\"name\":[^,]*\.monitor[^,]*" | head -5');
        if ($dump) {
            foreach (explode("\n", $dump) as $line) {
                if (preg_match('/"name":\s*"([^"]+\.monitor[^"]*)"/', $line, $m)) {
                    $result['pipewire_sources'][] = $m[1];
                }
            }
        }
    }
    // ALSA
    $arecord = trim(@shell_exec('arecord -L 2>/dev/null | head -20') ?? '');
    if ($arecord !== '') {
        $result['alsa'] = true;
        foreach (explode("\n", $arecord) as $line) {
            $line = trim($line);
            if ($line !== '' && strpos($line, ':') === false) {
                // skip description lines
                continue;
            }
            if (preg_match('/^(\w+:.*)/', $line, $m)) {
                $result['alsa_devices'][] = $m[1];
            }
        }
        if (empty($result['alsa_devices'])) {
            $result['alsa_devices'] = ['default', 'hw:0,0', 'plughw:0,0'];
        }
    } else {
        // fallback check
        if (file_exists('/proc/asound/cards')) {
            $cards = @file_get_contents('/proc/asound/cards');
            if ($cards && strpos($cards, ']:') !== false) {
                $result['alsa'] = true;
                $result['alsa_devices'] = ['default', 'hw:0,0'];
            }
        }
    }
    // Deduplicate
    $result['pulse_sources'] = array_values(array_unique($result['pulse_sources']));
    $result['pipewire_sources'] = array_values(array_unique($result['pipewire_sources']));
    $result['alsa_devices'] = array_values(array_unique($result['alsa_devices']));
    // liveAvailable: ffmpeg plus ANY capture backend (pipewire preferred,
    // pulse/alsa acceptable). FPP10 group sinks are fpp_group_* (not only
    // fpp_group_default), so match the prefix.
    $hasFppGroup = false;
    foreach ($result['pipewire_sources'] as $s) {
        if (strpos($s, 'fpp_group_') !== false) { $hasFppGroup = true; break; }
    }
    $result['has_fpp_group'] = $hasFppGroup;
    $result['liveAvailable'] = $result['ffmpeg'] && ($result['pipewire'] || $result['pulse'] || $result['alsa']);
    $result['exactAvailable'] = $result['ffmpeg'] && $result['pipewire'] && $hasFppGroup;
    $result['pipewire_required'] = false;
    $cache = $result;
    $toStore = $result;
    $toStore['_cache_v'] = $cacheVersion;
    fppListenLiveAtomicJsonWrite($cacheFile, $toStore);
    return $result;
}

function fppListenLiveGetFppStatus($maxAgeMs = 1000) {
    // Shared short cache. /sync and /status both poll this; without it the
    // browser's 4-5 Hz polling becomes 4-5 fppd round trips per second per
    // listener. $maxAgeMs = 0 forces a fresh read (used at sequence changes).
    static $memo = null, $memoAt = 0.0;
    $now = microtime(true);
    if ($memo !== null && $maxAgeMs > 0 && (($now - $memoAt) * 1000.0) < $maxAgeMs) {
        return $memo;
    }
    $cacheFile = fppListenLiveGetStatusCacheFile();
    if ($cacheFile !== null && $maxAgeMs > 0 && is_readable($cacheFile)) {
        $wrapped = @json_decode(@file_get_contents($cacheFile), true);
        if (is_array($wrapped) && isset($wrapped['at'], $wrapped['data']) && is_array($wrapped['data'])) {
            $ageMs = ($now - (float)$wrapped['at']) * 1000.0;
            if ($ageMs >= 0 && $ageMs < $maxAgeMs) {
                $memo = $wrapped['data'];
                $memoAt = (float)$wrapped['at'];
                return $memo;
            }
        }
    }

    // Use FPP's proxied API (Apache -> fppd) as the stable surface (§3.3).
    // Very short timeout keeps the UI responsive if fppd is slow.
    $urls = [
        'http://localhost/api/fppd/status',
        'http://127.0.0.1/api/fppd/status',
    ];

    // Prefer curl with very short timeout to avoid hanging FPP UI
    if (function_exists('curl_init')) {
        foreach ($urls as $url) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 1);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 1);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);
            $json = @curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if (function_exists('curl_close') && version_compare(PHP_VERSION, '8.0', '<')) {
                @curl_close($ch);
            }
            if ($json !== false && $httpCode === 200 && $json !== '') {
                $data = json_decode($json, true);
                if (is_array($data)) {
                    $memo = $data;
                    $memoAt = microtime(true);
                    if ($cacheFile !== null) {
                        fppListenLiveAtomicJsonWrite($cacheFile, ['at' => $memoAt, 'data' => $data]);
                    }
                    return $data;
                }
            }
        }
    }
    // No fallback to Apache — would deadlock, return null quickly to keep UI responsive
    return null;
}


function fppListenLiveGetMultisyncElapsed($preFetchedStatus = null) {
    // FPP remotes sync to master via multisync UDP packets; fppd applies them
    // to its own playback position, so /api/fppd/status seconds_elapsed (+
    // milliseconds_elapsed for sub-second precision) IS the multisync-aware
    // clock on both player and remote. There is no separate HTTP
    // "multisync elapsed" route in FPP, so the old candidate URL probes only
    // added latency and always missed. Derive from status.
    // $preFetchedStatus avoids a second HTTP call when the caller already has it.
    // NOTE: no HTTP probes here — see function header. Status is authoritative.
    $status = $preFetchedStatus !== null ? $preFetchedStatus : fppListenLiveGetFppStatus();
    if (is_array($status)) {
        // Some FPP versions embed master info under 'multisync' as an array
        if (isset($status['multisync']) && is_array($status['multisync'])) {
            foreach (['elapsed','seconds_elapsed','masterElapsed'] as $k) {
                if (isset($status['multisync'][$k]) && is_numeric($status['multisync'][$k])) return (float)$status['multisync'][$k];
            }
        }
        // Prefer sub-second precision when fppd provides it
        if (isset($status['seconds_elapsed']) && is_numeric($status['seconds_elapsed'])) {
            $elapsed = (float)$status['seconds_elapsed'];
            if (isset($status['milliseconds_elapsed']) && is_numeric($status['milliseconds_elapsed'])) {
                $ms = (float)$status['milliseconds_elapsed'];
                if ($ms >= $elapsed * 1000 - 1500 && $ms <= $elapsed * 1000 + 1500) {
                    return $ms / 1000.0;
                }
            }
            return $elapsed;
        }
    }
    return null;
}

// Are optional display-only plugins installed? Probe only installed plugins;
// absent plugins otherwise cause four failed HTTP requests per poll.
function fppListenLiveOptionalPluginInstalled($kind) {
    $root = fppListenLiveMediaRoot();
    $dirs = glob(rtrim($root, '/') . '/plugins/*', GLOB_ONLYDIR);
    if (!is_array($dirs)) $dirs = [];
    foreach ($dirs as $dir) {
        $norm = strtolower(preg_replace('/[^a-z0-9]/i', '', basename($dir)));
        if ($kind === 'background' && strpos($norm, 'backgroundmusic') !== false) return true;
        if ($kind === 'afterhours' && strpos($norm, 'afterhours') !== false) return true;
    }
    return false;
}

function fppListenLiveProbeBackgroundMusicStatus() {
    // Use the BackgroundMusic plugin's own HTTP API (§3.3) — do not read /tmp files outside our plugindata (§5)
    $urls = [
        'http://localhost/api/plugin/fpp-plugin-BackgroundMusic/status',
        'http://127.0.0.1/api/plugin/fpp-plugin-BackgroundMusic/status',
        'http://localhost/api/plugin/BackgroundMusic/status',
        'http://127.0.0.1/api/plugin/BackgroundMusic/status',
    ];
    foreach ($urls as $url) {
        $json = null;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 1);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 1);
            $tmp = @curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($tmp !== false && $code === 200 && $tmp !== '' && $tmp[0] === '{') {
                $json = $tmp;
            }
        } else {
            $ctx = stream_context_create(['http' => ['timeout' => 1]]);
            $tmp = @file_get_contents($url, false, $ctx);
            if ($tmp !== false && $tmp !== '' && $tmp[0] === '{') $json = $tmp;
        }
        if ($json) {
            $data = json_decode($json, true);
            if (is_array($data)) return $data;
        }
    }
    return null;
}

function fppListenLiveProbeAfterHoursStatus() {
    $urls = [
        'http://localhost/api/plugin/fpp-after-hours/getDetails',
        'http://127.0.0.1/api/plugin/fpp-after-hours/getDetails',
    ];
    foreach ($urls as $url) {
        $json = null;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 2);
            $tmp = @curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($tmp !== false && $code === 200 && $tmp !== '' && $tmp[0] === '{') {
                $json = $tmp;
            }
        } else {
            $ctx = stream_context_create(['http' => ['timeout' => 2]]);
            $tmp = @file_get_contents($url, false, $ctx);
            if ($tmp !== false && $tmp !== '' && $tmp[0] === '{') $json = $tmp;
        }
        if ($json) {
            $data = json_decode($json, true);
            if (is_array($data)) return $data;
        }
    }
    return null;
}

// One shared short-TTL status cache for all callers (status, diagnostics,
// detection). Entries include installed/responding so callers can distinguish
// "not installed" from "installed but not responding".
function fppListenLivePluginProbeState($kind, $force = false) {
    static $memo = [];
    if (!$force && isset($memo[$kind])) return $memo[$kind];
    $cacheFile = fppListenLiveGetStateDir() . '/ll_plugin_probes.json';
    $cache = is_readable($cacheFile) ? @json_decode(@file_get_contents($cacheFile), true) : [];
    if (!is_array($cache)) $cache = [];
    $entry = $cache[$kind] ?? null;
    $fresh = is_array($entry) && isset($entry['at']) && (microtime(true) - (float)$entry['at']) < 5.0;
    if (!$fresh || $force) {
        $installed = fppListenLiveOptionalPluginInstalled($kind);
        $status = null;
        if ($installed) {
            $status = $kind === 'background'
                ? fppListenLiveProbeBackgroundMusicStatus()
                : fppListenLiveProbeAfterHoursStatus();
        }
        $entry = [
            'installed' => $installed,
            'responding' => $status !== null,
            'status' => $status,
            'at' => microtime(true),
        ];
        $cache[$kind] = $entry;
        fppListenLiveAtomicJsonWrite($cacheFile, $cache);
    }
    return $memo[$kind] = $entry;
}

function fppListenLiveGetBackgroundMusicStatus() {
    $e = fppListenLivePluginProbeState('background');
    return $e['responding'] ? $e['status'] : null;
}

function fppListenLiveGetAfterHoursStatus() {
    $e = fppListenLivePluginProbeState('afterhours');
    return $e['responding'] ? $e['status'] : null;
}

// AfterHours getDetails returns status:true even when nothing is playing.
// Treat it as playing only when an explicit playing flag or a live data item
// says so; a configured stream list alone is not playback.
function fppListenLiveAfterHoursIsPlaying($ah) {
    if (!is_array($ah)) return false;
    // After Hours getDetails reports playback as data.musicIsRunning. Older
    // responses/tests used isPlaying/playing or per-stream status entries.
    if (array_key_exists('musicIsRunning', $ah)) return !empty($ah['musicIsRunning']);
    if (!empty($ah['data']) && is_array($ah['data']) &&
        array_key_exists('musicIsRunning', $ah['data'])) {
        return !empty($ah['data']['musicIsRunning']);
    }
    foreach (['isPlaying', 'playing'] as $k) {
        if (array_key_exists($k, $ah)) return !empty($ah[$k]);
    }
    if (!empty($ah['data']) && is_array($ah['data'])) {
        foreach ($ah['data'] as $item) {
            if (!is_array($item)) continue;
            if (!empty($item['isPlaying']) || !empty($item['playing']) ||
                !empty($item['musicIsRunning'])) return true;
            if (isset($item['status']) && $item['status'] === 'playing') return true;
        }
    }
    return false;
}

function fppListenLiveGetDetectedMedia($fppStatus = null) {
    // Display/diagnostics only — never used to stream or sync audio.
    // Returns [ 'path' => ..., 'type' => 'fpp'|'background'|'afterhours', 'info' => ... ] or null
    // 1) FPP current song/sequence
    if ($fppStatus === null) $fppStatus = fppListenLiveGetFppStatus();
    if ($fppStatus) {
        $media = $fppStatus['current_song'] ?? $fppStatus['current_sequence'] ?? null;
        if ($media && is_string($media) && $media !== '' && $media !== 'false') {
            $path = fppListenLiveGetMediaPath($media);
            if ($path && file_exists($path)) {
                return ['path' => $path, 'type' => 'fpp', 'media' => $media, 'elapsed' => (float)($fppStatus['seconds_elapsed'] ?? 0)];
            }
            // Even if file not found, return media name for diagnostics
            return ['path' => null, 'type' => 'fpp', 'media' => $media, 'elapsed' => (float)($fppStatus['seconds_elapsed'] ?? 0)];
        }
    }
     // 2) BackgroundMusic plugin — check if it is playing
    $bg = fppListenLiveGetBackgroundMusicStatus();
    if ($bg) {
        // Check if background is a stream (internet radio) — handle before file candidates
        $bgSource = $bg['config']['BackgroundMusicSource'] ?? $bg['BackgroundMusicSource'] ?? '';
        $bgStreamUrl = $bg['config']['BackgroundMusicStreamURL'] ?? $bg['BackgroundMusicStreamURL'] ?? $bg['stream_url'] ?? $bg['streamUrl'] ?? '';
        if (($bgSource === 'stream' || !empty($bg['streamSource']) || !empty($bg['stream_source'])) && $bgStreamUrl) {
            return ['path' => null, 'type' => 'background', 'media' => $bgStreamUrl, 'streamUrl' => $bgStreamUrl, 'bgStatus' => $bg, 'elapsed' => 0];
        }
        // Try various field names used by different versions
        $candidates = [];
        // Common fields: currentTrack, currentSong, track, nowPlaying, currentMedia
        foreach (['currentTrack','currentSong','current_track','track','nowPlaying','currentMedia','playingTrack'] as $k) {
            if (isset($bg[$k]) && is_string($bg[$k]) && $bg[$k] !== '') $candidates[] = $bg[$k];
            if (isset($bg['data'][$k]) && is_string($bg['data'][$k]) && $bg['data'][$k] !== '') $candidates[] = $bg['data'][$k];
        }
        // Also check nested status objects
        if (isset($bg['status']) && is_array($bg['status'])) {
            foreach (['currentTrack','track'] as $k) if (isset($bg['status'][$k]) && is_string($bg['status'][$k])) $candidates[] = $bg['status'][$k];
        }
        // Check isPlaying flag
        $isPlaying = false;
        foreach (['isPlaying','playing','running','backgroundMusicRunning','isRunning'] as $k) {
            if (!empty($bg[$k])) $isPlaying = true;
            if (!empty($bg['data'][$k])) $isPlaying = true;
        }
        // Extract elapsed for background — use trackElapsed if available (for sync)
        $bgElapsed = 0;
        foreach (['trackElapsed','elapsed','position','currentTime'] as $ek) {
            if (isset($bg[$ek]) && is_numeric($bg[$ek])) { $bgElapsed = (float)$bg[$ek]; break; }
            if (isset($bg['data'][$ek]) && is_numeric($bg['data'][$ek])) { $bgElapsed = (float)$bg['data'][$ek]; break; }
        }
        // Also check statusFile values: statusData elapsed is seconds
        if ($bgElapsed == 0 && isset($bg['trackElapsed'])) $bgElapsed = (float)$bg['trackElapsed'];
        foreach ($candidates as $media) {
            $path = fppListenLiveGetMediaPath($media);
            if ($path && file_exists($path)) {
                return ['path' => $path, 'type' => 'background', 'media' => $media, 'elapsed' => $bgElapsed, 'bgStatus' => $bg];
            }
        }
        // If bg says playing but we couldn't find file, return bg status for diagnostics (§5 — do not read another plugin's /tmp)
        if ($isPlaying || !empty($candidates)) {
            // Small retry for just-changed track (file may not be indexed yet)
            usleep(300000);
            foreach ($candidates as $media) {
                $path = fppListenLiveGetMediaPath($media);
                if ($path && file_exists($path)) {
                    return ['path' => $path, 'type' => 'background', 'media' => $media, 'elapsed' => $bgElapsed, 'bgStatus' => $bg];
                }
            }
            return ['path' => null, 'type' => 'background', 'media' => $candidates[0] ?? 'unknown', 'elapsed' => $bgElapsed, 'bgStatus' => $bg];
        }
        // Also check if bg has playlist details with current index
        if (isset($bg['playlistDetails']) || isset($bg['tracks'])) {
            return ['path' => null, 'type' => 'background', 'media' => 'background playlist', 'bgStatus' => $bg];
        }
    }
    // 3) After-hours plugin — internet stream (not local file)
    $ah = fppListenLiveGetAfterHoursStatus();
    if ($ah && fppListenLiveAfterHoursIsPlaying($ah)) {
        if (isset($ah['data']) && is_array($ah['data'])) {
            // Current After Hours getDetails: data is an associative payload
            // with musicIsRunning plus the active stream fields.
            if (!empty($ah['data']['musicIsRunning']) ||
                !empty($ah['data']['isPlaying']) || !empty($ah['data']['playing']) ||
                (isset($ah['data']['status']) && $ah['data']['status'] === 'playing')) {
                $url = $ah['data']['url'] ?? $ah['data']['streamUrl'] ?? $ah['data']['stream_url'] ?? '';
                if ($url) return ['path' => null, 'type' => 'afterhours', 'media' => $url, 'ahStatus' => $ah, 'streamUrl' => $url];
            }
            // Older list-shaped response: one entry per configured stream.
            foreach ($ah['data'] as $stream) {
                if (!is_array($stream)) continue;
                if (!empty($stream['isPlaying']) || !empty($stream['playing']) ||
                    !empty($stream['musicIsRunning']) ||
                    (isset($stream['status']) && $stream['status'] === 'playing')) {
                    $url = $stream['url'] ?? $stream['streamUrl'] ?? $stream['stream_url'] ?? '';
                    if ($url) return ['path' => null, 'type' => 'afterhours', 'media' => $url, 'ahStatus' => $ah, 'streamUrl' => $url];
                }
            }
        }
        $topUrl = $ah['url'] ?? $ah['streamUrl'] ?? $ah['stream_url'] ?? '';
        if ($topUrl) return ['path' => null, 'type' => 'afterhours', 'media' => $topUrl, 'ahStatus' => $ah, 'streamUrl' => $topUrl];
        return ['path' => null, 'type' => 'afterhours', 'media' => 'after-hours stream', 'ahStatus' => $ah];
    }
    return null;
}

function fppListenLiveMediaRoot() {
    $md = getenv('MEDIADIR');
    if (is_string($md) && $md !== '') return rtrim($md, '/');
    if (isset($GLOBALS['settings']['mediaDirectory']) && is_string($GLOBALS['settings']['mediaDirectory']) && $GLOBALS['settings']['mediaDirectory'] !== '') {
        return rtrim($GLOBALS['settings']['mediaDirectory'], '/');
    }
    return '/home/fpp/media';
}

function fppListenLivePathInMediaRoot($path) {
    // Containment guard: /media endpoint must never serve files outside the
    // media tree (path traversal via absolute paths or ../ segments).
    $real = realpath($path);
    if ($real === false) return false;
    $root = realpath(fppListenLiveMediaRoot());
    if ($root === false) $root = fppListenLiveMediaRoot();
    return $real === $root || strpos($real, rtrim($root, '/') . '/') === 0;
}

function fppListenLiveMediaAllowedRoots() {
    $root = fppListenLiveMediaRoot();
    return [rtrim($root, '/') . '/music', rtrim($root, '/') . '/videos'];
}

function fppListenLivePathInAllowedMediaRoots($path) {
    $real = realpath($path);
    if ($real === false) return false;
    foreach (fppListenLiveMediaAllowedRoots() as $allowed) {
        $allowedReal = realpath($allowed);
        $base = $allowedReal !== false ? $allowedReal : $allowed;
        if ($real === $base || strpos($real, rtrim($base, '/') . '/') === 0) return true;
    }
    return false;
}

function fppListenLiveIsAllowedMediaFile($path) {
    $ext = strtolower(pathinfo((string)$path, PATHINFO_EXTENSION));
    $allowed = ['mp3','m4a','aac','wav','ogg','flac','mp4','mkv','mov','avi','webm'];
    return in_array($ext, $allowed, true);
}

function fppListenLiveGetMediaPath($mediaName) {
    // Reject NUL bytes outright (bypass realpath checks on some builds).
    if (!is_string($mediaName) || $mediaName === '' || strpos($mediaName, "\0") !== false) return null;
    // If already absolute — only inside configured music/videos folders.
    if (strpos($mediaName, '/') === 0) {
        if (file_exists($mediaName) && fppListenLivePathInAllowedMediaRoots($mediaName) && fppListenLiveIsAllowedMediaFile($mediaName)) return $mediaName;
        return null;
    }
    // Resolve only under FPP's configured music/videos folders; no arbitrary
    // media-root files, no hardcoded /home/fpp bases, no filesystem search.
    $mediaRoot = fppListenLiveMediaRoot();
    $base = basename($mediaName);
    $candidates = [
        $mediaRoot . '/music/' . $mediaName,
        $mediaRoot . '/videos/' . $mediaName,
        $mediaRoot . '/music/' . $base,
        $mediaRoot . '/videos/' . $base,
    ];
    foreach (array_unique($candidates) as $candidate) {
        if (file_exists($candidate) && fppListenLivePathInAllowedMediaRoots($candidate) && fppListenLiveIsAllowedMediaFile($candidate)) return $candidate;
    }
    return null;
}

function fppListenLiveBuildFfmpegCommand($settings, $detection) {
    $ffmpeg = fppListenLiveFindFfmpeg();
    $bitrate = preg_match('/^\d+k$/', $settings['bitrate'] ?? '') ? $settings['bitrate'] : '128k';
    $sr = (int)($settings['sample_rate'] ?? 44100);
    if (!in_array($sr, [22050, 32000, 44100, 48000])) $sr = 44100;
    $channels = (int)($settings['channels'] ?? 2);
    if ($channels < 1 || $channels > 2) $channels = 2;

    $source = $settings['source'] ?? 'auto';

    // Strip ID3/XING for MSE-friendly raw MP3 frames. parec always outputs
    // 48 kHz stereo s16le (FPP's own PipeWire preview pattern); ffmpeg resamples
    // to the configured output format.
    $enc = ' -ac ' . $channels . ' -ar ' . $sr . ' -codec:a libmp3lame -b:a ' . escapeshellarg($bitrate) . ' -write_xing 0 -id3v2_version 0 -f mp3 -flush_packets 1 -';

    // Build ordered attempts — prioritize PipeWire (FPP 10), then Pulse, then ALSA.
    $attempts = [];
    $parec = fppListenLiveFindParec();

    $isMonitor = function ($name) {
        $n = strtolower((string)$name);
        return strpos($n, '.monitor') !== false || strpos($n, 'loopback') !== false;
    };

    // Monitor sources use parec -> ffmpeg (the same root+socket pattern as
    // FPP's GetPipeWireAudioPreview()). ffmpeg's pulse input is kept as a
    // fallback, also under $SUDO + the PipeWire env so it can reach the FPP
    // 10 socket. No PipeWire recorder attempts: on PipeWire those connected to
    // the default input instead of FPP's output, which could capture a mic.
    $addMonitorAttempts = function ($src, $parecLabel, $pulseLabel) use (&$attempts, $ffmpeg, $enc, $parec) {
        if ($parec !== '') {
            $inner = escapeshellarg($parec) . ' --latency-msec=100 -d ' . escapeshellarg($src) .
                ' --format=s16le --rate=48000 --channels=2 --raw | ' .
                escapeshellarg($ffmpeg) . ' -hide_banner -loglevel error -analyzeduration 0 -probesize 32 -fflags +nobuffer -flush_packets 1 -f s16le -ar 48000 -ac 2 -i pipe:0' .
                $enc;
            $attempts[] = [
                '/bin/sh -c ' . escapeshellarg($inner),
                true,
                true,
                $parecLabel . ':' . $src
            ];
        }
        $pulseBody = escapeshellarg($ffmpeg) . ' -hide_banner -loglevel error -f pulse -i ' . escapeshellarg($src) . $enc;
        $attempts[] = [
            $pulseBody,
            true,
            true,
            $pulseLabel . ':' . $src
        ];
    };
    $addAlsaAttempt = function ($dev, $label) use (&$attempts, $ffmpeg, $enc) {
        $body = escapeshellarg($ffmpeg) . ' -hide_banner -loglevel error -f alsa -i ' . escapeshellarg($dev) . $enc;
        $attempts[] = [$body, false, false, $label];
    };

    if ($source === 'auto') {
        // Automatic capture is restricted to monitor/loopback sinks so we never
        // grab a microphone or line-in by accident.
        if (!empty($detection['pipewire'])) {
            $monitors = array_values(array_filter($detection['pipewire_sources'], $isMonitor));
            $activeMonitors = $detection['active_monitors'] ?? [];
            usort($monitors, function($a,$b) use ($activeMonitors) {
                $score = function($s) use ($activeMonitors) {
                    if (in_array($s, $activeMonitors, true)) return -2;
                    if (strpos($s, 'fpp_group_default.monitor') !== false) return 0;
                    if (strpos($s, 'fpp_alsa_audio.monitor') !== false) return 1;
                    if (strpos($s, 'fpp_fx') !== false) return 2;
                    if (strpos($s, 'bgmusic') !== false) return 1;
                    if (strpos($s, 'alsa_output') !== false) return 3;
                    return 4;
                };
                return $score($a) - $score($b);
            });
            foreach ($monitors as $src) {
                $addMonitorAttempts($src, 'pipewire', 'pipewire-pulse');
            }
        }
        // Pulse monitors (when pipewire-pulse / PulseAudio exposes them).
        if (!empty($detection['pulse'])) {
            foreach ($detection['pulse_sources'] as $s) {
                if ($isMonitor($s)) {
                    $addMonitorAttempts($s, 'pulse', 'pulse');
                }
            }
        }
        // ALSA loopback only — no default/hardware probing in automatic mode.
        foreach (['hw:Loopback,1,0', 'hw:Loopback,0,0', 'dsnoop:Loopback'] as $dev) {
            $addAlsaAttempt($dev, 'alsa:' . $dev);
        }
    } elseif ($source === 'pulse' || $source === 'pipewire') {
        // Explicit source selection: honors the configured device even if it is
        // a physical input (UI warns about microphone/line-in selection).
        $ps = trim((string)($settings['pulse_source'] ?? 'auto'));
        if ($ps !== '' && $ps !== 'auto') {
            $body = escapeshellarg($ffmpeg) . ' -hide_banner -loglevel error -f pulse -i ' . escapeshellarg($ps) . $enc;
            $attempts[] = [$body, true, true, 'pulse:' . $ps];
        } else {
            foreach ($detection['pulse_sources'] as $s) {
                if ($isMonitor($s)) {
                    $addMonitorAttempts($s, 'pulse', 'pulse');
                }
            }
            foreach ($detection['pipewire_sources'] as $s) {
                if ($isMonitor($s)) {
                    $addMonitorAttempts($s, 'pipewire', 'pipewire-pulse');
                }
            }
        }
    } elseif ($source === 'alsa') {
        // Explicit source selection: honors the chosen ALSA device. The UI warns
        // that a physical device may be a microphone or line input.
        $alsaDev = trim((string)($settings['alsa_device'] ?? 'default'));
        if ($alsaDev === '') $alsaDev = 'default';
        $addAlsaAttempt($alsaDev, 'alsa:' . $alsaDev);
    }

    $cmds = [];
    $seenCmds = [];
    foreach ($attempts as $a) {
        // Deduplicate on the underlying body (not the wrapped command, which
        // carries a unique PGID file path). The same monitor can be discovered
        // via both PipeWire and Pulse; probing it twice wastes probe budget.
        $key = $a[0] . '|' . (!empty($a[1]) ? '1' : '0') . '|' . (!empty($a[2]) ? '1' : '0');
        if (isset($seenCmds[$key])) continue;
        $seenCmds[$key] = true;
        $cmds[] = [fppListenLiveWrapCaptureCommand($a[0], !empty($a[1]), !empty($a[2])), $a[3]];
    }
    return $cmds;
}

// Compact, privacy-neutral summary for logs/diagnostics when capture fails.
function fppListenLiveCaptureSummary($settings, $detection, $cmds) {
    return [
        'source' => (string)($settings['source'] ?? 'auto'),
        'ffmpeg' => !empty($detection['ffmpeg']),
        'parec' => !empty($detection['parec']),
        'pipewire' => !empty($detection['pipewire']),
        'pulse' => !empty($detection['pulse']),
        'alsa' => !empty($detection['alsa']),
        'pipewire_sources' => count($detection['pipewire_sources'] ?? []),
        'pulse_sources' => count($detection['pulse_sources'] ?? []),
        'active_monitors' => count($detection['active_monitors'] ?? []),
        'alsa_devices' => count($detection['alsa_devices'] ?? []),
        'runtime_env' => (string)($detection['runtime_env'] ?? ''),
        'candidates' => array_map(fn($c) => $c[1], $cmds),
    ];
}

// Validate that the first buffered bytes look like MPEG audio (raw MP3 frame
// sync or ID3 tag). Used by probes so a working source is recognized as soon
// as it yields audio instead of waiting for a full multi-kilobyte block.
function fppListenLiveHasMp3Data($buffer) {
    if (!is_string($buffer) || strlen($buffer) < 512) return false;
    if (substr($buffer, 0, 3) === 'ID3') return true;
    return ord($buffer[0]) === 0xFF && (ord($buffer[1]) & 0xE0) === 0xE0;
}

// Probe capture candidates for MP3 data within an overall deadline and a
// per-candidate timeout. Failed or aborted probes are torn down through
// fppListenLiveCleanupCapture() (whole process group, sudo-aware). On success
// the still-open stdout handle and process metadata are returned so the caller
// can stream them and own final cleanup. On client abort returns ['aborted' => true].
function fppListenLiveProbeCapture(array $cmds, $overallDeadline, $candidateTimeout = 2.0, $logFailures = true) {
    foreach ($cmds as $pair) {
        if (!is_array($pair) || count($pair) < 2) continue;
        $cmd = (string)$pair[0];
        $label = (string)$pair[1];
        if (microtime(true) >= $overallDeadline) break;
        $started = fppListenLiveStartCapture($cmd);
        if ($started === null) {
            if ($logFailures) fppListenLiveLog('Stream probe failed to proc_open: ' . $label . ' cmd=' . $cmd);
            continue;
        }
        $proc = $started['proc'];
        $pipes = $started['pipes'];
        $pid = $started['pid'];
        $candidateDeadline = min($overallDeadline, microtime(true) + $candidateTimeout);
        $gotData = false;
        $buffer = '';
        $stderr = '';
        while (microtime(true) < $candidateDeadline) {
            $chunk = @fread($pipes[1], 8192);
            if ($chunk !== false && $chunk !== '') {
                $buffer .= $chunk;
                if (fppListenLiveHasMp3Data($buffer)) {
                    $gotData = true;
                    break;
                }
            }
            $errChunk = @fread($pipes[2], 4096);
            if ($errChunk !== false && $errChunk !== '') $stderr .= $errChunk;
            $status = @proc_get_status($proc);
            if (is_array($status) && empty($status['running']) && @feof($pipes[1])) break;
            if (connection_aborted()) {
                fppListenLiveCleanupCapture($proc, $pipes, $pid);
                return ['aborted' => true];
            }
            usleep(50000);
        }
        if (!$gotData) {
            $extraErr = @stream_get_contents($pipes[2]);
            if ($extraErr) $stderr .= $extraErr;
            $status = @proc_get_status($proc);
            $exitCode = is_array($status) ? ($status['exitcode'] ?? -1) : -1;
            if ($logFailures) {
                $stderrTrim = trim(substr($stderr, 0, 1200));
                fppListenLiveLog('Stream probe no data: ' . $label . ' exit=' . $exitCode . ' stderr=' . ($stderrTrim ?: '(empty)') . ' cmd=' . $cmd);
            }
            fppListenLiveCleanupCapture($proc, $pipes, $pid);
            continue;
        }
        if (is_resource($pipes[2])) @fclose($pipes[2]);
        return [
            'handle' => $pipes[1],
            'proc' => $proc,
            'pipes' => $pipes,
            'pid' => $pid,
            'label' => $label,
            'buffer' => $buffer,
            'cmd' => $cmd,
        ];
    }
    return null;
}

// ---------------- Playback session cap (4 global listeners) ----------------
// One browser page owns one listener lease across live capture and exact-sync
// media chunks. The registry is cross-process state in RAM (never the SD
// card). Direct clients without a listener ID retain a per-request lease.
function fppListenLiveStreamSessionLimit() {
    return 4;
}

function fppListenLiveListenerLeaseSeconds() {
    return 45;
}

function fppListenLiveStreamSessionRegistryFile() {
    return fppListenLiveGetStateDir() . '/ll_stream_sessions.json';
}

function fppListenLiveNormalizeListenerId($raw) {
    if (!is_string($raw)) return null;
    $raw = trim($raw);
    return preg_match('/^[A-Za-z0-9_-]{16,96}$/', $raw) ? $raw : null;
}

function fppListenLiveListenerLeaseKey($listenerId) {
    $id = fppListenLiveNormalizeListenerId($listenerId);
    return $id === null ? null : 'listener:' . $id;
}

function fppListenLivePidAlive($pid) {
    $pid = (int)$pid;
    if ($pid <= 0) return false;
    if (is_dir('/proc')) return file_exists('/proc/' . $pid);
    if (function_exists('posix_kill')) return @posix_kill($pid, 0);
    return true;
}

function fppListenLiveWithStreamSessionLock(callable $fn) {
    $stateDir = fppListenLiveGetStateDir();
    if (!is_dir($stateDir)) @mkdir($stateDir, 0700, true);
    $lockFile = $stateDir . '/ll_stream_sessions.lock';
    $fp = @fopen($lockFile, 'c');
    if ($fp) @flock($fp, LOCK_EX);
    try {
        return $fn();
    } finally {
        if ($fp) {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }
}

function fppListenLiveStreamSessionsLoadClean() {
    $file = fppListenLiveStreamSessionRegistryFile();
    $data = is_readable($file) ? @json_decode(@file_get_contents($file), true) : [];
    if (!is_array($data)) $data = [];
    $now = microtime(true);
    $clean = [];
    foreach ($data as $id => $entry) {
        if (!is_array($entry)) continue;
        $type = $entry['type'] ?? 'request';
        $beat = (float)($entry['heartbeat'] ?? ($entry['started'] ?? 0));
        if ($type === 'listener') {
            // Listener leases are page-owned and renewed by stream/media
            // requests, not by the PHP worker that happened to create them.
            if ($beat > 0 && ($now - $beat) <= fppListenLiveListenerLeaseSeconds()) {
                $clean[(string)$id] = $entry;
            }
            continue;
        }
        $pid = (int)($entry['pid'] ?? 0);
        // Dead request process or missing heartbeat for >2 minutes is stale.
        if ($pid <= 0 || !fppListenLivePidAlive($pid)) continue;
        if ($beat > 0 && ($now - $beat) > 120) continue;
        $clean[(string)$id] = $entry;
    }
    return $clean;
}

function fppListenLiveStreamSessionsWrite(array $sessions) {
    return fppListenLiveAtomicJsonWrite(fppListenLiveStreamSessionRegistryFile(), $sessions);
}

function fppListenLiveStreamSessionAcquire($id = null, $listenerId = null) {
    $leaseKey = $listenerId !== null ? fppListenLiveListenerLeaseKey($listenerId) : null;
    if ($listenerId !== null && $leaseKey === null) return null;
    if ($leaseKey === null && ($id === null || $id === '')) {
        $rand = function_exists('random_bytes') ? bin2hex(random_bytes(6)) : uniqid('', true);
        $id = 'll-' . getmypid() . '-' . $rand;
    }
    return fppListenLiveWithStreamSessionLock(function () use ($id, $leaseKey) {
        $sessions = fppListenLiveStreamSessionsLoadClean();
        $now = microtime(true);
        if ($leaseKey !== null) {
            if (isset($sessions[$leaseKey])) {
                // Idempotent: all /stream and /media requests from this page
                // share the same single global slot.
                $sessions[$leaseKey]['heartbeat'] = $now;
                fppListenLiveStreamSessionsWrite($sessions);
                return $leaseKey;
            }
            if (count($sessions) >= fppListenLiveStreamSessionLimit()) return null;
            $sessions[$leaseKey] = [
                'type' => 'listener',
                'started' => $now,
                'heartbeat' => $now,
            ];
            fppListenLiveStreamSessionsWrite($sessions);
            return $leaseKey;
        }
        if (count($sessions) >= fppListenLiveStreamSessionLimit()) return null;
        $sessions[$id] = [
            'type' => 'request',
            'pid' => getmypid(),
            'started' => $now,
            'heartbeat' => $now,
        ];
        fppListenLiveStreamSessionsWrite($sessions);
        return $id;
    });
}

function fppListenLiveStreamSessionHeartbeat($id) {
    fppListenLiveWithStreamSessionLock(function () use ($id) {
        $sessions = fppListenLiveStreamSessionsLoadClean();
        if (!isset($sessions[$id])) return;
        $sessions[$id]['heartbeat'] = microtime(true);
        fppListenLiveStreamSessionsWrite($sessions);
    });
}

function fppListenLiveStreamSessionRelease($id) {
    fppListenLiveWithStreamSessionLock(function () use ($id) {
        $sessions = fppListenLiveStreamSessionsLoadClean();
        if (isset($sessions[$id])) {
            unset($sessions[$id]);
            fppListenLiveStreamSessionsWrite($sessions);
        }
    });
}

function fppListenLiveListenerLeaseActive($listenerId) {
    $key = fppListenLiveListenerLeaseKey($listenerId);
    if ($key === null) return false;
    $sessions = fppListenLiveStreamSessionsLoadClean();
    return isset($sessions[$key]);
}

// Acquire the request's global slot. A supplied listener ID maps to a shared
// page lease; callers must only release request leases at request end.
function fppListenLiveAcquireRequestLease(&$listenerId = null) {
    $raw = $_GET['listener'] ?? $_POST['listener'] ?? fppListenLiveParam('listener', null);
    $listenerId = fppListenLiveNormalizeListenerId($raw);
    if ($listenerId !== null) {
        return ['id' => fppListenLiveStreamSessionAcquire(null, $listenerId), 'shared' => true];
    }
    return ['id' => fppListenLiveStreamSessionAcquire(), 'shared' => false];
}

function fppListenLiveReleaseRequestLease(array $lease, &$id) {
    if (!$lease['shared'] && $id !== null) {
        fppListenLiveStreamSessionRelease($id);
        $id = null;
    }
}

// Page lifecycle endpoint: explicit release on pause/stop/pagehide; optional
// heartbeat keeps the lease fresh while a page is actively playing.
function fppListenLiveListenerEndpoint() {
    $raw = $_POST['listener'] ?? $_GET['listener'] ?? null;
    $listenerId = fppListenLiveNormalizeListenerId($raw);
    if ($listenerId === null) {
        return fppListenLiveJson(['success' => false, 'error' => 'Invalid listener id']);
    }
    $action = strtolower((string)($_POST['action'] ?? $_GET['action'] ?? 'heartbeat'));
    $key = fppListenLiveListenerLeaseKey($listenerId);
    if ($action === 'release') {
        fppListenLiveStreamSessionRelease($key);
        return fppListenLiveJson(['success' => true, 'released' => true]);
    }
    if ($action === 'heartbeat') {
        fppListenLiveStreamSessionHeartbeat($key);
        return fppListenLiveJson(['success' => true, 'heartbeat' => true]);
    }
    return fppListenLiveJson(['success' => false, 'error' => 'Unknown action']);
}

// ---------------- Endpoints ----------------

function getEndpointsfppListenLive() {
    $result = [];
    $result[] = ['method' => 'GET',  'endpoint' => 'status',      'callback' => 'fppListenLiveStatusEndpoint'];
    $result[] = ['method' => 'GET',  'endpoint' => 'diagnostics', 'callback' => 'fppListenLiveDiagnosticsEndpoint'];
    $result[] = ['method' => 'GET',  'endpoint' => 'nowplaying',  'callback' => 'fppListenLiveNowPlayingEndpoint'];
    $result[] = ['method' => 'GET',  'endpoint' => 'stream',      'callback' => 'fppListenLiveStreamEndpoint'];
    $result[] = ['method' => 'GET',  'endpoint' => 'media',       'callback' => 'fppListenLiveMediaStreamEndpoint'];
    $result[] = ['method' => 'POST', 'endpoint' => 'save',        'callback' => 'fppListenLiveSaveEndpoint'];
    $result[] = ['method' => 'POST', 'endpoint' => 'test',        'callback' => 'fppListenLiveTestEndpoint'];
    $result[] = ['method' => 'GET',  'endpoint' => 'icon',        'callback' => 'fppListenLiveIconEndpoint'];
    $result[] = ['method' => 'GET',  'endpoint' => 'logs',        'callback' => 'fppListenLiveLogsEndpoint'];
    $result[] = ['method' => 'GET',  'endpoint' => 'sync',        'callback' => 'fppListenLiveSyncEndpoint'];
    $result[] = ['method' => 'GET',  'endpoint' => 'clock',       'callback' => 'fppListenLiveClockEndpoint'];
    $result[] = ['method' => 'POST', 'endpoint' => 'listener',    'callback' => 'fppListenLiveListenerEndpoint'];
    // Updates, installation, reinstall, uninstall and fppd restarts are owned
    // by FPP's Plugin Manager — never expose them over HTTP.
    return $result;
}

// Alias for case-insensitive loader (FPP normalizes plugin name; guard for case-insensitive PHP)
if (!function_exists('getEndpointsfpplistenlive')) {
    function getEndpointsfpplistenlive() { return getEndpointsfppListenLive(); }
}

function fppListenLiveStatusEndpoint() {
    $settings = fppListenLiveLoadSettings();
    $detection = fppListenLiveDetectAudioSources();
    $fppStatus = fppListenLiveGetFppStatus();
    // BackgroundMusic / AfterHours probes are only needed when fppd has no
    // media of its own. During a show this removes up to 6 HTTP round trips
    // from a request the UI polls every second.
    $hasFppMedia = is_array($fppStatus) && (
        (!empty($fppStatus['current_song']) && $fppStatus['current_song'] !== 'false') ||
        (!empty($fppStatus['current_sequence']) && $fppStatus['current_sequence'] !== 'false')
    );
    $bgStatus = $hasFppMedia ? null : fppListenLiveGetBackgroundMusicStatus();
    $ahStatus = $hasFppMedia ? null : fppListenLiveGetAfterHoursStatus();
    $bgProbe = $hasFppMedia ? ['installed' => null, 'responding' => null] : fppListenLivePluginProbeState('background');
    $ahProbe = $hasFppMedia ? ['installed' => null, 'responding' => null] : fppListenLivePluginProbeState('afterhours');
    $afterhoursPlaying = fppListenLiveAfterHoursIsPlaying($ahStatus);
    $fallback = fppListenLiveGetDetectedMedia($fppStatus);
    $nowPlaying = null;
    if ($fppStatus) {
        $nowPlaying = [
            'status_name' => $fppStatus['status_name'] ?? $fppStatus['status'] ?? 'unknown',
            'current_playlist' => $fppStatus['current_playlist'] ?? null,
            'current_sequence' => $fppStatus['current_sequence'] ?? null,
            'current_song' => $fppStatus['current_song'] ?? null,
            'seconds_elapsed' => $fppStatus['seconds_elapsed'] ?? 0,
            'seconds_remaining' => $fppStatus['seconds_remaining'] ?? 0,
            'time_elapsed' => $fppStatus['time_elapsed'] ?? '',
            'time_remaining' => $fppStatus['time_remaining'] ?? '',
        ];
        if (isset($fppStatus['current_song'])) {
            $nowPlaying['media'] = $fppStatus['current_song'];
        } elseif (isset($fppStatus['current_sequence'])) {
            $nowPlaying['media'] = $fppStatus['current_sequence'];
        }
    }
    // Exact sync plays FPP's current media file via /media; the live fallback
    // captures FPP's audio output (including background mixed via PipeWire).
    $activeSource = 'fpp';
    if ($fppStatus && !empty($fppStatus['current_song'])) {
        $activeSource = 'fpp';
    } elseif ($fppStatus) {
        $activeSource = $fppStatus['status_name'] ?? 'idle';
    } else {
        $activeSource = 'unavailable';
    }
    // Monotonic vs wall split — mirrors PulseMesh PendingInsertMirror epoch discipline
    $monoMs = FPPListenLiveTiming::monotonicMs();
    $wallMs = FPPListenLiveTiming::wallClockMs();
    // epoch is wall at construction; monotonic alone cannot be converted to wall (CLOCK_MONOTONIC from boot)
    static $epochMs = null;
    if ($epochMs === null) $epochMs = $wallMs;

    // Server-side confidence: unresolved for 250ms after any media change (track change settle)
    $hasMedia = !empty($fallback['media']) || !empty($fppStatus['current_song']) || !empty($fppStatus['current_sequence']);
    // Persist last media key tick so confidence survives across PHP processes
    // in the RAM runtime state directory (never the SD card).
    $announcedAtMs = null;
    $mediaKey = ($fallback['media'] ?? '') . '|' . ($fppStatus['current_song'] ?? '') . '|' . ($bgStatus['currentTrack'] ?? $bgStatus['filename'] ?? '');
    $announceFile = fppListenLiveGetStateDir() . '/ll_media_announce.json';
    @mkdir(dirname($announceFile), 0700, true);
    $prev = @json_decode(@file_get_contents($announceFile), true);
    if (!is_array($prev) || ($prev['key'] ?? '') !== $mediaKey) {
        $announcedAtMs = $monoMs;
        fppListenLiveAtomicJsonWrite($announceFile, ['key' => $mediaKey, 'at' => $monoMs]);
    } else {
        $announcedAtMs = isset($prev['at']) ? (float)$prev['at'] : $monoMs;
    }
    $confidence = FPPListenLiveTiming::confidence((float)$monoMs, $announcedAtMs, (bool)$hasMedia);

    return fppListenLiveJson([
        'success' => true,
        'settings' => $settings,
        'detection' => $detection,
        'fpp_status' => $fppStatus,
        'background_status' => $bgStatus,
        'afterhours_status' => $ahStatus,
        'background_installed' => !empty($bgProbe['installed']),
        'background_responding' => !empty($bgProbe['responding']),
        'afterhours_installed' => !empty($ahProbe['installed']),
        'afterhours_responding' => !empty($ahProbe['responding']),
        'afterhours_playing' => $afterhoursPlaying,
        'fallback_media' => $fallback,
        'active_source' => $activeSource,
        'now_playing' => $nowPlaying,
        'stream_url' => 'api/plugin/fpp-ListenLive/stream',
        'media_url' => 'api/plugin/fpp-ListenLive/media',
        'listeners_active' => count(fppListenLiveStreamSessionsLoadClean()),
        'listener_limit' => fppListenLiveStreamSessionLimit(),
        'timing' => [
            'monotonic_ms' => $monoMs,
            'wall_ms' => $wallMs,
            'epoch_ms' => $epochMs,
            'confidence' => $confidence,
            'announced_at_ms' => $announcedAtMs,
        ]
    ]);
}

function fppListenLiveDiagnosticsEndpoint() {
    // The UI's Refresh button passes ?refresh=1 to bypass the 60 s cache.
    $force = isset($_GET['refresh']) && (string)$_GET['refresh'] === '1';
    $detection = fppListenLiveDetectAudioSources($force);
    $fppStatus = fppListenLiveGetFppStatus();
    $bgStatus = fppListenLiveGetBackgroundMusicStatus();
    $ahStatus = fppListenLiveGetAfterHoursStatus();
    $bgProbe = fppListenLivePluginProbeState('background');
    $ahProbe = fppListenLivePluginProbeState('afterhours');
    $fallback = fppListenLiveGetDetectedMedia($fppStatus);
    $settings = fppListenLiveLoadSettings();
    $cmds = fppListenLiveBuildFfmpegCommand($settings, $detection);
    return fppListenLiveJson([
        'success' => true,
        'detection' => $detection,
        'capture_summary' => fppListenLiveCaptureSummary($settings, $detection, $cmds),
        'settings' => $settings,
        'ffmpeg_commands' => array_map(fn($c) => $c[1] . ' => ' . $c[0], $cmds),
        'fpp_reachable' => $fppStatus !== null,
        'background_reachable' => $bgStatus !== null,
        'afterhours_reachable' => $ahStatus !== null,
        'background_installed' => !empty($bgProbe['installed']),
        'background_responding' => !empty($bgProbe['responding']),
        'afterhours_installed' => !empty($ahProbe['installed']),
        'afterhours_responding' => !empty($ahProbe['responding']),
        'fallback_media' => $fallback,
        'background_status' => $bgStatus,
        'afterhours_status' => $ahStatus,
    ]);
}

function fppListenLiveNowPlayingEndpoint() {
    $fppStatus = fppListenLiveGetFppStatus();
    if ($fppStatus === null) {
        return fppListenLiveJson(['success' => false, 'error' => 'Could not reach FPPD at http://localhost/api/fppd/status']);
    }
    return fppListenLiveJson(['success' => true, 'status' => $fppStatus]);
}

function fppListenLiveStreamEndpoint() {
    $settings = fppListenLiveLoadSettings();
    if (empty($settings['enabled'])) {
        header('HTTP/1.1 503 Service Unavailable');
        header('Content-Type: application/json');
        return fppListenLiveJson(['success' => false, 'error' => 'Listen Live is disabled in plugin settings. Enable it in Content Setup → Listen Live → Config.']);
    }

    // Live capture only. PipeWire/Pulse/ALSA availability and MultiSync do not
    // gate the stream: sync precision degrades from exact to status fallback
    // instead of returning 503.
    $detection = fppListenLiveDetectAudioSources();
    $ffmpeg = $detection['ffmpeg'];
    if (!$ffmpeg) {
        header('HTTP/1.1 503 Service Unavailable');
        header('Content-Type: application/json');
        fppListenLiveLog('Stream unavailable: ffmpeg not found');
        return fppListenLiveJson(['success' => false, 'error' => 'FFmpeg not found. Reinstall the plugin via the FPP Plugin Manager to install its declared ffmpeg dependency.']);
    }
    // Global cap: one slot per listener page (shared with /media chunks), or
    // one per-request slot for direct clients that omit a listener ID.
    $listenerId = null;
    $lease = fppListenLiveAcquireRequestLease($listenerId);
    $streamSessionId = $lease['id'];
    if ($streamSessionId === null) {
        header('HTTP/1.1 503 Service Unavailable');
        header('Content-Type: application/json');
        fppListenLiveLog('Stream rejected: active playback listener limit reached');
        return fppListenLiveJson(['success' => false, 'error' => 'Too many active Listen Live listeners (limit ' . fppListenLiveStreamSessionLimit() . '). Close another Listen Live tab and try again.']);
    }
    // Only per-request leases are released when this response ends. A shared
    // listener lease lives until the page releases it or it expires.
    if (!$lease['shared']) {
        register_shutdown_function(function () use ($lease, $streamSessionId) {
            $leaseId = $streamSessionId;
            fppListenLiveReleaseRequestLease($lease, $leaseId);
        });
    }
    // Probe live capture candidates WITHOUT sending headers yet — find first that yields data.
    // Bounded overall deadline prevents one bad source from tying up a PHP-FPM worker.
    // The overall budget is deliberately several seconds so a few dead monitor
    // candidates cannot starve a later working monitor on the same machine.
    $cmds = fppListenLiveBuildFfmpegCommand($settings, $detection);
    $probeResult = fppListenLiveProbeCapture($cmds, microtime(true) + 8.0, 2.0, true);
    if (is_array($probeResult) && !empty($probeResult['aborted'])) {
        fppListenLiveReleaseRequestLease($lease, $streamSessionId);
        exit;
    }

    if ($probeResult) {
        // We have live capture — now send headers and stream
        header('Content-Type: audio/mpeg');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
        header('Accept-Ranges: none');
        header('Connection: close');
        // Same-origin only: the raw stream must not be readable by arbitrary sites.

        set_time_limit(0);
        ignore_user_abort(true);
        while (ob_get_level() > 0) { @ob_end_clean(); }
        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', '0');
        @ini_set('implicit_flush', '1');
        ob_implicit_flush(1);

        $handle = $probeResult['handle'];
        $proc = $probeResult['proc'] ?? null;
        $pipes = $probeResult['pipes'] ?? [$handle];
        $label = $probeResult['label'];
        $buffer = $probeResult['buffer'];

        fppListenLiveLog('Stream started source=' . $label . ' (live capture)');

        stream_set_blocking($handle, true);
        echo $buffer;
        flush();
        $lastFlush = microtime(true);
        $lastHeartbeat = $lastFlush;
        $bytesSent = strlen($buffer);
        while (!feof($handle) && connection_status() === CONNECTION_NORMAL) {
            if (microtime(true) - $lastHeartbeat > 5.0) {
                if ($lease['shared']) {
                    if (!fppListenLiveListenerLeaseActive($listenerId)) break;
                    fppListenLiveStreamSessionHeartbeat($streamSessionId);
                } else {
                    fppListenLiveStreamSessionHeartbeat($streamSessionId);
                }
                $lastHeartbeat = microtime(true);
            }
            $chunk = fread($handle, 8192);
            if ($chunk === false) break;
            if ($chunk !== '') {
                echo $chunk;
                flush();
                $bytesSent += strlen($chunk);
                $lastFlush = microtime(true);
                // Small pacing to avoid overwhelming client, but not too much for live
                usleep(2000);
            } else {
                // Check if proc died
                if ($proc) {
                    $st = proc_get_status($proc);
                    if (!$st['running']) break;
                } else if (feof($handle)) break;
                // Keepalive: if no data for 1s but we have sent data, send a tiny keepalive comment to prevent proxy timeout
                if (microtime(true) - $lastFlush > 1.0 && $bytesSent > 0) {
                    // Send MP3 Xing header as keepalive (4 bytes of silence frame)
                    // Instead, just flush and continue
                    flush();
                    $lastFlush = microtime(true);
                }
                usleep(10000);
            }
            if (connection_aborted()) break;
            // Watchdog: if we haven't sent data in 30s but should be live, log and continue
            if (microtime(true) - $lastFlush > 30 && $bytesSent > 10000) {
                fppListenLiveLog('Stream live still running but no data for 30s: ' . $label . ' sent=' . $bytesSent);
                $lastFlush = microtime(true);
            }
        }
        // Check why we exited — log for debugging drops after ~60s
        $aborted = connection_aborted();
        $eof = feof($handle);
        $pid = (int)($probeResult['pid'] ?? 0);
        $exitCode = -1;
        if ($proc) {
            $status = @proc_get_status($proc);
            if (is_array($status) && isset($status['exitcode'])) $exitCode = (int)$status['exitcode'];
        }
        // Tear down the whole capture process group and close all pipes.
        if ($proc) fppListenLiveCleanupCapture($proc, $pipes, $pid);
        else {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) @fclose($pipe);
            }
        }
        fppListenLiveReleaseRequestLease($lease, $streamSessionId);
        fppListenLiveLog('Stream ended live: ' . $label . ' eof=' . ($eof?1:0) . ' aborted=' . ($aborted?1:0) . ' status=' . connection_status() . ' exit=' . $exitCode);
        // Live source ended (device closed / track gap) — exit so the
        // client reconnects and is routed to the current source again.
        exit;
    }

    // Live capture failed for all candidates — nothing is streamable right now.
    $summary = fppListenLiveCaptureSummary($settings, $detection, $cmds);
    fppListenLiveLog('Stream live capture failed for all candidates — no live source, stream unavailable summary=' . json_encode($summary, JSON_UNESCAPED_SLASHES));
    fppListenLiveReleaseRequestLease($lease, $streamSessionId);
    header('HTTP/1.1 503 Service Unavailable');
    header('Content-Type: application/json');
    $hint = 'Live capture failed. Tried: ' . implode(', ', array_map(fn($c)=>$c[1], $cmds));
    if (empty($cmds)) {
        $hint = "Source mode '" . ($settings['source'] ?? 'auto') . "' produced no capture candidates. Automatic mode captures monitors/loopbacks only.";
    }
    if (!$detection['pipewire'] && !$detection['pulse'] && !$detection['alsa']) {
        $hint .= ' — no capture devices detected. Ensure PipeWire/Pulse is running and FPP audio is configured.';
    }
    return fppListenLiveJson(['success' => false, 'error' => 'Stream unavailable — live capture failed.', 'details' => $hint, 'hint' => 'Start a playlist or background music, or check Diagnostics tab for capture devices.']);
}

function fppListenLiveMediaStreamEndpoint() {
    $settings = fppListenLiveLoadSettings();
    if (empty($settings['enabled'])) {
        header('HTTP/1.1 503 Service Unavailable');
        header('Content-Type: application/json');
        return fppListenLiveJson(['success' => false, 'error' => 'Listen Live is disabled in plugin settings. Enable it in Content Setup → Listen Live → Config.']);
    }
    // Direct media file streaming with optional seek: /api/plugin/fpp-ListenLive/media?file=xxx&seek=seconds
    $file = $_GET['file'] ?? $_GET['media'] ?? fppListenLiveParam('file', null);
    // FPP router may pass file as path param: /media/<name>
    if (!$file && isset($_GET['file'])) $file = $_GET['file'];
    // Try to get from URI
    if (!$file) {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if (preg_match('#/media/(.+)$#', $uri, $m)) {
            $file = urldecode($m[1]);
        }
    }
    // Also check FPP's param helper
    if (!$file) {
        $file = fppListenLiveParam('file', fppListenLiveParam('media', null));
    }

    if (!$file) {
        // If no file specified, stream currently playing media
        $fppStatus = fppListenLiveGetFppStatus();
        $file = $fppStatus['current_song'] ?? $fppStatus['current_sequence'] ?? null;
        if (!$file) {
            header('HTTP/1.1 404 Not Found');
            return fppListenLiveJson(['success' => false, 'error' => 'No file specified and nothing is currently playing']);
        }
    }

    $path = fppListenLiveGetMediaPath($file);
    if (!$path || !file_exists($path) || !fppListenLivePathInAllowedMediaRoots($path) || !fppListenLiveIsAllowedMediaFile($path)) {
        header('HTTP/1.1 404 Not Found');
        return fppListenLiveJson(['success' => false, 'error' => 'Media not found']);
    }

    // Same one-slot-per-page lease as /stream; exact-sync chunk requests from
    // one page all reuse its listener lease. Direct /media clients without a
    // listener ID receive a per-request lease.
    $listenerId = null;
    $lease = fppListenLiveAcquireRequestLease($listenerId);
    $streamSessionId = $lease['id'];
    if ($streamSessionId === null) {
        header('HTTP/1.1 503 Service Unavailable');
        header('Content-Type: application/json');
        fppListenLiveLog('Media rejected: active playback listener limit reached');
        return fppListenLiveJson(['success' => false, 'error' => 'Too many active Listen Live listeners (limit ' . fppListenLiveStreamSessionLimit() . '). Close another Listen Live tab and try again.']);
    }
    if (!$lease['shared']) {
        register_shutdown_function(function () use ($lease, $streamSessionId) {
            $leaseId = $streamSessionId;
            fppListenLiveReleaseRequestLease($lease, $leaseId);
        });
    }

    $seek = isset($_GET['seek']) ? (float)$_GET['seek'] : 0;
    $duration = isset($_GET['duration']) ? (float)$_GET['duration'] : 0;
    $chunkFormat = isset($_GET['format']) ? strtolower((string)$_GET['format']) : 'mp3';
    // Never launch ffmpeg for an empty tail. PCM block scheduling treats 204
    // as a clean end-of-file signal; other requests receive 416.
    $durationKnown = fppListenLiveMediaDuration($file);
    if ($durationKnown > 0 && $seek >= $durationKnown - 0.005) {
        $isPcmBlock = ($seek > 0 || $duration > 0) && $chunkFormat === 'pcm';
        fppListenLiveReleaseRequestLease($lease, $streamSessionId);
        if ($isPcmBlock) {
            header('HTTP/1.1 204 No Content');
            header('X-Media-Duration: ' . sprintf('%.3f', $durationKnown));
            return '';
        }
        header('HTTP/1.1 416 Range Not Satisfiable');
        header('X-Media-Duration: ' . sprintf('%.3f', $durationKnown));
        return fppListenLiveJson(['success' => false, 'error' => 'Seek is at or beyond the end of the media file']);
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? finfo_file($finfo, $path) : 'audio/mpeg';
    if ($finfo) finfo_close($finfo);
    // Fallback mime by extension
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $mimeMap = ['mp3'=>'audio/mpeg','ogg'=>'audio/ogg','wav'=>'audio/wav','flac'=>'audio/flac','m4a'=>'audio/mp4','aac'=>'audio/aac'];
    if (isset($mimeMap[$ext])) $mime = $mimeMap[$ext];

    header('Content-Type: ' . $mime);
    // Content-Length is set only for the raw byte path below. The seek/transcode
    // and Range paths send different lengths (and remove this header).
    header('Accept-Ranges: bytes');
    header('Cache-Control: no-cache');
    // Support Range requests for seeking
    if (isset($_SERVER['HTTP_RANGE'])) {
        $size = filesize($path);
        if (preg_match('/bytes=(\d+)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
            $start = (int)$m[1];
            $end = $m[2] !== '' ? (int)$m[2] : $size - 1;
            if ($start < $size && $end < $size) {
                header('HTTP/1.1 206 Partial Content');
                header("Content-Range: bytes $start-$end/$size");
                header('Content-Length: ' . ($end - $start + 1));
                $fp = @fopen($path, 'rb');
                if (!$fp) {
                    header('HTTP/1.1 500 Internal Server Error');
                    fppListenLiveReleaseRequestLease($lease, $streamSessionId);
                    return fppListenLiveJson(['success' => false, 'error' => 'Could not open media file']);
                }
                fseek($fp, $start);
                $remaining = $end - $start + 1;
                ignore_user_abort(true);
                while ($remaining > 0 && !feof($fp) && connection_status() === CONNECTION_NORMAL) {
                    $chunk = fread($fp, min(8192, $remaining));
                    if ($chunk === false) break;
                    echo $chunk;
                    flush();
                    $remaining -= strlen($chunk);
                }
                fclose($fp);
                fppListenLiveReleaseRequestLease($lease, $streamSessionId);
                exit;
            }
        }
    }
    // Seek with optional duration for chunked exact fetch.
    if ($seek > 0 || $duration > 0) {
        if ($durationKnown > 0 && $seek + $duration > $durationKnown) {
            $duration = max(0.02, $durationKnown - $seek);
        }
        $ffmpeg = fppListenLiveFindFfmpeg();
        $durArg = $duration > 0 ? ' -t ' . escapeshellarg(sprintf('%.3f', $duration)) : '';
        // Input seek (-ss before -i) is fast and honors fractional seconds;
        // truncating to int threw away up to 999ms of frame-exact precision.
        $seekArg = escapeshellarg(sprintf('%.3f', max(0, $seek)));
        if ($chunkFormat === 'pcm') {
            // Sample-exact chunks: raw signed 16-bit PCM has no encoder/decoder
            // priming delay, so the first sample really is the requested seek.
            // The browser builds an AudioBuffer directly (no decodeAudioData).
            $body = escapeshellarg($ffmpeg) . ' -nostdin -hide_banner -loglevel error' .
                   ' -accurate_seek -ss ' . $seekArg . ' -i ' . escapeshellarg($path) . $durArg .
                   ' -vn -map 0:a:0 -ac 2 -ar 44100 -f s16le -';
            header('Content-Type: application/octet-stream');
            header('X-Audio-Format: pcm-s16le');
            header('X-Sample-Rate: 44100');
            header('X-Channels: 2');
            header('X-Seek: ' . sprintf('%.3f', max(0, $seek)));
            if ($duration > 0) header('X-Duration: ' . sprintf('%.3f', $duration));
            if ($durationKnown > 0) header('X-Media-Duration: ' . sprintf('%.3f', $durationKnown));
        } else {
            $body = escapeshellarg($ffmpeg) . ' -nostdin -hide_banner -loglevel error -accurate_seek -ss ' .
                   $seekArg . ' -i ' . escapeshellarg($path) . $durArg .
                   ' -codec:a libmp3lame -b:a 128k -write_xing 0 -id3v2_version 0 -f mp3 -';
            header('Content-Type: audio/mpeg');
        }
        fppListenLiveHeaderRemove('Content-Length');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        set_time_limit(0);
        ignore_user_abort(true);
        while (ob_get_level() > 0) @ob_end_clean();
        // Local FFmpeg transcode: low priority in its own process group so exact
        // sync chunk ffmpeg processes never starve FPP show playback or leak
        // children when the browser aborts a seek.
        $cmd = fppListenLiveWrapCaptureCommand($body, false, false);
        $started = fppListenLiveStartCapture($cmd);
        if (!$started) {
            fppListenLiveReleaseRequestLease($lease, $streamSessionId);
            header('HTTP/1.1 500 Internal Server Error');
            return fppListenLiveJson(['success' => false, 'error' => 'Could not start audio transcode process']);
        }
        $handle = $started['pipes'][1];
        $errPipe = $started['pipes'][2];
        stream_set_blocking($handle, true);
        while (!feof($handle) && connection_status() === CONNECTION_NORMAL) {
            $chunk = fread($handle, 8192);
            if ($chunk !== false && $chunk !== '') { echo $chunk; flush(); }
            if (is_resource($errPipe)) @fread($errPipe, 4096);
            if (connection_aborted()) break;
        }
        fppListenLiveCleanupCapture($started['proc'], $started['pipes'], $started['pid'], false);
        fppListenLiveReleaseRequestLease($lease, $streamSessionId);
        exit;
    }
    header('Content-Length: ' . filesize($path));
    ignore_user_abort(true);
    readfile($path);
    fppListenLiveReleaseRequestLease($lease, $streamSessionId);
    exit;
}

function fppListenLiveSaveEndpoint() {
    $data = $_POST;
    if (empty($data)) {
        $raw = json_decode(file_get_contents('php://input'), true);
        if (is_array($raw)) $data = $raw;
    }
    if (empty($data)) {
        return fppListenLiveJson(['success' => false, 'error' => 'No data received']);
    }
    $existing = fppListenLiveLoadSettings();
    $allowed = ['enabled','source','bitrate','sample_rate','channels','alsa_device','pulse_source','volume'];
    $clean = $existing;
    foreach ($allowed as $k) {
        if (array_key_exists($k, $data)) $clean[$k] = $data[$k];
    }
    // Validate
    $clean['enabled'] = !empty($clean['enabled']) ? 1 : 0;
    $validSources = ['auto','pulse','alsa'];
    if (!in_array($clean['source'], $validSources)) $clean['source'] = 'auto';
    $validBitrates = ['64k','96k','128k','160k','192k','256k','320k'];
    if (!in_array($clean['bitrate'], $validBitrates)) $clean['bitrate'] = '128k';
    $clean['sample_rate'] = (int)$clean['sample_rate'];
    if (!in_array($clean['sample_rate'], [22050,32000,44100,48000])) $clean['sample_rate'] = 44100;
    $clean['channels'] = (int)$clean['channels'];
    if ($clean['channels'] < 1 || $clean['channels'] > 2) $clean['channels'] = 2;
    $clean['volume'] = max(0, min(200, (int)$clean['volume']));

    // Validate explicit capture devices against what this host actually
    // exposes. Auto/default always remain valid so a transient detection
    // failure does not make the configuration impossible to save.
    $clean['pulse_source'] = trim((string)($clean['pulse_source'] ?? 'auto'));
    if ($clean['pulse_source'] === '') $clean['pulse_source'] = 'auto';
    $clean['alsa_device'] = trim((string)($clean['alsa_device'] ?? 'default'));
    if ($clean['alsa_device'] === '') $clean['alsa_device'] = 'default';
    // Device names come from detected hardware listings (for example ALSA's
    // hw:CARD=Loopback,DEV=0). Only reject control/NUL bytes and overlong
    // values here; exact membership in the detected lists below is the real
    // validation, so every device the plugin lists can be saved.
    foreach (['pulse_source', 'alsa_device'] as $devKey) {
        $devVal = (string)$clean[$devKey];
        if (strlen($devVal) > 256 || preg_match('/[\x00-\x1F\x7F]/', $devVal)) {
            return fppListenLiveJson(['success' => false, 'error' => 'Invalid capture device name']);
        }
    }
    if ($clean['pulse_source'] !== 'auto' || $clean['alsa_device'] !== 'default') {
        $detection = fppListenLiveDetectAudioSources();
        if ($clean['pulse_source'] !== 'auto') {
            $allowedPulse = array_merge($detection['pulse_sources'] ?? [], $detection['pipewire_sources'] ?? []);
            if (!in_array($clean['pulse_source'], $allowedPulse, true)) {
                return fppListenLiveJson(['success' => false, 'error' => 'Pulse source is not a detected capture device. Choose auto or a device from Diagnostics.']);
            }
        }
        if ($clean['alsa_device'] !== 'default' && $clean['alsa_device'] !== 'auto') {
            $allowedAlsa = $detection['alsa_devices'] ?? [];
            if (!in_array($clean['alsa_device'], $allowedAlsa, true)) {
                return fppListenLiveJson(['success' => false, 'error' => 'ALSA device is not a detected capture device. Choose default or a device from Diagnostics.']);
            }
        }
    }

    if (fppListenLiveSaveSettings($clean) === false) {
        return fppListenLiveJson(['success' => false, 'error' => 'Could not write settings file. Check permissions.']);
    }
    fppListenLiveLog('Settings saved: source=' . $clean['source'] . ' bitrate=' . $clean['bitrate']);
    return fppListenLiveJson(['success' => true, 'message' => 'Settings saved', 'settings' => $clean]);
}

function fppListenLiveTestEndpoint() {
    $detection = fppListenLiveDetectAudioSources();
    $settings = fppListenLiveLoadSettings();
    $results = [];
    $results[] = ['check' => 'FFmpeg installed (' . $detection['ffmpeg_path'] . ')', 'ok' => $detection['ffmpeg'] ? 1 : 0, 'detail' => $detection['ffmpeg_pipewire'] ? 'pipewire demuxer yes' : ''];
    $results[] = ['check' => 'PipeWire available', 'ok' => $detection['pipewire'] ? 1 : 0, 'detail' => implode(', ', array_slice($detection['pipewire_sources'],0,3))];
    $results[] = ['check' => 'PulseAudio (pipewire-pulse) available', 'ok' => $detection['pulse'] ? 1 : 0, 'detail' => implode(', ', $detection['pulse_sources'])];
    $results[] = ['check' => 'ALSA available', 'ok' => $detection['alsa'] ? 1 : 0, 'detail' => implode(', ', array_slice($detection['alsa_devices'],0,3))];
    $fppStatus = fppListenLiveGetFppStatus();
    $bgStatus = fppListenLiveGetBackgroundMusicStatus();
    $ahStatus = fppListenLiveGetAfterHoursStatus();
    $fallback = fppListenLiveGetDetectedMedia();
    $results[] = ['check' => 'FPPD reachable', 'ok' => $fppStatus ? 1 : 0];
    if ($fppStatus) {
        $media = $fppStatus['current_song'] ?? $fppStatus['current_sequence'] ?? 'none';
        $results[] = ['check' => 'FPP currently playing', 'ok' => 1, 'detail' => is_string($media) ? $media : json_encode($media)];
    }
    $bgProbe = fppListenLivePluginProbeState('background');
    $ahProbe = fppListenLivePluginProbeState('afterhours');
    $bgDetail = $bgStatus ? json_encode(array_slice($bgStatus,0,2)) : (!empty($bgProbe['installed']) ? 'installed / not responding' : 'not installed');
    $ahDetail = $ahStatus ? 'responding' : (!empty($ahProbe['installed']) ? 'installed / not responding' : 'not installed');
    // Optional plugins are not required for Listen Live; report status
    // without failing the capture diagnostics when they are absent.
    $results[] = ['check' => 'BackgroundMusic plugin (optional)', 'ok' => $bgStatus ? 1 : 0, 'optional' => 1, 'detail' => $bgDetail];
    $results[] = ['check' => 'AfterHours plugin (optional)', 'ok' => $ahStatus ? 1 : 0, 'optional' => 1, 'detail' => $ahDetail];
    if ($fallback) {
        $results[] = ['check' => 'Detected media (' . $fallback['type'] . ', display only)', 'ok' => !empty($fallback['path']) || !empty($fallback['streamUrl']) ? 1 : 0, 'detail' => $fallback['media'] . (empty($fallback['path']) && empty($fallback['streamUrl']) ? ' (file not found)' : '')];
    } else {
        $results[] = ['check' => 'Detected media (display only)', 'ok' => 0, 'detail' => 'No FPP/background/after-hours media found'];
    }
    // Probe the chosen capture source in memory (pipes only, no temp files),
    // low priority and with a single ~3s total deadline across all candidates.
    if ($detection['ffmpeg']) {
        $cmds = fppListenLiveBuildFfmpegCommand($settings, $detection);
        $probeOk = false;
        $probe = fppListenLiveProbeCapture($cmds, microtime(true) + 3.0, 2.0, false);
        if (is_array($probe) && !empty($probe['handle'])) {
            $probeOk = true;
            fppListenLiveCleanupCapture($probe['proc'], $probe['pipes'], $probe['pid']);
        }
        $results[] = ['check' => 'Audio capture probe (3s)', 'ok' => $probeOk ? 1 : 0, 'detail' => $probeOk ? 'Got audio data' : 'No audio frames captured - check source selection'];
    }
    $allOk = true;
    foreach ($results as $r) if (empty($r['optional']) && !$r['ok']) $allOk = false;
    return fppListenLiveJson(['success' => $allOk, 'results' => $results, 'detection' => $detection]);
}

function fppListenLiveIconEndpoint() {
    $iconFile = FPP_LISTENLIVE_PLUGIN_DIR . '/icon.png';
    if (!file_exists($iconFile)) {
        header('HTTP/1.0 404 Not Found');
        return fppListenLiveJson(['error' => 'Icon not found']);
    }
    $mtime = filemtime($iconFile);
    $etag = '"' . md5_file($iconFile) . '"';
    header('Content-Type: image/png');
    header('Content-Length: ' . filesize($iconFile));
    header('Cache-Control: no-cache, must-revalidate');
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
        header('HTTP/1.1 304 Not Modified');
        exit;
    }
    readfile($iconFile);
    exit;
}

function fppListenLiveLogsEndpoint() {
    $logFile = fppListenLiveGetLogFile();
    if (!file_exists($logFile)) return fppListenLiveJson(['success' => true, 'entries' => []]);
    $fileLines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($fileLines === false) return fppListenLiveJson(['success' => false, 'error' => 'Could not read log file.']);
    $fileLines = array_slice($fileLines, -100);
    $lines = [];
    foreach ($fileLines as $line) {
        if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) (fpp-ListenLive) (\S+): (.*)$/', $line, $m)) {
            $message = $m[4];
            $level = 'INFO';
            if (strpos($message, 'ERROR') !== false) $level = 'ERROR';
            elseif (strpos($message, 'SUCCESS') !== false) $level = 'SUCCESS';
            elseif (strpos($message, 'WARNING') !== false) $level = 'WARNING';
            $lines[] = ['timestamp' => $m[1], 'source' => $m[3], 'level' => $level, 'message' => $message];
        } else {
            $lines[] = ['timestamp' => '', 'source' => '', 'level' => 'INFO', 'message' => $line];
        }
    }
    return fppListenLiveJson(['success' => true, 'entries' => array_reverse($lines)]);
}

// Last-resort status clock when the native plugin is unavailable. Cached
// briefly: the browser polls /sync frequently and fppd status is an HTTP
// round trip (§3.3). Callers that already have a status pass it in.
function fppListenLiveFppSyncFallback($fppStatus = null) {
    static $cache = null, $cachedAt = 0.0;
    $now = microtime(true);
    if ($cache !== null && ($now - $cachedAt) < 0.25) {
        // Advance the cached status sample to read time. fppd's elapsed is
        // monotonic, so a short extrapolation is more precise than re-polling.
        $c = $cache;
        $dt = $now - (float)($c['snapshot_time'] ?? $now);
        if ($dt >= 0 && $dt < 1.0 && $c['elapsed'] >= 0) {
            $c['extrapolated_seconds'] = (float)$c['elapsed'] + $dt;
        }
        $c['snapshot_wall_ms'] = $now * 1000.0;
        return $c;
    }
    if ($fppStatus === null) $fppStatus = fppListenLiveGetFppStatus();
    $t0 = $now;
    $fallback = fppListenLiveGetDetectedMedia($fppStatus);
    $elapsed = FPPListenLiveTiming::elapsedFromStatus($fppStatus, null, $fallback);
    // fppd exposes sub-second precision when it provides milliseconds_elapsed.
    // Do not leave the player quantised to whole seconds in fallback mode.
    $msElapsed = fppListenLiveGetMultisyncElapsed($fppStatus);
    if ($msElapsed !== null && $msElapsed >= 0) $elapsed = $msElapsed;
    $dur = FPPListenLiveTiming::durationFromStatus($fppStatus, null, $fallback);
    $media = $fallback['media'] ?? $fppStatus['current_song'] ?? $fppStatus['current_sequence'] ?? '';
    if (!is_string($media)) $media = '';
    // The samples were taken between $t0 and now; their effective time is the
    // midpoint. Extrapolate from there so the returned position is at read time.
    $snapshot = ($t0 + microtime(true)) / 2.0;
    $cache = [
        'has_media' => $media !== '' && $media !== 'false',
        'media' => $media,
        'seconds' => $elapsed,
        'elapsed' => $elapsed,
        'extrapolated_seconds' => $elapsed,
        'duration' => $dur,
        'fpp_milliseconds' => $fppStatus['milliseconds_elapsed'] ?? null,
        'snapshot_time' => $snapshot,
        'snapshot_wall_ms' => $snapshot * 1000.0,
    ];
    $cachedAt = microtime(true);
    return $cache;
}

// Bring a sync snapshot forward to the server's response time exactly once.
// The browser MUST NOT add (Date.now() - wall_ms): that is clock skew between
// two machines, not latency. It adds only its measured RTT/2 to master_seconds.
function fppListenLiveReanchorMaster(array $sync, $serverWallMs) {
    $snap = null;
    if (isset($sync['snapshot_wall_ms']) && is_numeric($sync['snapshot_wall_ms'])) {
        $snap = (float)$sync['snapshot_wall_ms'];
    } elseif (isset($sync['wall_ms']) && is_numeric($sync['wall_ms'])) {
        $snap = (float)$sync['wall_ms'];
    }
    $base = (isset($sync['extrapolated_seconds']) && is_numeric($sync['extrapolated_seconds']))
        ? (float)$sync['extrapolated_seconds']
        : ((isset($sync['seconds']) && is_numeric($sync['seconds'])) ? (float)$sync['seconds'] : -1.0);
    $sync['master_seconds'] = $base;
    $sync['sync_age_ms'] = 0;
    if ($snap !== null && $base >= 0) {
        $age = ($serverWallMs - $snap) / 1000.0;
        if ($age >= 0 && $age < 1.0) {
            $sync['master_seconds'] = $base + $age;
            $sync['sync_age_ms'] = (int)round($age * 1000);
        } elseif ($age >= 1.0) {
            // Stale snapshot: do not pretend it is current.
            $sync['sync_age_ms'] = (int)round($age * 1000);
        }
    }
    return $sync;
}

// Compact transport state from fppd. Cheap: one cached status read, no plugin
// probes. The browser uses this for auto-play, track switching and endings,
// while the native clock remains authoritative for time.
function fppListenLiveSyncTransport($fppStatus, array $sync = []) {
    $known = is_array($fppStatus);
    $song = $known ? ($fppStatus['current_song'] ?? '') : '';
    $seq  = $known ? ($fppStatus['current_sequence'] ?? '') : '';
    $pl   = $known ? ($fppStatus['current_playlist'] ?? '') : '';
    if (is_array($pl)) $pl = $pl['playlist'] ?? '';
    if (!is_string($song) || $song === 'false') $song = '';
    if (!is_string($seq) || $seq === 'false') $seq = '';
    if (!is_string($pl)) $pl = '';
    $statusName = $known ? (string)($fppStatus['status_name'] ?? ($fppStatus['status'] ?? '')) : '';
    $playing = false;
    $paused = false;
    if ($known) {
        $sn = strtolower($statusName);
        $paused = in_array($sn, ['paused', 'pause'], true);
        $stopped = in_array($sn, ['idle', 'stopped', 'stopping', 'paused', 'pause', ''], true);
        $activeName = strpos($sn, 'play') !== false || strpos($sn, 'run') !== false;
        $playing = !$stopped && ($activeName || $song !== '' || $seq !== '');
    }
    $elapsed = null;
    $remaining = null;
    if ($known) {
        if (isset($fppStatus['milliseconds_elapsed']) && is_numeric($fppStatus['milliseconds_elapsed'])) {
            $elapsed = (float)$fppStatus['milliseconds_elapsed'] / 1000.0;
        } elseif (isset($fppStatus['seconds_elapsed']) && is_numeric($fppStatus['seconds_elapsed'])) {
            $elapsed = (float)$fppStatus['seconds_elapsed'];
        }
        if (isset($fppStatus['seconds_remaining']) && is_numeric($fppStatus['seconds_remaining'])) {
            $remaining = (float)$fppStatus['seconds_remaining'];
        }
    }
    $duration = null;
    if (isset($sync['duration']) && is_numeric($sync['duration']) && (float)$sync['duration'] > 0) {
        $duration = (float)$sync['duration'];
    } elseif ($elapsed !== null && $remaining !== null) {
        $duration = $elapsed + $remaining;
    }
    $item = $sync['playlist_item'] ?? null;
    $action = isset($sync['playlist_action']) && is_string($sync['playlist_action']) ? $sync['playlist_action'] : '';
    return [
        'available' => $known,
        'playing' => $playing,
        'paused' => $paused,
        'status_name' => $statusName,
        'current_song' => $song,
        'current_sequence' => $seq,
        'current_playlist' => $pl,
        'playlist_item' => $item,
        'playlist_action' => $action,
        'media_key' => $song . '|' . $seq . '|' . $pl . '|' . (string)$item,
        'elapsed' => $elapsed,
        'seconds_remaining' => $remaining,
        'duration' => $duration,
        'clock_epoch' => substr(md5($song . '|' . $seq . '|' . $pl . '|' . (string)$item), 0, 12),
    ];
}

// A transition is over only when the native clock has actually restarted AND
// agrees with fppd's position for the new media. Releasing on native < 1s
// alone lets the clock jump mid-block and cut off playback a few seconds after
// a track change.
function fppListenLiveGateClockReset(array $t, array $sync, $ageSeconds) {
    $nativePos = isset($sync['extrapolated_seconds']) && is_numeric($sync['extrapolated_seconds'])
        ? (float)$sync['extrapolated_seconds']
        : ((isset($sync['seconds']) && is_numeric($sync['seconds'])) ? (float)$sync['seconds'] : -1.0);
    $fppPos = $t['elapsed'] !== null ? (float)$t['elapsed'] : -1.0;
    $expected = ($sync['file_type'] ?? '') === 'sequence' ? (string)($t['current_sequence'] ?? '') : (string)($t['current_song'] ?? '');
    $nativeMedia = (string)($sync['media'] ?? '');
    $mediaOk = $expected === '' || $nativeMedia === '' || $nativeMedia === $expected;
    $agree = $nativePos >= 0 && $fppPos >= 0 && abs($nativePos - $fppPos) <= 1.0;
    return ($mediaOk && $agree) || $ageSeconds > 3.0;
}

// Attach fppd transport state to a native sync payload, map a sequence
// clock to the audio file FPP is actually playing, and fill duration.
function fppListenLiveApplyTransportToSync(array $sync, $fppStatus, $nowWall) {
    $t = fppListenLiveSyncTransport($fppStatus, $sync);
    $song = $t['current_song'];

    // A sequence reports the master clock but is not an audio file. Fetch the
    // current_song audio for chunks; if the sequence has no audio, go idle
    // instead of trying to decode the .fseq.
    if (($sync['file_type'] ?? '') === 'sequence') {
        if ($song !== '') {
            $sync['sync_media'] = $sync['media'] ?? '';
            $sync['media'] = $song;
            $sync['has_media'] = true;
        } else {
            $sync['has_media'] = false;
            $sync['media'] = '';
            $sync['seconds'] = -1;
            $sync['extrapolated_seconds'] = -1;
            $sync['file_type'] = 'sequence-silent';
        }
    }

    // Native has no position: use fppd's sub-second status clock for a song.
    // Never run the BackgroundMusic/AfterHours probe chain from this hot path.
    if (empty($sync['has_media']) || empty($sync['media'])) {
        if ($song !== '') {
            $sync['has_media'] = true;
            $sync['media'] = $song;
            $sync['seconds'] = $t['elapsed'] !== null ? $t['elapsed'] : -1;
            $sync['extrapolated_seconds'] = $t['elapsed'] !== null ? $t['elapsed'] : -1;
            $sync['file_type'] = 'fppd-status';
            $sync['snapshot_wall_ms'] = $nowWall;
            $sync['clock_source'] = 'fppd-status';
            $sync['confidence'] = 'unresolved';
        }
    }

    // Prefer the audio file's own duration: during an fseq show fppd reports
    // the sequence length, which is not the song length. Cached per file.
    if (!empty($sync['media'])) {
        $fileDur = fppListenLiveMediaDuration($sync['media']);
        if ($fileDur > 0) $sync['duration'] = $fileDur;
    }
    if (empty($sync['duration']) || !is_numeric($sync['duration'])) {
        if ($t['duration'] !== null) $sync['duration'] = $t['duration'];
    }
    $sync['has_duration'] = isset($sync['duration']) && is_numeric($sync['duration']) && (float)$sync['duration'] > 0;
    $sync['clock_epoch'] = $t['clock_epoch'];
    $sync['transport'] = $t;
    return $sync;
}

// Track a transport media-key change until the native clock restarts. fppd
// flips current_song immediately; MultiSync can still report the previous
// track's position for a poll or two. Without this gate a cutover seeks past
// the new file's duration and the scheduler never fetches a chunk.
function fppListenLiveTransportGate($fppStatus, array $sync, $nowMs) {
    $t = fppListenLiveSyncTransport($fppStatus, $sync);
    $cacheFile = fppListenLiveGetStateDir() . '/ll_transport.json';
    $state = is_readable($cacheFile) ? @json_decode(@file_get_contents($cacheFile), true) : [];
    if (!is_array($state)) $state = [];
    $original = $state;
    $key = (string)($t['media_key'] ?? '');
    $prev = (string)($state['key'] ?? '');
    $posEpoch = (int)($state['position_epoch'] ?? 0);
    if ($prev !== '' && $key !== $prev) {
        // One fresh fppd status on the next request so current_song/duration
        // are correct before a cutover primes the new media.
        $posEpoch++;
        $state = [
            'key' => $key, 'at' => $nowMs, 'pending' => true, 'fresh' => true,
            'position_epoch' => $posEpoch, 'last_elapsed' => $t['elapsed'],
            'last_at' => $nowMs, 'was_playing' => !empty($t['playing']),
        ];
    } elseif ($prev === '') {
        $posEpoch = max(1, $posEpoch);
        $state = [
            'key' => $key, 'at' => $nowMs, 'pending' => false,
            'position_epoch' => $posEpoch, 'last_elapsed' => $t['elapsed'],
            'last_at' => $nowMs, 'was_playing' => !empty($t['playing']),
        ];
    } else {
        $state['key'] = $key;
        $elapsed = $t['elapsed'];
        $lastElapsed = $state['last_elapsed'] ?? null;
        $lastAt = isset($state['last_at']) ? (float)$state['last_at'] : 0.0;
        // Detect a repeat / seek within the same media file from fppd's
        // position even when the media key itself did not change.
        if (is_numeric($elapsed) && is_numeric($lastElapsed) && $lastAt > 0 &&
            !empty($t['playing']) && !empty($state['was_playing']) && empty($t['paused'])) {
            $expected = (float)$lastElapsed + max(0.0, ($nowMs - $lastAt) / 1000.0);
            if ((float)$elapsed < (float)$lastElapsed - 0.4 ||
                abs((float)$elapsed - $expected) > 1.25) {
                $posEpoch++;
            }
        }
        $state['position_epoch'] = $posEpoch;
        $state['last_elapsed'] = $elapsed;
        $state['last_at'] = $nowMs;
        $state['was_playing'] = !empty($t['playing']);
    }
    $t['position_epoch'] = $posEpoch;
    $pending = !empty($state['pending']);
    if ($pending) {
        $age = ($nowMs - (float)($state['at'] ?? $nowMs)) / 1000.0;
        if (fppListenLiveGateClockReset($t, $sync, $age)) {
            $pending = false;
            $state['pending'] = false;
        }
    }
    if ($state !== $original) fppListenLiveAtomicJsonWrite($cacheFile, $state);
    return [$t, $pending];
}

// Apply a pending transport transition to the master position. fppd's
// sub-second elapsed is the only safe seed until the native clock restarts.
function fppListenLiveApplyTransportGate(array $sync, array $t, $pending, $nowWall) {
    if (!$pending) return $sync;
    $seed = $t['elapsed'] !== null ? (float)$t['elapsed'] : -1.0;
    if ($seed < 0 && isset($sync['extrapolated_seconds']) && is_numeric($sync['extrapolated_seconds'])) {
        $seed = (float)$sync['extrapolated_seconds'];
    }
    $sync['clock_reset_pending'] = true;
    $sync['confidence'] = 'unresolved';
    $sync['snapshot_wall_ms'] = $nowWall;
    if ($seed >= 0) {
        $sync['master_seconds'] = $seed;
        $sync['seconds'] = $seed;
        $sync['extrapolated_seconds'] = $seed;
        $sync['sync_age_ms'] = 0;
    } else {
        $sync['master_seconds'] = -1;
    }
    return $sync;
}

function fppListenLiveConsumeFreshTransportStatus() {
    $cacheFile = fppListenLiveGetStateDir() . '/ll_transport.json';
    $state = is_readable($cacheFile) ? @json_decode(@file_get_contents($cacheFile), true) : [];
    if (!is_array($state) || empty($state['fresh'])) return false;
    unset($state['fresh']);
    fppListenLiveAtomicJsonWrite($cacheFile, $state);
    return true;
}

function fppListenLiveFinishSync(array $raw, $fppStatus, $nowWall, $source) {
    $nativePositionEpoch = isset($raw['position_epoch']) ? (int)$raw['position_epoch'] : 0;
    // Gate first: it needs the native clock before transport mapping rewrites
    // media/seconds for a sequence.
    list($t, $pending) = fppListenLiveTransportGate($fppStatus, $raw, $nowWall);
    $sync = fppListenLiveApplyTransportToSync($raw, $fppStatus, $nowWall);
    $sync['transport']['position_epoch'] = (int)($t['position_epoch'] ?? 0);
    if ($pending) $sync = fppListenLiveApplyTransportGate($sync, $t, $pending, $nowWall);
    $sync = fppListenLiveReanchorMaster($sync, $nowWall);
    $sync['source'] = $source;
    $sync['position_epoch'] = (int)($t['position_epoch'] ?? 0);
    // Changes on track changes and on same-file repeats/seeks in either the
    // native packet stream or the fppd status position stream.
    $sync['playback_epoch'] = (string)($t['clock_epoch'] ?? '') . ':' .
        (int)($t['position_epoch'] ?? 0) . ':' . $nativePositionEpoch;
    if ($pending) $sync['clock_reset_pending'] = true;
    return fppListenLiveJson($sync);
}

function fppListenLiveSyncEndpoint() {
    // Never 503 here: sync precision degrades (native c++ -> status poll)
    // instead of failing. JS polls this while playing; a 503 breaks exact sync.

    // 1) Native plugin API via Apache proxy — cheapest and most precise. Do
    //    not touch the heavy fallback path until we know it is unavailable.
    $cppSync = null;
    if (function_exists('curl_init')) {
        $ch = curl_init('http://localhost/api/plugin-apis/ListenLive/sync');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 1);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 1);
        $tmp = @curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($tmp !== false && $code === 200 && $tmp !== '' && $tmp[0] === '{') {
            $cppSync = json_decode($tmp, true);
        }
    }

    // 2) Transport: normally one cached fppd status. On a media-key change a
    //    single fresh read is forced so the new song is mapped before priming.
    $freshTransportStatus = fppListenLiveConsumeFreshTransportStatus();
    $fppStatus = fppListenLiveGetFppStatus($freshTransportStatus ? 0 : 500);

    // 3) Status fallback only when the native clock is unavailable.
    $fallback = null;
    if (!is_array($cppSync)) {
        $fallback = fppListenLiveFppSyncFallback($fppStatus);
    }

    // Capture the response time AFTER all polling so extrapolation is exact.
    $nowMono = FPPListenLiveTiming::monotonicMs();
    $nowWall = FPPListenLiveTiming::wallClockMs();

    if (is_array($cppSync)) {
        // C++ wall_ms and PHP wall clocks are the same clock on the same host,
        // so this age is well defined (monotonic_ms epochs are NOT comparable).
        $cppSync['snapshot_wall_ms'] = isset($cppSync['wall_ms']) && is_numeric($cppSync['wall_ms'])
            ? (float)$cppSync['wall_ms'] : (float)$nowWall;
        $cppSync['native_wall_ms'] = $cppSync['snapshot_wall_ms'];
        return fppListenLiveFinishSync($cppSync, $fppStatus, $nowWall, 'c++');
    }

    // Final fallback: status poll — not frame-exact, but sub-second where fppd
    // provides milliseconds_elapsed and extrapolated to response time.
    $sync = [
        'has_media' => $fallback['has_media'],
        'media' => $fallback['media'],
        'seconds' => $fallback['seconds'],
        'extrapolated_seconds' => $fallback['extrapolated_seconds'],
        'snapshot_wall_ms' => $fallback['snapshot_wall_ms'] ?? $nowWall,
        'duration' => $fallback['duration'],
        'file_type' => 'fppd-status',
        'confidence' => 'unresolved',
        'clock_source' => 'fppd-status',
        'monotonic_ms' => $nowMono,
        'wall_ms' => $nowWall,
        'frame' => $fallback['extrapolated_seconds'] >= 0 ? (int)($fallback['extrapolated_seconds'] * 44100) : -1,
    ];
    return fppListenLiveFinishSync($sync, $fppStatus, $nowWall, 'fallback');
}

function fppListenLiveClockEndpoint() {
    // Never 503: clock is always answerable from PHP time.
    $nowMono = FPPListenLiveTiming::monotonicMs();
    $nowWall = FPPListenLiveTiming::wallClockMs();
    // Try C++ clock via Apache proxy — stable surface (§3.3)
    if (function_exists('curl_init')) {
        $ch = curl_init('http://localhost/api/plugin-apis/ListenLive/clock');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 1);
        $tmp = @curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($tmp !== false && $code === 200 && $tmp !== '' && $tmp[0] === '{') {
            $j = json_decode($tmp, true);
            if (is_array($j)) return fppListenLiveJson($j);
        }
    }
    return fppListenLiveJson([
        'monotonic_ms' => $nowMono,
        'wall_ms' => $nowWall,
        'epoch_ms' => $nowWall - $nowMono,
        'source' => 'php',
    ]);
}

// Helpers that do NOT collide with FPP's reserved names (PluginApiFunctionConflicts scans for `function json`/`function param`)
function fppListenLiveParam($key, $default = null) {
    // Prefer FPP's native param() if it exists (limonade)
    if (function_exists('param') && is_callable('param')) {
        // Call FPP's param via indirection to avoid tokenizer seeing `param` definition
        $fn = 'param';
        return $fn($key, $default);
    }
    if (isset($_GET[$key])) return $_GET[$key];
    if (isset($_POST[$key])) return $_POST[$key];
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    if (preg_match('#/' . preg_quote($key, '#') . '/([^/?]+)#', $uri, $m)) return urldecode($m[1]);
    return $default;
}
function fppListenLiveJson($data) {
    // Prefer FPP's native json() if available
    if (function_exists('json') && is_callable('json')) {
        $fn = 'json';
        return $fn($data);
    }
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_IGNORE);
    exit;
}
function fppListenLiveHeaderRemove($name) {
    if (function_exists('header_remove')) header_remove($name);
}

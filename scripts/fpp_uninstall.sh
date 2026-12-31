#!/bin/bash

#############################################################
## Listen Live Plugin for FPP (fpp-ListenLive)             ##
## Author: jessica12ryan                                   ##
## URL: https://github.com/jessica12ryan/fpp-ListenLive    ##
#############################################################
## Uninstall Script                                        ##
#############################################################

: "${FPPDIR:=/opt/fpp}"

# FPP's common defines MEDIADIR/FPPUSER/FPPGROUP and setSetting. Source it
# defensively so this script also works when run by hand. No `set -u` here, and
# nothing from common is written to disk by this script.
if [ -f "${FPPDIR}/scripts/common" ]; then
    . "${FPPDIR}/scripts/common" 2>/dev/null || true
elif [ -f "/opt/fpp/scripts/common" ]; then
    . "/opt/fpp/scripts/common" 2>/dev/null || true
fi

# Request fppd restart so the removed native component is unloaded. PluginManager
# only reads native plugins at startup (see lint_plugin.py RESTART_FLAG_SNIPPET).
if [ -f "${FPPDIR:-/opt/fpp}/scripts/common" ]; then
    ( set +u; source "${FPPDIR:-/opt/fpp}/scripts/common" && setSetting restartFlag 1 ) || true
elif [ -f "/opt/fpp/scripts/common" ]; then
    ( set +u; source "/opt/fpp/scripts/common" && setSetting restartFlag 1 ) || true
fi

proc_pgid() {
    [ -r "/proc/$1/stat" ] || return 1
    sed 's/^.*) //' "/proc/$1/stat" 2>/dev/null | awk '{print $3}'
}

proc_start_ticks() {
    [ -r "/proc/$1/stat" ] || return 1
    sed 's/^.*) //' "/proc/$1/stat" 2>/dev/null | awk '{print $20}'
}

proc_has_capture_marker() {
    [ -r "/proc/$1/environ" ] || return 1
    tr '\0' '\n' < "/proc/$1/environ" 2>/dev/null | grep -qx 'FPP_LISTENLIVE_CAPTURE=1'
}

signal_capture_group() {
    pgid="$1"
    case "$pgid" in ''|*[!0-9]*) return ;; esac
    [ "$pgid" -gt 1 ] || return
    own_pgid="$(proc_pgid $$ 2>/dev/null || true)"
    [ "$pgid" = "$own_pgid" ] && return
    kill -TERM -- "-${pgid}" 2>/dev/null || true
    sleep 0.1 2>/dev/null || true
    kill -KILL -- "-${pgid}" 2>/dev/null || true
    if [ "$(id -u)" != "0" ] && command -v sudo >/dev/null 2>&1; then
        sudo -n kill -KILL -- "-${pgid}" 2>/dev/null || true
    fi
}

signal_capture_pid() {
    pid="$1"
    case "$pid" in ''|*[!0-9]*) return ;; esac
    [ "$pid" -gt 1 ] || return
    [ "$pid" = "$$" ] && return
    kill -TERM "$pid" 2>/dev/null || true
    kill -KILL "$pid" 2>/dev/null || true
    if [ "$(id -u)" != "0" ] && command -v sudo >/dev/null 2>&1; then
        sudo -n kill -KILL "$pid" 2>/dev/null || true
    fi
}

# Kill any lingering captures started by this plugin. Prefer the metadata the
# plugin wrote (PGID, leader PID and process start time) so PID reuse can never
# signal an unrelated process. Fall back to our explicit environment marker if
# metadata is missing or damaged. Never use broad process-name kills.
for state_dir in /dev/shm/fpp-listenlive-* /run/user/*/fpp-listenlive; do
    [ -d "$state_dir" ] || continue
    for meta in "$state_dir"/capture_*.json; do
        [ -f "$meta" ] || continue
        pgid="$(sed -n 's/.*"pgid"[[:space:]]*:[[:space:]]*\([0-9][0-9]*\).*/\1/p' "$meta" | head -n 1)"
        leader="$(sed -n 's/.*"leader"[[:space:]]*:[[:space:]]*\([0-9][0-9]*\).*/\1/p' "$meta" | head -n 1)"
        start_ticks="$(sed -n 's/.*"start_ticks"[[:space:]]*:[[:space:]]*"\([0-9][0-9]*\)".*/\1/p' "$meta" | head -n 1)"
        # Require the recorded start time so a reused PID/PGID can never make
        # us signal an unrelated process; the marker scan below is the fallback.
        [ -n "$pgid" ] && [ -n "$leader" ] && [ -n "$start_ticks" ] || continue
        actual_pgid="$(proc_pgid "$leader" 2>/dev/null || true)"
        [ "$actual_pgid" = "$pgid" ] || continue
        actual_start="$(proc_start_ticks "$leader" 2>/dev/null || true)"
        [ "$actual_start" = "$start_ticks" ] || continue
        signal_capture_group "$pgid"
    done
done

for env_file in /proc/[0-9]*/environ; do
    [ -r "$env_file" ] || continue
    pid="${env_file#/proc/}"
    pid="${pid%/environ}"
    case "$pid" in ''|*[!0-9]*) continue ;; esac
    proc_has_capture_marker "$pid" || continue
    pgid="$(proc_pgid "$pid" 2>/dev/null || true)"
    if [ -n "$pgid" ] && [ "$pgid" = "$pid" ]; then
        signal_capture_group "$pgid"
    else
        signal_capture_pid "$pid"
    fi
done

# Undo side effects outside the plugin directory only on a real uninstall.
# During a reinstall (FPP_PLUGIN_REINSTALL=1) the config and durable plugindata
# must survive so settings and duration caches are not lost. Volatile runtime
# state in RAM/tmp is removed in both cases.
MEDIA_DIR="${MEDIADIR:-/home/fpp/media}"
case "$MEDIA_DIR" in ''|'/') MEDIA_DIR='/home/fpp/media' ;; esac
rm -rf "${MEDIA_DIR}/plugindata/fpp-ListenLive-cache" 2>/dev/null || true
rm -f "${MEDIA_DIR}/plugindata/fpp-ListenLive/ll_stream_sessions.json" \
      "${MEDIA_DIR}/plugindata/fpp-ListenLive/ll_stream_sessions.lock" \
      "${MEDIA_DIR}/plugindata/fpp-ListenLive"/ll_capture_pgid_* \
      "${MEDIA_DIR}/plugindata/fpp-ListenLive"/capture_*.json \
      "${MEDIA_DIR}/plugindata/fpp-ListenLive/ll_detection.json" \
      "${MEDIA_DIR}/plugindata/fpp-ListenLive/ll_transport.json" \
      "${MEDIA_DIR}/plugindata/fpp-ListenLive/ll_plugin_probes.json" \
      "${MEDIA_DIR}/plugindata/fpp-ListenLive/ll_media_announce.json" \
      "${MEDIA_DIR}/plugindata/fpp-ListenLive/ll_fpp_status.json" 2>/dev/null || true
rm -rf /dev/shm/fpp-listenlive-* /run/user/*/fpp-listenlive 2>/dev/null || true
rm -rf /tmp/fpp-listenlive-* 2>/dev/null || true
if [ "${FPP_PLUGIN_REINSTALL:-0}" != "1" ]; then
    rm -f "${MEDIA_DIR}/config/plugin.fpp-ListenLive" 2>/dev/null || true
    rm -rf "${MEDIA_DIR}/plugindata/fpp-ListenLive" 2>/dev/null || true
    echo "fpp-ListenLive: Removed plugin config and plugindata (not a reinstall)."
else
    echo "fpp-ListenLive: Reinstall detected - plugin config and plugindata retained."
fi

echo "fpp-ListenLive: Plugin uninstalled."
echo "fpp-ListenLive: Remove ${PLUGIN_DIR:-/home/fpp/media/plugins/fpp-ListenLive} to delete the plugin files."

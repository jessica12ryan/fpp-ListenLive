<?php
/**
 * #############################################################
 * ## Listen Live Plugin for FPP (fpp-ListenLive)             ##
 * ## Author: jessica12ryan                                   ##
 * ## URL: https://github.com/jessica12ryan/fpp-ListenLive    ##
 * #############################################################
 * ## status.php                                              ##
 * #############################################################
 */
$llPluginDir = __DIR__;
require_once $llPluginDir . '/ui_settings.php';
$llSettings = fppListenLiveUISettings();
$enabled = !empty($llSettings['enabled']) ? 1 : 0;
// Preserve FPP global $settings for tab visibility
$_fppUiLevel = (int)($GLOBALS['settings']['uiLevel'] ?? $settings['uiLevel'] ?? 0);
$uiLevel = $_fppUiLevel;
$showLogsTab = $uiLevel >= 1;
$showDevTab = $uiLevel >= 3;
?>
<style>
.tab-bar { display: flex; flex-wrap: wrap; gap: 0; margin-bottom: 12px; border-bottom: 2px solid var(--bs-border-color); }
.tab-bar a { display: block; padding: 8px 18px; text-decoration: none; color: var(--bs-body-color); background: var(--bs-tertiary-bg); border: 1px solid var(--bs-border-color); border-bottom: none; border-radius: 4px 4px 0 0; margin-bottom: -2px; margin-right: 3px; font-size: 14px; }
.tab-bar a.active { background: var(--bs-body-bg); color: var(--bs-body-color); border-color: var(--bs-border-color); border-bottom-color: var(--bs-body-bg); font-weight: 600; }
.tab-bar a:hover:not(.active) { background: var(--bs-secondary-bg); }
#ll_status_table, #ll_diag_table { max-width: 100%; overflow-x: auto; }
#ll_status_table table, #ll_diag_table table { width: 100% !important; max-width: 100%; table-layout: fixed; }
#ll_status_table td, #ll_diag_table td { padding: 4px; overflow-wrap: anywhere; word-break: break-word; }
#ll_status_table code, #ll_diag_table code { overflow-wrap: anywhere; word-break: break-word; }
@media only screen and (max-width: 600px) {
    fieldset { padding: 5px !important; }
    .tab-bar a { padding: 6px 10px; font-size: 13px; }
    #ll_status_table table, #ll_diag_table table { width: 100% !important; table-layout: fixed; }
    #ll_status_table td, #ll_diag_table td { display: block; width: 100% !important; box-sizing: border-box; overflow-wrap: anywhere; }
    #ll_status_table .icon-help, #ll_diag_table .icon-help { max-width: 100%; }
    input.buttons, .buttons { max-width: 100%; box-sizing: border-box; }
}
</style>

<?php include __DIR__ . '/tabs.inc'; ?>

<div style="margin:0 auto;">
    <fieldset class="border p-3">
        <legend>Listen Live — Status</legend>
        <div class="p-3">
            <div id="ll_status_table"><span class="text-secondary">Loading...</span></div>
            <p style="margin-top:10px;">
                <a class="buttons" href="plugin.php?plugin=fpp-ListenLive&page=listen.php">▶ Listen Now</a>
                <a class="buttons" href="plugin.php?plugin=fpp-ListenLive&page=config.php">Configure</a>
            </p>
        </div>
    </fieldset>

    <fieldset class="border p-3" style="margin-top:12px;">
        <legend>Diagnostics</legend>
        <div class="p-3" id="ll_diag_table"><span class="text-secondary">Loading...</span></div>
        <p style="margin-top:8px;"><input type="button" class="buttons" value="↻ Refresh" onclick="llStatus.refresh();"></p>
    </fieldset>
</div>

<script>
var llStatus = {
    refresh: function() {
        $.ajax({
            url: 'api/plugin/fpp-ListenLive/status',
            type: 'GET',
            dataType: 'json',
            success: function(d) {
                if (!d.success) {
                    $('#ll_status_table').html('<span class="text-danger">Error: ' + escHtml(d.error || 'Unknown') + '</span>');
                    return;
                }
                var s = d.fpp_status || {};
                var settings = d.settings || {};
                var det = d.detection || {};
                var html = '<table class="fppTable" style="width:100%;">';
                html += '<tr><td style="padding:4px;"><b>Plugin Enabled:</b></td><td style="padding:4px;">' + (settings.enabled ? '<span class="text-success">Yes</span>' : '<span class="text-danger">No</span>') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Master on/off for Listen Live from Config. When disabled, api/plugin/fpp-ListenLive/stream and /media return HTTP 503 and the Listen page shows disabled."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html += '<tr><td style="padding:4px;"><b>Audio Source:</b></td><td style="padding:4px;">' + escHtml(settings.source || 'auto') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Configured capture backend from Config: auto (monitors/loopbacks only), pulse, or alsa. Explicit pulse/alsa selections can target a physical input and warn in Config."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html += '<tr><td style="padding:4px;"><b>Bitrate:</b></td><td style="padding:4px;">' + escHtml(settings.bitrate || '') + ' / ' + escHtml(String(settings.sample_rate || '')) + ' Hz / ' + (settings.channels===1?'Mono':'Stereo') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Encoding settings from Config: MP3 bitrate, sample rate and channels. 128k / 44100 Hz / Stereo is recommended for shows."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                var fppStatusText = s.status_name || s.status || 'unknown';
                if (!s.status_name && !s.status && !d.fpp_status) fppStatusText = 'unreachable';
                html += '<tr><td style="padding:4px;"><b>FPP Status:</b></td><td style="padding:4px;">' + escHtml(fppStatusText) + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Current FPP playback state from fppd via /api/fppd/status: playing, paused, idle, stopped. Paused is distinct from idle. Unreachable means fppd did not respond."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html += '<tr><td style="padding:4px;"><b>Current Playlist:</b></td><td style="padding:4px;">' + escHtml(fieldText(s.current_playlist)) + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Name of the playlist currently playing, if any (from fppd status current_playlist)."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html += '<tr><td style="padding:4px;"><b>Current Sequence:</b></td><td style="padding:4px;">' + escHtml(fieldText(s.current_sequence)) + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Current sequence file (.fseq) being played, if any."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html += '<tr><td style="padding:4px;"><b>Current Song:</b></td><td style="padding:4px;">' + escHtml(fieldText(s.current_song)) + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Current audio/media file being played. Exact sync plays this file timed to FPP\'s clock; the best-effort live fallback captures FPP\'s audio output."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                var elNum = parseFloat(s.seconds_elapsed || s.time_elapsed || 0) || 0;
                var remNum = parseFloat(s.seconds_remaining || s.time_remaining || 0) || 0;
                var totalNum = elNum + remNum;
                html += '<tr><td style="padding:4px;"><b>Elapsed:</b></td><td style="padding:4px;">' + escHtml(elNum.toFixed(1)) + ' s' + (totalNum > 0 ? ' / ' + escHtml(totalNum.toFixed(1)) + ' s total' : '') + (remNum > 0 ? ' <span class="text-secondary">(' + escHtml(remNum.toFixed(1)) + ' s remaining)</span>' : '') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Playback position: seconds elapsed, total duration and remaining time. Used for exact-sync display and progress."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                // Detected background/AfterHours media (display only — never streamed)
                if ((!s.current_song || s.current_song === '—') && d.fallback_media && d.fallback_media.media) {
                    html += '<tr><td style="padding:4px;"><b>Detected media (' + escHtml(d.fallback_media.type) + ', display only):</b></td><td style="padding:4px;">' + escHtml(fieldText(d.fallback_media.media)) + (d.fallback_media.path ? '' : ' <span class="text-warning">(not found)</span>') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Media reported by BackgroundMusic or AfterHours when FPP is idle. Display/diagnostics only: exact sync plays FPP\'s current media file when available, while the live fallback captures FPP\'s audio output."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                }
                if (d.background_installed) html += '<tr><td style="padding:4px;"><b>BackgroundMusic:</b></td><td style="padding:4px;"><span class="text-success">installed</span>' + (d.background_responding ? ' <span class="text-secondary">responding</span>' : ' <span class="text-warning">not responding</span>') + ' <span class="text-secondary" style="font-size:12px;">(live fallback captures its audio when playing)</span> <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="BackgroundMusic plugin integration: when installed and playing, its audio is part of FPP\'s live output captured by the live fallback via PipeWire/Pulse."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                if (d.afterhours_installed) html += '<tr><td style="padding:4px;"><b>AfterHours:</b></td><td style="padding:4px;"><span class="text-success">installed</span>' + (d.afterhours_responding ? ' <span class="text-secondary">responding</span>' : ' <span class="text-warning">not responding</span>') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="AfterHours plugin integration: detected for status display; the live fallback streams FPP\'s audio output."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html += '<tr><td style="padding:4px;"><b>Stream URL:</b></td><td style="padding:4px;"><code>api/plugin/fpp-ListenLive/stream</code> <a href="api/plugin/fpp-ListenLive/stream" target="_blank">Test</a> <span class="text-secondary" style="font-size:12px;">— live fallback (best-effort capture of FPP output)</span> <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Live fallback endpoint: GET api/plugin/fpp-ListenLive/stream returns audio/mpeg captured from the configured FPP capture source. Exact sync instead fetches PCM chunks from /media. Open Test in a new tab to try directly."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html += '</table>';
                $('#ll_status_table').html(html);
                if (typeof SetupToolTips === 'function') SetupToolTips();

                // diagnostics — include PipeWire and background plugins
                var html2 = '<table class="fppTable" style="width:100%;">';
                html2 += '<tr><td style="padding:4px;"><b>FFmpeg:</b></td><td style="padding:4px;">' + (det.ffmpeg ? '<span class="text-success">Found</span> (' + escHtml(det.ffmpeg_path)+ (det.ffmpeg_pipewire ? ', pipewire' : '') +')' : '<span class="text-danger">Missing</span>') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Whether FFmpeg binary was found and its path. Required for live capture and for exact-sync PCM chunk transcodes."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html2 += '<tr><td style="padding:4px;"><b>PipeWire:</b></td><td style="padding:4px;">' + (det.pipewire ? '<span class="text-success">Yes</span>' : '<span class="text-secondary">No</span>') + (det.pipewire_sources && det.pipewire_sources.length ? ' — ' + escHtml(det.pipewire_sources.slice(0,2).join(', ')) : '') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="PipeWire availability on FPP 10. Used for live fallback capture; Auto prefers fpp_group_default.monitor. Lists detected monitor sources."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html2 += '<tr><td style="padding:4px;"><b>PulseAudio:</b></td><td style="padding:4px;">' + (det.pulse ? '<span class="text-success">Yes</span>' : '<span class="text-secondary">No</span>') + (det.pulse_sources && det.pulse_sources.length ? ' — ' + escHtml(det.pulse_sources.slice(0,2).join(', ')) : '') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="PulseAudio (pipewire-pulse compatibility) availability and detected sources. Auto mode uses monitor/loopback sources only."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html2 += '<tr><td style="padding:4px;"><b>ALSA:</b></td><td style="padding:4px;">' + (det.alsa ? '<span class="text-success">Yes</span>' : '<span class="text-secondary">No</span>') + (det.alsa_devices && det.alsa_devices.length ? ' — ' + escHtml(det.alsa_devices.slice(0,2).join(', ')) : '') + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="ALSA availability and devices (default, hw:0,0 etc). Auto mode uses ALSA loopback only; explicit ALSA selection may target a physical input."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                if (d.fallback_media) {
                    var fm = d.fallback_media;
                    html2 += '<tr><td style="padding:4px;"><b>Detected media (display only):</b></td><td style="padding:4px;">' + escHtml(fieldText(fm.type) + ': ' + fieldText(fm.media)) + (fm.path ? ' <span class="text-success">(found)</span>' : (fm.streamUrl ? ' <span class="text-success">(stream URL)</span>' : ' <span class="text-danger">(not found)</span>')) + ' <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Detected media from FPP status, BackgroundMusic, or AfterHours. Display/diagnostics only: exact sync plays FPP\'s current media file when available, and the live fallback captures FPP\'s audio output."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                }
                if (d.background_status) html2 += '<tr><td style="padding:4px;"><b>BackgroundMusic:</b></td><td style="padding:4px;"><span class="text-success">Plugin responding</span> <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Whether BackgroundMusic plugin responded to status check (/api/plugin/fpp-plugin-BackgroundMusic/status)."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                if (d.afterhours_status) html2 += '<tr><td style="padding:4px;"><b>AfterHours:</b></td><td style="padding:4px;"><span class="text-success">Plugin responding</span> <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-title="Whether AfterHours plugin responded to status check."><img src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span></td></tr>';
                html2 += '</table>';
                $('#ll_diag_table').html(html2);
                if (typeof SetupToolTips === 'function') SetupToolTips();
            },
            error: function() {
                $('#ll_status_table').html('<span class="text-danger">Could not reach plugin API</span>');
                $('#ll_diag_table').html('<span class="text-danger">Could not reach API</span>');
            }
        });
    }
};
function escHtml(s){ if(s==null) return ''; return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
function fieldText(v){
    if (v == null || v === '') return '—';
    if (typeof v === 'string' || typeof v === 'number' || typeof v === 'boolean') return String(v);
    if (Array.isArray(v)) return v.join(', ');
    if (typeof v === 'object') {
        if (typeof v.name === 'string' && v.name !== '') return v.name;
        if (typeof v.playlist === 'string' && v.playlist !== '') return v.playlist;
        return '—';
    }
    return String(v);
}
$(document).ready(function(){ llStatus.refresh(); setInterval(llStatus.refresh, 5000); });
</script>

<?php include __DIR__ . '/footer.inc'; ?>

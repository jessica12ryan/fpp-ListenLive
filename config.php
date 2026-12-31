<?php
/**
 * #############################################################
 * ## Listen Live Plugin for FPP (fpp-ListenLive)             ##
 * ## Author: jessica12ryan                                   ##
 * ## URL: https://github.com/jessica12ryan/fpp-ListenLive    ##
 * #############################################################
 * ## config.php                                              ##
 * #############################################################
 */
$llPluginDir = __DIR__;
require_once $llPluginDir . '/ui_settings.php';
$llSettings = fppListenLiveUISettings();
// Do NOT overwrite FPP global $settings — keep it for UI level detection
// Tabs.inc will read $GLOBALS['settings']['uiLevel'] correctly
$_fppUiLevel = (int)($GLOBALS['settings']['uiLevel'] ?? 0);
if ($_fppUiLevel === 0 && isset($settings['uiLevel'])) {
    $_fppUiLevel = (int)$settings['uiLevel'];
}
$uiLevel = $_fppUiLevel;
$showLogsTab = $uiLevel >= 1;
$showDevTab = $uiLevel >= 3;
?>
<style>
#ll_test_result { max-width: 100%; overflow-x: auto; }
#ll_test_result table { width: 100% !important; max-width: 100%; table-layout: fixed; }
#ll_test_result td { overflow-wrap: anywhere; word-break: break-word; }
@media only screen and (max-width: 600px) {
    fieldset { padding: 5px !important; }
    table { width: 100% !important; max-width: 100%; table-layout: fixed; word-wrap: break-word; overflow-wrap: anywhere; }
    td { display: block; width: 100% !important; box-sizing: border-box; overflow-wrap: anywhere; }
    #ll_test_result td { display: block; width: 100% !important; }
    input[type="text"], select { width: 100% !important; max-width: 100%; box-sizing: border-box; }
    input.buttons { width: 100%; margin-bottom: 4px; box-sizing: border-box; }
    code { overflow-wrap: anywhere; word-break: break-word; }
}
</style>

<?php include __DIR__ . '/tabs.inc'; ?>

<div style="margin:0 auto;">
    <fieldset class="border p-3">
        <legend>Listen Live — Configuration</legend>
        <div class="p-3">
            <table>
                <tr>
                    <td style="padding: 4px;"><b>Enable Live Streaming:</b></td>
                    <td style="padding: 4px;">
                        <input type="checkbox" id="ll_enabled" <?php echo !empty($llSettings['enabled']) ? 'checked' : ''; ?>>
                        <span id="ll_enabled_tip" data-bs-toggle="tooltip" data-bs-html="true" data-bs-placement="auto" data-bs-title="When enabled, Exact sync plays FPP's current media file via api/plugin/fpp-ListenLive/media, and the best-effort live fallback captures FPP's audio output via api/plugin/fpp-ListenLive/stream as audio/mpeg. When disabled, both endpoints return HTTP 503 Service Unavailable and the player shows &quot;Listen Live is disabled.&quot;"><img id="ll_enabled_img" src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span>
                    </td>
                </tr>
                <tr>
                    <td style="padding: 4px;"><b>Audio Source:</b></td>
                    <td style="padding: 4px;">
                        <select id="ll_source">
                            <option value="auto" <?php echo ($llSettings['source']==='auto'?'selected':''); ?>>Auto (monitors/loopbacks only)</option>
                            <option value="pulse" <?php echo ($llSettings['source']==='pulse'?'selected':''); ?>>PulseAudio (monitors or explicit source)</option>
                            <option value="alsa" <?php echo ($llSettings['source']==='alsa'?'selected':''); ?>>ALSA (loopback or explicit device)</option>
                        </select>
                        <span id="ll_source_tip" data-bs-toggle="tooltip" data-bs-html="true" data-bs-placement="auto" data-bs-title="How FPP&#39;s live fallback captures audio. Exact sync instead plays media files from FPP&#39;s media tree directly. Auto (recommended) uses only monitor/loopback sources — an exact copy of what the audience hears, including sequences, media and effects. Explicit PulseAudio or ALSA modes use the device entered below; that device may be a physical microphone or line-in input."><img id="ll_source_img" src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span>
                        <div class="text-warning" style="font-size:12px; margin-top:4px;">Warning: explicit PulseAudio/ALSA device selections can capture a physical microphone or line-in input. Auto mode uses monitors/loopbacks only.</div>
                    </td>
                </tr>
                <tr id="row_pulse" style="<?php echo $llSettings['source']==='alsa' ? 'display:none;' : ''; ?>">
                    <td style="padding: 4px;"><b>Pulse Source:</b></td>
                    <td style="padding: 4px;">
                        <input type="text" id="ll_pulse_source" size="30" value="<?php echo htmlspecialchars($llSettings['pulse_source'] ?? 'auto'); ?>" placeholder="auto">
                        <span id="ll_pulse_source_tip" data-bs-toggle="tooltip" data-bs-html="true" data-bs-placement="auto" data-bs-title="PipeWire/PulseAudio source to capture. &quot;auto&quot; with Auto mode selects only monitor/loopback sources (prefers fpp_group_default.monitor on FPP 10). Entering a specific source name here with PulseAudio mode selects that source explicitly and may capture a physical microphone or line input. Save validates an explicit name against the sources detected on this host; use a source from Diagnostics. Detected sources are listed below."><img id="ll_pulse_source_img" src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span>
                        <div id="ll_pulse_list" class="text-secondary" style="font-size:12px; margin-top:4px;"></div>
                    </td>
                </tr>
                <tr id="row_alsa" style="<?php echo $llSettings['source']==='pulse' ? 'display:none;' : ''; ?>">
                    <td style="padding: 4px;"><b>ALSA Device:</b></td>
                    <td style="padding: 4px;">
                        <input type="text" id="ll_alsa_device" size="30" value="<?php echo htmlspecialchars($llSettings['alsa_device'] ?? 'default'); ?>" placeholder="default">
                        <span id="ll_alsa_device_tip" data-bs-toggle="tooltip" data-bs-html="true" data-bs-placement="auto" data-bs-title="ALSA capture device. Auto mode uses ALSA loopback only (hw:Loopback,1,0). Choosing ALSA as the source makes this an explicit device selection — default, hw:0,0, plughw:0,0, etc. — which may be a physical microphone or line input. Save validates an explicit device against the devices detected on this host; default stays valid even if detection fails. Detected devices are listed below."><img id="ll_alsa_device_img" src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span>
                        <div id="ll_alsa_list" class="text-secondary" style="font-size:12px; margin-top:4px;"></div>
                    </td>
                </tr>
                <tr>
                    <td style="padding: 4px;"><b>Bitrate:</b></td>
                    <td style="padding: 4px;">
                        <select id="ll_bitrate">
                            <?php foreach (['64k','96k','128k','160k','192k','256k','320k'] as $br): ?>
                            <option value="<?php echo $br; ?>" <?php echo ($llSettings['bitrate']===$br?'selected':''); ?>><?php echo $br; ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span id="ll_bitrate_tip" data-bs-toggle="tooltip" data-bs-html="true" data-bs-placement="auto" data-bs-title="MP3 encoding bitrate for the live stream. Higher = better quality but more CPU and bandwidth. 128k is recommended; 64k/96k reduce CPU. The exact Web Audio path uses raw PCM and ignores this setting."><img id="ll_bitrate_img" src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span>
                    </td>
                </tr>
                <tr>
                    <td style="padding: 4px;"><b>Sample Rate:</b></td>
                    <td style="padding: 4px;">
                        <select id="ll_samplerate">
                            <option value="44100" <?php echo ($llSettings['sample_rate']==44100?'selected':''); ?>>44100 Hz (CD)</option>
                            <option value="48000" <?php echo ($llSettings['sample_rate']==48000?'selected':''); ?>>48000 Hz</option>
                            <option value="32000" <?php echo ($llSettings['sample_rate']==32000?'selected':''); ?>>32000 Hz</option>
                            <option value="22050" <?php echo ($llSettings['sample_rate']==22050?'selected':''); ?>>22050 Hz (low)</option>
                        </select>
                        <span id="ll_samplerate_tip" data-bs-toggle="tooltip" data-bs-html="true" data-bs-placement="auto" data-bs-title="Audio sample rate. 44100 Hz (CD quality) is recommended and matches most show media. Use 48000 Hz if your media is 48 kHz, or 22050 Hz for low-bandwidth."><img id="ll_samplerate_img" src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span>
                    </td>
                </tr>
                <tr>
                    <td style="padding: 4px;"><b>Channels:</b></td>
                    <td style="padding: 4px;">
                        <select id="ll_channels">
                            <option value="2" <?php echo ($llSettings['channels']==2?'selected':''); ?>>Stereo (2)</option>
                            <option value="1" <?php echo ($llSettings['channels']==1?'selected':''); ?>>Mono (1)</option>
                        </select>
                        <span id="ll_channels_tip" data-bs-toggle="tooltip" data-bs-html="true" data-bs-placement="auto" data-bs-title="Number of audio channels. Stereo (2) preserves left/right. Mono (1) halves bandwidth and is fine for voice announcements."><img id="ll_channels_img" src="images/redesign/help-icon.svg" class="icon-help" alt="help"></span>
                    </td>
                </tr>
                <tr>
                    <td style="padding: 4px;"></td>
                    <td style="padding: 4px;">
                        <input type="button" class="buttons" value="Save Settings" onclick="llConfig.save();">
                        <input type="button" class="buttons" value="Test Capture" onclick="llConfig.test();">
                        <span id="ll_save_result" style="margin-left:8px;"></span>
                    </td>
                </tr>
                <tr>
                    <td></td>
                    <td><div id="ll_test_result" style="margin-top:4px;"></div></td>
                </tr>
            </table>
        </div>
    </fieldset>

    <br />

    <fieldset class="border p-3">
        <legend>How Audio Capture Works</legend>
        <div class="p-3">
            <p><b>Exact sync</b> (primary) fetches raw PCM blocks from FPP's media tree and is frame-locked to MultiSync. If blocks fail repeatedly, the player falls back to the best-effort live MP3 stream, which captures FPP's audio output using the selected source:</p>
            <ul>
                <li><b>Auto (recommended):</b> captures only monitor/loopback sources. On FPP 10 with PipeWire this prefers <code>fpp_group_default.monitor</code> — an exact copy of what the audience hears, including sequences + media + effects.</li>
                <li><b>PulseAudio:</b> in Auto mode uses Pulse monitor/loopback sources only. Explicit Pulse mode honors the source entered above and may target a physical microphone or line input.</li>
                <li><b>ALSA:</b> in Auto mode uses only an ALSA loopback device (<code>snd-aloop</code>). Explicit ALSA mode uses the selected device, which may be a physical microphone or line input.</li>
            </ul>
            <p class="text-secondary" style="font-size:13px;">
                The live fallback is served as <code>audio/mpeg</code> at <code>api/plugin/fpp-ListenLive/stream</code> and played with a standard HTML5 &lt;audio&gt; element — no extra ports or Icecast server required. Up to 4 active listeners are allowed globally; each browser page uses one slot shared by its exact-sync <code>/media</code> chunks and <code>/stream</code> fallback (released on pause/stop/page close or after a short inactivity lease). Direct clients such as VLC without a listener ID use one per-request slot.
                For best results, keep the browser tab on the same LAN as FPP. The exact path adds ~0.5 s of audible latency; the live fallback has unmeasured browser/network buffering. Volatile runtime state lives in RAM (<code>/dev/shm/fpp-listenlive-&lt;uid&gt;</code>) rather than on the SD card, and audio is never stored on disk.
            </p>
        </div>
    </fieldset>

    <br />

    <fieldset class="border p-3">
        <legend>Quick Links</legend>
        <div class="p-3">
            <a href="plugin.php?plugin=fpp-ListenLive&page=listen.php" class="buttons">▶ Go to Listen Live</a>
            <a href="plugin.php?plugin=fpp-ListenLive&page=status.php" class="buttons">View Status</a>
        </div>
    </fieldset>
</div>

<script>
var llConfig = {
    save: function() {
        var data = {
            enabled: $('#ll_enabled').is(':checked') ? 1 : 0,
            source: $('#ll_source').val(),
            bitrate: $('#ll_bitrate').val(),
            sample_rate: parseInt($('#ll_samplerate').val(), 10),
            channels: parseInt($('#ll_channels').val(), 10),
            alsa_device: $('#ll_alsa_device').val() || 'default',
            pulse_source: $('#ll_pulse_source').val() || 'auto'
        };
        $('#ll_save_result').html('<span class="text-warning">Saving...</span>');
        $.ajax({
            url: 'api/plugin/fpp-ListenLive/save',
            type: 'POST',
            contentType: 'application/json',
            data: JSON.stringify(data),
            dataType: 'json',
            success: function(resp) {
                if (resp.success) {
                    $('#ll_save_result').html('<span class="text-success">Saved!</span>');
                    $.jGrowl('Settings saved', { themeState: 'success' });
                } else {
                    $('#ll_save_result').html('<span class="text-danger">' + (resp.error || 'Failed') + '</span>');
                }
            },
            error: function(xhr) {
                var msg = 'Could not save';
                try { var r = JSON.parse(xhr.responseText); if (r.error) msg = r.error; } catch(e){}
                $('#ll_save_result').html('<span class="text-danger">' + msg + '</span>');
            }
        });
    },
    test: function() {
        $('#ll_test_result').html('<span class="text-warning">Testing audio capture (this may take a few seconds)...</span>');
        $.ajax({
            url: 'api/plugin/fpp-ListenLive/test',
            type: 'POST',
            contentType: 'application/json',
            data: '{}',
            dataType: 'json',
            success: function(d) {
                var html = '<table class="fppTable" style="width:auto;">';
                if (d.results) {
                    for (var i=0;i<d.results.length;i++) {
                        var r=d.results[i];
                        html += '<tr><td>' + escHtml(r.check) + '</td><td>' + (r.ok ? '<span class="text-success">&#10003;</span>' : '<span class="text-danger">&#10007;</span>') + (r.detail ? ' <span class="text-secondary">(' + escHtml(r.detail) + ')</span>' : '') + '</td></tr>';
                    }
                }
                html += '</table>';
                if (d.success) html = '<span class="text-success"><b>All checks passed.</b></span><br>' + html;
                else html = '<span class="text-warning"><b>Some checks failed — see details.</b></span><br>' + html;
                $('#ll_test_result').html(html);
            },
            error: function() { $('#ll_test_result').html('<span class="text-danger">Test failed: could not reach API</span>'); }
        });
    },
    refreshSources: function() {
        $.ajax({
            url: 'api/plugin/fpp-ListenLive/diagnostics?refresh=1',
            type: 'GET',
            dataType: 'json',
            success: function(d) {
                var det = d.detection || {};
                if (det.pulse_sources && det.pulse_sources.length) {
                    $('#ll_pulse_list').html('Detected Pulse sources: ' + escHtml(det.pulse_sources.join(', ')));
                } else {
                    $('#ll_pulse_list').html('No Pulse sources detected — is PulseAudio running?');
                }
                if (det.alsa_devices && det.alsa_devices.length) {
                    $('#ll_alsa_list').html('Detected ALSA devices: ' + escHtml(det.alsa_devices.slice(0,4).join(', ')));
                }
            }
        });
    }
};

function escHtml(s){ if(s==null) return ''; return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

$(document).ready(function(){
    $('#ll_source').on('change', function(){
        var v=$(this).val();
        $('#row_pulse').toggle(v !== 'alsa');
        $('#row_alsa').toggle(v !== 'pulse');
    });
    llConfig.refreshSources();
    if (typeof SetupToolTips === 'function') SetupToolTips();
});
</script>

<?php include __DIR__ . '/footer.inc'; ?>

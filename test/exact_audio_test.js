#!/usr/bin/env node
/*
 * Host regression test for the Web Audio block slicer.
 * Extracts scheduleBlock() from listen.php and runs it with stubbed AudioContext
 * objects. Catches unbound `this`, NaN buffer lengths and non-contiguous chunks.
 */
'use strict';
const fs = require('fs');
const path = require('path');

const root = path.dirname(__dirname);
const php = fs.readFileSync(path.join(root, 'listen.php'), 'utf8');
const marker = '    scheduleBlock: function(pcm, sr, ch, baseWhen, baseSeek) {';
const start = php.indexOf(marker);
if (start < 0) { console.error('exact_audio_test: scheduleBlock not found'); process.exit(1); }
const endMarker = '\n    // First block (or recovery from an empty queue)';
const end = php.indexOf(endMarker, start);
if (end < 0) { console.error('exact_audio_test: scheduleBlock end not found'); process.exit(1); }
let method = php.slice(start, end).trim();
if (method.endsWith(',')) method = method.slice(0, -1);

const engine = eval('({' + method + '})');
const frames = 4 * 44100;
const pcm = new Int16Array(frames * 2);
for (let i = 0; i < pcm.length; i++) pcm[i] = Math.sin(i / 100) * 30000;

engine.ctx = {
  currentTime: 9,
  destination: {},
  createBuffer(ch, len, sr) {
    if (!Number.isInteger(len) || len <= 0) throw new Error('bad buffer length ' + len);
    const data = [];
    for (let c = 0; c < ch; c++) data.push(new Float32Array(len));
    return { getChannelData: (c) => data[c] };
  },
  createBufferSource() { return { connect() {}, start(w) { if (!isFinite(w)) throw new Error('bad start ' + w); } }; },
  createGain() { return { gain: { value: 1 }, connect() {} }; }
};
engine.gain = null;
engine.scheduled = [];
engine.late = 0;
engine.nextSeek = -1;
engine.nextWhen = -1;
engine.chunkSeconds = 0.5;
engine.armAudible = function () {};

const ok = engine.scheduleBlock(pcm, 44100, 2, 10, 10);
if (!ok) fail('scheduleBlock returned false');
if (engine.scheduled.length !== 8) fail('expected 8 slices, got ' + engine.scheduled.length);
let cursorWhen = 10;
let cursorSeek = 10;
for (const s of engine.scheduled) {
  if (!isFinite(s.when) || !isFinite(s.end) || !isFinite(s.seek)) fail('non-finite slice: ' + JSON.stringify(s));
  if (Math.abs(s.when - cursorWhen) > 0.001) fail('gap before slice at ' + s.when);
  if (Math.abs(s.seek - cursorSeek) > 0.001) fail('content gap before slice at ' + s.seek);
  if (Math.abs((s.end - s.when) - 0.5) > 0.001) fail('bad slice length ' + (s.end - s.when));
  cursorWhen = s.end;
  cursorSeek = s.seek + (s.end - s.when);
}
if (Math.abs(engine.nextWhen - cursorWhen) > 0.001) fail('nextWhen not contiguous');
if (Math.abs(engine.nextSeek - cursorSeek) > 0.001) fail('nextSeek not contiguous');

// A block that arrives after the next slice deadline drops only the stale
// slices instead of scheduling audio in the past.
engine.ctx.currentTime = 10.2;
engine.scheduled = [];
engine.late = 0;
engine.nextSeek = -1;
engine.nextWhen = 0;
if (!engine.scheduleBlock(pcm, 44100, 2, 10, 10)) fail('late scheduleBlock returned false');
if (engine.late !== 1) fail('expected exactly one skipped late slice, got ' + engine.late);
if (engine.scheduled.length !== 7) fail('expected 7 future slices, got ' + engine.scheduled.length);
if (Math.abs(engine.scheduled[0].when - 10.5) > 0.001) fail('first future slice should start at 10.5');
if (Math.abs(engine.nextSeek - 14) > 0.001) fail('late slice still advances content cursor');

// A positive short tail block (under the old 256-frame floor) is valid audio;
// only a truly empty buffer is an error.
engine.ctx.currentTime = 0;
engine.scheduled = [];
engine.late = 0;
engine.nextSeek = -1;
engine.nextWhen = 0;
const shortTail = new Int16Array(100 * 2);
if (!engine.scheduleBlock(shortTail, 44100, 2, 1, 0)) fail('short positive tail was rejected');
if (engine.scheduled.length !== 1) fail('short positive tail did not schedule one slice');
let emptyThrew = false;
try { engine.scheduleBlock(new Int16Array(0), 44100, 2, 1, 0); }
catch (e) { emptyThrew = /empty PCM chunk/.test(e.message); }
if (!emptyThrew) fail('zero-length PCM block did not raise empty PCM chunk');

// Decoded tails often end before ffprobe duration: empty/short near-end blocks
// are clean EOF, while an empty mid-song block remains a real failure.
{
  const detectTailEnd = extractMethod('    detectTailEnd: function(seek, want, duration, res, sr, ch) {').detectTailEnd;
  const empty204 = detectTailEnd(4.99, 0.03, 5.0, { empty: true, duration: 5.0 }, 44100, 2);
  if (empty204 !== 5.0) fail('204 tail was not classified as EOF');
  const empty200 = detectTailEnd(4.98, 0.05, 5.0, { buf: new ArrayBuffer(0) }, 44100, 2);
  if (Math.abs(empty200 - 4.98) > 0.001) fail('empty 200 tail was not classified as EOF');
  const shortActual = new Int16Array(Math.floor(0.88 * 44100) * 2).buffer;
  const shortEnd = detectTailEnd(4.0, 1.03, 5.0, { buf: shortActual }, 44100, 2);
  if (Math.abs(shortEnd - 4.88) > 0.01) fail('short final block end was ' + shortEnd);
  const midEmpty = detectTailEnd(1.0, 4.0, 30.0, { buf: new ArrayBuffer(0) }, 44100, 2);
  if (midEmpty !== -1) fail('empty mid-song block must still fail');
  const fullTail = new Int16Array(Math.floor(1.03 * 44100) * 2).buffer;
  const fullEnd = detectTailEnd(4.0, 1.03, 5.0, { buf: fullTail }, 44100, 2);
  if (fullEnd !== -1) fail('full-length final block must schedule normally');
}

// Fallback must revive the native stream. The bridge is no longer suspended,
// so resumeNative() may not be gated on a flag that is never set true.
const rnMarker = '    resumeNative: function() {';
const rnStart = php.indexOf(rnMarker);
if (rnStart < 0) fail('resumeNative not found');
const rnEndMarker = '\n    },';
const rnEnd = php.indexOf(rnEndMarker, rnStart);
if (rnEnd < 0) fail('resumeNative end not found');
let rnMethod = php.slice(rnStart, rnEnd + rnEndMarker.length).trim();
if (rnMethod.endsWith(',')) rnMethod = rnMethod.slice(0, -1);
const player = eval('({' + rnMethod + '})');
player.audio = {
  muted: true,
  paused: true,
  src: '',
  load() { this.loaded = true; },
  play() { this.played = true; return Promise.resolve(); }
};
player.isPlaying = true;
player.reconnectAttempts = 3;
player.unparkNativeAudio = function () { this.unparked = true; };
player.updateNativePlayerVisibility = function () { this.visibilityUpdated = true; };
player.buildUrl = () => 'stream?t=123';
global.llPlayer = player;
player.resumeNative();
if (player.audio.src !== 'stream?t=123') fail('resumeNative did not set a fresh cache-busted src');
if (!player.audio.loaded) fail('resumeNative did not reload the native element');
if (!player.audio.played) fail('resumeNative did not start playback');
if (player.reconnectAttempts !== 0) fail('resumeNative did not reset reconnect attempts');
if (!player.unparked) fail('resumeNative did not unpark the native element');
if (!player.visibilityUpdated) fail('resumeNative did not update native visibility');

function extractMethod(marker) {
  const start = php.indexOf(marker);
  if (start < 0) fail('missing method: ' + marker.trim());
  const endMarker = '\n    },';
  const end = php.indexOf(endMarker, start);
  if (end < 0) fail('unterminated method: ' + marker.trim());
  let method = php.slice(start, end + endMarker.length).trim();
  if (method.endsWith(',')) method = method.slice(0, -1);
  return eval('({' + method + '})');
}

// Exact Web Audio is primary: /stream is only a bridge, so native stream
// errors (503 JSON => NotSupportedError / media error 4) must be ignored
// while exact is selected and has not fallen back.
const exactPrimary = extractMethod('    exactAudioPrimary: function() {');
const nativeBridge = extractMethod('    nativeIsBridge: function() {');
const nativeError = extractMethod('    handleNativeStreamError: function(e) {');
const uiPlayer = Object.assign({}, exactPrimary, nativeBridge, nativeError);
global.llPlayer = uiPlayer;
global.llExactAudio = { useAudio: true, fallbackActive: false };
uiPlayer.isPlaying = true;
uiPlayer.ignoringStreamErrors = false;
let handledPlayErrors = 0;
uiPlayer.handlePlayError = function () { handledPlayErrors++; };
const origWarn = console.warn;
console.warn = function () {};
if (!uiPlayer.exactAudioPrimary()) fail('exact audio should be primary by default');
if (!uiPlayer.nativeIsBridge()) fail('native stream must be a bridge while exact is primary, even before active is set');
uiPlayer.handleNativeStreamError({ name: 'NotSupportedError', message: 'The operation is not supported.' });
if (handledPlayErrors !== 0) fail('native 503 error surfaced while exact primary');
global.llExactAudio.fallbackActive = true;
if (uiPlayer.exactAudioPrimary()) fail('exact audio should not be primary after fallback');
if (uiPlayer.nativeIsBridge()) fail('native stream must surface errors after exact fallback');
uiPlayer.handleNativeStreamError({ name: 'NotSupportedError', message: 'The operation is not supported.' });
if (handledPlayErrors !== 1) fail('native stream failure did not surface after exact fallback');
global.llExactAudio.fallbackActive = false;
global.llExactAudio.useAudio = false;
uiPlayer.handleNativeStreamError({ name: 'NotSupportedError', message: 'The operation is not supported.' });
if (handledPlayErrors !== 2) fail('native stream failure did not surface when exact is disabled');
console.warn = origWarn;


// Mute is user intent only; exact/native arbitration parks the hidden native
// element instead of setting audio.muted. Auto-start must stay unmuted.
{
  const syncMute = extractMethod('    syncNativeMute: function() {');
  const visibility = extractMethod('    updateNativePlayerVisibility: function() {');
  const owns = extractMethod('    exactOwnsOutput: function() {');
  const classes = { add() {}, remove() {} };
  const audio = { muted: false, volume: 0.8, paused: false, pause() { this.paused = true; }, classList: classes };
  let parked = 0, unparked = 0;
  global.document = { getElementById: (id) => id === 'll_vol' ? { value: '80' } : null };
  global.llExactAudio = { useAudio: true, fallbackActive: false, blocked: false, active: true, audible: true,
                          ctx: { state: 'running' }, gain: { applyGain() {} } };
  const p = Object.assign({}, owns, visibility, syncMute, {
    isPlaying: true, isMuted: false, audio: audio,
    parkNativeAudio() { parked++; audio.pause(); },
    unparkNativeAudio() { unparked++; }
  });
  global.llPlayer = p;
  p.syncNativeMute();
  if (audio.muted) fail('auto-start exact audio muted the native element');
  if (parked !== 1 || !audio.paused) fail('exact own output did not park the native bridge');
  p.isMuted = true;
  p.syncNativeMute();
  if (!audio.muted) fail('explicit user mute did not mute native audio');
  p.isMuted = false;
  global.llExactAudio.ctx.state = 'suspended';
  p.syncNativeMute();
  if (audio.muted) fail('unmute stayed muted while exact context was suspended');
  if (unparked === 0) fail('suspended exact context did not unpark native audio');
  if (!audio.classList) fail('visibility helper lost the audio classList');
}

// The visible native controls belong only to native playback; exact Web Audio
// hides them, while fallback/blocked/native modes show them.
{
  const visibility = extractMethod('    updateNativePlayerVisibility: function() {');
  let added = 0, removed = 0;
  const a = { classList: { add() { added++; }, remove() { removed++; } } };
  global.llPlayer = Object.assign({}, visibility, { audio: a });
  global.llExactAudio = { useAudio: true, fallbackActive: false, blocked: false };
  llPlayer.updateNativePlayerVisibility();
  if (added !== 1 || removed !== 0) fail('native controls were not hidden while exact owned output');
  global.llExactAudio.fallbackActive = true;
  llPlayer.updateNativePlayerVisibility();
  if (removed !== 1) fail('native controls were not shown in fallback mode');
  global.llExactAudio.fallbackActive = false;
  global.llExactAudio.blocked = true;
  llPlayer.updateNativePlayerVisibility();
  if (removed !== 2) fail('native controls were not shown when AudioContext was blocked');
  global.llExactAudio.useAudio = false;
  llPlayer.updateNativePlayerVisibility();
  if (removed !== 3) fail('native controls were not shown when exact sync was disabled');
}

// armAudible must not claim audible output or mute/park native when the
// context is still suspended or becomes suspended before the first slice.
{
  const arm = extractMethod('    armAudible: function(firstWhen) {');
  const realSetTimeout = global.setTimeout;
  let scheduledFn = null;
  global.setTimeout = function (fn) { scheduledFn = fn; return 0; };
  let live = 0, blocked = 0;
  global.llPlayer = { syncNativeMute() {}, markLive() { live++; } };
  const e = Object.assign({}, arm, {
    audible: false, generation: 1, ctx: { state: 'running', currentTime: 0 },
    blockExact() { blocked++; }
  });
  e.armAudible(0.5);
  e.ctx.state = 'suspended';
  scheduledFn();
  global.setTimeout = realSetTimeout;
  if (e.audible || live !== 0) fail('suspended AudioContext was marked audible');
  if (blocked !== 1) fail('suspended AudioContext did not enter blocked state');
}

// The first exact block must not request past EOF when waiting for a repeat.
{
  const primeFill = extractMethod('    primeFill: function() {');
  const markMediaEnded = extractMethod('    markMediaEnded: function(endSeek) {');
  const resetMediaEnd = extractMethod('    resetMediaEnd: function() {');
  const detectTailEnd = extractMethod('    detectTailEnd: function(seek, want, duration, res, sr, ch) {');
  let requestCalls = 0;
  global.llMasterClock = { masterNow: () => 29.99 };
  const pe = Object.assign({}, primeFill, markMediaEnded, resetMediaEnd, detectTailEnd, {
    active: true,
    ctx: { state: 'running', currentTime: 0, resume() {} },
    anchored: true,
    fallbackActive: false,
    fetching: 0,
    generation: 1,
    mediaEnded: false,
    effectiveEnd: -1,
    lastSync: { media: 'eof.mp3', duration: 30, has_duration: true, master_seconds: 29.5 },
    targetLatency: 0.5,
    blockSeconds: 4,
    needPrime: true,
    fill() {},
    status() {},
    requestBlock() { requestCalls++; return Promise.resolve(); }
  });
  pe.primeFill();
  if (requestCalls !== 0) fail('primeFill requested /media past EOF');
  if (!pe.mediaEnded) fail('primeFill EOF guard did not mark end of media');
}

// FPP pause is a distinct transport state: stop scheduled exact audio and
// report paused rather than treating a pause as end-of-show.
{
  const onSync = extractMethod('    onSync: function(d) {');
  let cleared = 0;
  let statusText = '';
  let muteSync = 0;
  global.llMasterClock = { masterNow: () => 1, jumpEpoch: 0 };
  global.llPlayer = { syncNativeMute() { muteSync++; }, markTrackChange() {} };
  const os = Object.assign({}, onSync, {
    pendingCutover: false,
    transitionUntil: 0,
    anchored: true,
    audible: true,
    idleCount: 0,
    lastSync: null,
    clearQueue(fade) { cleared++; },
    status(s) { statusText = s; }
  });
  os.onSync({ media: 'song.mp3', transport: { available: true, paused: true, playing: false } });
  if (cleared !== 1) fail('paused transport did not clear scheduled exact chunks');
  if (os.audible) fail('paused transport left exact audio marked audible');
  if (statusText !== 'paused') fail('paused transport status was ' + statusText);
  if (muteSync === 0) fail('paused transport did not resync native mute');
}

// requestBlock must reject on timeout (bounded failure, never a hung fetch).
(async function () {
  const requestBlock = extractMethod('    requestBlock: function(gen, url, timeoutMs) {');
  global.window = { AbortController: global.AbortController };
  const rb = Object.assign({}, requestBlock, {
    fallbackActive: false,
    fetchController: null,
    abortFetch() { if (this.fetchController) { try { this.fetchController.abort(); } catch (e) {} this.fetchController = null; } }
  });
  global.fetch = function (url, opts) {
    return new Promise(function (resolve, reject) {
      if (opts && opts.signal) {
        opts.signal.addEventListener('abort', function () {
          const e = new Error('aborted'); e.name = 'AbortError'; reject(e);
        });
      }
    });
  };
  let timedOut = false;
  try { await rb.requestBlock(1, 'media?x', 25); }
  catch (e) { timedOut = /timeout/.test(e.message); }
  if (!timedOut) fail('requestBlock did not reject with a timeout');

  global.fetch = function () {
    return Promise.resolve({ status: 204, headers: { get: () => '12.500' } });
  };
  const empty = await rb.requestBlock(1, 'media?x', 100);
  if (!empty.empty || empty.duration !== 12.5) fail('requestBlock did not surface EOF 204 duration');

  global.fetch = function () {
    return Promise.resolve({
      ok: true, status: 200,
      headers: {
        get: function (h) {
          if (h === 'X-Sample-Rate') return '44100';
          if (h === 'X-Channels') return '2';
          if (h === 'X-Media-Duration') return '5.250';
          return null;
        }
      },
      arrayBuffer: () => Promise.resolve(new ArrayBuffer(0))
    });
  };
  const pcmBlock = await rb.requestBlock(1, 'media?x', 100);
  if (pcmBlock.duration !== 5.25 || pcmBlock.info.ch !== 2) {
    fail('requestBlock did not surface X-Media-Duration on a PCM 200 response');
  }

  global.fetch = function () {
    return Promise.resolve({
      ok: false, status: 503,
      text: () => Promise.resolve('{"success":false,"error":"Too many active Listen Live listeners"}')
    });
  };
  let serverError = '';
  try { await rb.requestBlock(1, 'media?x', 100); }
  catch (e) { serverError = e.message; }
  if (!/Too many active/.test(serverError)) fail('requestBlock did not preserve server error detail');

  // A short final PCM block must not be treated as a failed chunk, must not
  // clear queued audio, and must stop further requests for this track.
  {
    const fill = extractMethod('    fill: function() {');
    const markMediaEnded = extractMethod('    markMediaEnded: function(endSeek) {');
    const resetMediaEnd = extractMethod('    resetMediaEnd: function() {');
    const detectTailEnd = extractMethod('    detectTailEnd: function(seek, want, duration, res, sr, ch) {');
    global.llListener = { url: (u) => u };
    let requests = 0, clears = 0, statusText = '', scheduledCalls = 0;
    const tailBuf = new Int16Array(Math.floor(0.88 * 44100) * 2).buffer;
    const realSetTimeout2 = global.setTimeout;
    global.setTimeout = function () { return 0; };
    const fe = Object.assign({}, fill, markMediaEnded, resetMediaEnd, detectTailEnd, {
      active: true, ctx: { state: 'running', currentTime: 1, resume() {} },
      anchored: true, fallbackActive: false, blocked: false, mediaEnded: false,
      pendingCutover: false, fetching: 0, generation: 1, retryAt: 0, failCount: 0,
      nextSeek: 4.0, nextWhen: 1.0, targetLatency: 0.5, blockSeconds: 4.0,
      prefetchDepth: 5.0, lastError: '',
      lastSync: { media: 'song.mp3', has_duration: true, duration: 5.0, playback_epoch: 'e1' },
      scheduled: [{ when: 0, end: 10, seek: 0, src: { stop() {} }, gain: {} }],
      clearQueue() { clears++; },
      correct() { return false; },
      status(s) { statusText = s; },
      scheduleBlock() { scheduledCalls++; return true; },
      requestBlock() {
        requests++;
        return Promise.resolve({ buf: tailBuf, info: { sr: 44100, ch: 2 } });
      }
    });
    fe.fill();
    await Promise.resolve(); await Promise.resolve(); await Promise.resolve();
    global.setTimeout = realSetTimeout2;
    if (requests !== 1) fail('short tail triggered ' + requests + ' requests instead of 1');
    if (clears !== 0) fail('short tail cleared queued audio');
    if (fe.failCount !== 0) fail('short tail incremented failure count');
    if (!fe.mediaEnded) fail('short tail did not mark end of media');
    if (scheduledCalls !== 1) fail('short tail did not schedule its remaining audio');
    if (statusText !== 'end of media') fail('short tail status was ' + statusText);
    fe.fill();
    if (requests !== 1) fail('fill requested /media again after end of media');
  }

  // A 204 end-of-media response also keeps queued audio and stays ended until
  // onSync resets the state for the next track/repeat.
  {
    const fill = extractMethod('    fill: function() {');
    const markMediaEnded = extractMethod('    markMediaEnded: function(endSeek) {');
    const resetMediaEnd = extractMethod('    resetMediaEnd: function() {');
    const detectTailEnd = extractMethod('    detectTailEnd: function(seek, want, duration, res, sr, ch) {');
    global.llListener = { url: (u) => u };
    let requests = 0, clears = 0;
    const realSetTimeout3 = global.setTimeout;
    global.setTimeout = function () { return 0; };
    const fe = Object.assign({}, fill, markMediaEnded, resetMediaEnd, detectTailEnd, {
      active: true, ctx: { state: 'running', currentTime: 1, resume() {} },
      anchored: true, fallbackActive: false, blocked: false, mediaEnded: false,
      pendingCutover: false, fetching: 0, generation: 1, retryAt: 0, failCount: 0,
      nextSeek: 4.9, nextWhen: 1.0, targetLatency: 0.5, blockSeconds: 4.0,
      prefetchDepth: 5.0, lastError: '',
      lastSync: { media: 'eof.mp3', has_duration: true, duration: 5.0, playback_epoch: 'e2' },
      scheduled: [{ when: 0, end: 10, seek: 0, src: { stop() {} }, gain: {} }],
      clearQueue() { clears++; },
      correct() { return false; },
      status() {},
      scheduleBlock() { fail('204 tail should not schedule a block'); },
      requestBlock() {
        requests++;
        return Promise.resolve({ empty: true, duration: 4.9 });
      }
    });
    fe.fill();
    await Promise.resolve(); await Promise.resolve(); await Promise.resolve();
    global.setTimeout = realSetTimeout3;
    if (requests !== 1) fail('204 tail triggered ' + requests + ' requests');
    if (clears !== 0) fail('204 tail cleared queued audio');
    if (!fe.mediaEnded || fe.effectiveEnd !== 4.9) fail('204 tail did not mark end of media');
    fe.resetMediaEnd();
    if (fe.mediaEnded) fail('resetMediaEnd did not clear ended state');
  }

  console.log('exact_audio_test: all checks passed');
})().catch(function (e) { fail(e && e.stack ? e.stack : String(e)); });

function fail(msg) { console.error('exact_audio_test: FAIL ' + msg); process.exit(1); }

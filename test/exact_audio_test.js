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
player.buildUrl = () => 'stream?t=123';
global.llPlayer = player;
player.resumeNative();
if (player.audio.src !== 'stream?t=123') fail('resumeNative did not set a fresh cache-busted src');
if (!player.audio.loaded) fail('resumeNative did not reload the native element');
if (!player.audio.played) fail('resumeNative did not start playback');
if (player.reconnectAttempts !== 0) fail('resumeNative did not reset reconnect attempts');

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

// The first exact block must not request past EOF when waiting for a repeat.
{
  const primeFill = extractMethod('    primeFill: function() {');
  let requestCalls = 0;
  let retryScheduled = 0;
  const realSetTimeout = global.setTimeout;
  global.setTimeout = function (fn, ms) { retryScheduled = ms; return 0; };
  global.llMasterClock = { masterNow: () => 29.99 };
  const pe = Object.assign({}, primeFill, {
    active: true,
    ctx: { state: 'running', currentTime: 0, resume() {} },
    anchored: true,
    fallbackActive: false,
    fetching: 0,
    generation: 1,
    lastSync: { media: 'eof.mp3', duration: 30, has_duration: true, master_seconds: 29.5 },
    targetLatency: 0.5,
    blockSeconds: 4,
    needPrime: true,
    fill() {},
    status() {},
    requestBlock() { requestCalls++; return Promise.resolve(); }
  });
  pe.primeFill();
  global.setTimeout = realSetTimeout;
  if (requestCalls !== 0) fail('primeFill requested /media past EOF');
  if (retryScheduled !== 250) fail('primeFill EOF guard should retry after 250ms, got ' + retryScheduled);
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
      ok: false, status: 503,
      text: () => Promise.resolve('{"success":false,"error":"Too many active Listen Live listeners"}')
    });
  };
  let serverError = '';
  try { await rb.requestBlock(1, 'media?x', 100); }
  catch (e) { serverError = e.message; }
  if (!/Too many active/.test(serverError)) fail('requestBlock did not preserve server error detail');

  console.log('exact_audio_test: all checks passed');
})().catch(function (e) { fail(e && e.stack ? e.stack : String(e)); });

function fail(msg) { console.error('exact_audio_test: FAIL ' + msg); process.exit(1); }

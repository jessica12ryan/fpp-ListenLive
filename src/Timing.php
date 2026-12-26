<?php
/**
 * #############################################################
 * ## Listen Live — Timing helper (host-testable)            ##
 * ## Mirrors PulseMesh PendingInsertMirror discipline:       ##
 * ## dependency-free, clock-injected, monotonic vs wall     ##
 * #############################################################
 *
 * No FPP, no filesystem, no curl. All inputs are parameters.
 * Deadline evaluation happens at read time (view), not on a timer.
 */

class FPPListenLiveTiming
{
    // PulseMesh-equivalent windows — generous multiples of tick/poll
    const IDLE_SETTLE_MS = 250;          // cf PendingInsertMirror idleSettleMs
    const IMMEDIATE_TIMEOUT_MS = 2000;   // cf immediateStartTimeoutMs

    /**
     * Format seconds as MM:SS — identical to listen.php:formatTime
     */
    public static function formatTime(int $sec): string
    {
        $sec = max(0, $sec);
        $m = intdiv($sec, 60);
        $s = $sec % 60;
        return sprintf('%02d:%02d', $m, $s);
    }

    /**
     * Remaining duration, clamped to >=0. 0 means unknown/live.
     */
    public static function remaining(float $duration, float $elapsed): float
    {
        if ($duration <= 0) return 0.0;
        $r = $duration - $elapsed;
        return $r > 0 ? $r : 0.0;
    }

    /**
     * Half-second deduplication — mirrors PulseMesh SendMediaSyncPacket's
     * curTS = (int)(seconds*2). Returns true if should SEND (changed half-sec).
     */
    public static function shouldSend(float $prevSeconds, float $curSeconds): bool
    {
        return (int)($prevSeconds * 2.0) !== (int)($curSeconds * 2.0);
    }

    /**
     * Extract the authoritative elapsed in seconds from the three status
     * shapes. Pure: caller passes the already-decoded arrays/nulls.
     *
     * Priority: BackgroundMusic trackElapsed > fpp_status seconds_elapsed > fallback elapsed.
     * Returns 0 when nothing is playing.
     */
    public static function elapsedFromStatus(?array $fppStatus, ?array $bgStatus, ?array $fallback): float
    {
        if ($bgStatus !== null) {
            foreach (['trackElapsed', 'elapsed', 'position', 'currentTime'] as $k) {
                if (isset($bgStatus[$k]) && is_numeric($bgStatus[$k])) return (float)$bgStatus[$k];
                if (isset($bgStatus['data'][$k]) && is_numeric($bgStatus['data'][$k])) return (float)$bgStatus['data'][$k];
            }
            // Do not cast a non-numeric value here: it would yield 0.0 and
            // shadow a valid fppd elapsed value below.
        }
        if ($fppStatus !== null && isset($fppStatus['seconds_elapsed']) && is_numeric($fppStatus['seconds_elapsed'])) {
            return (float)$fppStatus['seconds_elapsed'];
        }
        if ($fallback !== null && isset($fallback['elapsed']) && is_numeric($fallback['elapsed'])) {
            return (float)$fallback['elapsed'];
        }
        return 0.0;
    }

    public static function durationFromStatus(?array $fppStatus, ?array $bgStatus, ?array $fallback): float
    {
        // bgStatus trackDuration is most precise
        if ($bgStatus !== null) {
            foreach (['trackDuration', 'duration'] as $k) {
                if (isset($bgStatus[$k]) && is_numeric($bgStatus[$k]) && (float)$bgStatus[$k] > 0) return (float)$bgStatus[$k];
                if (isset($bgStatus['data'][$k]) && is_numeric($bgStatus['data'][$k]) && (float)$bgStatus['data'][$k] > 0) return (float)$bgStatus['data'][$k];
            }
        }
        if ($fallback !== null) {
            if (isset($fallback['bgStatus']['trackDuration']) && is_numeric($fallback['bgStatus']['trackDuration'])) return (float)$fallback['bgStatus']['trackDuration'];
            if (isset($fallback['bgStatus']['duration']) && is_numeric($fallback['bgStatus']['duration'])) return (float)$fallback['bgStatus']['duration'];
        }
        if ($fppStatus !== null && isset($fppStatus['seconds_elapsed'], $fppStatus['seconds_remaining'])
            && is_numeric($fppStatus['seconds_elapsed']) && is_numeric($fppStatus['seconds_remaining'])) {
            return (float)$fppStatus['seconds_elapsed'] + (float)$fppStatus['seconds_remaining'];
        }
        return 0.0;
    }

    /**
     * Confidence at read time. PulseMesh rule: still deciding => unresolved.
     * The window is IDLE_SETTLE_MS after a track change.
     * Caller passes nowMs (monotonic) and announcedAtMs (monotonic of last media change).
     */
    public static function confidence(float $nowMs, ?float $announcedAtMs, bool $hasMedia): string
    {
        if (!$hasMedia) return 'exact'; // empty is exact (nothing pending)
        if ($announcedAtMs === null) return 'exact';
        $age = $nowMs - $announcedAtMs;
        if ($age < self::IDLE_SETTLE_MS) return 'unresolved';
        return 'exact';
    }

    // Clock sources — same split as PendingInsertMirror: monotonic for deadlines,
    // wall for epoch. Pure wrappers so tests can inject values instead of calling.

    public static function monotonicMs(): int
    {
        // hrtime(true) is monotonic ns since arbitrary point (CLOCK_MONOTONIC)
        if (function_exists('hrtime')) {
            return (int)(hrtime(true) / 1e6);
        }
        return (int)(microtime(true) * 1000);
    }

    public static function wallClockMs(): int
    {
        return (int)(microtime(true) * 1000);
    }

    // --- Exact-scheduling math (mirrored by llClock/llExactAudio in listen.php) ---

    /**
     * Advance a master-clock sample to "now" using a MONOTONIC clock only.
     * Never mix two machines' wall clocks: that injects clock skew as media lag.
     */
    public static function masterAt(float $masterAtSample, float $sampleMonoMs, float $nowMonoMs): float
    {
        $dt = ($nowMonoMs - $sampleMonoMs) / 1000.0;
        return $masterAtSample + ($dt > 0 ? $dt : 0.0);
    }

    /**
     * Anchor the first chunk: its content starts at master + latency, and it
     * is scheduled to start at the same offset in AudioContext time. At the
     * scheduled instant, content time == master time (zero drift by design).
     */
    public static function planChunk(float $masterNow, float $ctxNow, float $latency, float $chunkSeconds): array
    {
        $seek = $masterNow + $latency;
        $when = $ctxNow + $latency;
        return [
            'seek' => round($seek, 3),
            'when' => $when,
            'end' => $seek + $chunkSeconds,
        ];
    }

    /** Positive = browser audio is AHEAD of FPP; negative = behind. */
    public static function drift(float $audioMedia, float $masterNow): float
    {
        return $audioMedia - $masterNow;
    }

    public static function shouldNudge(float $drift, float $nudge = 0.03): bool
    {
        return abs($drift) >= $nudge;
    }

    public static function shouldResync(float $drift, float $limit = 0.15): bool
    {
        return abs($drift) >= $limit;
    }

    /** Number of stereo 16-bit PCM frames in a chunk payload. */
    public static function pcmFrames(int $bytes, int $channels = 2): int
    {
        if ($channels <= 0) return 0;
        return intdiv(max(0, $bytes), 2 * $channels);
    }
}

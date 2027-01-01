#include "fpp-pch.h"

#include <sys/socket.h>
#include <sys/un.h>
#include <unistd.h>
#include <iostream>
#include <string>
#include <cstring>
#include <cmath>
#include <mutex>
#include <memory>
#include <atomic>
#include <chrono>
// FPP's portability shim picks the right jsoncpp header on Debian and macOS.
#include "fpp-json.h"

#include "Plugin.h"
#include "MultiSync.h"

#ifdef PM_HAVE_NOARG_REGISTER_APIS
#include "fpphttp.h"
#elif __has_include("fpphttp.h")
#include "fpphttp.h"
#else
#include <httpserver.hpp>
#endif

#ifndef PM_HAVE_NOARG_REGISTER_APIS
using LlHttpResponse = decltype(std::declval<httpserver::http_resource&>().render_GET(
    std::declval<const httpserver::http_request&>()));
using HttpServerCompat = httpserver::webserver;
#endif

#define LL_SYNC_PATH "/ListenLive/sync"
#define LL_CLOCK_PATH "/ListenLive/clock"

// How old a sync packet may be before we stop calling the clock "exact".
// FPP sends media/sequence sync packets roughly every half second.
#define LL_FRESH_MS 1500
#define LL_EXTRAPOLATE_MAX_MS 2000

class FPPListenLiveSyncPlugin : public FPPPlugin,
                                public MultiSyncPlugin
#ifndef PM_HAVE_NOARG_REGISTER_APIS
    ,
                                public httpserver::http_resource
#endif
{
public:
    FPPListenLiveSyncPlugin()
        : FPPPlugin("fpp-ListenLive"),
          m_epochWall(wallClockMs())
    {
        publishLocked();
        LogInfo(VB_PLUGIN, "Initializing ListenLive Sync Plugin (MultiSync sequence+media, exact)\n");
        MultiSync::INSTANCE.addMultiSyncPlugin(this);
    }

    virtual ~FPPListenLiveSyncPlugin() = default;

    std::function<bool()> shutdown() override {
        // Unregister from MultiSync before the plugin object is destroyed while
        // a sequence may still be running. Idempotent with FPP's unload path.
        if (!m_shutdown.exchange(true)) {
            MultiSync::INSTANCE.removeMultiSyncPlugin(this);
        }
        return nullptr;
    }

    // ------------------------------------------------------------------
    // MultiSync media callbacks — master position for a media file.
    // ------------------------------------------------------------------
    virtual void SendMediaOpenPacket(const std::string &filename) override
    {
        openPacket(m_media, filename);
    }
    virtual void SendMediaSyncStartPacket(const std::string &filename) override
    {
        startPacket(m_media, filename);
    }
    virtual void SendMediaSyncStopPacket(const std::string &filename) override
    {
        (void)filename;
        stopPacket(m_media);
    }
    virtual void SendMediaSyncPacket(const std::string &filename, float seconds) override
    {
        recordSync(m_media, filename, seconds, -1, "media");
    }

    // ------------------------------------------------------------------
    // MultiSync sequence callbacks — FPP sends these instead of media
    // sync when a sequence (fseq) is playing. Without these, a sequence
    // show has no native clock and the player falls back to status poll.
    // ------------------------------------------------------------------
    virtual void SendSeqOpenPacket(const std::string &filename) override
    {
        openPacket(m_seq, filename);
    }
    virtual void SendSeqSyncStartPacket(const std::string &filename) override
    {
        startPacket(m_seq, filename);
    }
    virtual void SendSeqSyncStopPacket(const std::string &filename) override
    {
        (void)filename;
        stopPacket(m_seq);
    }
    virtual void SendSeqSyncPacket(const std::string &filename, int frames, float seconds) override
    {
        recordSync(m_seq, filename, seconds, frames, "sequence");
    }

    // ------------------------------------------------------------------
    // Remote side: fppd drives Received* from the master's UDP packets.
    // Mirror them into the same state so remotes expose the same clock.
    // ------------------------------------------------------------------
    virtual void ReceivedMediaOpenPacket(const std::string &filename) override
    {
        openPacket(m_media, filename);
    }
    virtual void ReceivedMediaSyncStartPacket(const std::string &filename) override
    {
        startPacket(m_media, filename);
    }
    virtual void ReceivedMediaSyncStopPacket(const std::string &filename) override
    {
        (void)filename;
        stopPacket(m_media);
    }
    virtual void ReceivedMediaSyncPacket(const std::string &filename, float seconds) override
    {
        recordSync(m_media, filename, seconds, -1, "media");
    }

    virtual void ReceivedSeqOpenPacket(const std::string &filename) override
    {
        openPacket(m_seq, filename);
    }
    virtual void ReceivedSeqSyncStartPacket(const std::string &filename) override
    {
        startPacket(m_seq, filename);
    }
    virtual void ReceivedSeqSyncStopPacket(const std::string &filename) override
    {
        (void)filename;
        stopPacket(m_seq);
    }
    virtual void ReceivedSeqSyncPacket(const std::string &filename, int frames, float seconds) override
    {
        recordSync(m_seq, filename, seconds, frames, "sequence");
    }

    virtual void playlistCallback(const Json::Value& playlist, const std::string& action, const std::string& section, int item) override
    {
        std::string name;
        int size = 0;
        if (playlist.isMember("name") && playlist["name"].isString()) name = playlist["name"].asString();
        if (playlist.isMember("size") && playlist["size"].isInt()) size = playlist["size"].asInt();
        std::lock_guard<std::mutex> lock(m_writeMutex);
        m_lastPlaylist = name;
        m_lastPlaylistAction = action;
        m_lastPlaylistSize = size;
        m_lastPlaylistItem = item;
        m_lastPlaylistMono = monotonicMs();
        publishLocked();
    }

#ifdef PM_HAVE_NOARG_REGISTER_APIS
    void registerApis() override
    {
        FPPPlugins::registerPluginApi(LL_SYNC_PATH,
            [this](const HttpRequestPtr&, HttpCallback&& callback) {
                callback(makeStringResponse(syncJson(), 200, "application/json"));
            },
            { drogon::Get, drogon::Head });
        FPPPlugins::registerPluginApi(LL_CLOCK_PATH,
            [this](const HttpRequestPtr&, HttpCallback&& callback) {
                callback(makeStringResponse(clockJson(), 200, "application/json"));
            },
            { drogon::Get });
        LogInfo(VB_PLUGIN, "ListenLive sync registered at /api/plugin-apis%s and %s\n", LL_SYNC_PATH, LL_CLOCK_PATH);
    }
    void unregisterApis() override
    {
        FPPPlugins::unregisterPluginApi(LL_SYNC_PATH);
        FPPPlugins::unregisterPluginApi(LL_CLOCK_PATH);
    }
#else
#pragma GCC diagnostic push
#pragma GCC diagnostic ignored "-Wdeprecated-declarations"
    void registerApis(HttpServerCompat* ws) override
    {
        ws->register_resource(LL_SYNC_PATH, this, false);
        // clock path shares same resource — we use query param ?clock=1
        LogInfo(VB_PLUGIN, "ListenLive sync registered at /api/plugin-apis%s\n", LL_SYNC_PATH);
    }
    void unregisterApis(HttpServerCompat* ws) override
    {
        ws->unregister_resource(LL_SYNC_PATH);
    }
#pragma GCC diagnostic pop
    LlHttpResponse render_GET(const httpserver::http_request& req) override
    {
        (void)req;
        // Simple: /ListenLive/sync?clock=1 returns clock only
        std::string q = req.get_arg("clock");
        if (q == "1") return std::make_shared<httpserver::string_response>(clockJson(), 200, "application/json");
        return std::make_shared<httpserver::string_response>(syncJson(), 200, "application/json");
    }
#endif

private:
    // Media and sequence are tracked separately: a sequence show also has a
    // media file, and the media position must stay authoritative for the audio
    // chunk we fetch. The sequence state is the fallback for fseq-only shows.
    struct SyncState {
        std::string file;
        float seconds = -1.0f;
        int64_t mono = 0;
        int64_t wall = 0;
        int half = -1;
        int frames = -1;
        bool seen = false;
        uint64_t epoch = 0;
    };

    // Immutable reader-visible state. Audio/HTTP handlers load the published
    // snapshot atomically and never take the producer lock.
    struct Snapshot {
        SyncState media;
        SyncState seq;
        std::string playlist;
        std::string playlistAction;
        int playlistSize = 0;
        int playlistItem = 0;
        int64_t playlistMono = 0;
    };

    void openPacket(SyncState &st, const std::string &filename)
    {
        std::lock_guard<std::mutex> lock(m_writeMutex);
        if (st.file != filename || st.seen) st.epoch++;
        st.file = filename;
        st.seen = true;
        publishLocked();
    }

    void startPacket(SyncState &st, const std::string &filename)
    {
        std::lock_guard<std::mutex> lock(m_writeMutex);
        st.epoch++;
        st.file = filename;
        st.seconds = 0.0f;
        st.mono = monotonicMs();
        st.wall = wallClockMs();
        st.half = 0;
        st.frames = -1;
        st.seen = true;
        publishLocked();
    }

    void stopPacket(SyncState &st)
    {
        std::lock_guard<std::mutex> lock(m_writeMutex);
        st.file.clear();
        st.seconds = -1.0f;
        st.mono = monotonicMs();
        st.wall = wallClockMs();
        st.half = -1;
        st.frames = -1;
        publishLocked();
    }

    void recordSync(SyncState &st, const std::string &filename, float seconds,
                    int frames, const char *fileType)
    {
        (void)fileType;
        int curHalf = static_cast<int>(seconds * 2.0f);
        // This runs on FPP's output thread for every frame. Never wait for
        // another thread: if the short state update is busy, skip this frame
        // and let the next sync packet update the position.
        std::unique_lock<std::mutex> lock(m_writeMutex, std::try_to_lock);
        if (!lock.owns_lock()) return;
        bool seek = (st.seconds >= 0 && (seconds < st.seconds || seconds - st.seconds > 0.6f));
        if (st.half != curHalf || st.file != filename || seek) {
            if (seek || st.file != filename) st.epoch++;
            st.half = curHalf;
            st.file = filename;
            st.seconds = seconds;
            st.mono = monotonicMs();
            st.wall = wallClockMs();
            st.frames = frames;
            st.seen = true;
            publishLocked();
        }
    }

    // Returns the state to report, or nullptr. Fresh media wins; otherwise
    // fresh sequence; otherwise the most recent stale state (so callers can
    // still see confidence "unresolved").
    static const SyncState* chosen(const Snapshot &snap, int64_t nowMono)
    {
        const SyncState &m = snap.media;
        const SyncState &s = snap.seq;
        bool mFresh = m.seen && !m.file.empty() && m.seconds >= 0 &&
                      (nowMono - m.mono) < LL_FRESH_MS;
        bool sFresh = s.seen && !s.file.empty() && s.seconds >= 0 &&
                      (nowMono - s.mono) < LL_FRESH_MS;
        if (mFresh) return &snap.media;
        if (sFresh) return &snap.seq;
        if (m.seen && m.seconds >= 0 && m.mono >= s.mono) return &snap.media;
        if (s.seen && s.seconds >= 0) return &snap.seq;
        return nullptr;
    }

    // Called only by FPP producer callbacks while holding m_writeMutex (or in
    // the constructor before registration). No web request ever takes this
    // lock, so publishing cannot be delayed by an HTTP handler.
    void publishLocked()
    {
        auto next = std::make_shared<Snapshot>();
        next->media = m_media;
        next->seq = m_seq;
        next->playlist = m_lastPlaylist;
        next->playlistAction = m_lastPlaylistAction;
        next->playlistSize = m_lastPlaylistSize;
        next->playlistItem = m_lastPlaylistItem;
        next->playlistMono = m_lastPlaylistMono;
        std::shared_ptr<const Snapshot> published = next;
        std::atomic_store_explicit(&m_published, published, std::memory_order_release);
    }

    // Lock-free for readers: never blocks producer callbacks in FPP.
    std::shared_ptr<const Snapshot> snapshot() const
    {
        return std::atomic_load_explicit(&m_published, std::memory_order_acquire);
    }

    std::string syncJson()
    {
        std::shared_ptr<const Snapshot> held = snapshot();
        Snapshot empty;
        const Snapshot &snap = held ? *held : empty;
        int64_t nowMono = monotonicMs();
        int64_t nowWall = wallClockMs();
        const SyncState *chosenState = chosen(snap, nowMono);
        bool hasMedia = chosenState && !chosenState->file.empty() && chosenState->seconds >= 0;
        bool isMedia = hasMedia && chosenState == &snap.media;
        const SyncState &st = hasMedia ? *chosenState : snap.media;
        Json::Value j;
        j["monotonic_ms"] = (Json::Int64)nowMono;
        j["wall_ms"] = (Json::Int64)nowWall;
        j["epoch_ms"] = (Json::Int64)m_epochWall;

        j["has_media"] = hasMedia;
        j["media"] = hasMedia ? st.file : "";
        j["file_type"] = hasMedia ? (isMedia ? "media" : "sequence") : "";
        j["seconds"] = hasMedia ? st.seconds : -1.0f;
        j["frames"] = hasMedia ? st.frames : -1;
        j["frame"] = hasMedia ? (int)(st.seconds * 44100.0) : -1;
        j["last_media_half"] = hasMedia ? st.half : -1;
        j["packet_age_ms"] = hasMedia ? (Json::Int64)(nowMono - st.mono) : -1;
        j["position_epoch"] = (Json::UInt64)st.epoch;

        if (hasMedia) {
            float delta = (nowMono - st.mono) / 1000.0f;
            if (delta >= 0 && delta < (LL_EXTRAPOLATE_MAX_MS / 1000.0f)) {
                j["extrapolated_seconds"] = st.seconds + delta;
                j["extrapolated"] = true;
            } else {
                j["extrapolated_seconds"] = st.seconds;
                j["extrapolated"] = false;
            }
        } else {
            j["extrapolated_seconds"] = -1.0f;
            j["extrapolated"] = false;
        }

        j["playlist"] = snap.playlist;
        j["playlist_action"] = snap.playlistAction;
        j["playlist_size"] = snap.playlistSize;
        j["playlist_item"] = snap.playlistItem;
        j["playlist_mono"] = (Json::Int64)snap.playlistMono;
        bool fresh = hasMedia && (nowMono - st.mono) < LL_FRESH_MS;
        j["confidence"] = fresh ? "exact" : "unresolved";
        Json::StreamWriterBuilder b;
        b["indentation"] = "";
        return Json::writeString(b, j);
    }

    std::string clockJson()
    {
        int64_t nowMono = monotonicMs();
        int64_t nowWall = wallClockMs();
        Json::Value j;
        j["monotonic_ms"] = (Json::Int64)nowMono;
        j["wall_ms"] = (Json::Int64)nowWall;
        j["epoch_ms"] = (Json::Int64)m_epochWall;
        Json::StreamWriterBuilder b;
        b["indentation"] = "";
        return Json::writeString(b, j);
    }

    static int64_t monotonicMs()
    {
        return std::chrono::duration_cast<std::chrono::milliseconds>(
                   std::chrono::steady_clock::now().time_since_epoch())
            .count();
    }
    static int64_t wallClockMs()
    {
        return std::chrono::duration_cast<std::chrono::milliseconds>(
                   std::chrono::system_clock::now().time_since_epoch())
            .count();
    }

    std::mutex m_writeMutex;
    std::atomic<bool> m_shutdown{false};
    std::shared_ptr<const Snapshot> m_published;
    SyncState m_media;
    SyncState m_seq;
    int64_t m_epochWall = 0;

    std::string m_lastPlaylist;
    std::string m_lastPlaylistAction;
    int m_lastPlaylistSize = 0;
    int m_lastPlaylistItem = 0;
    int64_t m_lastPlaylistMono = 0;
};

FPP_PLUGIN_SUPPORTS_UNLOAD()

extern "C"
{
    FPPPlugin *createPlugin()
    {
        return new FPPListenLiveSyncPlugin();
    }
}

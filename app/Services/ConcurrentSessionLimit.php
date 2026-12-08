<?php

namespace App\Services;

use App\Models\AuditConnection;
use App\Models\Device;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Cap live remote-control sessions per account.
 *
 * A RustDesk session runs peer-to-peer through hbbs/hbbr and never passes
 * through this application, so the console cannot refuse a new connection
 * as it is being made. What it can do is mark the oldest session with a
 * disconnect request; the device picks it up on its next heartbeat and closes
 * that conn id (docs/client-api.md §8). The cap is therefore enforced a few
 * seconds late — that is the only channel the console has.
 *
 * Sessions are attributed to the controlling account through the controlling
 * device (AuditConnection.from_peer -> Device.user_id), which is the machine
 * the buyer signed in from. A peer with no owning user is still grouped by its
 * own id, so a stranger opening several sessions from one machine is capped
 * too. The number of sessions each account may hold is configurable in the
 * Users screen (users.max_sessions), with an installation-wide default.
 */
class ConcurrentSessionLimit
{
    /** Only sessions from this recent are treated as live. Mirrors ActiveSessions. */
    private const ACTIVE_WINDOW_HOURS = 24;

    /** Remote Control; other session types do not count toward the cap. */
    private const CONTROL_TYPE = 0;

    /** Installation-wide default; 0 disables the default for uncapped accounts. */
    public static function limit(): int
    {
        return max(0, (int) config('ourdesk.max_active_sessions', 5));
    }

    public static function enabled(): bool
    {
        return self::limit() > 0;
    }

    /**
     * Effective cap for one account. A per-user value of 0 means "no cap";
     * null falls back to the installation default.
     */
    public static function limitFor(?User $user): int
    {
        return $user === null ? self::limit() : $user->sessionLimit();
    }

    /**
     * Account owning the controlling device, or null when the device is not
     * registered / has no owner.
     */
    public static function ownerOf(string $peerId): ?User
    {
        if ($peerId === '') {
            return null;
        }

        $userId = Device::query()->where('rustdesk_id', $peerId)->value('user_id');

        return $userId === null ? null : User::query()->find($userId);
    }

    /**
     * Apply the cap after a session was authorised. Keeps the just-opened row
     * (by id) and asks the account's older live control sessions to close.
     *
     * Call from the audit controller inside its nonce-deduped write so a
     * retried post cannot re-kick a replacement session.
     *
     * @return int number of sessions newly marked for disconnect
     */
    public static function enforceAfterAuthorized(AuditConnection $session): int
    {
        if (! self::enabled() || $session->from_peer === null || $session->from_peer === '') {
            return 0;
        }

        $owner = self::ownerOf($session->from_peer);
        if ($owner !== null && $owner->is_admin) {
            return 0;
        }

        $cap = self::limitFor($owner);
        if ($cap <= 0) {
            return 0;
        }

        $rows = self::liveControlSessions($session->from_peer, $owner);

        // The newest row is the session that just opened. When the post is a
        // retry of an older conn id, $session may not be the newest — in that
        // case still keep it: a retry must never kill the current session.
        $keepId = (int) $session->id;
        $toClose = $rows->reject(fn (AuditConnection $row) => (int) $row->id === $keepId)
            ->sortByDesc('id')
            ->slice($cap - 1)
            ->values();

        return self::requestDisconnect($toClose);
    }

    /**
     * Full sweep for the scheduled command. Covers sessions opened before the
     * feature was enabled, and audit posts that were lost entirely.
     *
     * @return int number of sessions newly marked for disconnect
     */
    public static function sweep(): int
    {
        if (! self::enabled()) {
            return 0;
        }

        $active = AuditConnection::query()
            ->whereNull('closed_at')
            ->whereNull('disconnect_requested_at')
            ->whereNotNull('from_peer')
            ->where('from_peer', '!=', '')
            ->where('conn_type', self::CONTROL_TYPE)
            ->where('created_at', '>=', now()->subHours(self::ACTIVE_WINDOW_HOURS))
            ->orderBy('id')
            ->get(['id', 'from_peer']);

        if ($active->isEmpty()) {
            return 0;
        }

        $ownerCache = [];
        $groupOwners = [];
        $groups = [];

        foreach ($active as $row) {
            $peer = (string) $row->from_peer;
            if (! array_key_exists($peer, $ownerCache)) {
                $ownerCache[$peer] = self::ownerOf($peer);
            }
            $owner = $ownerCache[$peer];
            if ($owner !== null && $owner->is_admin) {
                continue;
            }

            // Group by account where known, by peer id otherwise. Both forms
            // are strings, so prefix the account key to keep them distinct.
            $key = $owner !== null ? 'u:'.$owner->id : 'p:'.$peer;
            $groupOwners[$key] = $owner;
            $groups[$key][] = $row;
        }

        $marked = 0;
        foreach ($groups as $key => $rows) {
            $cap = self::limitFor($groupOwners[$key]);
            if ($cap <= 0 || count($rows) <= $cap) {
                continue;
            }

            $keepIds = collect($rows)->sortByDesc('id')->take($cap)->pluck('id')->all();
            $toClose = collect($rows)->reject(fn (AuditConnection $row) => in_array((int) $row->id, $keepIds, true));
            $marked += self::requestDisconnect($toClose);
        }

        return $marked;
    }

    /**
     * Live control sessions for one account (or one unowned peer).
     *
     * @return Collection<int, AuditConnection>
     */
    private static function liveControlSessions(string $peerId, ?User $owner): Collection
    {
        $query = AuditConnection::query()
            ->whereNull('closed_at')
            ->where('conn_type', self::CONTROL_TYPE)
            ->where('created_at', '>=', now()->subHours(self::ACTIVE_WINDOW_HOURS));

        if ($owner !== null) {
            $ownedPeers = Device::query()->where('user_id', $owner->id)->pluck('rustdesk_id')->all();
            // Include the current peer even if its device row was deleted.
            $peers = array_values(array_unique([...$ownedPeers, $peerId]));
            $query->whereIn('from_peer', $peers);
        } else {
            $query->where('from_peer', $peerId);
        }

        return $query->orderBy('id')->get(['id', 'from_peer']);
    }

    /**
     * Mark sessions for heartbeat-based termination. Rows already asked to
     * disconnect are skipped so a sweep cannot reset their retry timer.
     *
     * @param Collection<int, AuditConnection> $rows
     */
    private static function requestDisconnect(Collection $rows): int
    {
        $ids = $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return 0;
        }

        return AuditConnection::query()
            ->whereIn('id', $ids)
            ->whereNull('closed_at')
            ->whereNull('disconnect_requested_at')
            ->update(['disconnect_requested_at' => now()]);
    }
}

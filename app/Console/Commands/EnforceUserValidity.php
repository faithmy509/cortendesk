<?php

namespace App\Console\Commands;

use App\Models\AuditConnection;
use App\Models\Device;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * ServerLink::policy() stops NEW connections from devices whose owner is
 * outside the service window within one policy pull. A session that is
 * already live, however, does not consult the policy again — ask the device
 * to close those through the same heartbeat channel the console uses for
 * operator-initiated disconnects.
 */
class EnforceUserValidity extends Command
{
    protected $signature = 'cortendesk:enforce-user-validity';

    protected $description = 'Disconnect live sessions whose owner is outside its service window';

    public function handle(): int
    {
        $expiredUserIds = User::query()
            ->where('is_admin', false)
            ->where(function ($q) {
                $q->where('valid_from', '>', now())
                    ->orWhere('valid_until', '<=', now());
            })
            ->pluck('id');

        if ($expiredUserIds->isEmpty()) {
            return self::SUCCESS;
        }

        $deviceIds = Device::query()
            ->whereIn('user_id', $expiredUserIds)
            ->pluck('rustdesk_id');

        if ($deviceIds->isEmpty()) {
            return self::SUCCESS;
        }

        $requested = AuditConnection::query()
            ->whereIn('rustdesk_id', $deviceIds)
            ->whereNull('closed_at')
            ->whereNull('disconnect_requested_at')
            ->update(['disconnect_requested_at' => now()]);

        if ($requested > 0) {
            $this->info("Requested disconnect for {$requested} session(s) outside their service window.");
        }

        return self::SUCCESS;
    }
}

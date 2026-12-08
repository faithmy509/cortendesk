<?php

namespace App\Console\Commands;

use App\Services\ConcurrentSessionLimit;
use Illuminate\Console\Command;

/**
 * Safety net for the one-session-per-account rule.
 *
 * The audit controller enforces the cap as each session is authorised, which
 * covers normal traffic. This sweep also catches sessions opened before the
 * feature was enabled and audit posts that never arrived. It only marks rows
 * for the heartbeat channel; it never talks to hbbs/hbbr directly.
 */
class EnforceConcurrentSessions extends Command
{
    protected $signature = 'ourdesk:enforce-concurrent-sessions';

    protected $description = 'Close extra live control sessions beyond the per-account limit';

    public function handle(): int
    {
        if (! ConcurrentSessionLimit::enabled()) {
            return self::SUCCESS;
        }

        $closed = ConcurrentSessionLimit::sweep();

        if ($closed > 0) {
            $this->info("Requested disconnect for {$closed} extra session(s).");
        }

        return self::SUCCESS;
    }
}

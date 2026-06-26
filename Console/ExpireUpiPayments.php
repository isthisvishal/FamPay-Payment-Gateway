<?php

namespace Paymenter\Extensions\Gateways\UpiManual\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Artisan command to clean up expired UPI payment sessions.
 *
 * Deletes rows where status='pending' AND expires_at < now().
 * This frees paise offsets for reuse by new sessions.
 *
 * IMPORTANT: Only deletes 'pending' rows. Never touches 'pending_verification'
 * rows — those are awaiting manual or auto approval.
 *
 * Recommended: run every minute via crontab.
 * See README.md for crontab setup instructions.
 */
class ExpireUpiPayments extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'upi:expire-payments';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete expired pending UPI payment slots to free paise offsets';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $count = DB::table('upi_manual_payments')
            ->where('status', 'pending')
            ->where('expires_at', '<', now())
            ->delete();

        if ($count > 0) {
            $this->info("Cleaned up {$count} expired UPI payment slot(s).");
        }

        return self::SUCCESS;
    }
}

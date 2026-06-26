<?php

namespace Paymenter\Extensions\Gateways\UpiManual\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Models\Invoice;
use App\Helpers\ExtensionHelper;

/**
 * Artisan command to auto-approve UPI payments by checking Gmail IMAP for FamPay notifications.
 *
 * Connects to the admin's Gmail via IMAP using credentials stored in the gateway's
 * admin settings (NOT from .env — reads directly from the settings DB table).
 *
 * Searches for unread emails from no-reply@famapp.in, extracts the received amount,
 * matches it against pending payment slots by unique_amount, and auto-approves
 * the corresponding invoice via ExtensionHelper::paymentDone().
 *
 * Requires: PHP IMAP extension (apt install php8.x-imap)
 * Requires: Gmail IMAP enabled (Gmail → Settings → Forwarding and POP/IMAP)
 *
 * Recommended: run every minute via crontab.
 * See README.md for setup instructions.
 */
class ProcessFamPayEmails extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'upi:process-fampay-emails';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check Gmail for FamPay payment notifications and auto-approve matching UPI invoices';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        // Read settings directly from DB — no gateway instance available in CLI context.
        // The settings table stores gateway config, joined via the extensions table.
        $settings = DB::table('settings')
            ->join('extensions', 'settings.settingable_id', '=', 'extensions.id')
            ->where('extensions.extension', 'UpiManual')
            ->where('extensions.type', 'gateway')
            ->whereIn('settings.key', ['notify_gmail', 'gmail_app_password'])
            ->pluck('settings.value', 'settings.key');

        $gmail       = $settings['notify_gmail'] ?? null;
        $appPassword = $settings['gmail_app_password'] ?? null;

        if (!$gmail || !$appPassword) {
            $this->error('Gmail credentials not configured in UPI Manual gateway settings.');
            return self::FAILURE;
        }

        // Check PHP IMAP extension is available
        if (!function_exists('imap_open')) {
            $this->error('PHP IMAP extension is not installed. Run: apt install php8.3-imap && systemctl restart php8.3-fpm');
            return self::FAILURE;
        }

        // Connect to Gmail IMAP over SSL
        $mailbox = @imap_open(
            '{imap.gmail.com:993/imap/ssl}INBOX',
            $gmail,
            $appPassword,
            0,
            1,
            ['DISABLE_AUTHENTICATOR' => 'GSSAPI']
        );

        if (!$mailbox) {
            $this->error('IMAP connection failed: ' . imap_last_error());
            return self::FAILURE;
        }

        // Search for unread emails from FamPay's notification address from last 1 day
        $since = date('d-M-Y', strtotime('-1 day'));
        $uids = @imap_search($mailbox, 'UNSEEN FROM "no-reply@famapp.in" SINCE "' . $since . '"', SE_UID);

        if (!$uids) {
            $this->info('No new FamPay emails found.');
            imap_close($mailbox);
            return self::SUCCESS;
        }

        $this->info('Found ' . count($uids) . ' new FamPay email(s).');

        foreach ($uids as $uid) {
            $this->processEmail($mailbox, $uid);
        }

        imap_close($mailbox);
        return self::SUCCESS;
    }

    /**
     * Process a single FamPay notification email.
     *
     * Extracts the received amount and optional UTR, matches against
     * pending payment slots, and auto-approves the invoice if found.
     *
     * @param  resource  $mailbox  IMAP connection resource
     * @param  int       $uid      Email UID
     */
    private function processEmail($mailbox, int $uid): void
    {
        // Fetch plain text body (part 1 of the MIME structure)
        $body = imap_fetchbody($mailbox, $uid, '1', FT_UID | FT_PEEK);
        if (empty($body)) {
            // Fallback: fetch entire body if part 1 is empty
            $body = imap_fetchbody($mailbox, $uid, '', FT_UID | FT_PEEK);
        }

        // Decode quoted-printable encoding (FamPay typically uses this)
        $body = quoted_printable_decode($body);

        // Extract amount — FamPay format: "You have successfully received ₹100.02 from"
        // ₹ in UTF-8 is \xe2\x82\xb9, also handle Rs. and INR prefixes
        if (!preg_match('/received\s+(?:₹|Rs\.?|INR\s*)([0-9]+(?:\.[0-9]+)?)/u', $body, $amountMatch)) {
            $this->warn("Could not parse incoming payment amount from FamPay email UID {$uid}. May be an outgoing payment or different format. Skipping.");
            $this->markRead($mailbox, $uid);
            return;
        }

        $amount = round((float) $amountMatch[1], 2);

        // Extract UTR if present (for logging purposes)
        preg_match('/UTR:\s*([0-9]+)/i', $body, $utrMatch);
        $utr = $utrMatch[1] ?? null;

        $this->info("Processing payment: ₹{$amount}" . ($utr ? " UTR: {$utr}" : ''));

        // Find matching pending payment by exact unique_amount
        // Only matches pending or pending_verification slots — no fuzzy matching
        $payment = DB::table('upi_manual_payments')
            ->whereIn('status', ['pending', 'pending_verification'])
            ->where('unique_amount', $amount)
            ->orderBy('created_at', 'asc')
            ->first();

        if (!$payment) {
            $this->warn("No pending payment found for ₹{$amount}. May already be approved or expired.");
            $this->markRead($mailbox, $uid);
            return;
        }

        // Load the invoice model
        $invoice = Invoice::find($payment->invoice_id);
        if (!$invoice) {
            $this->error("Invoice ID {$payment->invoice_id} not found in database.");
            $this->markRead($mailbox, $uid);
            return;
        }

        // Auto-approve via Paymenter's ExtensionHelper
        try {
            ExtensionHelper::addPayment($invoice->id, null, $amount, 0, $utr ?? ('FAMPAY-AUTO-' . $uid));
        } catch (\Throwable $e) {
            $this->error("Failed to approve invoice INV-{$invoice->id}: " . $e->getMessage());
            $this->markRead($mailbox, $uid);
            return;
        }

        // Update our payment row with approved status and UTR
        DB::table('upi_manual_payments')
            ->where('id', $payment->id)
            ->update([
                'status'     => 'approved',
                'utr'        => $utr,
                'updated_at' => now(),
            ]);

        $this->info("✓ Auto-approved INV-{$invoice->id} for ₹{$amount}" . ($utr ? " (UTR: {$utr})" : ''));

        // Mark the email as read so it's not processed again
        $this->markRead($mailbox, $uid);
    }

    /**
     * Mark an email as read (Seen) by UID.
     *
     * @param  resource  $mailbox  IMAP connection resource
     * @param  int       $uid      Email UID
     */
    private function markRead($mailbox, int $uid): void
    {
        imap_setflag_full($mailbox, (string) $uid, '\\Seen', ST_UID);
    }
}

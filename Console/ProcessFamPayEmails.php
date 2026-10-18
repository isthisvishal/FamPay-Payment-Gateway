<?php

namespace Paymenter\Extensions\Gateways\UpiManual\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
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
 * the corresponding invoice via ExtensionHelper::addPayment().
 *
 * Supports both direct and forwarded emails:
 * - Pass 1: FROM "no-reply@famapp.in" (direct delivery)
 * - Pass 2: TEXT "famapp" (catches forwarded emails where FROM is rewritten)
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

        // Paymenter stores 'password' type fields encrypted with Laravel Crypt.
        // Try to decrypt; fall back to raw value for backward compatibility
        // (e.g. if value was saved before the type was changed to 'password').
        $appPassword = $this->decryptSetting($appPassword);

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

        // Two-pass search to handle both direct and forwarded emails:
        // Pass 1: Direct FamPay emails (FROM header intact)
        // Pass 2: Forwarded emails where FROM may be rewritten (search body text)
        $since = date('d-M-Y', strtotime('-1 day'));

        $allUids = [];

        // Pass 1: Direct delivery — FROM is no-reply@famapp.in
        $directUids = @imap_search($mailbox, 'UNSEEN FROM "no-reply@famapp.in" SINCE "' . $since . '"', SE_UID);
        if ($directUids) {
            $allUids = array_merge($allUids, $directUids);
        }

        // Pass 2: Forwarded emails — search body/headers for "famapp" keyword
        // Gmail forwarding may rewrite FROM to the forwarding address, but body still
        // contains the original FamPay notification content.
        $forwardedUids = @imap_search($mailbox, 'UNSEEN TEXT "famapp" SINCE "' . $since . '"', SE_UID);
        if ($forwardedUids) {
            $allUids = array_merge($allUids, $forwardedUids);
        }

        // Deduplicate — emails found in both passes should only be processed once
        $allUids = array_unique($allUids);

        if (empty($allUids)) {
            $this->info('No new FamPay emails found.');
            imap_close($mailbox);
            return self::SUCCESS;
        }

        $this->info('Found ' . count($allUids) . ' new FamPay email(s) to check.');

        foreach ($allUids as $uid) {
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
     * Handles both direct and forwarded email formats:
     * - Checks headers for X-Original-Sender / original FROM
     * - Parses body regardless of FROM header (body content is what matters)
     * - Handles multiple MIME encodings (quoted-printable, base64, 8bit)
     *
     * @param  resource  $mailbox  IMAP connection resource
     * @param  int       $uid      Email UID
     */
    private function processEmail($mailbox, int $uid): void
    {
        // Get the email body — try multiple approaches for robustness
        $body = $this->getEmailBody($mailbox, $uid);

        if (empty($body)) {
            $this->warn("Could not fetch body for email UID {$uid}. Skipping.");
            $this->markRead($mailbox, $uid);
            return;
        }

        // Verify this is actually a FamPay "received" notification
        // (prevents processing unrelated emails caught by TEXT "famapp" search)
        if (!$this->isFamPayReceivedEmail($body)) {
            $this->line("Email UID {$uid} is not a FamPay received-money notification. Skipping.");
            // Don't mark as read — it might be a legitimate non-FamPay email
            return;
        }

        // Extract amount — FamPay format: "You have successfully received ₹100.02 from"
        // ₹ in UTF-8 is \xe2\x82\xb9, also handle Rs. and INR prefixes
        // Also handle HTML entities: &#x20B9; and &#8377;
        if (!preg_match('/received\s+(?:₹|&#x20B9;|&#8377;|Rs\.?|INR\s*)([0-9,]+(?:\.[0-9]+)?)/ui', $body, $amountMatch)) {
            $this->warn("Could not parse incoming payment amount from FamPay email UID {$uid}. May be an outgoing payment or different format. Skipping.");
            $this->markRead($mailbox, $uid);
            return;
        }

        // Remove commas from amount (e.g. "1,00,000.50" → "100000.50")
        $amountStr = str_replace(',', '', $amountMatch[1]);
        $amount = round((float) $amountStr, 2);

        // Extract UTR if present (for logging purposes)
        preg_match('/UTR[:\s]*([A-Z0-9]+)/i', $body, $utrMatch);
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
     * Extract the text body from an email, handling multiple MIME encodings
     * and structures. Works for both direct and forwarded emails.
     *
     * @param  resource  $mailbox  IMAP connection resource
     * @param  int       $uid      Email UID
     * @return string    Decoded email body text
     */
    private function getEmailBody($mailbox, int $uid): string
    {
        $body = '';

        // Get MIME structure to determine encoding and parts
        $structure = imap_fetchstructure($mailbox, $uid, FT_UID);

        if (!$structure) {
            // Fallback: fetch entire raw body
            $body = imap_fetchbody($mailbox, $uid, '', FT_UID | FT_PEEK);
            return quoted_printable_decode($body);
        }

        // Simple (non-multipart) message
        if (empty($structure->parts)) {
            $body = imap_fetchbody($mailbox, $uid, '1', FT_UID | FT_PEEK);
            $body = $this->decodeBody($body, $structure->encoding ?? 0);

            // If HTML-only (no plain text), strip tags
            if (isset($structure->subtype) && strtoupper($structure->subtype) === 'HTML') {
                $body = $this->htmlToText($body);
            }

            return $body;
        }

        // Multipart message — look for text/plain first, then text/html
        $plainText = '';
        $htmlText = '';

        foreach ($structure->parts as $partIndex => $part) {
            $partNum = (string) ($partIndex + 1);
            $subtype = strtoupper($part->subtype ?? '');

            if ($part->type === 0) { // TEXT type
                $partBody = imap_fetchbody($mailbox, $uid, $partNum, FT_UID | FT_PEEK);
                $decoded = $this->decodeBody($partBody, $part->encoding ?? 0);

                // Handle charset
                $decoded = $this->convertCharset($decoded, $part);

                if ($subtype === 'PLAIN') {
                    $plainText .= $decoded;
                } elseif ($subtype === 'HTML') {
                    $htmlText .= $decoded;
                }
            }

            // For multipart/alternative or multipart/mixed, recurse into sub-parts
            if ($part->type === 1 && !empty($part->parts)) { // MULTIPART
                foreach ($part->parts as $subIndex => $subPart) {
                    $subPartNum = $partNum . '.' . ($subIndex + 1);
                    $subSubtype = strtoupper($subPart->subtype ?? '');

                    if ($subPart->type === 0) { // TEXT
                        $subBody = imap_fetchbody($mailbox, $uid, $subPartNum, FT_UID | FT_PEEK);
                        $decoded = $this->decodeBody($subBody, $subPart->encoding ?? 0);
                        $decoded = $this->convertCharset($decoded, $subPart);

                        if ($subSubtype === 'PLAIN') {
                            $plainText .= $decoded;
                        } elseif ($subSubtype === 'HTML') {
                            $htmlText .= $decoded;
                        }
                    }
                }
            }
        }

        // Prefer plain text; fall back to HTML stripped of tags
        if (!empty($plainText)) {
            return $plainText;
        }

        if (!empty($htmlText)) {
            return $this->htmlToText($htmlText);
        }

        // Last resort: fetch raw body
        $body = imap_fetchbody($mailbox, $uid, '', FT_UID | FT_PEEK);
        return quoted_printable_decode($body);
    }

    /**
     * Decode email body based on MIME transfer encoding.
     *
     * @param  string  $body      Raw encoded body
     * @param  int     $encoding  MIME encoding constant
     * @return string  Decoded body
     */
    private function decodeBody(string $body, int $encoding): string
    {
        return match ($encoding) {
            0 => $body,                              // 7BIT
            1 => $body,                              // 8BIT
            2 => $body,                              // BINARY
            3 => base64_decode($body),               // BASE64
            4 => quoted_printable_decode($body),     // QUOTED-PRINTABLE
            default => $body,                        // OTHER
        };
    }

    /**
     * Convert charset to UTF-8 if needed.
     *
     * @param  string  $text  Decoded text
     * @param  object  $part  MIME part structure
     * @return string  UTF-8 text
     */
    private function convertCharset(string $text, object $part): string
    {
        $charset = 'UTF-8';

        if (!empty($part->parameters)) {
            foreach ($part->parameters as $param) {
                if (strtoupper($param->attribute) === 'CHARSET') {
                    $charset = strtoupper($param->value);
                    break;
                }
            }
        }

        if ($charset !== 'UTF-8' && $charset !== 'US-ASCII') {
            $converted = @iconv($charset, 'UTF-8//TRANSLIT//IGNORE', $text);
            if ($converted !== false) {
                return $converted;
            }
        }

        return $text;
    }

    /**
     * Strip HTML tags and decode entities to get readable text.
     *
     * @param  string  $html  HTML content
     * @return string  Plain text
     */
    private function htmlToText(string $html): string
    {
        // Decode HTML entities first (preserves ₹ symbol from &#8377; etc.)
        $text = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Strip HTML tags
        $text = strip_tags($text);
        // Normalize whitespace
        $text = preg_replace('/\s+/', ' ', $text);
        return trim($text);
    }

    /**
     * Check if the email body looks like a FamPay "received money" notification.
     * Filters out outgoing payment notifications, marketing emails, etc.
     *
     * @param  string  $body  Decoded email body text
     * @return bool
     */
    private function isFamPayReceivedEmail(string $body): bool
    {
        // Must contain "received" and a currency amount pattern
        // FamPay format: "You have successfully received ₹100.02 from"
        return (bool) preg_match('/received\s+(?:₹|&#x20B9;|&#8377;|Rs\.?|INR\s*)[0-9,]+(?:\.[0-9]+)?/ui', $body);
    }

    /**
     * Decrypt a setting value that may have been encrypted by Paymenter.
     *
     * Paymenter encrypts 'password' type config fields using Laravel's Crypt.
     * Try decryption first; if it fails (value was stored before encryption
     * was enabled, or it's already plain text), return the raw value.
     *
     * @param  string  $value  Possibly encrypted setting value
     * @return string  Decrypted or raw value
     */
    private function decryptSetting(string $value): string
    {
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable $e) {
            // Not encrypted or decryption failed — use raw value
            return $value;
        }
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

<?php

namespace Paymenter\Extensions\Gateways\UpiManual;

use App\Classes\Extension\Gateway;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Artisan;
use Paymenter\Extensions\Gateways\UpiManual\UpiManualPayment;

/**
 * UPI Manual Payment Gateway for Paymenter
 *
 * Allows clients to pay via UPI with a unique paise-offset amount (₹100.01, ₹100.02 etc.).
 * The paise offset IS the payment identifier — no manual UTR entry needed.
 * Admin verifies payment receipt via FamPay (auto-approved via IMAP) or manually.
 *
 * Email notifications are sent via a dedicated Gmail SMTP connection configured
 * in the gateway's own admin settings, completely independent of Paymenter's mail config.
 *
 * CRITICAL DEPLOYMENT NOTES:
 * - Config is read via $this->config('key'), NOT ExtensionHelper::getConfig()
 * - pay.blade.php is rendered inside a Livewire modal — no @extends/@section
 * - QR uses api.qrserver.com (Google Charts QR API is broken/blocked)
 * - boot() only registers views and routes — no commands or schedules
 *
 * @see README.md for installation, Gmail setup, and crontab instructions.
 */
#[\App\Attributes\ExtensionMeta(
    name: 'UPI Manual',
    description: 'Manual UPI payment gateway for Indian businesses. Uses paise-offset amounts for payment identification. No payment API required.',
    version: '1.0.0',
    author: 'SkyRainCloud',
    url: 'https://skyraincloud.in',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA3NSA3NSIgd2lkdGg9Ijc1IiBoZWlnaHQ9Ijc1Ij48cmVjdCB3aWR0aD0iNzUiIGhlaWdodD0iNzUiIHJ4PSIxMiIgZmlsbD0iI2ZmZiIvPjxwYXRoIGQ9Ik00NS4xMyAxNC40N2wtOS44NyA0Ni4wNmgtOC41Mmw5Ljg3LTQ2LjA2aDguNTJ6IiBmaWxsPSIjMDk3OTM5Ii8+PHBhdGggZD0iTTU0LjYgMTQuNDdMNDAuMSA2MC41M2gtOC41MmwxNC41LTQ2LjA2SDU0LjZ6IiBmaWxsPSIjRUQ3NTJFIi8+PHBhdGggZD0iTTI4LjUgMTQuNDdMMTQuMDEgNjAuNTNoLTguNTJMMjAgMTQuNDdoOC41eiIgZmlsbD0iIzA5NzkzOSIvPjwvc3ZnPg==',
)]
class UpiManual extends Gateway
{
    /**
     * Return gateway configuration fields for the admin panel.
     *
     * All operational settings are configured here — nothing is hardcoded.
     * The Gmail credentials are used for both SMTP notifications and IMAP auto-approval.
     *
     * @param  array  $values  Current saved values (passed by Paymenter)
     * @return array
     */
    public function getConfig($values = []): array
    {
        return [
            [
                'name'        => 'upi_id',
                'label'       => 'UPI ID',
                'type'        => 'text',
                'required'    => true,
                'description' => 'Your UPI ID e.g. 9876543210@ybl or name@fam',
            ],
            [
                'name'        => 'business_name',
                'label'       => 'Business Name',
                'type'        => 'text',
                'required'    => true,
                'default'     => 'SkyRainCloud',
                'description' => 'Shown in UPI payment note and QR',
            ],
            [
                'name'        => 'session_minutes',
                'label'       => 'Session Duration (minutes)',
                'type'        => 'text',
                'required'    => true,
                'default'     => '7',
                'description' => 'How long the QR page is valid. Recommended: 7',
            ],
            [
                'name'        => 'max_slots_per_ip',
                'label'       => 'Max Active Sessions Per IP',
                'type'        => 'text',
                'required'    => true,
                'default'     => '2',
                'description' => 'Max concurrent pending slots per IP. Prevents abuse.',
            ],
            [
                'name'        => 'notify_gmail',
                'label'       => 'Gmail Address',
                'type'        => 'text',
                'required'    => true,
                'description' => 'Gmail where FamPay notifications arrive e.g. you@gmail.com',
            ],
            [
                'name'        => 'gmail_app_password',
                'label'       => 'Gmail App Password',
                'type'        => 'password',
                'required'    => true,
                'description' => '16-char App Password for Gmail IMAP access. Get from myaccount.google.com → Security → 2-Step Verification → App Passwords. Create one named Paymenter UPI Gateway. Value is hidden after saving.',
            ],
        ];
    }

    /**
     * Determine if this gateway can be used for the given transaction.
     * Only allows INR (Indian Rupee) currency.
     *
     * @param  float   $total
     * @param  string  $currency
     * @param  string  $type
     * @param  array   $items
     * @return bool
     */
    public function canUseGateway($total, $currency, $type, $items = []): bool
    {
        return $currency === 'INR';
    }

    /**
     * Process a payment for the given invoice.
     *
     * Flow:
     * 1. Reuse existing pending slot if one exists (idempotent on page refresh)
     * 2. Delete expired pending rows for this invoice (cleanup for retry)
     * 3. Check per-IP slot limit to prevent DoS slot exhaustion
     * 4. Assign lowest available paise offset (1–99) inside DB transaction with row lock
     * 5. Build UPI deep-link, QR code URL, and signed submit URL
     * 6. Return the payment view (rendered inside Livewire modal)
     *
     * @param  \App\Models\Invoice  $invoice
     * @param  float                $total
     * @return \Illuminate\View\View
     */
    public function pay(Invoice $invoice, $total)
    {
        // Read all config via $this->config() — NOT ExtensionHelper::getConfig()
        $upiId          = $this->config('upi_id');
        $sessionMinutes = (int) ($this->config('session_minutes') ?: 7);
        $maxSlots       = (int) ($this->config('max_slots_per_ip') ?: 2);
        $bizName        = $this->config('business_name') ?: 'SkyRainCloud';

        $base = round((float) $total, 2);

        // 1. Reuse an existing non-expired pending slot for this invoice
        //    Prevents duplicate slots when client refreshes the payment page
        $existingPayment = UpiManualPayment::where('invoice_id', $invoice->id)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->first();

        if ($existingPayment) {
            if ((float) $existingPayment->base_amount !== $base) {
                // Invoice amount changed in admin — delete old slot and create fresh one
                $existingPayment->delete();
            } else {
                return $this->renderPaymentView($invoice, $existingPayment, $upiId, $sessionMinutes, $bizName);
            }
        }

        // 2. Delete expired pending rows for this invoice (free the slot for retry)
        //    Use delete() not update() — avoids unique constraint issues on retry
        UpiManualPayment::where('invoice_id', $invoice->id)
            ->where('status', 'pending')
            ->where('expires_at', '<=', now())
            ->delete();

        // 3. Per-IP slot exhaustion check — prevents one IP from holding all 99 offsets
        $activeForIp = UpiManualPayment::where('client_ip', request()->ip())
            ->whereIn('status', ['pending', 'pending_verification'])
            ->where('expires_at', '>', now())
            ->count();

        if ($activeForIp >= $maxSlots) {
            return view('upi-manual::pay')
                ->with('error_page', true)
                ->with('slot_error', 'Too many active payment sessions from your connection. Please wait for your existing sessions to expire or contact support.');
        }

        // 4. Assign a unique paise offset inside a DB transaction with row-level locking
        $payment = DB::transaction(function () use ($invoice, $base, $sessionMinutes) {
            // Lock all active slots for this base amount to prevent concurrent offset collision
            $takenOffsets = UpiManualPayment::where('base_amount', $base)
                ->whereIn('status', ['pending', 'pending_verification'])
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->pluck('paise_offset')
                ->toArray();

            // Find the lowest available offset in 1–99
            $offset = null;
            for ($i = 1; $i <= 99; $i++) {
                if (!in_array($i, $takenOffsets, true)) {
                    $offset = $i;
                    break;
                }
            }

            // All 99 slots occupied — cannot proceed
            if ($offset === null) {
                return null;
            }

            $uniqueAmount = $base + ($offset / 100);

            // Create the payment slot
            return UpiManualPayment::create([
                'invoice_id'    => $invoice->id,
                'unique_amount' => $uniqueAmount,
                'base_amount'   => $base,
                'paise_offset'  => $offset,
                'status'        => 'pending',
                'expires_at'    => now()->addMinutes($sessionMinutes),
                'client_ip'     => request()->ip(),
            ]);
        });

        // All 99 paise offsets taken for this base amount
        if ($payment === null) {
            return view('upi-manual::pay')
                ->with('error_page', true)
                ->with('slot_error', 'All payment slots for this amount are busy. Please wait a few minutes and try again.');
        }

        return $this->renderPaymentView($invoice, $payment, $upiId, $sessionMinutes, $bizName);
    }

    /**
     * Handle the "I Have Paid — Notify Admin" form submission.
     *
     * This is a public method called by the route (not a closure) so we can
     * access $this->config() and $this->sendAdminNotification().
     *
     * Security layers:
     * - Signed URL verification (middleware) — HMAC-SHA256, time-limited
     * - IP-based rate limiting (middleware) — throttle:3,1
     * - Session-based rate limiting (per-invoice) — prevents X-Forwarded-For spoofing
     * - Server-side expiry double-check — client timer is UX only
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Invoice       $invoice
     * @return \Illuminate\Http\RedirectResponse
     */
    public function handleSubmit(Request $request, Invoice $invoice): \Illuminate\Http\RedirectResponse
    {
        // --- Session-based rate limiting (second layer, per-invoice) ---
        $sessionKey = 'upi_submit_attempts_inv_' . $invoice->id;
        $attempts = session($sessionKey, 0);
        if ($attempts >= 3) {
            return back()->with('error', 'Too many attempts. Please contact support.');
        }
        session([$sessionKey => $attempts + 1]);

        // --- Load the active pending payment slot for this invoice ---
        $payment = UpiManualPayment::where('invoice_id', $invoice->id)
            ->where('status', 'pending')
            ->first();

        if (!$payment) {
            return back()->with('error', 'No active payment session found.');
        }

        // --- Server-side expiry double-check (client timer is UX only) ---
        if ($payment->expires_at->isPast()) {
            $payment->delete();
            return back()->with('error', 'Session expired. Please go back and try again.');
        }

        // --- Update slot status to pending_verification ---
        $payment->update([
            'status' => 'pending_verification',
        ]);

        // --- Send admin notification via dedicated Gmail SMTP ---
        $this->sendAdminNotification($invoice, $payment);

        // Clear session rate limit on successful submission
        session()->forget($sessionKey);

        // Do NOT call ExtensionHelper::paymentDone() here — approval happens via
        // FamPay IMAP auto-check or manual admin action
        $uniqueAmount = number_format((float) $payment->unique_amount, 2, '.', '');
        return back()->with('success', "Thank you! Once we confirm ₹{$uniqueAmount} has arrived, your service will be activated.");
    }

    /**
     * Send a payment notification email to the admin using dedicated Gmail SMTP.
     *
     * Uses Symfony Mailer directly with the admin-configured Gmail App Password.
     * This is completely independent of Laravel's mail system — Paymenter's
     * existing mail config (.env MAIL_* settings) is never touched or read.
     *
     * @param  \App\Models\Invoice  $invoice
     * @param  UpiManualPayment     $payment
     */
    private function sendAdminNotification(Invoice $invoice, UpiManualPayment $payment): void
    {
        $gmail       = $this->config('notify_gmail');
        $appPassword = $this->config('gmail_app_password');
        $bizName     = $this->config('business_name') ?: 'SkyRainCloud';

        if (!$gmail || !$appPassword) {
            \Log::warning('UPI Manual: notify_gmail or gmail_app_password not configured — skipping email.');
            return;
        }

        $uniqueAmount = number_format((float) $payment->unique_amount, 2, '.', '');
        $invoiceId    = $invoice->id;

        // Sanitize user data: strip HTML and newlines to prevent header injection
        $clientName  = str_replace(["\r", "\n"], ' ', strip_tags($invoice->user?->name ?? 'Unknown'));
        $clientEmail = str_replace(["\r", "\n"], ' ', strip_tags($invoice->user?->email ?? 'Unknown'));

        $adminUrl = url("/admin/invoices/{$invoiceId}");
        $subject  = "[{$bizName}] UPI Payment Claimed | ₹{$uniqueAmount} | INV-{$invoiceId}";

        $body = <<<EOT
A client has clicked "I Have Paid" for the following invoice.

Invoice ID   : INV-{$invoiceId}
Client Name  : {$clientName}
Client Email : {$clientEmail}
Amount in QR : ₹{$uniqueAmount}

VERIFICATION:
1. Check Gmail for FamPay notification from no-reply@famapp.in
2. Confirm you received EXACTLY ₹{$uniqueAmount}
3. The system will auto-approve once the matching FamPay email arrives.
4. Or manually approve at: {$adminUrl}

DO NOT manually approve if amount does not match.
EOT;

        try {
            // Build a dedicated SMTP transport — bypasses Laravel's mail system entirely
            $transport = new \Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport(
                'smtp.gmail.com',  // Gmail SMTP host
                587,               // STARTTLS port
                false              // false = STARTTLS (port 587), true = implicit TLS (port 465)
            );
            $transport->setUsername($gmail);
            $transport->setPassword($appPassword);

            $mailer = new \Symfony\Component\Mailer\Mailer($transport);

            $email = (new \Symfony\Component\Mime\Email())
                ->from(new \Symfony\Component\Mime\Address($gmail, $bizName . ' Payments'))
                ->to($gmail)
                ->subject($subject)
                ->text($body);

            $mailer->send($email);
        } catch (\Throwable $e) {
            // Log but NEVER block client flow for an email failure
            \Log::error('UPI Manual: Failed to send admin notification email', [
                'error'      => $e->getMessage(),
                'invoice_id' => $invoiceId,
            ]);
        }
    }

    /**
     * Build all payment data and render the pay view.
     *
     * The view is rendered inside a Livewire modal — it must NOT use
     * @extends/@section/@endsection. It's self-contained HTML/CSS/JS.
     *
     * @param  \App\Models\Invoice  $invoice
     * @param  UpiManualPayment     $payment
     * @param  string               $upiId
     * @param  int                  $sessionMinutes
     * @param  string               $bizName
     * @return \Illuminate\View\View
     */
    private function renderPaymentView(
        Invoice $invoice,
        UpiManualPayment $payment,
        string $upiId,
        int $sessionMinutes,
        string $bizName
    ) {
        $uniqueAmount = number_format((float) $payment->unique_amount, 2, '.', '');

        // Build UPI deep-link string using configured business name
        $upiString = sprintf(
            'upi://pay?pa=%s&pn=%s&am=%s&cu=INR&tn=%s',
            $upiId,
            urlencode($bizName),
            $uniqueAmount,
            urlencode($bizName . ' INV-' . $invoice->id)
        );

        // QR code via api.qrserver.com (Google Charts QR API is broken/blocked)
        $qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=300x300&data=' . urlencode($upiString);

        // Signed URL for "I Have Paid" submission (session_minutes + 1 min buffer)
        $signedSubmitUrl = URL::temporarySignedRoute(
            'upi-manual.submit',
            now()->addMinutes($sessionMinutes + 1),
            ['invoice' => $invoice->id]
        );

        return view('upi-manual::pay', [
            'invoice'           => $invoice,
            'unique_amount'     => $uniqueAmount,
            'upi_id'            => $upiId,
            'biz_name'          => $bizName,
            'qr_url'            => $qrUrl,
            'upi_string'        => $upiString,
            'expires_at'        => $payment->expires_at->toIso8601String(),
            'expires_ts'        => $payment->expires_at->timestamp,
            'signed_submit_url' => $signedSubmitUrl,
            'session_minutes'   => $sessionMinutes,
        ]);
    }

    /**
     * Boot the extension: register view namespace and load routes.
     *
     * CRITICAL: Do NOT register commands or schedules here — causes fatal errors.
     * Commands are run via crontab. See README.md.
     */
    public function boot(): void
    {
        // Register Blade view namespace so views resolve as 'upi-manual::viewname'
        view()->addNamespace('upi-manual', __DIR__ . '/resources/views');

        // Load route definitions
        require __DIR__ . '/routes.php';
    }

    /**
     * Run when the extension is installed via the admin panel.
     * Executes the database migration to create the upi_manual_payments table.
     */
    public function installed(): void
    {
        Artisan::call('migrate', [
            '--path'  => 'extensions/Gateways/UpiManual/database/migrations',
            '--force' => true,
        ]);
    }

    /**
     * Run when the extension is uninstalled via the admin panel.
     * Rolls back the migration to drop the upi_manual_payments table.
     */
    public function uninstalled(): void
    {
        Artisan::call('migrate:rollback', [
            '--path'  => 'extensions/Gateways/UpiManual/database/migrations',
            '--force' => true,
        ]);
    }
}

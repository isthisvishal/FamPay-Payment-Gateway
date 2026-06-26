# UPI Manual Payment Gateway for Paymenter

Open-source UPI manual payment gateway for [Paymenter](https://paymenter.org) billing panel.
Designed for Indian hosting businesses accepting UPI payments without a payment API.

## How Auto-Approval Works
1. Client pays exact paise amount (₹100.02 etc.)
2. FamPay sends email to your Gmail from no-reply@famapp.in
3. upi:process-fampay-emails runs every minute via cron
4. Connects to Gmail via IMAP, finds unread FamPay received-money emails
5. Parses amount, matches to pending slot by unique_amount
6. Calls ExtensionHelper::addPayment($invoice->id, null, $amount, 0, $utr) to approve
7. Payment page polls /upi-manual/invoice-status/{id} every 5 seconds
8. When status becomes 'paid', page redirects to invoice with ?checkPayment
9. Paymenter shows "The invoice has been paid" and provisions the service

> **The paise offset IS the payment identifier.** The exact amount (₹100.03 vs ₹100.04) distinguishes payments. Zero user input needed.

## Requirements

- Paymenter v2 (Laravel-based)
- PHP 8.1+ with IMAP extension
- MySQL / MariaDB / PostgreSQL
- Gmail account with 2-Step Verification enabled
- No additional Composer packages required

## Installation

### 1. Copy Extension Files

```bash
cd /var/www/paymenter
cp -r /path/to/UpiManual extensions/Gateways/UpiManual
```

### 2. Configure Gateway in Paymenter Admin

1. Go to **Admin → Extensions → Gateways → Create**
2. Select **UPI Manual** and click **Create**
3. Fill in all configuration fields:

| Field | Description |
|-------|-------------|
| **UPI ID** | Your UPI address (e.g. `9876543210@ybl` or `name@fam`) |
| **Business Name** | Appears in UPI payment note (e.g. `SkyRainCloud`) |
| **Session Duration** | How long the QR stays valid in minutes (recommended: `7`) |
| **Max Active Sessions Per IP** | Prevents abuse (recommended: `2`) |
| **Gmail Address** | Where FamPay notifications arrive |
| **Gmail App Password** | 16-char App Password (see setup below) |

---

### Post-Installation Steps

#### 1. Register Commands
Add to routes/console.php in your Paymenter root:
```php
// UPI Manual Gateway Commands
if (class_exists(\Paymenter\Extensions\Gateways\UpiManual\Console\ProcessFamPayEmails::class)) {
    app(\Illuminate\Contracts\Console\Kernel::class)->registerCommand(
        app(\Paymenter\Extensions\Gateways\UpiManual\Console\ProcessFamPayEmails::class)
    );
    app(\Illuminate\Contracts\Console\Kernel::class)->registerCommand(
        app(\Paymenter\Extensions\Gateways\UpiManual\Console\ExpireUpiPayments::class)
    );
}
```

#### 2. Add Invoice Status Route
Add to routes/web.php in your Paymenter root:
```php
// UPI Manual — invoice payment status check endpoint
Route::get('/upi-manual/invoice-status/{invoice}', function (\App\Models\Invoice $invoice) {
    return response()->json(['status' => $invoice->status]);
})->name('upi-manual.invoice-status');
```

#### 3. Add Timer + Polling Script to Invoice View
Add the MutationObserver script to the end of:
`themes/lucentui/views/invoices/show.blade.php`

```html
<script>
(function() {
    var iv = null;

    function startTimer(c) {
        if (c.upiTs) return;
        var el = document.getElementById('timer-text');
        if (!el) return;
        c.upiTs = true;
        var ts = parseInt(c.getAttribute('data-expires-ts')) * 1000;
        var badge = document.getElementById('upi-timer');
        var pc = document.getElementById('payment-content');
        var ov = document.getElementById('expired-overlay');
        var ab = document.getElementById('upi-app-btn');
        function tick() {
            var r = Math.floor((ts - Date.now()) / 1000);
            if (r <= 0) {
                el.textContent = '00:00';
                if (badge) badge.className = 'upi-timer danger';
                if (pc) pc.classList.add('blurred');
                if (ov) ov.style.display = 'flex';
                if (ab) { ab.style.pointerEvents='none'; ab.style.opacity='0.5'; }
                clearInterval(iv); return;
            }
            var m = Math.floor(r/60), s = r%60;
            el.textContent = (m<10?'0':'')+m+':'+(s<10?'0':'')+s;
            if (badge) badge.className = 'upi-timer'+(r<=60?' danger':r<=180?' warning':'');
        }
        if (iv) clearInterval(iv);
        tick(); iv = setInterval(tick, 1000);
    }

    function startPoll(c) {
        if (c.upiPoll) return;
        c.upiPoll = true;
        var iid = c.getAttribute('data-invoice-id');
        var inum = c.getAttribute('data-invoice-number');
        if (!iid || !inum) return;
        var rurl = '/invoices/' + inum + '?checkPayment';
        function chk() {
            fetch('/upi-manual/invoice-status/' + iid, {headers: {'Accept': 'application/json'}})
            .then(function(r) { return r.json(); })
            .then(function(d) { if (d && d.status === 'paid') window.location.href = rurl; })
            .catch(function() {});
        }
        setInterval(chk, 5000);
        chk();
        // Fallback redirect after 3 minutes in case polling fails
        setTimeout(function() { window.location.href = rurl; }, 180000);
    }

    new MutationObserver(function() {
        var c = document.querySelector('.upi-pay-container[data-expires-ts]');
        if (c && !c.upiTs) startTimer(c);
        if (c && !c.upiPoll) startPoll(c);
    }).observe(document.body, {childList:true, subtree:true});
})();
</script>
```
*Note: Must be reapplied if LucentUI theme is updated.*

#### 4. Install PHP IMAP Extension
```bash
apt install php8.3-imap -y && systemctl restart php8.3-fpm
```

#### 5. Enable Gmail IMAP
Gmail → Settings → See all settings → Forwarding and POP/IMAP → Enable IMAP → Save

#### 6. Add Crontab Entries
crontab -e

Add:
```cron
* * * * * cd /var/www/paymenter && php artisan upi:process-fampay-emails >> /var/log/upi-fampay.log 2>&1
* * * * * cd /var/www/paymenter && php artisan upi:expire-payments >> /dev/null 2>&1
```

#### 7. Mark Existing Gmail Emails as Read (first install only)
Run once via php artisan tinker to prevent processing thousands of old FamPay emails:
```php
$settings = DB::table('settings')
    ->join('extensions', 'settings.settingable_id', '=', 'extensions.id')
    ->where('extensions.extension', 'UpiManual')
    ->where('extensions.type', 'gateway')
    ->whereIn('settings.key', ['notify_gmail', 'gmail_app_password'])
    ->pluck('settings.value', 'settings.key');
$mailbox = imap_open('{imap.gmail.com:993/imap/ssl}INBOX', $settings['notify_gmail'], $settings['gmail_app_password'], 0, 1, ['DISABLE_AUTHENTICATOR' => 'GSSAPI']);
$uids = imap_search($mailbox, 'UNSEEN FROM "no-reply@famapp.in"', SE_UID);
if ($uids) { imap_setflag_full($mailbox, implode(',', $uids), '\\Seen', ST_UID); echo count($uids) . ' emails marked read'; }
imap_close($mailbox);
```

---

## Gmail App Password Setup

The gateway uses a **Gmail App Password** for both:
- Sending notification emails (SMTP)
- Reading FamPay payment notifications (IMAP)

This is completely independent of Paymenter's mail configuration. Your `.env` MAIL_* settings are never touched.

### Steps:

1. Go to [myaccount.google.com](https://myaccount.google.com) → **Security**
2. Ensure **2-Step Verification** is enabled (required for App Passwords)
3. Go to **2-Step Verification** → scroll to **App Passwords**
4. Click **Create** → name it `Paymenter UPI Gateway`
5. Copy the 16-character password (format: `xxxx xxxx xxxx xxxx`)
6. Paste into the **Gmail App Password** field in gateway settings (spaces are fine)

> ⚠️ This is **NOT** your Gmail login password. It's a separate app-specific password that can be revoked anytime.

## File Structure

```
extensions/Gateways/UpiManual/
├── UpiManual.php               # Main gateway class
├── UpiManualPayment.php        # Eloquent model
├── routes.php                  # POST route for "I Have Paid"
├── README.md                   # This file
├── Console/
│   ├── ExpireUpiPayments.php   # Cleanup expired slots
│   └── ProcessFamPayEmails.php # IMAP auto-approval
├── database/
│   └── migrations/
│       └── 2024_01_01_000000_create_upi_manual_payments_table.php
└── resources/
    └── views/
        └── pay.blade.php       # Payment page (Livewire modal)
```

## Security Features

| Feature | Implementation |
|---------|---------------|
| **Signed URLs** | `URL::temporarySignedRoute()` (HMAC-SHA256) — cannot be forged or replayed |
| **Zero user input** | No text inputs. Fully automated, no manual buttons |
| **Paise-offset identification** | Unique amount (₹X.01–₹X.99) identifies each payment |
| **DB transaction + row locking** | `lockForUpdate()` prevents offset collision under concurrent load |
| **Per-IP slot limiting** | Configurable max concurrent sessions per IP prevents DoS |
| **Session-based rate limiting** | Second layer per invoice, immune to X-Forwarded-For spoofing |
| **IP-based rate limiting** | `throttle:3,1` middleware — 3 requests per minute per IP |
| **Server-side expiry** | Enforced on submission — client timer is UX only |
| **Amount integrity** | `unique_amount` read from DB only, never from request input |
| **Email isolation** | Dedicated Symfony Mailer SMTP transport — Paymenter mail config untouched |
| **IMAP duplicate prevention** | Emails marked read immediately after processing |
| **Exact amount matching** | IMAP auto-approval only triggers on exact paise match — no fuzzy matching |
| **CSRF protection** | All forms include `@csrf`, route uses `web` middleware |
| **Header injection prevention** | Client data sanitized before email composition |

## Manual Approval (Fallback)

If auto-approval doesn't trigger (e.g. IMAP down, email parsing fails):

1. Check your Gmail for the FamPay notification
2. Note the exact paise amount received
3. Go to **Admin → Invoices → INV-{id}**
4. Approve the invoice manually

## Uninstallation

1. Go to **Admin → Extensions → Gateways → UPI Manual → Disable → Uninstall**
2. This rolls back the migration and drops the `upi_manual_payments` table
3. Remove the crontab entries for `upi:process-fampay-emails` and `upi:expire-payments`

## Troubleshooting

### IMAP connection fails
- Ensure Gmail IMAP is enabled (Settings → Forwarding and POP/IMAP)
- Verify App Password is correct (try regenerating)
- Check PHP IMAP extension: `php -m | grep imap`

### Timer doesn't start in payment modal
- The payment page is rendered inside a Livewire modal — the timer uses a self-invoking function with retries
- Check browser console for JavaScript errors

### Payment not auto-approving
- Check cron is running: `grep upi /var/log/syslog`
- Check IMAP logs: `cat /var/log/upi-fampay.log`
- Run manually: `php artisan upi:process-fampay-emails`

### QR code not loading
- Uses api.qrserver.com — ensure outbound HTTPS is not blocked

## License

MIT

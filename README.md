# UPI Manual / FamPay Payment Gateway for Paymenter

A production-ready, zero-transaction-fee UPI payment gateway extension for the [Paymenter](https://paymenter.org) billing panel. Designed for Indian businesses to accept instant UPI payments with **automated background verification** via FamPay notifications and a **modern Razorpay-inspired checkout modal UI**.

---

## ✨ Features

- **Razorpay-Grade Checkout Modal**: Centered popup dialog with clean neutral backdrop blur, merchant branding, and crisp typography.
- **Pure UPI Ecosystem**: Clean official NPCI UPI branding with Google Pay, PhonePe, Paytm, and BHIM badges.
- **Deep-Link & Fallback QR**: One-tap intent payment (`Pay via UPI App`) on mobile and reliable dual-fallback QR generation on desktop.
- **Live Reactive Countdown Timer**: 7-minute slot reservation timer powered by Alpine.js and Livewire `@script` directives with clock-skew protection.
- **Instant Modal Dismissal**: One-click Cross (`✕`) button, Escape key (`Esc`), and backdrop click that cleanly closes both the gateway popup and Paymenter's parent modal.
- **Animated Success Receipt**: Authentic green animated circular checkmark, transaction summary card, and automatic redirect progress bar.
- **Session Expired UI**: Clean timeout warning card with refund reassurance notice and a one-tap retry button.
- **Automated Verification (FamPay IMAP)**: Background cron job reads FamPay payment emails via IMAP and matches the unique paise offset (e.g., ₹149.03) to auto-approve invoices instantly.
- **Zero API / Platform Fees**: No Razorpay/Cashfree KYC or per-transaction gateway percentage charges required.

---

## 📋 Requirements

- **Paymenter**: 1.5.8+ (Laravel & Livewire 3 based)
- **PHP**: 8.1+ with `php-imap` extension installed
- **Database**: MySQL / MariaDB / PostgreSQL
- **FamPay & Gmail**: FamPay account sending transaction alert emails to a Gmail account with 2-Step Verification & App Password enabled.

---

## 🚀 Installation

### 1. Copy Extension Files
Clone or copy this repository into your Paymenter extensions directory:
```bash
cd /var/www/paymenter
cp -r /path/to/UpiManual extensions/Gateways/UpiManual
chown -R www-data:www-data extensions/Gateways/UpiManual
```

### 2. Install PHP IMAP Extension
If not already installed on your server:
```bash
sudo apt update && sudo apt install php8.3-imap -y
sudo systemctl restart php8.3-fpm
```

### 3. Register Gateway Commands in Paymenter
Add the background commands to `routes/console.php` in your Paymenter root directory:
```php
// UPI Manual / FamPay Gateway Commands
if (class_exists(\Paymenter\Extensions\Gateways\UpiManual\Console\ProcessFamPayEmails::class)) {
    app(\Illuminate\Contracts\Console\Kernel::class)->registerCommand(
        app(\Paymenter\Extensions\Gateways\UpiManual\Console\ProcessFamPayEmails::class)
    );
    app(\Illuminate\Contracts\Console\Kernel::class)->registerCommand(
        app(\Paymenter\Extensions\Gateways\UpiManual\Console\ExpireUpiPayments::class)
    );
}
```

### 4. Enable Gateway in Admin Panel
1. Log in to your Paymenter Admin Dashboard.
2. Navigate to **Admin → Extensions → Gateways**.
3. Locate **UPI Manual** and click **Create / Enable**.
4. Configure the settings:

| Setting | Description | Example |
| :--- | :--- | :--- |
| **UPI ID** | Your receiver VPA / UPI address | `name@fam` or `9876543210@ybl` |
| **Business Name** | Store name shown on UPI apps & QR note | `SkyRainCloud` |
| **Session Duration** | QR validity duration in minutes | `7` (Recommended) |
| **Max Active Sessions Per IP** | Concurrent active pending slots per IP | `2` |
| **Gmail Address** | Gmail address receiving FamPay notifications | `payments@gmail.com` |
| **Gmail App Password** | 16-character Google App Password | `xxxx xxxx xxxx xxxx` |

> 💡 **How to generate a Gmail App Password:**
> 1. Open [Google Account Security](https://myaccount.google.com/security).
> 2. Enable **2-Step Verification**.
> 3. Search for **App Passwords** → Create one named `Paymenter UPI`.
> 4. Paste the 16-character code into the gateway configuration.

---

### 5. Setup Cron Jobs
Run crontab on your server to automate payment verification and expired slot cleanup:
```bash
crontab -e
```
Add the following entries:
```cron
* * * * * cd /var/www/paymenter && php artisan upi:process-fampay-emails >> /var/log/upi-fampay.log 2>&1
* * * * * cd /var/www/paymenter && php artisan upi:expire-payments >> /dev/null 2>&1
```

### 6. Clear Cache
Flush compiled views and caches:
```bash
cd /var/www/paymenter
php artisan optimize:clear
sudo systemctl restart php8.3-fpm
```

---

## 📁 Directory Structure

```
UpiManual/
├── Console/
│   ├── ExpireUpiPayments.php        # Cleans up expired slots (>7 mins)
│   └── ProcessFamPayEmails.php      # IMAP background auto-approval worker
├── database/
│   └── migrations/
│       └── 2024_01_01_000000_create_upi_manual_payments_table.php
├── resources/
│   └── views/
│       └── pay.blade.php            # Self-contained Razorpay modal UI
├── routes.php                       # Live invoice payment status endpoint
├── UpiManual.php                    # Extension definition & gateway logic
├── UpiManualPayment.php             # Eloquent model for payments
├── logics.md                        # Technical overview of verification logic
├── LICENSE                          # MIT License
└── README.md
```

---

## 🔒 Security & Verification Logic

1. **Unique Paise Offsets**: When an invoice of ₹100 is opened, the gateway reserves a temporary slot with an exact paise offset (e.g. ₹100.01, ₹100.02).
2. **Deterministic Auto-Approval**: When the customer pays the exact amount, FamPay sends an email notification. The background worker parses the email, extracts the exact amount, identifies the invoice, and automatically marks it as `PAID`.
3. **No Man-in-the-Middle Risk**: Customers do not enter manual UTRs, preventing fraudulent confirmation attempts.
4. **Auto-Expiry**: Reserved amounts automatically release after the session duration expires if unpaid.

For deeper technical details on the architecture and email parsing rules, see [logics.md](logics.md).

---

## 📄 License

This project is open-source software licensed under the [MIT License](LICENSE).

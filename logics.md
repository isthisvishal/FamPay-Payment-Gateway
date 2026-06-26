# FamPay Payment Gateway Logics

This document describes the core logic, architecture, security features, and automated verification mechanism of the UPI Manual gateway for Paymenter.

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

## The Paise-Offset Logic
- **The paise offset IS the payment identifier.** The exact amount (e.g., ₹100.03 vs ₹100.04) distinguishes payments. No manual UTR entry is needed.
- Up to 99 unique slots (paise offsets from 0.01 to 0.99) are available concurrently for each base amount to prevent conflicts under concurrent load.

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

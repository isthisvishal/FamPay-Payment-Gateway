{{--
    UPI Manual Payment Page

    CRITICAL: This view is rendered inside a Livewire modal.
    - Do NOT use @extends, @section, or @endsection
    - Must be self-contained HTML/CSS/JS
    - Timer JS uses self-invoking function with retry + livewire:morphed listener
    - Uses data-expires-ts (Unix timestamp integer) — no Carbon parsing in blade
    - No user input fields — single "I Have Paid" button only

    Variables from UpiManual::renderPaymentView():
    $invoice, $unique_amount, $upi_id, $qr_url, $upi_string,
    $expires_at, $expires_ts, $signed_submit_url, $session_minutes

    Error page variables (slot allocation failure):
    $error_page (bool), $slot_error (string)
--}}

{{-- Error page: shown when all slots are busy or IP limit reached --}}
@if(!empty($error_page))
<div class="upi-pay-container" style="text-align: center; padding: 3rem 1rem;">
    <div style="max-width: 420px; margin: 0 auto; background: #fef2f2; border: 1px solid #fecaca; border-radius: 0.75rem; padding: 2rem;">
        <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="margin-bottom: 1rem;"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
        <h2 style="color: #991b1b; font-size: 1.25rem; margin: 0 0 0.75rem;">Payment Slots Busy</h2>
        <p style="color: #7f1d1d; font-size: 0.9rem; line-height: 1.6; margin: 0;">{{ $slot_error }}</p>
    </div>
</div>
@else
{{-- Normal payment page --}}
<div class="upi-pay-container" data-expires-ts="{{ $expires_ts }}" data-invoice-id="{{ $invoice->id }}" data-invoice-number="{{ $invoice->number }}">

    {{-- Flash messages from session (success/error after form submit) --}}
    @if(session('success'))
        <div class="upi-alert upi-alert-success">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
            <span>{{ session('success') }}</span>
        </div>
    @endif
    @if(session('error'))
        <div class="upi-alert upi-alert-error">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
            <span>{{ session('error') }}</span>
        </div>
    @endif
    @if($errors->any())
        <div class="upi-alert upi-alert-error">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    {{-- Header with UPI logo and countdown timer --}}
    <div class="upi-header">
        <div class="upi-logo">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 75 75" width="48" height="48">
                <rect width="75" height="75" rx="12" fill="#fff"/>
                <path d="M45.13 14.47l-9.87 46.06h-8.52l9.87-46.06h8.52z" fill="#097939"/>
                <path d="M54.6 14.47L40.1 60.53h-8.52l14.5-46.06H54.6z" fill="#ED752E"/>
                <path d="M28.5 14.47L14.01 60.53h-8.52L20 14.47h8.5z" fill="#097939"/>
            </svg>
            <h1>Pay via UPI</h1>
        </div>
        <div class="upi-timer" id="upi-timer">
            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
            <span id="timer-text">{{ str_pad((int)$session_minutes, 2, '0', STR_PAD_LEFT) }}:00</span>
        </div>
    </div>

    {{-- Important notice: exact amount warning --}}
    <div class="upi-notice">
        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        <div>
            <strong>Important:</strong> You MUST pay <strong>EXACTLY ₹{{ $unique_amount }}</strong> — do not round up or down.
            This specific amount is used to identify your payment. Paying a different amount will delay activation.
        </div>
    </div>

    {{-- Payment content section (blurred on expiry via JS) --}}
    <div class="upi-payment-content" id="payment-content">

        {{-- QR Code (api.qrserver.com — Google Charts QR API is broken) --}}
        <div class="upi-qr-section">
            <div class="upi-qr-wrapper">
                <img src="{{ $qr_url }}" alt="UPI QR Code for ₹{{ $unique_amount }}" width="300" height="300" id="upi-qr-img">
            </div>
        </div>

        {{-- UPI ID and Amount display --}}
        <div class="upi-details">
            <div class="upi-detail-row">
                <span class="upi-detail-label">UPI ID</span>
                <span class="upi-detail-value upi-id-text" id="upi-id-text">{{ $upi_id }}</span>
            </div>
            <div class="upi-amount-display">
                <span class="upi-amount-label">Amount to Pay</span>
                <span class="upi-amount-value">₹{{ $unique_amount }}</span>
            </div>
        </div>

        {{-- Pay via UPI App deep-link button (opens UPI app on mobile) --}}
        <a href="{{ $upi_string }}" class="upi-app-button" id="upi-app-btn">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="2" width="14" height="20" rx="2" ry="2"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>
            Pay via UPI App
        </a>

        {{-- Informational auto notice --}}
        <div class="upi-auto-notice">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
            <div>
                <strong>After paying</strong> — just wait. Your service activates automatically within 1–2 minutes once we detect your payment.
                <br><small>No button to click. No form to fill. Fully automatic.</small>
            </div>
        </div>
    </div>

    {{-- Expired overlay (hidden by default, shown when timer hits 0) --}}
    <div class="upi-expired-overlay" id="expired-overlay" style="display: none;">
        <div class="upi-expired-content">
            <svg xmlns="http://www.w3.org/2000/svg" width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
            <h2>Session Expired</h2>
            <p>This payment session has expired. Please go back and refresh to start a new session.</p>
        </div>
    </div>

    {{-- Footer note --}}
    <div class="upi-footer-note">
        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
        Your payment is verified automatically. Service activates within 1–2 minutes of payment.
    </div>
</div>

<style>
    .upi-pay-container {
        max-width: 480px;
        margin: 2rem auto;
        padding: 0 1rem;
        position: relative;
        font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
    }

    /* Flash alert styles */
    .upi-alert {
        display: flex; align-items: flex-start; gap: 0.75rem;
        padding: 0.875rem 1rem; border-radius: 0.625rem;
        margin-bottom: 1rem; font-size: 0.9rem; line-height: 1.5;
        animation: upi-slideDown 0.3s ease-out;
    }
    .upi-alert svg { flex-shrink: 0; margin-top: 0.1rem; }
    .upi-alert-success { background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; }
    .upi-alert-error { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }

    /* Header */
    .upi-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem; }
    .upi-logo { display: flex; align-items: center; gap: 0.75rem; }
    .upi-logo h1 { font-size: 1.5rem; font-weight: 700; margin: 0; color: #1e293b; }

    /* Countdown timer badge */
    .upi-timer {
        display: flex; align-items: center; gap: 0.4rem;
        background: #f1f5f9; padding: 0.5rem 0.875rem; border-radius: 2rem;
        font-size: 0.95rem; font-weight: 600; color: #334155;
        border: 1px solid #e2e8f0; transition: all 0.3s ease;
    }
    .upi-timer.warning { background: #fef3c7; color: #92400e; border-color: #fcd34d; }
    .upi-timer.danger { background: #fee2e2; color: #991b1b; border-color: #fca5a5; animation: upi-pulse 1s ease-in-out infinite; }

    /* Important amount notice */
    .upi-notice {
        display: flex; align-items: flex-start; gap: 0.75rem;
        background: linear-gradient(135deg, #fffbeb, #fef3c7);
        border: 1px solid #f59e0b; border-radius: 0.75rem;
        padding: 1rem 1.125rem; margin-bottom: 1.5rem;
        font-size: 0.875rem; line-height: 1.6; color: #78350f;
    }
    .upi-notice svg { flex-shrink: 0; color: #d97706; margin-top: 0.1rem; }
    .upi-notice strong { color: #92400e; }

    /* Payment content — blurred on expiry */
    .upi-payment-content { transition: filter 0.5s ease; }
    .upi-payment-content.blurred { filter: blur(8px) opacity(0.4); pointer-events: none; user-select: none; }

    /* QR code section */
    .upi-qr-section { display: flex; justify-content: center; margin-bottom: 1.5rem; }
    .upi-qr-wrapper {
        background: #fff; padding: 1rem; border-radius: 1rem;
        box-shadow: 0 4px 24px rgba(0, 0, 0, 0.08), 0 1px 4px rgba(0, 0, 0, 0.04);
        border: 1px solid #e2e8f0;
    }
    .upi-qr-wrapper img { display: block; border-radius: 0.5rem; }

    /* UPI ID + amount details card */
    .upi-details { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 0.75rem; padding: 1rem 1.25rem; margin-bottom: 1.25rem; }
    .upi-detail-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.75rem; padding-bottom: 0.75rem; border-bottom: 1px solid #e2e8f0; }
    .upi-detail-label { font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.05em; color: #64748b; font-weight: 600; }
    .upi-detail-value { font-weight: 700; color: #1e293b; font-size: 0.95rem; user-select: all; cursor: text; }
    .upi-amount-display { display: flex; justify-content: space-between; align-items: center; }
    .upi-amount-label { font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.05em; color: #64748b; font-weight: 600; }
    .upi-amount-value { font-size: 1.75rem; font-weight: 800; color: #059669; letter-spacing: -0.02em; }

    /* Pay via UPI App deep-link button */
    .upi-app-button {
        display: flex; align-items: center; justify-content: center; gap: 0.5rem;
        width: 100%; padding: 0.875rem 1.5rem;
        background: linear-gradient(135deg, #097939, #0a8f44); color: #fff;
        font-size: 1rem; font-weight: 600; border: none; border-radius: 0.75rem;
        text-decoration: none; cursor: pointer; transition: all 0.2s ease;
        box-shadow: 0 2px 8px rgba(9, 121, 57, 0.3); margin-bottom: 1.5rem;
    }
    .upi-app-button:hover { background: linear-gradient(135deg, #076b30, #097939); box-shadow: 0 4px 16px rgba(9, 121, 57, 0.4); transform: translateY(-1px); color: #fff; text-decoration: none; }
    .upi-app-button:active { transform: translateY(0); }

    /* Auto notice styles */
    .upi-auto-notice {
        display: flex; align-items: flex-start; gap: 0.75rem;
        background: linear-gradient(135deg, #ecfdf5, #d1fae5);
        border: 1px solid #6ee7b7; border-radius: 0.75rem;
        padding: 1rem 1.125rem; margin-bottom: 1.5rem;
        font-size: 0.875rem; line-height: 1.6; color: #065f46;
    }
    .upi-auto-notice svg { flex-shrink: 0; color: #059669; margin-top: 0.1rem; }
    .upi-auto-notice strong { color: #047857; }
    .upi-auto-notice small { color: #6b7280; font-size: 0.75rem; }

    /* Expired overlay */
    .upi-expired-overlay {
        position: absolute; top: 0; left: 0; right: 0; bottom: 0;
        display: flex; align-items: center; justify-content: center;
        z-index: 50; animation: upi-fadeIn 0.5s ease-out;
    }
    .upi-expired-content {
        background: rgba(255, 255, 255, 0.95); backdrop-filter: blur(4px);
        padding: 2.5rem; border-radius: 1rem; text-align: center;
        box-shadow: 0 8px 32px rgba(0, 0, 0, 0.12); border: 1px solid #e5e7eb;
        max-width: 360px;
    }
    .upi-expired-content svg { color: #dc2626; margin-bottom: 1rem; }
    .upi-expired-content h2 { font-size: 1.5rem; font-weight: 700; color: #dc2626; margin: 0 0 0.75rem; }
    .upi-expired-content p { font-size: 0.9rem; color: #6b7280; line-height: 1.6; margin: 0; }

    /* Footer note */
    .upi-footer-note {
        display: flex; align-items: center; justify-content: center; gap: 0.4rem;
        font-size: 0.775rem; color: #9ca3af; text-align: center;
        padding-top: 0.5rem; padding-bottom: 2rem;
    }

    /* Animations */
    @keyframes upi-slideDown { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
    @keyframes upi-fadeIn { from { opacity: 0; } to { opacity: 1; } }
    @keyframes upi-pulse { 0%, 100% { opacity: 1; } 50% { opacity: 0.7; } }

    /* Dark mode support */
    @media (prefers-color-scheme: dark) {
        .upi-logo h1 { color: #f1f5f9; }
        .upi-timer { background: #1e293b; color: #e2e8f0; border-color: #334155; }
        .upi-timer.warning { background: #451a03; color: #fbbf24; border-color: #92400e; }
        .upi-timer.danger { background: #450a0a; color: #fca5a5; border-color: #991b1b; }
        .upi-notice { background: linear-gradient(135deg, #451a03, #78350f); border-color: #92400e; color: #fef3c7; }
        .upi-notice strong { color: #fbbf24; }
        .upi-qr-wrapper { background: #fff; }
        .upi-details { background: #1e293b; border-color: #334155; }
        .upi-detail-row { border-bottom-color: #334155; }
        .upi-detail-label { color: #94a3b8; }
        .upi-detail-value { color: #f1f5f9; }
        .upi-amount-label { color: #94a3b8; }
        .upi-amount-value { color: #34d399; }
        .upi-alert-success { background: #064e3b; color: #a7f3d0; border-color: #065f46; }
        .upi-alert-error { background: #450a0a; color: #fca5a5; border-color: #991b1b; }
        .upi-expired-content { background: rgba(30, 41, 59, 0.95); border-color: #334155; }
        .upi-expired-content p { color: #94a3b8; }
        .upi-auto-notice { background: linear-gradient(135deg, #064e3b, #022c22); border-color: #047857; color: #a7f3d0; }
        .upi-auto-notice svg { color: #34d399; }
        .upi-auto-notice strong { color: #34d399; }
        .upi-auto-notice small { color: #94a3b8; }
    }

    /* Responsive */
    @media (max-width: 520px) {
        .upi-pay-container { padding: 0 0.75rem; margin: 1rem auto; }
        .upi-logo h1 { font-size: 1.25rem; }
        .upi-amount-value { font-size: 1.4rem; }
        .upi-qr-wrapper { padding: 0.75rem; }
        .upi-qr-wrapper img { width: 260px; height: 260px; }
    }
</style>

<script>
(function() {
    var timerStarted = false;
    var pollCount = 0;
    var maxPolls = 50; // 50 * 300ms = 15 seconds max

    function startTimer() {
        if (timerStarted) return;
        var container = document.querySelector('.upi-pay-container[data-expires-ts]');
        if (!container) return;
        var timerEl = document.getElementById('timer-text');
        if (!timerEl) return;

        timerStarted = true;

        var ts = parseInt(container.getAttribute('data-expires-ts')) * 1000;
        var timerBadge = document.getElementById('upi-timer');
        var paymentContent = document.getElementById('payment-content');
        var expiredOverlay = document.getElementById('expired-overlay');
        var upiAppBtn = document.getElementById('upi-app-btn');

        function tick() {
            var remaining = Math.floor((ts - Date.now()) / 1000);
            if (remaining <= 0) {
                timerEl.textContent = '00:00';
                if (timerBadge) timerBadge.className = 'upi-timer danger';
                if (paymentContent) paymentContent.classList.add('blurred');
                if (expiredOverlay) expiredOverlay.style.display = 'flex';
                if (upiAppBtn) { upiAppBtn.style.pointerEvents = 'none'; upiAppBtn.style.opacity = '0.5'; }
                clearInterval(iv);
                return;
            }
            var m = Math.floor(remaining / 60), s = remaining % 60;
            timerEl.textContent = (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
            if (timerBadge) timerBadge.className = 'upi-timer' + (remaining <= 60 ? ' danger' : remaining <= 180 ? ' warning' : '');
        }

        tick();
        var iv = setInterval(tick, 1000);
    }

    function poll() {
        if (timerStarted) return;
        pollCount++;
        startTimer();
        if (!timerStarted && pollCount < maxPolls) {
            setTimeout(poll, 300);
        }
    }

    // Hook into every possible Livewire/Alpine event
    ['livewire:morphed','livewire:morph','livewire:load','DOMContentLoaded'].forEach(function(ev) {
        document.addEventListener(ev, function() {
            timerStarted = false;
            pollCount = 0;
            poll();
        });
    });

    // Start polling immediately
    poll();
})();
</script>
@endif

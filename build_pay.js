const fs = require('fs');

const logoB64 = fs.existsSync('logo.png')
    ? fs.readFileSync('logo.png').toString('base64')
    : (fs.existsSync('logo_base64.txt') ? fs.readFileSync('logo_base64.txt', 'utf8').trim() : '');

function getTemplate(isBlade) {
    const errorCondition = isBlade ? "@if(!empty($error_page))" : "";
    const elseCondition = isBlade ? "@else" : "";
    const endIfCondition = isBlade ? "@endif" : "";
    const bizInit = isBlade ? "@php\n    $businessTitle = $biz_name ?? 'SkyRainCloud';\n@endphp" : "";
    const bizTitle = isBlade ? "{{ $businessTitle }}" : "SkyRainCloud";
    const invId = isBlade ? "{{ $invoice->id }}" : "1024";
    const invNumber = isBlade ? "{{ $invoice->number ?? $invoice->id }}" : "INV-1024";
    const expiresTs = isBlade ? "{{ $expires_ts }}" : (Math.floor(Date.now() / 1000) + 420).toString();
    const sessionMinutes = isBlade ? "{{ str_pad((int)$session_minutes, 2, '0', STR_PAD_LEFT) }}:00" : "07:00";
    const uniqueAmount = isBlade ? "{{ $unique_amount }}" : "149.03";
    const upiId = isBlade ? "{{ $upi_id }}" : "skyrain@fam";
    const qrUrl = isBlade ? "{{ $qr_url }}" : "https://quickchart.io/qr?size=220&text=upi%3A%2F%2Fpay%3Fpa%3Dskyrain%40fam%26pn%3DSkyRainCloud%26am%3D149.03%26cu%3DINR";
    const upiString = isBlade ? "{{ $upi_string }}" : "upi://pay?pa=skyrain@fam&pn=SkyRainCloud&am=149.03&cu=INR&tn=SkyRainCloud+INV-1024";

    const flashAlerts = isBlade ? `
    @if(session('success'))
        <div class="flash-alert flash-success">{{ session('success') }}</div>
    @endif
    @if(session('error') || $errors->any())
        <div class="flash-alert flash-error">{{ session('error') ?? $errors->first() }}</div>
    @endif` : '';

    return `${isBlade ? `{{--
    UPI Manual / FamPay Payment Gateway - Razorpay Standard Modal Popup UI
--}}` : `<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>UPI Checkout - ${bizTitle}</title>
    <link href="https://fonts.googleapis.com/css2?family=Lato:wght@400;600;700;800&display=swap" rel="stylesheet">
</head>
<body>`}

${errorCondition}
<div class="upi-modal-overlay">
    <div class="upi-popup-card" style="text-align: center; padding: 36px 20px;">
        <div style="width: 56px; height: 56px; border-radius: 50%; background: #fee2e2; color: #dc2626; display: flex; align-items: center; justify-content: center; font-size: 26px; font-weight: 700; margin: 0 auto 16px;">!</div>
        <h2 style="font-size: 20px; color: #991b1b; margin: 0 0 8px;">Payment Unavailable</h2>
        <p style="color: #7f1d1d; font-size: 14px; line-height: 1.5; margin: 0 0 20px;">${isBlade ? '{{ $slot_error }}' : 'Session busy'}</p>
        <button type="button" class="card--pay-btn rzp-btn-primary" onclick="window.location.reload();">Try Again</button>
    </div>
</div>
${elseCondition}
${bizInit}

<div class="upi-modal-overlay upi-pay-container"
     id="upi-payment-overlay"
     data-expires-ts="${expiresTs}"
     data-invoice-id="${invId}"
     data-invoice-number="${invNumber}"
     onclick="if(event.target===this){if(window.closeUpiModal){window.closeUpiModal();}else{this.style.display='none';window.location.href='/invoices/${invNumber}';}}"
     x-data="{
         remaining: ${isBlade ? '{{ (int)($session_minutes ?? 7) * 60 }}' : '420'},
         timerText: '${sessionMinutes}',
         init() {
             var self = this;
             var iv = setInterval(function() {
                 if (self.remaining <= 1) {
                     clearInterval(iv);
                     self.remaining = 0;
                     self.timerText = '00:00';
                     if (window.showPaymentTimedOut) {
                         window.showPaymentTimedOut('${invNumber}');
                     }
                     return;
                 }
                 self.remaining--;
                 var m = Math.floor(self.remaining / 60);
                 var s = self.remaining % 60;
                 self.timerText = (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
             }, 1000);
         },
         closeModal() {
             if (window.closeUpiModal) {
                 window.closeUpiModal();
             } else {
                 window.location.href = '/invoices/${invNumber}';
             }
         }
     }"
     x-init="init()"
     @keydown.escape.window="closeModal()">

    ${flashAlerts}

    <!-- POPUP MODAL CARD -->
    <div class="upi-popup-card" id="payment-card">
        <!-- Header with Uploaded Logo, Business Title, Amount and Cross Close Button -->
        <div class="popup-header" id="popup-header">
            <div class="header-merchant">
                <img src="data:image/png;base64,${logoB64}" alt="Logo" class="header-logo-img">
                <div class="header-meta">
                    <div class="header-biz-name">${bizTitle}</div>
                    <div class="header-sub">Invoice #${invNumber}</div>
                </div>
            </div>
            <div class="header-actions">
                <div class="header-amount-box">
                    <span class="curr">₹</span><span class="num">${uniqueAmount}</span>
                </div>
                <button type="button" class="popup-close-btn"
                        onclick="if(window.closeUpiModal){window.closeUpiModal();}else{var m=document.getElementById('upi-payment-overlay');if(m)m.style.display='none';window.location.href='/invoices/${invNumber}';}"
                        @click="closeModal()"
                        title="Close payment window"
                        aria-label="Close">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
        </div>

        <!-- Live Countdown Bar (Removed completely upon confirmation or timeout) -->
        <div class="popup-timer-bar" id="upi-timer" :class="remaining <= 60 ? 'popup-timer-bar danger' : 'popup-timer-bar'">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="margin-right: 5px;"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
            Session expires in <span id="timer-text" style="font-weight: 700; margin-left: 4px;" x-text="timerText">${sessionMinutes}</span>
        </div>

        <!-- Interactive Body -->
        <div class="popup-body" id="payment-content">
            <!-- Exact Paise Warning Banner -->
            <div class="paise-warning-banner">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#d97706" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                <span>Pay <strong>EXACTLY ₹${uniqueAmount}</strong>. The paise amount identifies your payment for auto-approval.</span>
            </div>

            <!-- 100% Reliable QR Code with QuickChart & Canvas Fallbacks -->
            <div class="qr-container">
                <div class="qr-frame">
                    <img src="${qrUrl}" width="190" height="190" alt="UPI QR Code" id="upi-qr-img"
                         onerror="if(!this.dataset.failed){this.dataset.failed='1';this.src='https://quickchart.io/qr?size=220&text=' + encodeURIComponent('${upiString}');}else{this.style.display='none';renderClientQr('${upiString}');}">
                    <div id="upi-qr-fallback" style="display:none; width:190px; height:190px; margin:0 auto;"></div>
                </div>
                <div class="qr-caption">Scan with any UPI App (GPay, PhonePe, Paytm, BHIM)</div>
                <!-- Razorpay Style UPI App Pills -->
                <div class="rzp-upi-apps">
                    <span class="rzp-app-tag gpay">GPay</span>
                    <span class="rzp-app-tag phonepe">PhonePe</span>
                    <span class="rzp-app-tag paytm">Paytm</span>
                    <span class="rzp-app-tag bhim">BHIM</span>
                </div>
            </div>

            <!-- UPI ID Row with Quick Copy -->
            <div class="upi-id-row">
                <div class="upi-id-data">
                    <span class="label">UPI ID</span>
                    <span class="val" id="upi-id-text">${upiId}</span>
                </div>
                <button type="button" class="copy-action-btn" onclick="copyUpiVal('${upiId}', this)">Copy</button>
            </div>

            <!-- Actual Razorpay Button UI -->
            <a href="${upiString}" class="card--pay-btn rzp-btn-primary" id="upi-app-btn">
                <span>Pay ₹${uniqueAmount} via UPI App</span>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
            </a>
        </div>

        <!-- Clean UPI Only Footer -->
        <div class="popup-footer" id="popup-footer">
            <div class="upi-footer-row">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 85 26" width="56" height="17" class="upi-logo-svg">
                    <path d="M0 24 L10 2 L16.5 2 L6.5 24 Z" fill="#097939"/>
                    <path d="M7 24 L17 2 L23.5 2 L13.5 24 Z" fill="#ED7523"/>
                    <text x="26" y="20.5" font-family="'Lato', 'Arial Black', -apple-system, sans-serif" font-weight="900" font-style="italic" font-size="20" fill="#0f172a" letter-spacing="-0.5px">UPI</text>
                </svg>
                <div class="footer-note">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#168afa" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -1px; margin-right: 3px;"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                    100% Secure UPI Payment &bull; Instant Auto-Approval
                </div>
            </div>
        </div>
    </div>
</div>
${endIfCondition}

<style>
/* CSS RESET & BOX SIZING */
*, *::before, *::after {
    box-sizing: border-box;
}

body {
    margin: 0;
    padding: 0;
    font-family: Lato, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    -webkit-font-smoothing: antialiased;
}

/* MODAL BACKDROP OVERLAY - NEUTRAL BLUR */
.upi-modal-overlay {
    position: fixed;
    inset: 0;
    width: 100vw;
    height: 100vh;
    background: rgba(0, 0, 0, 0.55);
    backdrop-filter: blur(4px);
    -webkit-backdrop-filter: blur(4px);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    z-index: 999999;
    padding: 16px;
    animation: upiFadeIn 0.25s ease-out;
}

/* POPUP MODAL CARD */
.upi-popup-card {
    background: #ffffff;
    width: 420px;
    max-width: 100%;
    border-radius: 12px;
    box-shadow: 0 20px 45px -10px rgba(0, 0, 0, 0.3), 0 0 0 1px rgba(0, 0, 0, 0.08);
    overflow: hidden;
    position: relative;
    animation: upiSlideUp 0.3s cubic-bezier(0.16, 1, 0.3, 1);
}

/* HEADER */
.popup-header {
    background: #ffffff;
    border-bottom: 1px solid #f1f5f9;
    padding: 16px 20px;
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.header-merchant {
    display: flex;
    align-items: center;
    gap: 12px;
}
.header-logo-img {
    height: 38px;
    width: auto;
    max-width: 130px;
    object-fit: contain;
    border-radius: 4px;
}
.header-meta {
    display: flex;
    flex-direction: column;
    text-align: left;
}
.header-biz-name {
    font-weight: 700;
    font-size: 15px;
    color: #0f172a;
    line-height: 1.25;
}
.header-sub {
    font-size: 12px;
    color: #64748b;
    font-weight: 500;
}
.header-actions {
    display: flex;
    align-items: center;
    gap: 12px;
}
.header-amount-box {
    text-align: right;
    display: flex;
    align-items: baseline;
    gap: 2px;
}
.header-amount-box .curr {
    font-size: 15px;
    font-weight: 700;
    color: #2b83ea;
}
.header-amount-box .num {
    font-size: 22px;
    font-weight: 800;
    color: #2b83ea;
    letter-spacing: -0.5px;
}
.popup-close-btn {
    width: 28px;
    height: 28px;
    border-radius: 50%;
    background: #f1f5f9;
    border: 1px solid #e2e8f0;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #64748b;
    cursor: pointer;
    transition: all 0.15s ease;
    padding: 0;
    flex-shrink: 0;
    outline: none;
}
.popup-close-btn:hover {
    background: #fee2e2;
    border-color: #fecaca;
    color: #ef4444;
    transform: scale(1.06);
}
.popup-close-btn:active {
    transform: scale(0.95);
}

/* LIVE COUNTDOWN BAR */
.popup-timer-bar {
    background: #f0fdf4;
    color: #166534;
    font-size: 12px;
    font-weight: 600;
    padding: 7px 16px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-bottom: 1px solid #bbf7d0;
    transition: background 0.3s, color 0.3s;
}
.popup-timer-bar.danger {
    background: #fef2f2;
    color: #991b1b;
    border-bottom-color: #fecaca;
}

/* POPUP BODY */
.popup-body {
    padding: 18px 20px;
}

/* PAISE WARNING BANNER */
.paise-warning-banner {
    background: #fffbeb;
    border: 1px solid #fef3c7;
    border-left: 3px solid #f59e0b;
    padding: 9px 12px;
    border-radius: 6px;
    font-size: 12px;
    color: #92400e;
    line-height: 1.45;
    margin-bottom: 16px;
    display: flex;
    align-items: flex-start;
    gap: 8px;
    text-align: left;
}
.paise-warning-banner strong {
    color: #78350f;
}

/* QR CONTAINER */
.qr-container {
    text-align: center;
    margin-bottom: 16px;
}
.qr-frame {
    display: inline-flex;
    padding: 10px;
    background: #ffffff;
    border: 1.5px solid #e2e8f0;
    border-radius: 12px;
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
}
.qr-frame img {
    display: block;
    border-radius: 4px;
}
.qr-caption {
    font-size: 12px;
    color: #64748b;
    font-weight: 600;
    margin-top: 8px;
}

/* UPI APP PILLS */
.rzp-upi-apps {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    margin-top: 6px;
}
.rzp-app-tag {
    font-size: 10px;
    font-weight: 700;
    padding: 2px 7px;
    border-radius: 4px;
    border: 1px solid #e2e8f0;
    background: #f8fafc;
    color: #475569;
}
.rzp-app-tag.gpay { color: #1a73e8; border-color: #d2e3fc; }
.rzp-app-tag.phonepe { color: #5f259f; border-color: #e9d5ff; }
.rzp-app-tag.paytm { color: #002e6e; border-color: #bae6fd; }
.rzp-app-tag.bhim { color: #0284c7; border-color: #bae6fd; }

/* UPI ID ROW */
.upi-id-row {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 8px 14px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 16px;
}
.upi-id-data {
    display: flex;
    flex-direction: column;
    text-align: left;
}
.upi-id-data .label {
    font-size: 10px;
    text-transform: uppercase;
    font-weight: 700;
    color: #94a3b8;
    letter-spacing: 0.5px;
}
.upi-id-data .val {
    font-size: 13.5px;
    font-weight: 700;
    color: #1e293b;
    font-family: monospace;
}
.copy-action-btn {
    background: #ffffff;
    border: 1px solid #cbd5e1;
    color: #2b83ea;
    font-size: 12px;
    font-weight: 700;
    padding: 5px 12px;
    border-radius: 6px;
    cursor: pointer;
    transition: all 0.15s ease;
}
.copy-action-btn:hover {
    background: #f1f5f9;
    border-color: #2b83ea;
}

/* ==========================================================
   ACTUAL RAZORPAY BUTTON UI CODE
   ========================================================== */
.card--pay-btn, .rzp-btn-primary {
    width: 100%;
    height: 44px;
    background: #2b83ea;
    background-image: linear-gradient(180deg, #2b83ea 0%, #168afa 100%);
    border-radius: 6px;
    padding: 0 16px;
    font-weight: 700;
    font-size: 14.5px;
    color: #ffffff !important;
    text-transform: none;
    border: none;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    box-shadow: 0 4px 12px rgba(43, 131, 234, 0.35);
    transition: all 0.2s ease;
    text-decoration: none;
    letter-spacing: 0.2px;
    outline: none;
}
.card--pay-btn:hover, .rzp-btn-primary:hover {
    background: #1d72d6;
    background-image: linear-gradient(180deg, #1d72d6 0%, #0d6fe4 100%);
    transform: translateY(-1px);
    box-shadow: 0 6px 16px rgba(43, 131, 234, 0.45);
}
.card--pay-btn:active, .rzp-btn-primary:active {
    transform: scale(0.99);
    box-shadow: 0 2px 6px rgba(43, 131, 234, 0.3);
}

.rzp-btn-secondary {
    width: 100%;
    height: 40px;
    background: #f8fafc;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    font-weight: 600;
    font-size: 13.5px;
    color: #475569 !important;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: all 0.15s ease;
    text-decoration: none;
    margin-top: 10px;
}
.rzp-btn-secondary:hover {
    background: #f1f5f9;
    color: #1e293b !important;
    border-color: #94a3b8;
}

/* MINIMALIST SECURITY FOOTER - UPI ONLY */
.popup-footer {
    background: #f8fafc;
    border-top: 1px solid #e2e8f0;
    padding: 12px 16px;
    text-align: center;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
}
.upi-footer-row {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
}
.upi-logo-svg {
    display: inline-block;
    flex-shrink: 0;
}
.popup-footer .footer-note {
    font-size: 11.5px;
    color: #64748b;
    font-weight: 600;
    display: inline-flex;
    align-items: center;
}

/* ==========================================================
   AUTHENTIC RAZORPAY SUCCESS CONFIRMATION UI
   (Clean Receipt, No Timer Bar, Vivid Emerald Animated Check)
   ========================================================== */
.rzp-confirm-container {
    animation: upiFadeIn 0.3s ease-out;
    text-align: center;
    padding: 0;
}
.rzp-confirm-header {
    background: linear-gradient(180deg, #ecfdf5 0%, #ffffff 100%);
    padding: 28px 20px 16px;
    border-bottom: 1px dashed #d1fae5;
}
.rzp-checkmark-circle {
    width: 64px;
    height: 64px;
    margin: 0 auto 14px;
    position: relative;
}
.rzp-checkmark-circle-svg {
    width: 64px;
    height: 64px;
    display: block;
}
.rzp-circle-bg {
    stroke-dasharray: 166;
    stroke-dashoffset: 166;
    animation: strokeCircle 0.6s cubic-bezier(0.65, 0, 0.45, 1) forwards;
}
.rzp-check-poly {
    transform-origin: 50% 50%;
    stroke-dasharray: 48;
    stroke-dashoffset: 48;
    animation: strokeCheck 0.35s cubic-bezier(0.65, 0, 0.45, 1) 0.5s forwards;
}
@keyframes strokeCircle { 100% { stroke-dashoffset: 0; } }
@keyframes strokeCheck { 100% { stroke-dashoffset: 0; } }

.rzp-confirm-title {
    font-size: 21px;
    font-weight: 800;
    color: #065f46;
    margin: 0 0 4px;
}
.rzp-confirm-amount {
    font-size: 28px;
    font-weight: 800;
    color: #0f172a;
    letter-spacing: -0.5px;
    margin-bottom: 4px;
}
.rzp-confirm-sub {
    font-size: 13px;
    color: #64748b;
    margin: 0;
}
.rzp-confirm-sub strong {
    color: #1e293b;
}

.rzp-confirm-body {
    padding: 18px 22px 22px;
}
.rzp-receipt-card {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 12px 14px;
    margin-bottom: 18px;
    text-align: left;
}
.rzp-receipt-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 13px;
    padding: 5px 0;
    border-bottom: 1px solid #f1f5f9;
}
.rzp-receipt-row:last-child {
    border-bottom: none;
}
.rzp-receipt-label {
    color: #64748b;
    font-weight: 500;
}
.rzp-receipt-val {
    font-weight: 700;
    color: #0f172a;
    font-family: inherit;
}
.rzp-badge-paid {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    background: #dcfce7;
    color: #15803d;
    font-weight: 800;
    font-size: 11px;
    padding: 3px 8px;
    border-radius: 4px;
    border: 1px solid #86efac;
}

.rzp-redirect-notice {
    font-size: 12px;
    color: #64748b;
    font-weight: 600;
    margin-top: 14px;
}
.rzp-redirect-bar-wrap {
    width: 100%;
    background: #e2e8f0;
    height: 4px;
    border-radius: 4px;
    overflow: hidden;
    margin-top: 6px;
}
.rzp-redirect-bar {
    width: 0%;
    height: 100%;
    background: #10b981;
    border-radius: 4px;
    animation: rzpProgressFill 2.4s linear forwards;
}
@keyframes rzpProgressFill {
    from { width: 0%; }
    to { width: 100%; }
}

/* ==========================================================
   AUTHENTIC RAZORPAY TIMEOUT / EXPIRED UI
   (Clean Screen, No Timer Bar, Razorpay Primary Button)
   ========================================================== */
.rzp-timeout-container {
    animation: upiFadeIn 0.3s ease-out;
    padding: 28px 22px 24px;
    text-align: center;
}
.rzp-timeout-icon-wrap {
    width: 62px;
    height: 62px;
    border-radius: 50%;
    background: #fef2f2;
    border: 2px solid #fee2e2;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0 auto 16px;
    color: #ef4444;
}
.rzp-timeout-title {
    font-size: 20px;
    font-weight: 800;
    color: #991b1b;
    margin: 0 0 6px;
}
.rzp-timeout-sub {
    font-size: 13px;
    color: #64748b;
    line-height: 1.5;
    margin: 0 0 16px;
}
.rzp-timeout-card {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 12px 14px;
    margin-bottom: 16px;
    text-align: left;
}
.rzp-timeout-notice {
    background: #fffbeb;
    border: 1px solid #fef3c7;
    border-radius: 6px;
    padding: 8px 12px;
    font-size: 11.5px;
    color: #92400e;
    line-height: 1.45;
    margin-bottom: 20px;
    text-align: left;
}

/* FLASH ALERTS */
.flash-alert {
    width: 420px;
    max-width: 100%;
    margin-bottom: 12px;
    padding: 10px 14px;
    border-radius: 6px;
    font-size: 13px;
}
.flash-success { background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; }
.flash-error { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }

@keyframes upiFadeIn {
    from { opacity: 0; }
    to { opacity: 1; }
}
@keyframes upiSlideUp {
    from { opacity: 0; transform: translateY(24px) scale(0.96); }
    to { opacity: 1; transform: translateY(0) scale(1); }
}
</style>

${isBlade ? '@script\n<script>' : '<script>'}
(function() {
    window.copyUpiVal = function(text, btnElement) {
        if (!navigator.clipboard) {
            var temp = document.createElement('input');
            temp.value = text;
            document.body.appendChild(temp);
            temp.select();
            document.execCommand('copy');
            document.body.removeChild(temp);
        } else {
            navigator.clipboard.writeText(text);
        }

        if (btnElement) {
            var old = btnElement.textContent;
            btnElement.textContent = 'Copied!';
            btnElement.style.color = '#16a34a';
            btnElement.style.borderColor = '#16a34a';
            setTimeout(function() {
                btnElement.textContent = old;
                btnElement.style.color = '';
                btnElement.style.borderColor = '';
            }, 1800);
        }
    };

    window.closeUpiModal = function() {
        var overlay = document.getElementById('upi-payment-overlay') || document.querySelector('.upi-modal-overlay');
        if (overlay) overlay.style.display = 'none';

        // 1. Click Paymenter's native exit button if present to close Livewire modal
        var exitBtn = document.querySelector('button[wire\\:click="exitPay"]');
        if (exitBtn) {
            exitBtn.removeAttribute('wire:confirm');
            exitBtn.click();
        }

        // 2. Redirect directly to invoice page to guarantee 100% clean view
        var inum = '${invNumber}';
        setTimeout(function() {
            if (inum) {
                window.location.href = '/invoices/' + inum;
            } else {
                window.location.reload();
            }
        }, 120);
    };

    document.addEventListener('click', function(e) {
        var overlay = document.querySelector('.upi-modal-overlay');
        if (overlay && e.target === overlay) {
            window.closeUpiModal();
        }
    });

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' || e.keyCode === 27) {
            window.closeUpiModal();
        }
    });

    window.renderClientQr = function(text) {
        var box = document.getElementById('upi-qr-fallback');
        if (!box) return;
        box.style.display = 'block';

        if (window.QRCode) {
            new QRCode(box, { text: text, width: 190, height: 190 });
        } else {
            var s = document.createElement('script');
            s.src = 'https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js';
            s.onload = function() {
                new QRCode(box, { text: text, width: 190, height: 190 });
            };
            document.head.appendChild(s);
        }
    };

    var timerStarted = false;
    var pollCount = 0;
    var maxPolls = 50;
    var statusInterval = null;
    var timerInterval = null;

    function renderRazorpaySuccessHtml(invoiceNum) {
        var now = new Date();
        var timeStr = now.toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) + ', ' +
                      now.toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit', hour12: true });

        return '<div class="rzp-confirm-container">' +
            '<div class="rzp-confirm-header">' +
                '<div class="rzp-checkmark-circle">' +
                    '<svg class="rzp-checkmark-circle-svg" viewBox="0 0 52 52">' +
                        '<circle class="rzp-circle-bg" cx="26" cy="26" r="24" fill="none" stroke="#10b981" stroke-width="3"/>' +
                        '<path class="rzp-check-poly" fill="none" stroke="#10b981" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" d="M14 27l8 8 16-16"/>' +
                    '</svg>' +
                '</div>' +
                '<div class="rzp-confirm-title">Payment Successful!</div>' +
                '<div class="rzp-confirm-amount">₹${uniqueAmount}</div>' +
                '<div class="rzp-confirm-sub">Paid securely to <strong>${bizTitle}</strong></div>' +
            '</div>' +
            '<div class="rzp-confirm-body">' +
                '<div class="rzp-receipt-card">' +
                    '<div class="rzp-receipt-row">' +
                        '<span class="rzp-receipt-label">Invoice Number</span>' +
                        '<span class="rzp-receipt-val">#' + invoiceNum + '</span>' +
                    '</div>' +
                    '<div class="rzp-receipt-row">' +
                        '<span class="rzp-receipt-label">Status</span>' +
                        '<span class="rzp-badge-paid">' +
                            '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>' +
                            'PAID' +
                        '</span>' +
                    '</div>' +
                    '<div class="rzp-receipt-row">' +
                        '<span class="rzp-receipt-label">Payment Mode</span>' +
                        '<span class="rzp-receipt-val">UPI Auto-Approval</span>' +
                    '</div>' +
                    '<div class="rzp-receipt-row">' +
                        '<span class="rzp-receipt-label">Date & Time</span>' +
                        '<span class="rzp-receipt-val" style="font-size:12px;">' + timeStr + '</span>' +
                    '</div>' +
                '</div>' +
                '<a href="/invoices/' + invoiceNum + '?checkPayment" class="card--pay-btn rzp-btn-primary">' +
                    '<span>Return to Store</span>' +
                    '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>' +
                '</a>' +
                '<div class="rzp-redirect-notice">Redirecting you to your invoice...</div>' +
                '<div class="rzp-redirect-bar-wrap"><div class="rzp-redirect-bar"></div></div>' +
            '</div>' +
        '</div>';
    }

    function renderRazorpayTimeoutHtml(invoiceNum) {
        return '<div class="rzp-timeout-container">' +
            '<div class="rzp-timeout-icon-wrap">' +
                '<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">' +
                    '<circle cx="12" cy="12" r="10"/>' +
                    '<polyline points="12 6 12 12 16 14"/>' +
                '</svg>' +
            '</div>' +
            '<div class="rzp-timeout-title">Payment Session Expired</div>' +
            '<div class="rzp-timeout-sub">The 7-minute reservation window for this unique amount has closed.</div>' +
            '<div class="rzp-timeout-card">' +
                '<div class="rzp-receipt-row">' +
                    '<span class="rzp-receipt-label">Invoice Number</span>' +
                    '<span class="rzp-receipt-val">#' + invoiceNum + '</span>' +
                '</div>' +
                '<div class="rzp-receipt-row">' +
                    '<span class="rzp-receipt-label">Amount</span>' +
                    '<span class="rzp-receipt-val">₹${uniqueAmount}</span>' +
                '</div>' +
                '<div class="rzp-receipt-row">' +
                    '<span class="rzp-receipt-label">Session Status</span>' +
                    '<span style="color:#dc2626; font-weight:700; font-size:12px;">TIMED OUT</span>' +
                '</div>' +
            '</div>' +
            '<div class="rzp-timeout-notice">' +
                'Please do not pay to an expired QR code. If any amount was deducted, your bank will automatically refund it within 24–48 hours.' +
            '</div>' +
            '<button type="button" class="card--pay-btn rzp-btn-primary" onclick="window.location.reload();">' +
                '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.67"/></svg>' +
                '<span>Start New Payment</span>' +
            '</button>' +
            '<a href="/invoices/' + invoiceNum + '" class="rzp-btn-secondary">Cancel & Back to Store</a>' +
        '</div>';
    }

    function showPaymentConfirmed(invoiceNum) {
        if (timerInterval) clearInterval(timerInterval);
        if (statusInterval) clearInterval(statusInterval);

        // COMPLETELY REMOVE session timer bar
        var timerEl = document.getElementById('upi-timer');
        if (timerEl) timerEl.remove();

        // Also hide standard header since confirmation has its own rich receipt header
        var headerEl = document.getElementById('popup-header');
        if (headerEl) headerEl.style.display = 'none';

        var contentEl = document.getElementById('payment-content');
        if (contentEl) {
            contentEl.style.padding = '0';
            contentEl.innerHTML = renderRazorpaySuccessHtml(invoiceNum);
        }

        setTimeout(function() {
            window.location.href = '/invoices/' + invoiceNum + '?checkPayment';
        }, 2600);
    }

    function showPaymentTimedOut(invoiceNum) {
        if (timerInterval) clearInterval(timerInterval);
        if (statusInterval) clearInterval(statusInterval);

        // COMPLETELY REMOVE session timer bar
        var timerEl = document.getElementById('upi-timer');
        if (timerEl) timerEl.remove();

        // Hide standard header so card looks focused on timeout resolution
        var headerEl = document.getElementById('popup-header');
        if (headerEl) headerEl.style.display = 'none';

        var contentEl = document.getElementById('payment-content');
        if (contentEl) {
            contentEl.style.padding = '0';
            contentEl.innerHTML = renderRazorpayTimeoutHtml(invoiceNum);
        }
    }

    function initUpiTimer() {
        var container = document.querySelector('.upi-pay-container[data-expires-ts]');
        if (!container || container.dataset.timerActive === 'true') return;

        var timerEl = document.getElementById('timer-text');
        if (!timerEl) return;

        container.dataset.timerActive = 'true';

        var rawTs = parseInt(container.getAttribute('data-expires-ts'), 10);
        var inum = container.getAttribute('data-invoice-number') || 'INV-1024';
        var invId = container.getAttribute('data-invoice-id');
        var timerBadge = document.getElementById('upi-timer');

        // Robust duration calculation: skew-proof
        var totalSecs = 420; // default 7 minutes
        if (!isNaN(rawTs) && rawTs > 0) {
            var diff = Math.floor((rawTs * 1000 - Date.now()) / 1000);
            if (diff > 5 && diff <= 1800) {
                totalSecs = diff;
            }
        }

        function updateDisplay(sRemaining) {
            if (sRemaining <= 0) {
                showPaymentTimedOut(inum);
                return;
            }
            var m = Math.floor(sRemaining / 60);
            var s = sRemaining % 60;
            if (timerEl) {
                timerEl.textContent = (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
            }
            if (timerBadge) {
                timerBadge.className = 'popup-timer-bar' + (sRemaining <= 60 ? ' danger' : '');
            }
        }

        updateDisplay(totalSecs);

        timerInterval = setInterval(function() {
            totalSecs--;
            if (totalSecs <= 0) {
                clearInterval(timerInterval);
                updateDisplay(0);
            } else {
                updateDisplay(totalSecs);
            }
        }, 1000);

        // Auto-poll invoice status
        if (invId) {
            statusInterval = setInterval(function() {
                if (!document.body.contains(container)) {
                    clearInterval(statusInterval);
                    clearInterval(timerInterval);
                    return;
                }
                fetch('/upi-manual/status/' + invId, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                })
                .then(function(res) { return res.json(); })
                .then(function(data) {
                    if (data && data.paid) {
                        clearInterval(statusInterval);
                        clearInterval(timerInterval);
                        showPaymentConfirmed(inum);
                    }
                })
                .catch(function() {});
            }, 2500);
        }
    }

    // Continuous watchdog & event bindings
    setInterval(initUpiTimer, 400);

    ['DOMContentLoaded', 'livewire:navigated', 'livewire:load', 'livewire:morph', 'livewire:morphed', 'alpine:init'].forEach(function(evt) {
        document.addEventListener(evt, initUpiTimer);
    });

    if (window.MutationObserver) {
        new MutationObserver(initUpiTimer).observe(document.body, { childList: true, subtree: true });
    }

    initUpiTimer();
})();
${isBlade ? '</script>\n@endscript' : '</script>'}
${isBlade ? '' : '</body>\n</html>'}`;
}

const bladeContent = getTemplate(true);
fs.writeFileSync('pay.blade.php', bladeContent);
if (!fs.existsSync('resources/views')) {
    fs.mkdirSync('resources/views', { recursive: true });
}
fs.writeFileSync('resources/views/pay.blade.php', bladeContent);
console.log('Build complete! Successfully generated pay.blade.php and resources/views/pay.blade.php.');

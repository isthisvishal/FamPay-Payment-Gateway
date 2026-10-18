<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| UPI Manual Gateway Routes
|--------------------------------------------------------------------------
|
| NOTE: The "I Have Paid" form has been removed from the client interface in
| favor of 100% automated IMAP/FamPay verification.
|
| This POST route remains active ONLY as a manual fallback/API endpoint if needed.
| In normal operations, clients do not trigger this route.
|
| Security middleware stack:
| - web: CSRF verification + session handling
| - signed: Laravel signed URL verification (HMAC-SHA256)
| - throttle:3,1: IP-based rate limiting (3 requests per minute per IP)
|
*/

Route::middleware(['web', 'signed', 'throttle:3,1'])
    ->post('/upi-manual/submit/{invoice}', [
        \Paymenter\Extensions\Gateways\UpiManual\UpiManual::class,
        'handleSubmit',
    ])
    ->name('upi-manual.submit');

Route::get('/upi-manual/status/{invoice}', function (\App\Models\Invoice $invoice) {
    return response()->json([
        'status' => $invoice->status,
        'paid'   => in_array(strtolower($invoice->status), ['paid', 'completed']),
    ]);
})->name('upi-manual.status');


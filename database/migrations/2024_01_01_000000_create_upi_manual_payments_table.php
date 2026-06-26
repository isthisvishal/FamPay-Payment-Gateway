<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the upi_manual_payments table for the UPI Manual gateway.
 *
 * Each row represents a payment slot with a unique paise-offset amount.
 * invoice_id is indexed (NOT unique) to allow retries after slot expiry.
 * UTR column is nullable — populated by FamPay IMAP auto-approval.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('upi_manual_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id');          // NOT unique — allows retry after expiry
            $table->decimal('unique_amount', 10, 2);           // base + paise offset (e.g. 100.03)
            $table->decimal('base_amount', 10, 2);             // Original invoice amount (e.g. 100.00)
            $table->tinyInteger('paise_offset')->unsigned();   // 1–99, the offset that identifies this payment
            $table->string('utr', 50)->nullable();             // Populated by FamPay IMAP auto-approval
            $table->string('client_ip', 45);                   // IP logged on slot creation
            $table->enum('status', [
                'pending',                                     // Slot created, awaiting client payment
                'pending_verification',                        // Client clicked "I Have Paid"
                'expired',                                     // Session timed out
                'approved',                                    // Payment confirmed (auto or manual)
                'rejected',                                    // Admin rejected (amount mismatch etc.)
            ])->default('pending');
            $table->timestamp('expires_at');                    // Session expiry timestamp
            $table->timestamps();

            // Performance indexes
            $table->index('invoice_id');
            $table->index(['base_amount', 'status', 'expires_at']);
            $table->index(['status', 'expires_at']);
            $table->index('utr');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('upi_manual_payments');
    }
};

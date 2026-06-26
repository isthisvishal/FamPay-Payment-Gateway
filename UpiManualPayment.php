<?php

namespace Paymenter\Extensions\Gateways\UpiManual;

use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent model for the upi_manual_payments table.
 *
 * Each record represents a payment slot with a unique paise-offset amount.
 * UTR is nullable — populated by the FamPay IMAP auto-approval command.
 */
class UpiManualPayment extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'upi_manual_payments';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<string>
     */
    protected $fillable = [
        'invoice_id',
        'unique_amount',
        'base_amount',
        'paise_offset',
        'utr',
        'client_ip',
        'status',
        'expires_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'unique_amount' => 'decimal:2',
        'base_amount'   => 'decimal:2',
        'paise_offset'  => 'integer',
        'expires_at'    => 'datetime',
    ];
}

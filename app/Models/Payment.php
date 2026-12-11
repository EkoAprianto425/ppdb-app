<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    protected $fillable = [
        'registration_id',
        'fee_type',
        'amount',
        'va_number',
        'va_ref',
        'payment_method',
        'va_bank',
        'paid_amount',  // Nominal yang benar-benar dibayarkan (cash, VA BTN, VA BCA)
        'status',
        'admin_note',
        'verified_by',
        'verified_at',
    ];

    protected $casts = [
        'verified_at' => 'datetime',
        'amount'      => 'float',
        'paid_amount' => 'float',
    ];

    const STATUS_PENDING = 'pending';
    const STATUS_SUCCESS = 'success';
    const STATUS_FAILED = 'failed';

    const METHOD_VA = 'va';
    const METHOD_VA_BCA = 'va_bca';
    const METHOD_MANUAL = 'manual';
    const METHOD_CASH = 'cash'; // Bayar tunai di sekolah

    const BANK_BTN = 'btn';
    const BANK_BCA = 'bca';

    /**
     * Scope query to payments that are still open to receive full or installment payments.
     */
    public function scopePayable($query)
    {
        return $query->where(function ($q) {
            $q->where('status', self::STATUS_PENDING)
              ->orWhere(function ($q2) {
                  $q2->where('status', self::STATUS_SUCCESS)
                     ->where(function ($q3) {
                         $q3->whereNull('paid_amount')
                            ->orWhereColumn('paid_amount', '<', 'amount');
                     });
              });
        });
    }

    /**
     * Remaining unpaid amount for this payment record.
     */
    public function remainingAmount(): float
    {
        return max(0.0, (float) $this->amount - (float) ($this->paid_amount ?? 0));
    }

    /**
     * Whether this payment has been paid in full.
     */
    public function isFullyPaid(): bool
    {
        return $this->status === self::STATUS_SUCCESS
            && (float) $this->amount > 0
            && $this->remainingAmount() <= 0;
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}

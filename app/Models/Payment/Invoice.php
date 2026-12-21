<?php

namespace App\Models\Payment;

use App\Models\Academic\AcademicSession;
use App\Models\ApiModel;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends ApiModel
{
    protected $table = 'invoices';

    protected $casts = [
        'due_date' => 'date',
        // B24.8 — waived_at had no cast, so a re-fetched invoice (waiveInvoice() returns
        // ->fresh()) held a raw DB string here instead of a Carbon instance, and
        // optional($i->waived_at)?->toISOString() silently produced null.
        'waived_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'session_id');
    }

    public function feeType(): BelongsTo
    {
        return $this->belongsTo(FeeType::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function waivedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'waived_by');
    }

    /**
     * Amount still owed, e.g. "5000.00". Worked in whole kobo (exact for
     * 2-decimal money) rather than bcsub(): production PHP has no bcmath
     * extension, and every registration page load crashed on it (2026-12-21).
     */
    public function balance(): string
    {
        $kobo = static fn ($naira): int => (int) round(((float) ($naira ?? 0)) * 100);

        return number_format(($kobo($this->amount) - $kobo($this->amount_paid)) / 100, 2, '.', '');
    }

    /**
     * Nothing paid yet: take the fee's current price (2026-11-18, a fee
     * changed by the admin must show everywhere). Paid and part-paid
     * invoices keep the price they were being paid at.
     */
    public function followCurrentPrice(?FeeType $feeType = null): static
    {
        $feeType ??= $this->feeType;
        if ($feeType !== null && in_array($this->status, ['PENDING', 'OVERDUE'], true) && (float) $this->amount_paid <= 0
            && (float) $feeType->amount > 0 && abs((float) $this->amount - (float) $feeType->amount) >= 0.005
            && $feeType->description !== \App\Modules\LegacyMigration\Support\FeeTypes::PLACEHOLDER) {
            $this->forceFill(['amount' => $feeType->amount])->save();
        }

        return $this;
    }
}

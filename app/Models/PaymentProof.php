<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentProof extends Model
{
    use HasFactory;

    public const STATUS_PENDIENTE = 'pendiente';

    public const STATUS_APLICADO = 'aplicado';

    public const STATUS_RECHAZADO = 'rechazado';

    protected $fillable = [
        'condominium_profile_id',
        'unit_id',
        'concepto',
        'tipo',
        'file_path',
        'file_type',
        'status',
        'folio',
        'resident_notes',
        'admin_notes',
        'submitted_at',
        'applied_at',
        'applied_by',
    ];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function condominiumProfile(): BelongsTo
    {
        return $this->belongsTo(CondominiumProfile::class);
    }

    public function appliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDIENTE;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_RECHAZADO;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UnitMonthlyFee extends Model
{
    protected $fillable = ['unit_id', 'effective_from', 'amount'];

    protected function casts(): array
    {
        return ['effective_from' => 'date', 'amount' => 'decimal:2'];
    }
}

<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Carbon;

class PaymentWindow
{
    public static function today(): Carbon
    {
        return now('America/Mexico_City')->startOfDay();
    }

    public static function lastDay(): Carbon
    {
        return self::today()->addWeekdays(2);
    }

    public static function rules(): array
    {
        return ['required', 'date_format:Y-m-d', function (string $attribute, mixed $value, Closure $fail): void {
            try {
                $date = Carbon::createFromFormat('!Y-m-d', $value, 'America/Mexico_City');
            } catch (\Throwable) {
                return;
            }
            if ($date->isWeekend() || $date->lt(self::today()) || $date->gt(self::lastDay())) {
                $fail('Selecciona un día hábil entre '.self::today()->format('d/m/Y').' y '.self::lastDay()->format('d/m/Y').'.');
            }
        }];
    }
}

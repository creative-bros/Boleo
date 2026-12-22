<?php

namespace App\Http\Controllers\Api\Resident;

use App\Http\Controllers\Controller;
use App\Models\ImportedResidentAccount;
use App\Models\Unit;
use App\Support\ResidentAccountStatement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccountController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        /** @var Unit $unit */
        $unit = $request->user();
        $profile = $unit->condominiumProfile;

        $importedAccount = ImportedResidentAccount::query()
            ->where('unit_id', $unit->id)
            ->latest('imported_at')
            ->first();

        $monthlyFee = (float) ($unit->monthlyFeeAt(now()) ?: ($unit->ordinary_fee ?: $unit->fee ?: 0));

        $rows = ResidentAccountStatement::rows($importedAccount, $monthlyFee);
        $summary = ResidentAccountStatement::summary($rows);

        $historial = collect($rows)->map(fn (array $row): array => [
            'concepto' => $row['name'],
            'tipo' => $row['receipt_type'] ?? 'ordinaria',
            'estatus' => $row['status'],
            'exigible' => (float) ($row['exigible_raw'] ?? 0),
            'pagado' => (float) ($row['paid_raw'] ?? 0),
            'adeudo' => (float) ($row['debt_raw'] ?? 0),
            'vencido' => ($row['status_key'] ?? null) === 'pendiente',
        ])->values();

        $vencidas = $historial->where('vencido', true)->values();
        $ordinarias = $historial->where('tipo', 'ordinaria')->values();
        $extraordinarias = $historial->where('tipo', 'extraordinaria')->values();
        $montoTotal = $historial->sum('exigible');
        $pagadoTotal = $historial->sum('pagado');
        $adeudoTotal = (float) ($summary['pending_amount'] ?? 0);

        return response()->json([
            'unit' => [
                'id' => $unit->id,
                'unit_number' => $unit->unit_number,
                'tower' => $unit->tower,
                'owner_name' => $unit->owner_name,
                'condominio' => $profile?->commercial_name,
            ],
            'resumen' => [
                'monto_total' => $montoTotal,
                'pagado_total' => $pagadoTotal,
                'adeudo' => $adeudoTotal,
                'resta' => max($montoTotal - $pagadoTotal, 0),
                'al_corriente' => $adeudoTotal < 0.01,
            ],
            'vencidas' => $vencidas,
            'ordinarias' => $ordinarias,
            'extraordinarias' => $extraordinarias,
            'historial' => $historial,
        ]);
    }
}

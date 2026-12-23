<?php

namespace App\Http\Controllers\Api\Resident;

use App\Http\Controllers\Controller;
use App\Models\PaymentProof;
use App\Models\Unit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentProofController extends Controller
{
    private const MENSAJE_PENDIENTE = 'Pago en proceso de conciliación por el administrador.';

    private const MENSAJE_APLICADO = 'Pago aplicado por el administrador.';

    private const MENSAJE_RECHAZADO = 'El administrador rechazó este comprobante.';

    public function index(Request $request): JsonResponse
    {
        /** @var Unit $unit */
        $unit = $request->user();

        $comprobantes = PaymentProof::query()
            ->where('unit_id', $unit->id)
            ->latest('submitted_at')
            ->get()
            ->map(fn (PaymentProof $proof): array => $this->payload($proof));

        return response()->json(['comprobantes' => $comprobantes]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:15360'],
            'concepto' => ['nullable', 'string', 'max:255'],
            'tipo' => ['nullable', 'in:ordinaria,extraordinaria'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        /** @var Unit $unit */
        $unit = $request->user();
        $file = $data['file'];
        $extension = strtolower((string) $file->getClientOriginalExtension());
        $type = $extension === 'pdf' ? 'pdf' : 'photo';

        $path = $file->store('payment-proofs/'.$unit->id, 'documents');

        $proof = PaymentProof::query()->create([
            'condominium_profile_id' => $unit->condominium_profile_id,
            'unit_id' => $unit->id,
            'concepto' => $data['concepto'] ?? null,
            'tipo' => $data['tipo'] ?? null,
            'file_path' => $path,
            'file_type' => $type,
            'status' => PaymentProof::STATUS_PENDIENTE,
            'resident_notes' => $data['notes'] ?? null,
            'submitted_at' => now(),
        ]);

        return response()->json([
            'comprobante' => $this->payload($proof),
        ], 201);
    }

    private function payload(PaymentProof $proof): array
    {
        $mensaje = match (true) {
            $proof->isRejected() => self::MENSAJE_RECHAZADO,
            $proof->isPending() => self::MENSAJE_PENDIENTE,
            default => self::MENSAJE_APLICADO,
        };

        return [
            'id' => $proof->id,
            'status' => $proof->status,
            'concepto' => $proof->concepto,
            'tipo' => $proof->tipo,
            'file_type' => $proof->file_type,
            'folio' => $proof->folio,
            'admin_notes' => $proof->admin_notes,
            'submitted_at' => $proof->submitted_at?->toIso8601String(),
            'applied_at' => $proof->applied_at?->toIso8601String(),
            'mensaje' => $mensaje,
        ];
    }
}

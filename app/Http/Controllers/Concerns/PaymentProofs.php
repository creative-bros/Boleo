<?php

namespace App\Http\Controllers\Concerns;

use App\Models\PaymentProof;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

trait PaymentProofs
{
    public function acceptPayments(): View
    {
        $statusFilter = (string) request('status', 'pendiente');

        $validStatuses = ['all', PaymentProof::STATUS_PENDIENTE, PaymentProof::STATUS_APLICADO, PaymentProof::STATUS_RECHAZADO];

        if (! in_array($statusFilter, $validStatuses, true)) {
            $statusFilter = 'pendiente';
        }

        $proofs = PaymentProof::query()
            ->with(['unit', 'condominiumProfile', 'appliedBy'])
            ->when($statusFilter !== 'all', fn ($query) => $query->where('status', $statusFilter))
            ->orderByRaw("case when status = 'pendiente' then 0 else 1 end")
            ->latest('submitted_at')
            ->get();

        $summary = [
            [
                'label' => 'Pendientes',
                'value' => (string) PaymentProof::query()->where('status', PaymentProof::STATUS_PENDIENTE)->count(),
                'meta' => 'Esperando revisión',
                'tone' => 'warning',
            ],
            [
                'label' => 'Aplicados',
                'value' => (string) PaymentProof::query()->where('status', PaymentProof::STATUS_APLICADO)->count(),
                'meta' => 'Ya conciliados en Finanzas',
                'tone' => 'success',
            ],
            [
                'label' => 'Rechazados',
                'value' => (string) PaymentProof::query()->where('status', PaymentProof::STATUS_RECHAZADO)->count(),
                'meta' => 'No se aplicaron',
                'tone' => 'danger',
            ],
            [
                'label' => 'Total recibidos',
                'value' => (string) PaymentProof::query()->count(),
                'meta' => 'Desde la app de residentes',
                'tone' => 'primary',
            ],
        ];

        return $this->page('accept-payments', [
            'headline' => 'Aceptar pagos',
            'subheadline' => 'Revisa los comprobantes que los residentes suben desde la app y aplícalos en Finanzas.',
            'summary' => $summary,
            'proofs' => $proofs,
            'statusFilter' => $statusFilter,
        ]);
    }

    public function applyPaymentProof(Request $request, PaymentProof $paymentProof): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'folio' => ['required', 'string', 'max:100'],
            'admin_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $paymentProof->update([
            'status' => PaymentProof::STATUS_APLICADO,
            'folio' => trim($data['folio']),
            'admin_notes' => trim((string) ($data['admin_notes'] ?? '')) ?: null,
            'applied_at' => now(),
            'applied_by' => Auth::id(),
        ]);

        $paymentProof->loadMissing(['unit', 'condominiumProfile']);
        request()->session()->put('settings_condominium_profile_id', $paymentProof->condominium_profile_id);

        return redirect()
            ->route('billing', [
                'condominium' => $paymentProof->condominiumProfile?->commercial_name,
                'q' => $paymentProof->unit?->unit_number,
            ])
            ->with('status', 'Comprobante marcado como aplicado. Folio '.$paymentProof->folio.'. Completa el abono'.$this->tipoHint($paymentProof).' en Finanzas.');
    }

    public function unapplyPaymentProof(PaymentProof $paymentProof): RedirectResponse
    {
        $this->ensureAdmin();

        abort_unless($paymentProof->status === PaymentProof::STATUS_APLICADO, 422, 'Solo se puede desaplicar un comprobante ya aplicado.');

        $folioAnterior = $paymentProof->folio;

        $paymentProof->update([
            'status' => PaymentProof::STATUS_PENDIENTE,
            'folio' => null,
            'admin_notes' => null,
            'applied_at' => null,
            'applied_by' => null,
        ]);

        $paymentProof->loadMissing(['unit', 'condominiumProfile']);
        request()->session()->put('settings_condominium_profile_id', $paymentProof->condominium_profile_id);

        return redirect()
            ->route('billing', [
                'condominium' => $paymentProof->condominiumProfile?->commercial_name,
                'q' => $paymentProof->unit?->unit_number,
            ])
            ->with('status', 'Comprobante desaplicado (folio anterior: '.($folioAnterior ?: 'sin folio').'). Recuerda desaplicar también el abono'.$this->tipoHint($paymentProof).' en Finanzas para que el adeudo vuelva a reflejarse.');
    }

    private function tipoHint(PaymentProof $paymentProof): string
    {
        return match ($paymentProof->tipo) {
            'ordinaria' => ' de la cuota ordinaria ('.($paymentProof->concepto ?: 'sin mes especificado').') en "Recibos ordinarios"',
            'extraordinaria' => ' de la cuota extraordinaria ('.($paymentProof->concepto ?: 'sin concepto especificado').') en "Recibos extraordinarios"',
            default => $paymentProof->concepto ? ' de "'.$paymentProof->concepto.'"' : '',
        };
    }

    public function rejectPaymentProof(Request $request, PaymentProof $paymentProof): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'admin_notes' => ['required', 'string', 'max:2000'],
        ]);

        $paymentProof->update([
            'status' => PaymentProof::STATUS_RECHAZADO,
            'admin_notes' => trim($data['admin_notes']),
            'applied_at' => now(),
            'applied_by' => Auth::id(),
        ]);

        return redirect()
            ->route('accept-payments')
            ->with('status', 'Comprobante rechazado. El residente verá el motivo en la app.');
    }

    public function paymentProofFile(PaymentProof $paymentProof): Response
    {
        $this->ensureAdmin();

        abort_unless(Storage::disk('documents')->exists($paymentProof->file_path), 404);

        return response()->file(Storage::disk('documents')->path($paymentProof->file_path));
    }
}

<?php

namespace App\Http\Controllers\Api\Resident;

use App\Http\Controllers\Controller;
use App\Models\CondominiumProfile;
use App\Models\Unit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function condominiums(): JsonResponse
    {
        $all = CondominiumProfile::query()->get(['id', 'commercial_name']);

        $condominios = $all
            ->filter(fn (CondominiumProfile $profile): bool => trim((string) $profile->commercial_name) !== '')
            ->sortBy(fn (CondominiumProfile $profile): string => $profile->commercial_name)
            ->map(fn (CondominiumProfile $profile): array => [
                'id' => $profile->id,
                'name' => $profile->commercial_name,
            ])
            ->values();

        return response()->json([
            'condominios' => $condominios,
            '_debug_total_rows' => $all->count(),
            '_debug_sample' => $all->map(fn (CondominiumProfile $p): array => [
                'id' => $p->id,
                'raw' => $p->commercial_name,
                'len' => strlen((string) $p->commercial_name),
            ])->values(),
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'condominium_profile_id' => ['required', 'integer', 'exists:condominium_profiles,id'],
            'unit_number' => ['required', 'string', 'max:50'],
            'phone' => ['required', 'string', 'max:40'],
        ]);

        $phone = $this->normalizePhone($data['phone']);

        $unit = Unit::query()
            ->where('condominium_profile_id', $data['condominium_profile_id'])
            ->where('unit_number', trim($data['unit_number']))
            ->first();

        $candidatePhones = $unit ? array_filter([
            $this->normalizePhone((string) $unit->owner_phone_primary),
            $this->normalizePhone((string) $unit->owner_phone_secondary),
            $this->normalizePhone((string) $unit->tenant_phone_primary),
            $this->normalizePhone((string) $unit->tenant_phone_secondary),
        ]) : [];

        if (! $unit || $phone === '' || ! in_array($phone, $candidatePhones, true)) {
            throw ValidationException::withMessages([
                'phone' => 'Los datos no coinciden con ningún residente registrado.',
            ]);
        }

        $unit->tokens()->delete();
        $token = $unit->createToken('resident-app')->plainTextToken;

        return response()->json([
            'token' => $token,
            'unit' => $this->unitPayload($unit),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['ok' => true]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['unit' => $this->unitPayload($request->user())]);
    }

    private function normalizePhone(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?: '';
    }

    private function unitPayload(Unit $unit): array
    {
        return [
            'id' => $unit->id,
            'unit_number' => $unit->unit_number,
            'tower' => $unit->tower,
            'owner_name' => $unit->owner_name,
            'condominium' => [
                'id' => $unit->condominiumProfile?->id,
                'name' => $unit->condominiumProfile?->commercial_name,
            ],
        ];
    }
}

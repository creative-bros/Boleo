<?php

namespace Tests\Feature;

use App\Models\CondominiumProfile;
use App\Models\PaymentProof;
use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ResidentMobileApiTest extends TestCase
{
    use RefreshDatabase;

    private CondominiumProfile $profile;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->profile = CondominiumProfile::create(['commercial_name' => 'REAL DE BOLEO II', 'ordinary_fee_amount' => 500]);
        $this->unit = Unit::create([
            'condominium_profile_id' => $this->profile->id,
            'tower' => 'A',
            'unit_number' => '103',
            'unit_type' => 'Departamento',
            'owner_name' => 'Marina Aranda de la Cruz',
            'owner_phone_primary' => '55 1234 5678',
            'ordinary_fee' => 500,
            'fee' => 500,
            'status' => 'Atrasado',
        ]);
    }

    public function test_resident_can_log_in_with_condominium_unit_and_phone(): void
    {
        $response = $this->postJson('/api/v1/resident/login', [
            'condominium_profile_id' => $this->profile->id,
            'unit_number' => '103',
            'phone' => '5512345678',
        ]);

        $response->assertOk()->assertJsonStructure(['token', 'unit' => ['id', 'unit_number', 'condominium']]);
    }

    public function test_resident_can_log_in_without_phone_when_unit_has_none_on_file(): void
    {
        $unitWithoutPhone = Unit::create([
            'condominium_profile_id' => $this->profile->id,
            'tower' => 'B',
            'unit_number' => '403',
            'unit_type' => 'Departamento',
            'owner_name' => 'Victor Manuel Velez Resendiz',
            'ordinary_fee' => 500,
            'fee' => 500,
            'status' => 'Al corriente',
        ]);

        $response = $this->postJson('/api/v1/resident/login', [
            'condominium_profile_id' => $this->profile->id,
            'unit_number' => '403',
        ]);

        $response->assertOk()->assertJsonPath('unit.id', $unitWithoutPhone->id);
    }

    public function test_resident_can_log_in_with_owner_name_instead_of_unit_number(): void
    {
        $response = $this->postJson('/api/v1/resident/login', [
            'condominium_profile_id' => $this->profile->id,
            'unit_number' => 'marina aranda de la cruz',
            'phone' => '5512345678',
        ]);

        $response->assertOk()->assertJsonStructure(['token', 'unit' => ['id', 'unit_number', 'condominium']]);
    }

    public function test_resident_login_fails_with_wrong_phone(): void
    {
        $response = $this->postJson('/api/v1/resident/login', [
            'condominium_profile_id' => $this->profile->id,
            'unit_number' => '103',
            'phone' => '0000000000',
        ]);

        $response->assertStatus(422);
    }

    public function test_resident_login_does_not_match_unit_number_from_another_condominium(): void
    {
        $otherProfile = CondominiumProfile::create(['commercial_name' => 'Otro Condominio']);
        Unit::create([
            'condominium_profile_id' => $otherProfile->id,
            'tower' => 'A',
            'unit_number' => '103',
            'unit_type' => 'Departamento',
            'owner_name' => 'Otro Residente',
            'owner_phone_primary' => '5512345678',
            'fee' => 500,
            'status' => 'Al corriente',
        ]);

        $response = $this->postJson('/api/v1/resident/login', [
            'condominium_profile_id' => $otherProfile->id,
            'unit_number' => '103',
            'phone' => '5512345678',
        ]);

        $response->assertOk();

        $mismatched = $this->postJson('/api/v1/resident/login', [
            'condominium_profile_id' => $this->profile->id,
            'unit_number' => '999',
            'phone' => '5512345678',
        ]);

        $mismatched->assertStatus(422);
    }

    public function test_resident_login_is_rate_limited_after_repeated_failures(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/resident/login', [
                'condominium_profile_id' => $this->profile->id,
                'unit_number' => '103',
                'phone' => '0000000000',
            ])->assertStatus(422);
        }

        $this->postJson('/api/v1/resident/login', [
            'condominium_profile_id' => $this->profile->id,
            'unit_number' => '103',
            'phone' => '5512345678',
        ])->assertStatus(429);
    }

    public function test_authenticated_resident_can_see_account_summary(): void
    {
        $token = $this->unit->createToken('resident-app')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/resident/cuenta');

        $response->assertOk()->assertJsonStructure([
            'unit' => ['id', 'unit_number', 'condominio'],
            'resumen' => ['monto_total', 'pagado_total', 'adeudo', 'resta', 'al_corriente'],
            'vencidas',
            'historial',
        ]);
    }

    public function test_ordinary_receipts_appear_in_ordinarias_and_historial(): void
    {
        \App\Models\ResidentReceipt::create([
            'condominium_profile_id' => $this->profile->id,
            'unit_id' => $this->unit->id,
            'period_year' => 2026,
            'period_month' => 11,
            'amount_due' => 100,
            'amount_paid' => 0,
        ]);

        $token = $this->unit->createToken('resident-app')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/resident/cuenta');

        $response->assertOk();
        $response->assertJsonCount(1, 'ordinarias');
        $response->assertJsonPath('ordinarias.0.adeudo', 100);
        $response->assertJsonPath('ordinarias.0.tipo', 'ordinaria');
    }

    public function test_resident_can_upload_a_payment_proof_photo(): void
    {
        Storage::fake('documents');
        $token = $this->unit->createToken('resident-app')->plainTextToken;
        $file = UploadedFile::fake()->image('comprobante.jpg');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/resident/comprobantes', ['file' => $file]);

        $response->assertCreated()
            ->assertJsonPath('comprobante.status', PaymentProof::STATUS_PENDIENTE)
            ->assertJsonPath('comprobante.mensaje', 'Pago en proceso de conciliación por el administrador.');

        $this->assertDatabaseHas('payment_proofs', [
            'unit_id' => $this->unit->id,
            'condominium_profile_id' => $this->profile->id,
            'status' => PaymentProof::STATUS_PENDIENTE,
            'file_type' => 'photo',
        ]);

        $proof = PaymentProof::firstOrFail();
        Storage::disk('documents')->assertExists($proof->file_path);
    }

    public function test_resident_can_upload_a_payment_proof_with_concepto(): void
    {
        Storage::fake('documents');
        $token = $this->unit->createToken('resident-app')->plainTextToken;
        $file = UploadedFile::fake()->image('comprobante.jpg');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/resident/comprobantes', ['file' => $file, 'concepto' => 'Nov-26', 'tipo' => 'ordinaria']);

        $response->assertCreated()
            ->assertJsonPath('comprobante.concepto', 'Nov-26')
            ->assertJsonPath('comprobante.tipo', 'ordinaria');

        $this->assertDatabaseHas('payment_proofs', [
            'unit_id' => $this->unit->id,
            'concepto' => 'Nov-26',
            'tipo' => 'ordinaria',
        ]);
    }

    public function test_rejected_payment_proof_shows_the_reason_in_the_resident_history(): void
    {
        PaymentProof::create([
            'condominium_profile_id' => $this->profile->id,
            'unit_id' => $this->unit->id,
            'concepto' => 'Oct-26',
            'file_path' => 'payment-proofs/'.$this->unit->id.'/comprobante.jpg',
            'file_type' => 'photo',
            'status' => PaymentProof::STATUS_RECHAZADO,
            'admin_notes' => 'La foto no coincide con el monto reportado.',
            'submitted_at' => now(),
            'applied_at' => now(),
        ]);

        $token = $this->unit->createToken('resident-app')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/resident/comprobantes');

        $response->assertOk()
            ->assertJsonPath('comprobantes.0.status', 'rechazado')
            ->assertJsonPath('comprobantes.0.admin_notes', 'La foto no coincide con el monto reportado.')
            ->assertJsonPath('comprobantes.0.mensaje', 'El administrador rechazó este comprobante.');
    }

    public function test_resident_cannot_access_account_without_token(): void
    {
        $this->getJson('/api/v1/resident/cuenta')->assertStatus(401);
    }
}

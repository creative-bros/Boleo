<?php

namespace Tests\Feature;

use App\Models\CondominiumProfile;
use App\Models\PaymentProof;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AcceptPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private CondominiumProfile $profile;

    private Unit $unit;

    private PaymentProof $proof;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');

        $this->profile = CondominiumProfile::create(['commercial_name' => 'REAL DE BOLEO II', 'ordinary_fee_amount' => 500]);
        $this->unit = Unit::create([
            'condominium_profile_id' => $this->profile->id,
            'tower' => 'A',
            'unit_number' => '103',
            'unit_type' => 'Departamento',
            'owner_name' => 'Marina Aranda de la Cruz',
            'owner_phone_primary' => '5512345678',
            'fee' => 500,
            'status' => 'Atrasado',
        ]);

        $path = 'payment-proofs/'.$this->unit->id.'/comprobante.jpg';
        Storage::disk('documents')->put($path, 'contenido-de-prueba');

        $this->proof = PaymentProof::create([
            'condominium_profile_id' => $this->profile->id,
            'unit_id' => $this->unit->id,
            'file_path' => $path,
            'file_type' => 'photo',
            'status' => PaymentProof::STATUS_PENDIENTE,
            'submitted_at' => now(),
        ]);
    }

    public function test_admin_sees_pending_payment_proof_in_accept_payments_view(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('accept-payments'))
            ->assertOk()
            ->assertSee('Aceptar pagos')
            ->assertSee('103');
    }

    public function test_admin_can_apply_a_payment_proof_with_a_folio(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->patch(route('accept-payments.apply', $this->proof), ['folio' => 'F-0001'])
            ->assertRedirect(route('billing', [
                'condominium' => $this->profile->commercial_name,
                'q' => $this->unit->unit_number,
            ]));

        $this->proof->refresh();
        $this->assertSame(PaymentProof::STATUS_APLICADO, $this->proof->status);
        $this->assertSame('F-0001', $this->proof->folio);
        $this->assertNotNull($this->proof->applied_at);
    }

    public function test_non_admin_cannot_apply_a_payment_proof(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'user']))
            ->patch(route('accept-payments.apply', $this->proof), ['folio' => 'F-0001'])
            ->assertForbidden();

        $this->proof->refresh();
        $this->assertSame(PaymentProof::STATUS_PENDIENTE, $this->proof->status);
    }

    public function test_admin_can_view_the_uploaded_payment_proof_file(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('accept-payments.file', $this->proof))
            ->assertOk();
    }

    public function test_admin_can_reject_a_payment_proof_with_a_reason(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->patch(route('accept-payments.reject', $this->proof), ['admin_notes' => 'La foto no coincide con el monto reportado.'])
            ->assertRedirect(route('accept-payments'));

        $this->proof->refresh();
        $this->assertSame(PaymentProof::STATUS_RECHAZADO, $this->proof->status);
        $this->assertSame('La foto no coincide con el monto reportado.', $this->proof->admin_notes);
        $this->assertNotNull($this->proof->applied_at);
    }

    public function test_rejecting_a_payment_proof_requires_a_reason(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->patch(route('accept-payments.reject', $this->proof), [])
            ->assertSessionHasErrors('admin_notes');

        $this->proof->refresh();
        $this->assertSame(PaymentProof::STATUS_PENDIENTE, $this->proof->status);
    }

    public function test_non_admin_cannot_reject_a_payment_proof(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'user']))
            ->patch(route('accept-payments.reject', $this->proof), ['admin_notes' => 'motivo'])
            ->assertForbidden();

        $this->proof->refresh();
        $this->assertSame(PaymentProof::STATUS_PENDIENTE, $this->proof->status);
    }

    public function test_admin_can_unapply_an_applied_payment_proof(): void
    {
        $this->proof->update([
            'status' => PaymentProof::STATUS_APLICADO,
            'concepto' => 'Nov-26',
            'tipo' => 'ordinaria',
            'folio' => 'F-0001',
            'admin_notes' => 'pago de noviembre',
            'applied_at' => now(),
            'applied_by' => User::factory()->create(['role' => 'admin'])->id,
        ]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->patch(route('accept-payments.unapply', $this->proof))
            ->assertRedirect(route('billing', [
                'condominium' => $this->profile->commercial_name,
                'q' => $this->unit->unit_number,
            ]));

        $this->proof->refresh();
        $this->assertSame(PaymentProof::STATUS_PENDIENTE, $this->proof->status);
        $this->assertNull($this->proof->folio);
        $this->assertNull($this->proof->admin_notes);
        $this->assertNull($this->proof->applied_at);
        $this->assertNull($this->proof->applied_by);
    }

    public function test_cannot_unapply_a_payment_proof_that_is_not_applied(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->patch(route('accept-payments.unapply', $this->proof))
            ->assertStatus(422);
    }

    public function test_non_admin_cannot_unapply_a_payment_proof(): void
    {
        $this->proof->update(['status' => PaymentProof::STATUS_APLICADO, 'folio' => 'F-0001', 'applied_at' => now()]);

        $this->actingAs(User::factory()->create(['role' => 'user']))
            ->patch(route('accept-payments.unapply', $this->proof))
            ->assertForbidden();

        $this->proof->refresh();
        $this->assertSame(PaymentProof::STATUS_APLICADO, $this->proof->status);
    }
}

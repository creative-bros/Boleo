<?php

namespace Tests\Feature;

use App\Models\CondominiumProfile;
use App\Models\ImportedResidentAccount;
use App\Models\Payment;
use App\Models\ResidentReceipt;
use App\Models\Unit;
use App\Models\User;
use App\Support\PaymentWindow;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use ZipArchive;

class ResidentFinanceChangesTest extends TestCase
{
    use RefreshDatabase;

    private CondominiumProfile $profile;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-14 12:00:00', 'America/Mexico_City'));
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->profile = CondominiumProfile::create(['commercial_name' => 'REAL DE BOLEO II', 'ordinary_fee_amount' => 500]);
        $this->unit = Unit::create(['condominium_profile_id' => $this->profile->id, 'tower' => 'A', 'unit_number' => '103',
            'unit_type' => 'Departamento', 'owner_name' => 'Marina Aranda de la Cruz', 'owner_phone_primary' => '5512345678', 'ordinary_fee' => 500, 'fee' => 500, 'status' => 'Atrasado']);
    }

    private function receipt(int $month = 12, float $paid = 0): ResidentReceipt
    {
        return ResidentReceipt::create(['unit_id' => $this->unit->id, 'condominium_profile_id' => $this->profile->id,
            'period_year' => 2026, 'period_month' => $month, 'amount_due' => 500, 'amount_paid' => $paid]);
    }

    private function account(array $payload = []): ImportedResidentAccount
    {
        return ImportedResidentAccount::create(['unit_id' => $this->unit->id, 'condominium_profile_id' => $this->profile->id,
            'unit_number' => '103', 'tower' => 'A', 'owner_name' => $this->unit->owner_name, 'total_debt' => 700,
            'status' => 'adeudo', 'raw_payload' => $payload, 'imported_at' => now()]);
    }

    private function payment(array $overrides = []): array
    {
        return array_merge(['amount_due' => 500, 'payment_date' => '2026-12-14', 'paid_at' => '2026-12-14',
            'payment_method' => 'transferencia', 'payment_type' => 'total'], $overrides);
    }

    private function resident(array $overrides = []): array
    {
        return array_merge(['owner_name' => $this->unit->owner_name, 'owner_phone_primary' => '5522223333',
            'resident_type' => 'inquilino', 'tenant_name' => 'Beatriz Residente', 'tenant_phone_primary' => '5599998888',
            'monthly_fee' => 650, 'effective_month' => '2026-11'], $overrides);
    }

    public function test_payment_requires_explicit_amount_and_valid_business_dates_without_mutating_receipt(): void
    {
        $receipt = $this->receipt();
        foreach ([['amount_due' => null], ['amount_due' => 0], ['amount_due' => 300],
            ['payment_date' => '2026-12-17'], ['paid_at' => '2026-12-13'], ['paid_at' => '2026-12-19']] as $invalid) {
            $this->patch(route('billing.receipts.apply', $receipt), $this->payment($invalid))
                ->assertSessionHasErrors(array_keys($invalid));
            $this->assertDatabaseCount('payments', 0);
            $this->assertSame('500.00', $receipt->fresh()->amount_due);
            $this->assertSame('0.00', $receipt->fresh()->amount_paid);
        }
        $this->patch(route('billing.receipts.apply', $receipt), $this->payment(['payment_date' => '2026-12-16', 'paid_at' => '2026-12-16']))
            ->assertSessionHasNoErrors();
        $this->assertSame('pagado', $receipt->fresh()->status);
    }

    public function test_window_skips_weekends_and_remains_enforced_on_the_server(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 12:00:00', 'America/Mexico_City'));
        $this->assertSame('2026-12-22', PaymentWindow::lastDay()->toDateString());
        $receipt = $this->receipt();
        $this->patch(route('billing.receipts.apply', $receipt), $this->payment(['payment_date' => '2026-12-19', 'paid_at' => '2026-12-21']))
            ->assertSessionHasErrors('payment_date');
        $this->assertDatabaseCount('payments', 0);
        $this->patch(route('billing.receipts.apply', $receipt), $this->payment(['payment_date' => '2026-12-21', 'paid_at' => '2026-12-22']))
            ->assertSessionHasNoErrors();
    }

    public function test_single_payment_shows_month_and_amount_with_blank_amount_and_disabled_button(): void
    {
        $receipt = $this->receipt();
        $this->get(route('billing.receipts.apply-form', $receipt))->assertOk()
            ->assertSee('diciembre 2026')->assertSee('bulk-payment-item')->assertSee('$500.00')
            ->assertSee('value="" required', false)->assertSee('data-payment-submit disabled', false)
            ->assertSee('max="2026-12-16"', false);
    }

    public function test_bulk_payment_keeps_summary_context_and_returns_to_receipts(): void
    {
        $this->receipt(11);
        $account = $this->account(['nov-26' => 500, 'CUOTA EXTRA' => 200, 'TOTAL ADEUDO' => 700]);
        $params = ['unit' => $this->unit->id, 'account' => $account->id, 'condominium_profile_id' => $this->profile->id,
            'selected_rows' => ['period:2026:11'], 'summary_account' => $account->id, 'summary_type' => 'ordinarias'];
        $this->get(route('billing.statement.bulk-apply-form', $params))->assertOk()
            ->assertSee('name="summary_account" value="'.$account->id.'"', false)
            ->assertSee('name="summary_type" value="ordinarias"', false);
        $this->patch(route('billing.statement.bulk-apply'), $params + $this->payment())
            ->assertSessionHasNoErrors()->assertRedirect(route('billing.receipts-summary', ['account' => $account->id, 'type' => 'ordinarias']));
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_search_breaks_out_ordinary_extraordinary_and_total_pending(): void
    {
        $this->receipt(11, 100);
        $account = $this->account(['nov-26' => 500, 'CUOTA EXTRA' => 200, 'TOTAL ADEUDO' => 700]);
        $this->get(route('billing', ['condominium_profile_id' => $this->profile->id, 'account' => $account->id, 'q' => '103']))
            ->assertOk()->assertViewHas('searchReceiptTotals', fn ($totals): bool => $totals['ordinaria'] == 400 && $totals['extraordinaria'] == 200)
            ->assertSee('Total de recibos pendiente')->assertSee('$600.00');
    }

    public function test_fee_effective_month_updates_imported_and_existing_receipts_and_preserves_payments(): void
    {
        $past = $this->receipt(10, 500);
        $partial = $this->receipt(11, 100);
        $current = $this->receipt(12);
        $account = $this->account(['oct-26' => 0, 'nov-26' => 400, 'dic-26' => 500, 'TOTAL ADEUDO' => 900]);
        $payment = Payment::create(['unit_id' => $this->unit->id, 'resident_receipt_id' => $partial->id,
            'concept' => 'Abono', 'amount' => 100, 'paid_at' => now(), 'status' => 'Completado']);
        $this->patch(route('units.resident.update', $this->unit), $this->resident())->assertSessionHasNoErrors();
        $this->assertSame('500.00', $past->fresh()->amount_due);
        $this->assertSame('650.00', $partial->fresh()->amount_due);
        $this->assertSame('100.00', $partial->fresh()->amount_paid);
        $this->assertSame('650.00', $current->fresh()->amount_due);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'amount' => 100]);
        $this->assertSame(650.0, $this->unit->fresh()->monthlyFeeAt(Carbon::parse('2026-12-01')));
        $this->get(route('billing.receipts-summary', ['account' => $account->id, 'type' => 'ordinarias']))
            ->assertOk()->assertSee('$650.00')->assertSee('$550.00');
        $this->get(route('units', ['condominium' => $this->profile->commercial_name, 'q' => '103']))
            ->assertOk()->assertSee('Beatriz Residente')->assertSee('5599998888')->assertSee('Inquilino');
    }

    public function test_future_fee_does_not_change_current_fee_and_survives_subsequent_earlier_schedule(): void
    {
        $this->patch(route('units.resident.update', $this->unit), $this->resident(['monthly_fee' => 800, 'effective_month' => '2027-02']))
            ->assertSessionHasNoErrors();
        $this->assertSame(500.0, $this->unit->fresh()->monthlyFeeAt(Carbon::parse('2026-12-01')));
        $this->assertDatabaseHas('resident_receipts', ['unit_id' => $this->unit->id, 'period_year' => 2027, 'period_month' => 2, 'amount_due' => 800]);
        $this->patch(route('units.resident.update', $this->unit), $this->resident(['monthly_fee' => 600, 'effective_month' => '2027-01']))
            ->assertSessionHasNoErrors();
        $this->assertSame(600.0, $this->unit->fresh()->monthlyFeeAt(Carbon::parse('2027-01-01')));
        $this->assertSame(800.0, $this->unit->fresh()->monthlyFeeAt(Carbon::parse('2027-02-01')));
        $this->assertDatabaseHas('resident_receipts', ['unit_id' => $this->unit->id, 'period_year' => 2027, 'period_month' => 2, 'amount_due' => 800]);
    }

    public function test_new_condominium_receipts_use_each_units_fee_for_the_period(): void
    {
        $this->patch(route('units.resident.update', $this->unit), $this->resident(['monthly_fee' => 800, 'effective_month' => '2027-02']))
            ->assertSessionHasNoErrors();
        $other = Unit::create(['condominium_profile_id' => $this->profile->id, 'tower' => 'A', 'unit_number' => '104',
            'unit_type' => 'Departamento', 'owner_name' => 'Otro residente', 'ordinary_fee' => 500, 'fee' => 500, 'status' => 'Atrasado']);
        $this->post(route('billing.receipts.condominium.store'), [
            'condominium_profile_id' => $this->profile->id,
            'periods' => [['period' => '2027-01', 'amount_due' => 500], ['period' => '2027-03', 'amount_due' => 500]],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('resident_receipts', ['unit_id' => $this->unit->id, 'period_year' => 2027, 'period_month' => 1, 'amount_due' => 500]);
        $this->assertDatabaseHas('resident_receipts', ['unit_id' => $this->unit->id, 'period_year' => 2027, 'period_month' => 3, 'amount_due' => 800, 'fee_adjusted' => true]);
        $this->assertDatabaseHas('resident_receipts', ['unit_id' => $other->id, 'period_year' => 2027, 'period_month' => 3, 'amount_due' => 500]);
    }

    public function test_fee_change_rolls_back_when_below_existing_abonos_and_rejects_missing_month(): void
    {
        $receipt = $this->receipt(11, 400);
        $this->patch(route('units.resident.update', $this->unit), $this->resident(['monthly_fee' => 300]))->assertSessionHasErrors('monthly_fee');
        $this->assertSame('500.00', $receipt->fresh()->amount_due);
        $this->assertDatabaseCount('unit_monthly_fees', 0);
        $this->assertSame('condomino', $this->unit->fresh()->resident_type);
        $this->patch(route('units.resident.update', $this->unit), $this->resident(['effective_month' => null]))->assertSessionHasErrors('effective_month');
    }

    public function test_only_admin_can_update_resident_in_selected_condominium(): void
    {
        $other = CondominiumProfile::create(['commercial_name' => 'Otro']);
        $this->withSession(['settings_condominium_profile_id' => $other->id])
            ->patch(route('units.resident.update', $this->unit), $this->resident())->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'user']))
            ->patch(route('units.resident.update', $this->unit), $this->resident())->assertForbidden();
        $this->assertDatabaseCount('unit_monthly_fees', 0);
    }

    public function test_excel_uses_template_layout_current_balances_and_new_month_columns_without_source_residents(): void
    {
        $this->receipt(11, 100);
        $this->receipt(12);
        $this->account(['nov-26' => 500, 'dic-26' => 500, 'CUOTA EXTRA' => 200, 'TOTAL ADEUDO' => 1200]);
        $response = $this->get(route('billing.export', ['condominium_profile_id' => $this->profile->id, 'report' => 'base-excel']))
            ->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = tempnam(sys_get_temp_dir(), 'boleo-test-xlsx-');
        file_put_contents($path, $response->streamedContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $doc = new DOMDocument;
        $this->assertTrue($doc->loadXML($zip->getFromName('xl/worksheets/sheet1.xml')));
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $this->assertSame('DEPT', $xpath->evaluate('string(//m:c[@r="A2"]/m:is/m:t)'));
        $this->assertSame('Marina Aranda de la Cruz', $xpath->evaluate('string(//m:c[@r="F3"]/m:is/m:t)'));
        $this->assertSame('200', $xpath->evaluate('string(//m:c[@r="CX3"]/m:v)'));
        $this->assertSame('400', $xpath->evaluate('string(//m:c[@r="DH3"]/m:v)'));
        $this->assertSame('500', $xpath->evaluate('string(//m:c[@r="DI3"]/m:v)'));
        $this->assertSame('1100', $xpath->evaluate('string(//m:c[@r="DJ3"]/m:v)'));
        $this->assertSame('SUM(G3:DI3)', $xpath->evaluate('string(//m:c[@r="DJ3"]/m:f)'));
        $this->assertStringNotContainsString('Claudia Vargas', $zip->getFromName('xl/worksheets/sheet1.xml'));
        $this->assertFalse($zip->getFromName('xl/sharedStrings.xml'));
        $this->assertFalse($zip->getFromName('xl/comments1.xml'));
        $this->assertNotFalse($zip->getFromName('xl/styles.xml'));
        $zip->close();
        unlink($path);
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BillingReports;
use App\Http\Controllers\Concerns\PaymentProofs;
use App\Models\Amenity;
use App\Models\AmenityReservation;
use App\Models\AssemblyMinute;
use App\Models\BillingBaseImport;
use App\Models\CondominiumProfile;
use App\Models\ImportedResidentAccount;
use App\Models\MaintenanceExpense;
use App\Models\MaintenanceTask;
use App\Models\Payment;
use App\Models\PaymentProof;
use App\Models\Provider;
use App\Models\QuoteRequest;
use App\Models\ResidentReceipt;
use App\Models\Unit;
use App\Models\User;
use App\Support\AccountStatusLetterPdf;
use App\Support\BillingBaseSchema;
use App\Support\BillingExcelImporter;
use App\Support\ReportSignatureImage;
use App\Support\ResidentAccountStatement;
use App\Support\ResidentMonthlyReportPdf;
use App\Support\SimpleLetterheadPdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use ZipArchive;

class PortalController extends Controller
{
    use BillingReports;
    use PaymentProofs;

    public function login(): View
    {
        return view('portal.login');
    }

    public function tempFillTestPhones(): JsonResponse
    {
        $this->ensureAdmin();

        $profile = CondominiumProfile::query()->where('commercial_name', 'REAL DE BOLEO II')->firstOrFail();

        $noPhone = fn ($query, string $column) => $query->whereNull($column)->orWhere($column, '');

        $updated = Unit::query()
            ->where('condominium_profile_id', $profile->id)
            ->where(fn ($query) => $noPhone($query, 'owner_phone_primary'))
            ->where(fn ($query) => $noPhone($query, 'owner_phone_secondary'))
            ->where(fn ($query) => $noPhone($query, 'tenant_phone_primary'))
            ->where(fn ($query) => $noPhone($query, 'tenant_phone_secondary'))
            ->update(['owner_phone_primary' => '5555555555']);

        return response()->json(['updated_units' => $updated]);
    }

    public function register(): View
    {
        abort(403, 'Las cuentas deben ser creadas por un administrador.');
    }

    public function forgotPassword(): View
    {
        return view('portal.forgot-password');
    }

    public function authenticate(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:6'],
        ]);

        if (! Auth::attempt($request->only('email', 'password'), $request->boolean('remember'))) {
            // Retained explicitly as the administrator recovery login.
            if ($request->input('email') === 'admin@boleo.mx' && $request->input('password') === 'secret123') {
                User::query()->updateOrCreate([
                    'email' => 'admin@boleo.mx',
                ], [
                    'name' => 'Administrador Boleo',
                    'phone' => '5512345678',
                    'role' => 'admin',
                    'password' => Hash::make('secret123'),
                    'access_approved_at' => now(),
                ]);

                if (Auth::attempt($request->only('email', 'password'), $request->boolean('remember'))) {
                    $request->session()->regenerate();

                    return redirect()->route('dashboard');
                }
            }

            return back()
                ->withInput($request->only('email'))
                ->withErrors([
                    'email' => 'Las credenciales no son válidas.',
                ]);
        }

        $request->session()->regenerate();

        return redirect()->route('dashboard');
    }

    public function storeRegister(Request $request): RedirectResponse
    {
        abort(403, 'Las cuentas deben ser creadas por un administrador.');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function sendRecoveryMessage(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('settingsInfrastructure', [
            'email' => ['required', 'email'],
            'phone' => ['required', 'string', 'max:30'],
        ]);

        $user = User::query()
            ->where('email', $data['email'])
            ->where('phone', $data['phone'])
            ->first();

        if (! $user) {
            return back()
                ->withInput()
                ->withErrors([
                    'email' => 'No encontramos una cuenta que coincida con ese correo y número telefónico.',
                ]);
        }

        $token = Password::broker()->createToken($user);
        $resetUrl = route('password.reset', [
            'token' => $token,
            'email' => $user->email,
        ]);

        Mail::raw(
            "Hola {$user->name},\n\nRecibimos una solicitud para recuperar tu contraseña en Boleo.\n\nRestablécela aquí: {$resetUrl}\n\nSi no solicitaste este cambio, ignora este mensaje.",
            fn ($message) => $message
                ->to($user->email)
                ->subject('Recuperación de contraseña Boleo')
        );

        return back()->with('status', 'Te enviamos un mensaje de recuperación al correo registrado.');
    }

    public function showResetPassword(Request $request, string $token): View
    {
        return view('portal.reset-password', [
            'token' => $token,
            'email' => $request->query('email', ''),
        ]);
    }

    public function resetPassword(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('settingsUsers', [
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', 'min:6'],
        ]);

        $status = Password::reset(
            $data,
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();
                \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $user->id)->delete();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return back()
                ->withInput($request->only('email'))
                ->withErrors([
                    'email' => 'El enlace de recuperación no es válido o ya expiró.',
                ]);
        }

        return redirect()
            ->route('login')
            ->with('status', 'Contraseña actualizada correctamente. Ya puedes iniciar sesión.');
    }

    public function dashboard(): View
    {
        $assistantAdminOptions = [
            'Alondra Velázquez Hernández' => '5525403862',
            'Rene Alberto Solano' => '7228378509',
        ];
        $scheduleOptions = [
            'Lunes a viernes de 09:00 a 18:00' => 'Lunes a viernes de 09:00 a 18:00',
            'Lunes a sabado de 08:00 a 17:00' => 'Lunes a sabado de 08:00 a 17:00',
            'Sabado de 10:00 a 14:00' => 'Sabado de 10:00 a 14:00',
            'Hasta las 23:00 horas' => 'Hasta las 23:00 horas',
            'Previa autorizacion administrativa' => 'Previa autorizacion administrativa',
        ];
        $assistantAdminOptions = [
            'Alondra Velázquez Hernández' => '5525403862',
            'Rene Alberto Solano' => '7228378509',
        ];
        $scheduleOptions = [
            'Lunes a viernes de 09:00 a 18:00' => 'Lunes a viernes de 09:00 a 18:00',
            'Lunes a sabado de 08:00 a 17:00' => 'Lunes a sabado de 08:00 a 17:00',
            'Sabado de 10:00 a 14:00' => 'Sabado de 10:00 a 14:00',
            'Hasta las 23:00 horas' => 'Hasta las 23:00 horas',
            'Previa autorizacion administrativa' => 'Previa autorizacion administrativa',
        ];
        $q = trim((string) request('q', ''));
        $expenseMonth = $this->resolveExpenseMonth(request('expense_month'));
        $payments = Payment::query()
            ->with('unit')
            ->when($q !== '', function ($query) use ($q) {
                $query->where('concept', 'like', "%{$q}%")
                    ->orWhereHas('unit', function ($unitQuery) use ($q) {
                        $unitQuery->where('unit_number', 'like', "%{$q}%")
                            ->orWhere('owner_name', 'like', "%{$q}%")
                            ->orWhere('owner_email', 'like', "%{$q}%")
                            ->orWhere('tower', 'like', "%{$q}%");
                    });
            })
            ->latest('paid_at')
            ->get();

        $currentMonthTotal = (float) Payment::query()
            ->whereMonth('paid_at', now()->month)
            ->whereYear('paid_at', now()->year)
            ->sum('amount');

        $totalUnits = Unit::count();
        $billingRows = $this->buildBillingRows(Unit::query()->with('payments')->get(), $this->profile());
        $paidUnits = $billingRows->where('pending_amount', '<=', 0)->count();
        $lateUnits = max($totalUnits - $paidUnits, 0);
        $todayReservations = AmenityReservation::query()
            ->whereDate('booking_date', today())
            ->where('status', '!=', 'Cancelada')
            ->count();
        $activeMaintenanceTasks = MaintenanceTask::query()
            ->whereIn('status', ['Pendiente', 'En proceso'])
            ->count();
        $pendingQuoteRequests = QuoteRequest::query()
            ->where('status', QuoteRequest::STATUS_RECEIVED)
            ->count();
        $currentMonthPayments = Payment::query()
            ->whereMonth('paid_at', now()->month)
            ->whereYear('paid_at', now()->year)
            ->count();

        return $this->page('dashboard', [
            'headline' => 'Estado de la Comunidad',
            'subheadline' => 'Aquí se mostrará el resumen general cuando comiencen a registrar movimientos reales.',
            'stats' => [
                ['label' => 'Recaudacion Mensual', 'value' => $currentMonthTotal > 0 ? '$'.number_format($currentMonthTotal, 2) : '--', 'meta' => $currentMonthTotal > 0 ? 'Total registrado este mes' : 'Sin registros todavia', 'tone' => 'primary'],
                ['label' => 'Morosidad Actual', 'value' => $totalUnits > 0 ? $lateUnits.' / '.$totalUnits : '--', 'meta' => $totalUnits > 0 ? 'Unidades sin pago registrado' : 'Sin registros todavia', 'tone' => 'danger'],
                ['label' => 'Unidades al Día', 'value' => $totalUnits > 0 ? $paidUnits.' / '.$totalUnits : '--', 'meta' => $totalUnits > 0 ? 'Unidades con pagos registrados' : 'Sin registros todavía', 'tone' => 'success'],
            ],
            'modules' => [
                ['label' => 'Residentes', 'href' => route('units'), 'value' => (string) $totalUnits, 'meta' => 'Unidades y directorio'],
                ['label' => 'Amenidades', 'href' => route('amenities'), 'value' => (string) Amenity::query()->count(), 'meta' => $todayReservations.' reserva(s) hoy'],
                ['label' => 'Mantenimiento', 'href' => route('maintenance'), 'value' => (string) $activeMaintenanceTasks, 'meta' => 'Tareas activas'],
                ['label' => 'Cotización', 'href' => route('quote-requests'), 'value' => (string) $pendingQuoteRequests, 'meta' => 'Formulario web'],
                ['label' => 'Finanzas', 'href' => route('billing'), 'value' => (string) $currentMonthPayments, 'meta' => 'Pagos del mes'],
                ['label' => 'Altas', 'href' => route('altas'), 'value' => (string) User::query()->count(), 'meta' => 'Usuarios con acceso'],
                ['label' => 'Configuración', 'href' => route('settings'), 'value' => (string) CondominiumProfile::query()->count(), 'meta' => 'Condominios registrados'],
            ],
            'panels' => [
                'budget' => [],
                'tasks' => [],
                'movements' => $payments->take(10)->map(fn (Payment $payment) => [
                    'reference' => trim(($payment->unit?->tower ?? '').' - '.($payment->unit?->unit_number ?? ''), ' -'),
                    'concept' => $payment->concept,
                    'resident' => $payment->unit?->owner_name ?? 'Sin residente',
                    'email' => $payment->unit?->owner_email ?? 'Sin correo vinculado',
                    'date' => optional($payment->paid_at)->format('d M, Y'),
                    'amount' => '$'.number_format((float) $payment->amount, 2),
                    'status' => $payment->status,
                ])->all(),
            ],
        ]);
    }

    public function units(): View
    {
        $profile = $this->profile();
        $explicitProfileId = request()->integer('condominium_profile_id');
        if ($explicitProfileId > 0) {
            $profile = CondominiumProfile::findOrFail($explicitProfileId);
            request()->session()->put('settings_condominium_profile_id', $profile->id);
        }
        $searchQuery = trim((string) request('q', ''));
        $profileResolvedFromResidentQuery = false;

        if (request()->has('condominium')) {
            $searchedProfile = $this->profileFromCondominiumQuery(trim((string) request('condominium')), $profile);

            if (
                ! $explicitProfileId
                && $searchQuery !== ''
                && ! $this->queryIsAmbiguousUnitCode($searchQuery)
                && (! $searchedProfile || ! $this->profileHasResidentSearchMatch($searchedProfile, $searchQuery))
            ) {
                $residentProfile = $this->profileFromResidentSearchQuery($searchQuery);

                if ($residentProfile) {
                    $searchedProfile = $residentProfile;
                    $profileResolvedFromResidentQuery = true;
                }
            }

            if ($searchedProfile && $searchedProfile->id !== $profile->id) {
                request()->session()->put('settings_condominium_profile_id', $searchedProfile->id);
                $profile = $searchedProfile;
            }
        }

        $q = $searchQuery;
        $condominiumQuery = $profileResolvedFromResidentQuery
            ? (filled($profile->commercial_name) ? (string) $profile->commercial_name : trim((string) request('condominium', '')))
            : trim((string) request('condominium', $profile->commercial_name));
        $condominiumMatch = $condominiumQuery === ''
            ? $profile
            : $this->profileFromCondominiumQuery($condominiumQuery, $profile);
        $condominiumMatches = $condominiumQuery === '' || $condominiumMatch?->id === $profile->id || $profileResolvedFromResidentQuery;
        $displayCondominiumName = $this->displayCondominiumName($profile, $condominiumQuery, $condominiumMatches);
        $activeBaseImport = $this->activeBillingBaseImport($profile);
        $importedAccounts = $condominiumMatches
            ? ImportedResidentAccount::query()
                ->with('billingBaseImport')
                ->where('condominium_profile_id', $profile->id)
                ->when($activeBaseImport, fn ($query) => $query->where('billing_base_import_id', $activeBaseImport->id))
                ->latest('imported_at')
                ->get()
            : collect();
        $matchingImportedAccounts = $this->matchingImportedAccountsForResidentSearch($importedAccounts, $q);
        $matchingImportedUnitIds = $matchingImportedAccounts
            ->pluck('unit_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $units = $condominiumMatches
            ? Unit::query()
                ->where('condominium_profile_id', $profile->id)
                ->with([
                    'payments' => fn ($query) => $query->latest('paid_at'),
                    'residentReceipts' => fn ($query) => $query
                        ->where('condominium_profile_id', $profile->id)
                        ->orderByDesc('period_year')
                        ->orderByDesc('period_month'),
                ])
                ->when($q !== '', function ($query) use ($q, $matchingImportedUnitIds) {
                    $query->where(function ($unitQuery) use ($q, $matchingImportedUnitIds) {
                        $unitQuery->where('unit_number', 'like', "%{$q}%")
                            ->orWhere('tower', 'like', "%{$q}%")
                            ->orWhere('sub_tower', 'like', "%{$q}%")
                            ->orWhere('unit_type', 'like', "%{$q}%")
                            ->orWhere('owner_name', 'like', "%{$q}%")
                            ->orWhere('owner_email', 'like', "%{$q}%")
                            ->orWhere('owner_phone_primary', 'like', "%{$q}%")
                            ->orWhere('owner_phone_secondary', 'like', "%{$q}%")
                            ->orWhere('tenant_name', 'like', "%{$q}%")
                            ->orWhere('tenant_email', 'like', "%{$q}%")
                            ->orWhere('tenant_phone_primary', 'like', "%{$q}%")
                            ->orWhere('tenant_phone_secondary', 'like', "%{$q}%")
                            ->orWhere('parking_assignment', 'like', "%{$q}%")
                            ->orWhere('roof_garden', 'like', "%{$q}%")
                            ->orWhere('vehicle_tag', 'like', "%{$q}%")
                            ->orWhere('pedestrian_tag', 'like', "%{$q}%")
                            ->orWhere('storage_assignment', 'like', "%{$q}%")
                            ->orWhere('pet', 'like', "%{$q}%");

                        if ($matchingImportedUnitIds !== []) {
                            $unitQuery->orWhereIn('id', $matchingImportedUnitIds);
                        }
                    });
                })
                ->orderBy('tower')
                ->orderBy('unit_number')
                ->get()
            : collect();

        if ($q !== '') {
            $units = $this->sortUnitsByResidentSearchRelevance($units, $q);
        }

        $editingId = request()->integer('edit');
        $editingUnit = $editingId ? $units->firstWhere('id', $editingId) : null;
        $billingRows = $this->buildBillingRows($units, $profile)->keyBy('id');
        $importedByUnit = $importedAccounts
            ->filter(fn (ImportedResidentAccount $account): bool => filled($account->unit_id))
            ->keyBy('unit_id');
        $selectedAccountId = request()->integer('account');
        $selectedImportedAccountByRequest = $selectedAccountId > 0
            ? ($importedAccounts->firstWhere('id', $selectedAccountId) ?? ImportedResidentAccount::query()
                ->with('billingBaseImport')
                ->where('condominium_profile_id', $profile->id)
                ->find($selectedAccountId))
            : null;
        $selectedUnitId = request()->integer('unit');
        $selectedUnit = $selectedUnitId ? $units->firstWhere('id', $selectedUnitId) : null;

        if (! $selectedUnit && $selectedImportedAccountByRequest?->unit_id) {
            $selectedUnit = $units->firstWhere('id', $selectedImportedAccountByRequest->unit_id)
                ?? Unit::query()
                    ->with([
                        'payments' => fn ($query) => $query->latest('paid_at'),
                        'residentReceipts' => fn ($query) => $query
                            ->where('condominium_profile_id', $profile->id)
                            ->orderByDesc('period_year')
                            ->orderByDesc('period_month'),
                    ])
                    ->where(function ($query) use ($profile): void {
                        $query->where('condominium_profile_id', $profile->id)
                            ->orWhereNull('condominium_profile_id');
                    })
                    ->find($selectedImportedAccountByRequest->unit_id)
                ?? Unit::query()
                    ->with([
                        'payments' => fn ($query) => $query->latest('paid_at'),
                        'residentReceipts' => fn ($query) => $query
                            ->where('condominium_profile_id', $profile->id)
                            ->orderByDesc('period_year')
                            ->orderByDesc('period_month'),
                    ])
                    ->find($selectedImportedAccountByRequest->unit_id);
        }

        $selectedUnit ??= $q !== '' ? $units->first() : null;
        $selectedSummary = $selectedUnit
            ? ($billingRows->get($selectedUnit->id) ?? $this->billingSnapshot($selectedUnit, $profile))
            : null;
        $selectedImportedAccount = $selectedImportedAccountByRequest
            ?? ($selectedUnit
                ? ($importedByUnit->get($selectedUnit->id) ?? $this->findImportedAccountForUnit($importedAccounts, $selectedUnit))
                : null)
            ?? ($q !== '' ? $matchingImportedAccounts->first() : null);
        $selectedResidentSummary = $selectedImportedAccount
            ? $this->billingSnapshotFromImportedAccount(
                $selectedImportedAccount,
                $selectedUnit,
                $selectedSummary,
                $this->accountStatusLetterCutoffPeriod()
            )
            : $selectedSummary;
        $residentSearchResult = $selectedResidentSummary ? [
            'name' => $selectedResidentSummary['owner_name'] ?? '',
            'email' => $selectedResidentSummary['owner_email'] ?? '',
            'location' => $selectedResidentSummary['unit_label'] ?? '',
            'role' => $selectedUnit?->unit_type ?? ($selectedImportedAccount ? 'Base importada' : ''),
            'status' => $selectedResidentSummary['status_label'] ?? '--',
            'balance' => '$'.number_format((float) ($selectedResidentSummary['pending_amount'] ?? 0), 2),
            'paid' => $selectedUnit ? '$'.number_format((float) ($selectedResidentSummary['paid_amount'] ?? 0), 2) : '--',
            'fee' => $selectedUnit ? '$'.number_format((float) ($selectedResidentSummary['fee_amount'] ?? 0), 2) : '--',
            'source' => $selectedImportedAccount ? 'Base histórica importada' : 'Unidad registrada',
            'last_payment' => optional($selectedUnit?->payments->first()?->paid_at)->format('d M, Y') ?: '--',
            'unit_id' => $selectedUnit?->id,
            'account_id' => $selectedImportedAccount?->id,
            'details' => $selectedUnit ? $this->residentUnitDetails($selectedUnit) : '',
        ] : null;
        $residentReportCommands = [];

        if ($residentSearchResult) {
            $residentReportParams = array_filter([
                'unit' => $residentSearchResult['unit_id'],
                'account' => $residentSearchResult['account_id'],
                'month' => now()->format('Y-m'),
            ], fn ($value): bool => filled($value));

            $residentReportCommands = array_values(array_filter([
                ['label' => 'Estado de cuenta PDF', 'href' => route('billing.pdf', $residentReportParams), 'style' => 'ghost'],
                [
                    'label' => 'Reporte de no adeudores',
                    'href' => $residentSearchResult['account_id']
                        ? route('billing.letters.show', ['account' => $residentSearchResult['account_id'], 'template' => 'no_adeudo'])
                        : route('billing.report.pdf', ['month' => now()->format('Y-m')]),
                    'style' => 'ghost',
                ],
                [
                    'label' => 'Reporte de deudores',
                    'href' => $residentSearchResult['account_id']
                        ? route('billing.letters.show', ['account' => $residentSearchResult['account_id'], 'template' => 'adeudo'])
                        : route('billing.debtors.pdf', ['month' => now()->format('Y-m')]),
                    'style' => 'ghost',
                ],
                $residentSearchResult['unit_id'] ? [
                    'label' => 'Reporte mensual del residente',
                    'href' => route('billing.resident.monthly.pdf', $residentReportParams),
                    'style' => 'ghost',
                ] : null,
            ]));
        }
        $reportCutoffPeriod = $this->accountStatusLetterCutoffPeriod();
        $residentRows = $units->map(function (Unit $unit) use ($billingRows, $importedByUnit, $importedAccounts, $profile, $reportCutoffPeriod) {
            $summary = $billingRows->get($unit->id);
            $imported = $importedByUnit->get($unit->id) ?? $this->findImportedAccountForUnit($importedAccounts, $unit);
            $receiptSummary = $this->residentReceiptSummary(
                $unit->residentReceipts->where('condominium_profile_id', $profile->id)
            );

            return [
                'unit_id' => $unit->id,
                'account_id' => $imported?->id,
                'name' => $unit->owner_name ?: 'Sin residente',
                'email' => $unit->owner_email ?: 'Sin correo vinculado',
                'unit' => trim($unit->tower.' - '.$unit->unit_number, ' -') ?: 'Sin unidad',
                'type' => $unit->unit_type,
                'source' => $imported ? 'Unidad + base' : 'Unidad registrada',
                'status' => $imported
                    ? $this->importedAccountStatusLabel(
                        $imported,
                        $unit,
                        (float) ($summary['fee_amount'] ?? 0),
                        $reportCutoffPeriod
                    )
                    : ($summary['status_label'] ?? $unit->status),
                'balance' => '$'.number_format(
                    (float) ($imported
                        ? $this->importedAccountCurrentPendingAmount(
                            $imported,
                            $unit,
                            (float) ($summary['fee_amount'] ?? 0),
                            $reportCutoffPeriod
                        )
                        : ($summary['pending_amount'] ?? 0)),
                    2
                ),
                'fee' => '$'.number_format((float) ($summary['fee_amount'] ?? 0), 2),
                'paid' => '$'.number_format((float) ($summary['paid_amount'] ?? 0), 2),
                'extras' => $this->residentUnitInventory($unit),
                'details' => $this->residentUnitDetails($unit),
                'receipt_meta' => $receiptSummary['total'] > 0
                    ? $receiptSummary['paid_count'].' pagado(s), '.$receiptSummary['partial_count'].' parcial(es), '.$receiptSummary['pending_count'].' pendiente(s)'
                    : 'Sin recibos',
            ];
        })->toBase();
        $listedImportedAccountIds = $residentRows
            ->pluck('account_id')
            ->filter()
            ->all();
        $listedUnitIds = $residentRows
            ->pluck('unit_id')
            ->filter()
            ->all();
        $importedOnlyRows = $importedAccounts
            ->reject(fn (ImportedResidentAccount $account): bool => in_array($account->id, $listedImportedAccountIds, true)
                || (filled($account->unit_id) && in_array((int) $account->unit_id, $listedUnitIds, true)))
            ->when($q !== '', fn (Collection $accounts) => $accounts->filter(
                fn (ImportedResidentAccount $account): bool => $this->importedAccountMatchesQuery($account, $q)
            ))
            ->map(function (ImportedResidentAccount $account) use ($reportCutoffPeriod): array {
                return [
                    'unit_id' => null,
                    'account_id' => $account->id,
                    'name' => $account->owner_name ?: 'Sin residente',
                    'email' => $this->importedAccountEmail($account),
                    'unit' => trim($account->tower.' - '.$account->unit_number, ' -') ?: 'Sin unidad',
                    'type' => 'Base importada',
                    'source' => 'Base histórica importada',
                    'status' => $this->importedAccountStatusLabel($account, null, 0, $reportCutoffPeriod),
                    'balance' => '$'.number_format(
                        $this->importedAccountCurrentPendingAmount(
                            $account,
                            null,
                            0,
                            $reportCutoffPeriod
                        ),
                        2
                    ),
                    'fee' => '--',
                    'paid' => '--',
                    'extras' => 'Sin unidad vinculada',
                    'details' => '',
                    'receipt_meta' => 'Sin recibos',
                ];
            });
        $residentDirectory = $residentRows->merge($importedOnlyRows)->values();
        $condominiumOverview = [
            'name' => $displayCondominiumName,
            'address' => $profile->address ?: 'Ubicación sin capturar',
            'fee' => '$'.number_format((float) $profile->ordinary_fee_amount, 2),
            'units' => (string) $units->count(),
            'imported_accounts' => (string) $importedAccounts->count(),
            'active_base' => $activeBaseImport?->original_name ?: 'Sin base activa',
        ];

        return $this->page('units', [
            'headline' => 'Gestión de Unidades',
            'subheadline' => 'Control de residentes, inquilinos, accesos y espacios asignados.',
            'inventory' => [
                ['label' => 'Unidades visibles', 'value' => $units->count()],
                ['label' => 'Pagadas', 'value' => $units->where('status', 'Pagado')->count()],
                ['label' => 'Pendientes', 'value' => $units->where('status', 'Atrasado')->count()],
            ],
            'feeModes' => ['Estándar', 'Indiviso %'],
            'defaultFeeType' => $profile->fee_type,
            'billingRows' => $billingRows,
            'units' => $units,
            'residentDirectory' => $residentDirectory,
            'residentSearchResult' => $residentSearchResult,
            'selectedResidentUnit' => $selectedUnit,
            'residentCondominiums' => CondominiumProfile::orderBy('commercial_name')->get(),
            'residentCondominiumId' => $profile->id,
            'residentReportCommands' => $residentReportCommands,
            'selectedImportedAccount' => $selectedImportedAccount,
            'condominiumOverview' => $condominiumOverview,
            'activeBaseImport' => $activeBaseImport,
            'editingUnit' => $editingUnit,
            'unitStatuses' => ['Pagado', 'Atrasado', 'Vacante'],
            'condominiumQuery' => $condominiumQuery,
            'condominiumName' => $displayCondominiumName,
            'condominiumMatches' => $condominiumMatches,
            'characteristics' => $this->condominiumCharacteristics($profile, $units, $importedAccounts, $displayCondominiumName),
        ]);
    }

    public function storeUnit(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $profile = $this->profile();
        $data = $this->validateUnit($request);
        $data['condominium_profile_id'] = $profile->id;

        Unit::create($data);

        return redirect()
            ->to($this->unitsRouteUrl($profile, '#listado-residentes'))
            ->with('status', 'Unidad creada correctamente.');
    }

    public function updateUnit(Request $request, Unit $unit): RedirectResponse
    {
        $this->ensureAdmin();
        $profile = $this->profile();

        abort_unless(blank($unit->condominium_profile_id) || (int) $unit->condominium_profile_id === (int) $profile->id, 404);

        $data = $this->validateUnit($request, $unit);
        $data['condominium_profile_id'] = $profile->id;

        $unit->update($data);

        return redirect()
            ->to($this->unitsRouteUrl($profile, '#listado-residentes'))
            ->with('status', 'Unidad actualizada correctamente.');
    }

    public function updateResidentAccount(Request $request, Unit $unit): RedirectResponse
    {
        $this->ensureAdmin();
        $profile = $this->profile();
        abort_unless((int) $unit->condominium_profile_id === (int) $profile->id, 404);
        $data = $request->validate([
            'owner_name' => ['required', 'string', 'max:150'],
            'owner_phone_primary' => ['nullable', 'string', 'max:40'],
            'tenant_name' => ['nullable', 'string', 'max:150', 'required_if:resident_type,inquilino'],
            'tenant_phone_primary' => ['nullable', 'string', 'max:40'],
            'resident_type' => ['required', Rule::in(['condomino', 'inquilino'])],
            'monthly_fee' => ['nullable', 'numeric', 'min:0.01'],
            'effective_month' => ['nullable', 'required_with:monthly_fee', 'date_format:Y-m', 'after_or_equal:2017-01', 'before_or_equal:2100-12'],
        ]);
        \Illuminate\Support\Facades\DB::transaction(function () use ($unit, $profile, $data): void {
            $unit->refresh();
            $unit->update(collect($data)->only(['owner_name', 'owner_phone_primary', 'tenant_name', 'tenant_phone_primary', 'resident_type'])->all());
            $accounts = ImportedResidentAccount::where('condominium_profile_id', $profile->id)->where('unit_id', $unit->id)->get();
            foreach ($accounts as $account) {
                $payload = $account->raw_payload ?? [];
                foreach ($payload as $header => $value) {
                    if (in_array($this->normalizePayloadHeader((string) $header), ['NOMBRE', 'NOMBRE DUENO', 'PROPIETARIO'], true)) {
                        $payload[$header] = $unit->owner_name;
                    }
                }
                $account->update(['owner_name' => $unit->owner_name, 'raw_payload' => $payload]);
            }
            if (! filled($data['monthly_fee'] ?? null)) {
                return;
            }
            $start = Carbon::createFromFormat('!Y-m', $data['effective_month']);
            $unit->load(['residentReceipts', 'payments', 'monthlyFees']);
            $account = $this->findImportedAccountForUnit($accounts, $unit);
            $rows = $this->reportStatementRows($account, $unit, $profile);
            $oldFee = $this->billingSnapshot($unit, $profile)['fee_amount'] - (float) $unit->extraordinary_fee - (float) $unit->parking_rent - (float) $unit->storage_rent;
            if ($unit->monthlyFees->isEmpty() && $start->gt(Carbon::parse('2017-01-01'))) {
                $unit->monthlyFees()->create(['effective_from' => '2017-01-01', 'amount' => max($oldFee, 0)]);
            }
            $unit->monthlyFees()->updateOrCreate(['effective_from' => $start->toDateString()], ['amount' => $data['monthly_fee']]);
            $unit->load('monthlyFees');
            $next = $unit->monthlyFees->filter(fn ($fee): bool => $fee->effective_from->toDateString() > $start->toDateString())->sortBy(fn ($fee): string => $fee->effective_from->toDateString())->first()?->effective_from;
            $periods = $rows->filter(fn (array $row): bool => ($row['receipt_type'] ?? 'ordinaria') === 'ordinaria' && filled($row['period_month'] ?? null))
                ->keyBy(fn (array $row): string => sprintf('%04d-%02d', $row['period_year'], $row['period_month']));
            $months = $periods->keys()->push($start->format('Y-m'));
            for ($date = $start->copy(); $date->lte(now()->startOfMonth()); $date->addMonth()) {
                $months->push($date->format('Y-m'));
            }
            $delta = 0.0;
            foreach ($months->unique()->sort() as $month) {
                $date = Carbon::createFromFormat('!Y-m', $month);
                if ($date->lt($start) || ($next && $date->toDateString() >= $next->toDateString())) {
                    continue;
                }
                $row = $periods->get($month);
                $receipt = $unit->residentReceipts->first(fn ($r): bool => $r->period_year === $date->year && $r->period_month === $date->month);
                $paid = (float) ($receipt?->amount_paid ?? ($row['paid_raw'] ?? 0));
                $amount = (float) $data['monthly_fee'];
                if ($paid > $amount) {
                    throw ValidationException::withMessages(['monthly_fee' => 'La cuota de '.$month.' no puede ser menor a los abonos registrados ($'.number_format($paid, 2).').']);
                }
                $oldPending = $receipt ? max((float) $receipt->amount_due - $paid, 0) : ($row ? $this->statementRowPendingAmount($row) : 0);
                ResidentReceipt::updateOrCreate([
                    'unit_id' => $unit->id, 'condominium_profile_id' => $profile->id,
                    'period_year' => $date->year, 'period_month' => $date->month,
                ], ['amount_due' => $amount, 'amount_paid' => $paid, 'notes' => $receipt?->notes, 'fee_adjusted' => true]);
                $delta += max($amount - $paid, 0) - $oldPending;
            }
            $this->adjustImportedAccountDebtForUnit($unit, $delta, $profile);
        });

        return redirect()->to(route('units', ['condominium' => $profile->commercial_name, 'unit' => $unit->id, 'q' => $unit->unit_number]).'#buscador-residentes')
            ->with('status', 'Residente actualizado. La cuota se aplicó a los recibos desde el mes de vigencia indicado.');
    }

    public function destroyUnit(Unit $unit): RedirectResponse
    {
        $this->ensureAdmin();
        $profile = $this->profile();

        abort_unless(blank($unit->condominium_profile_id) || (int) $unit->condominium_profile_id === (int) $profile->id, 404);

        ImportedResidentAccount::query()
            ->where('condominium_profile_id', $profile->id)
            ->where(function ($query) use ($unit): void {
                $query->where('unit_id', $unit->id)
                    ->orWhere(function ($accountQuery) use ($unit): void {
                        $accountQuery->where('unit_number', $unit->unit_number)
                            ->where('tower', $unit->tower);
                    });
            })
            ->delete();

        $unit->delete();

        return redirect()
            ->to($this->unitsRouteUrl($profile, '#listado-residentes'))
            ->with('status', 'Unidad eliminada correctamente.');
    }

    public function updateUnitStatus(Request $request, Unit $unit): RedirectResponse
    {
        $this->ensureAdmin();
        $profile = $this->profile();

        abort_unless(blank($unit->condominium_profile_id) || (int) $unit->condominium_profile_id === (int) $profile->id, 404);

        $data = $request->validateWithBag('settingsUsers', [
            'status' => ['required', Rule::in(['Pagado', 'Atrasado', 'Vacante'])],
        ]);

        $unit->update([
            'status' => $data['status'],
        ]);

        return redirect()
            ->to($this->unitsRouteUrl($profile, '#listado-residentes'))
            ->with('status', 'Estatus de la unidad actualizado correctamente.');
    }

    public function importResidentUnits(Request $request, BillingExcelImporter $importer): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'residents_file' => ['required', 'file', 'max:102400'],
        ]);
        $profile = $this->profile();

        try {
            $result = $importer->importResidentDirectory($data['residents_file']->getRealPath(), $profile);
        } catch (Throwable $exception) {
            report($exception);

            return redirect()
                ->route('units', $this->condominiumRouteParams($profile))
                ->withErrors([
                    'residents_file' => 'No se pudo leer el archivo de residentes. Revisa que incluya columnas de condominio, departamento y nombre del dueño.',
                ]);
        }

        $targetProfile = filled($result['profile_id'] ?? null)
            ? CondominiumProfile::query()->find((int) $result['profile_id'])
            : null;
        $targetProfile ??= $profile;
        $request->session()->put('settings_condominium_profile_id', $targetProfile->id);

        return redirect()
            ->to($this->unitsRouteUrl($targetProfile, '#listado-residentes'))
            ->with('status', "Residentes importados correctamente. Registros guardados: {$result['imported']}. Omitidos: {$result['skipped']}.");
    }

    public function updateFeeType(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'fee_type' => ['required', Rule::in(['standard', 'indiviso'])],
        ]);

        $this->profile()->update([
            'fee_type' => $data['fee_type'],
        ]);

        return redirect()
            ->route('units')
            ->with('status', 'Modelo de cobro actualizado correctamente.');
    }

    public function amenities(): View
    {
        $amenities = Amenity::query()->orderBy('name')->get();
        $todayReservations = AmenityReservation::query()
            ->with(['amenity', 'user'])
            ->whereDate('booking_date', today())
            ->where('status', '!=', 'Cancelada')
            ->orderBy('start_time')
            ->get();
        $recentReservations = AmenityReservation::query()
            ->with(['amenity', 'user'])
            ->where('status', '!=', 'Cancelada')
            ->latest('booking_date')
            ->latest('start_time')
            ->take(12)
            ->get();
        $editingReservationId = request()->integer('edit_reservation');
        $editingReservation = $editingReservationId
            ? AmenityReservation::query()->with('amenity')->find($editingReservationId)
            : null;
        $canManageReservations = Auth::user()?->isAdmin() ?? false;
        $weeklyReservations = AmenityReservation::query()
            ->whereBetween('booking_date', [now()->startOfWeek()->toDateString(), now()->endOfWeek()->toDateString()])
            ->where('status', '!=', 'Cancelada')
            ->count();

        return $this->page('amenities', [
            'headline' => 'Gestión de Amenidades',
            'subheadline' => 'Administra las áreas comunes del condominio, su capacidad y disponibilidad.',
            'amenities' => $amenities->map(function (Amenity $amenity, int $index) {
                $accents = ['sunset', 'steel', 'copper', 'ghost'];

                return [
                    'id' => $amenity->id,
                    'name' => $amenity->name,
                    'status' => $amenity->status,
                    'capacity' => $amenity->capacity ?: 'Sin capacidad definida',
                    'hours' => $amenity->hours ?: 'Sin horario definido',
                    'accent' => $accents[$index % count($accents)],
                    'notes' => $amenity->notes,
                    'area' => $amenity->area,
                    'can_manage' => Auth::user()?->isAdmin() ?? false,
                ];
            })->all(),
            'todayBookings' => $todayReservations->map(fn (AmenityReservation $reservation) => [
                'id' => $reservation->id,
                'hour' => substr((string) $reservation->start_time, 0, 5),
                'title' => $reservation->amenity?->name ?? 'Amenidad',
                'meta' => trim(($reservation->user?->name ?? 'Sin usuario').' | '.substr((string) $reservation->end_time, 0, 5)),
                'status' => $reservation->status,
                'can_manage' => $canManageReservations,
            ])->all(),
            'maintenanceReports' => MaintenanceTask::query()
                ->latest('updated_at')
                ->take(6)
                ->get()
                ->map(fn (MaintenanceTask $task) => [
                    'area' => $task->area ?: 'Área común',
                    'last' => optional($task->updated_at)->format('d M Y'),
                    'status' => $task->status,
                    'next' => optional($task->due_date)->format('d M Y') ?: 'Pendiente',
                ])->all(),
            'amenityStatuses' => ['Disponible', 'Reservada', 'Mantenimiento'],
            'weeklyReservations' => $weeklyReservations,
            'reservations' => $recentReservations->map(fn (AmenityReservation $reservation) => [
                'id' => $reservation->id,
                'amenity' => $reservation->amenity?->name ?? 'Amenidad',
                'resident' => $reservation->user?->name ?? 'Sin usuario',
                'date' => optional($reservation->booking_date)->format('d M Y'),
                'schedule' => substr((string) $reservation->start_time, 0, 5).' - '.substr((string) $reservation->end_time, 0, 5),
                'status' => $reservation->status,
                'can_manage' => $canManageReservations,
            ])->all(),
            'editingReservation' => $canManageReservations ? $editingReservation : null,
        ]);
    }

    public function storeAmenity(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'area' => ['nullable', 'string', 'max:150'],
            'status' => ['required', Rule::in(['Disponible', 'Reservada', 'Mantenimiento'])],
            'capacity' => ['nullable', 'string', 'max:100'],
            'hours' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $data['area'] = $data['area'] ?? '';
        $data['capacity'] = $data['capacity'] ?? '';
        $data['hours'] = $data['hours'] ?? '';

        Amenity::create($data);

        return redirect()
            ->route('amenities')
            ->with('status', 'Amenidad registrada correctamente.');
    }

    public function destroyAmenity(Amenity $amenity): RedirectResponse
    {
        $this->ensureAdmin();

        $amenity->delete();

        return redirect()
            ->route('amenities')
            ->with('status', 'Amenidad eliminada correctamente.');
    }

    public function storeAmenityReservation(Request $request): RedirectResponse
    {
        [$data, $amenity] = $this->validateReservationData($request);

        AmenityReservation::query()->create([
            'amenity_id' => $amenity->id,
            'user_id' => Auth::id(),
            'booking_date' => $data['booking_date'],
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'status' => 'Reservada',
            'notes' => $data['notes'] ?? null,
        ]);

        $this->syncAmenityReservationStatus($amenity);

        return redirect()
            ->route('amenities')
            ->with('status', 'Reserva registrada correctamente.');
    }

    public function updateAmenityReservation(Request $request, AmenityReservation $reservation): RedirectResponse
    {
        abort_unless(Auth::user()?->isAdmin(), 403);

        $originalAmenity = $reservation->amenity;
        [$data, $amenity] = $this->validateReservationData($request, $reservation);

        $reservation->update([
            'amenity_id' => $amenity->id,
            'booking_date' => $data['booking_date'],
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'status' => $reservation->status === 'Cancelada' ? 'Reservada' : $reservation->status,
            'notes' => $data['notes'] ?? null,
        ]);

        if ($originalAmenity && $originalAmenity->id !== $amenity->id) {
            $this->syncAmenityReservationStatus($originalAmenity);
        }
        $this->syncAmenityReservationStatus($amenity);

        return redirect()
            ->route('amenities')
            ->with('status', 'Reserva actualizada correctamente.');
    }

    public function cancelAmenityReservation(AmenityReservation $reservation): RedirectResponse
    {
        abort_unless(Auth::user()?->isAdmin(), 403);

        $reservation->update([
            'status' => 'Cancelada',
        ]);

        if ($reservation->amenity) {
            $this->syncAmenityReservationStatus($reservation->amenity);
        }

        return redirect()
            ->route('amenities')
            ->with('status', 'Reserva cancelada correctamente.');
    }

    public function destroyAmenityReservation(AmenityReservation $reservation): RedirectResponse
    {
        abort_unless(Auth::user()?->isAdmin(), 403);

        $amenity = $reservation->amenity;
        $reservation->delete();

        if ($amenity) {
            $this->syncAmenityReservationStatus($amenity);
        }

        return redirect()
            ->route('amenities')
            ->with('status', 'Reserva eliminada correctamente.');
    }

    private function validateReservationData(Request $request, ?AmenityReservation $ignoreReservation = null): array
    {
        $data = $request->validate([
            'amenity_name' => ['required', 'string', 'max:150'],
            'booking_date' => ['required', 'date'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $amenityName = trim($data['amenity_name']);
        $amenity = Amenity::query()
            ->whereRaw('LOWER(name) = ?', [Str::lower($amenityName)])
            ->first();

        if (! $amenity) {
            $amenity = Amenity::query()->create([
                'name' => $amenityName,
                'area' => 'General',
                'status' => 'Disponible',
                'capacity' => 'Por definir',
                'hours' => 'Por definir',
                'notes' => 'Creada desde el módulo de reservas.',
            ]);
        }

        if ($amenity->status === 'Mantenimiento') {
            throw ValidationException::withMessages([
                'amenity_name' => 'Esta amenidad está en mantenimiento y no puede reservarse.',
            ]);
        }

        $conflictQuery = AmenityReservation::query()
            ->where('amenity_id', $amenity->id)
            ->whereDate('booking_date', $data['booking_date'])
            ->where('status', '!=', 'Cancelada')
            ->where(function ($query) use ($data) {
                $query->where(function ($inner) use ($data) {
                    $inner->where('start_time', '<', $data['end_time'])
                        ->where('end_time', '>', $data['start_time']);
                });
            });

        if ($ignoreReservation) {
            $conflictQuery->where('id', '!=', $ignoreReservation->id);
        }

        if ($conflictQuery->exists()) {
            throw ValidationException::withMessages([
                'booking_date' => 'Ya existe una reserva para esa amenidad en el horario seleccionado.',
            ]);
        }

        return [$data, $amenity];
    }

    private function syncAmenityReservationStatus(Amenity $amenity): void
    {
        if ($amenity->status === 'Mantenimiento') {
            return;
        }

        $hasActiveReservations = AmenityReservation::query()
            ->where('amenity_id', $amenity->id)
            ->where('status', '!=', 'Cancelada')
            ->whereDate('booking_date', '>=', today()->toDateString())
            ->exists();

        $amenity->update([
            'status' => $hasActiveReservations ? 'Reservada' : 'Disponible',
        ]);
    }

    public function maintenance(): View
    {
        $q = trim((string) request('q', ''));
        $expenseMonth = $this->resolveExpenseMonth(request()->string('expense_month')->toString());
        $providers = Provider::query()
            ->when($q !== '', function ($query) use ($q) {
                $query->where('name', 'like', "%{$q}%")
                    ->orWhere('category', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%");
            })
            ->orderBy('name')
            ->get();
        $tasks = MaintenanceTask::query()->with('provider')->orderByRaw("case when status = 'Pendiente' then 0 when status = 'En proceso' then 1 else 2 end")->orderBy('due_date')->get();
        $allExpenses = MaintenanceExpense::query()->with('provider')->latest('spent_at')->get();
        $expenses = $allExpenses
            ->filter(fn (MaintenanceExpense $expense) => $this->expenseMonthKey($expense) === $expenseMonth->format('Y-m'))
            ->values();
        $fixedTotal = (float) $expenses->where('expense_group', 'fixed')->sum('amount');
        $variableTotal = (float) $expenses->where('expense_group', 'variable')->sum('amount');
        $totalMonthlyExpenses = (float) $expenses->sum('amount');
        $expenseMotives = $this->expenseMotives();

        return $this->page('maintenance', [
            'headline' => 'Gestión de Mantenimiento',
            'subheadline' => 'Tareas, proveedores, último costo y gastos del mantenimiento del condominio.',
            'summary' => [
                ['label' => 'Gasto mensual', 'value' => $totalMonthlyExpenses > 0 ? '$'.number_format($totalMonthlyExpenses, 2) : '--', 'meta' => 'Total registrado en '.$expenseMonth->translatedFormat('F Y'), 'tone' => 'primary'],
                ['label' => 'Gastos fijos', 'value' => $fixedTotal > 0 ? '$'.number_format($fixedTotal, 2) : '--', 'meta' => 'Limpieza, servicio, vigilancia y similares', 'tone' => 'info'],
                ['label' => 'Gastos no fijos', 'value' => $variableTotal > 0 ? '$'.number_format($variableTotal, 2) : '--', 'meta' => 'Mantenimiento, agua, focos y compras variables', 'tone' => 'success'],
                ['label' => 'Urgente', 'value' => (string) $tasks->where('status', 'Pendiente')->count(), 'meta' => 'Tareas pendientes', 'tone' => 'danger'],
            ],
            'board' => [
                'Pendiente' => $this->mapTasks($tasks->where('status', 'Pendiente')),
                'En proceso' => $this->mapTasks($tasks->where('status', 'En proceso')),
                'Finalizado' => $this->mapTasks($tasks->where('status', 'Finalizado')),
            ],
            'expenses' => $expenses->map(fn (MaintenanceExpense $expense) => [
                'id' => $expense->id,
                'date' => optional($expense->spent_at)->format('d M Y'),
                'month' => optional($expense->report_month ?? $expense->spent_at)->translatedFormat('F Y'),
                'group' => $expense->expense_group === 'fixed' ? 'Fijo' : 'No fijo',
                'category' => $expense->category,
                'concept' => $expense->concept,
                'provider' => $expense->provider?->name ?? 'Sin proveedor',
                'amount' => '$'.number_format((float) $expense->amount, 2),
                'observations' => $expense->observations,
                'document_name' => $expense->document_name,
                'has_document' => filled($expense->document_path),
                'receipt_url' => route('maintenance.expenses.receipt.pdf', $expense),
                'document_url' => filled($expense->document_path) ? route('maintenance.expenses.document', $expense) : null,
            ])->all(),
            'providers' => $providers->map(fn (Provider $provider) => [
                'name' => $provider->name,
                'tag' => $provider->category,
                'contact' => trim(($provider->phone ?: '').' '.($provider->email ?: '')),
            ])->all(),
            'providerOptions' => $providers,
            'taskStatuses' => ['Pendiente', 'En proceso', 'Finalizado'],
            'expenseMonth' => $expenseMonth->format('Y-m'),
            'expenseMonthLabel' => $expenseMonth->translatedFormat('F Y'),
            'fixedExpenseCategories' => $this->fixedExpenseCategories(),
            'variableExpenseCategories' => $this->variableExpenseCategories(),
            'expenseCommands' => [
                ['label' => 'Reporte general PDF', 'href' => route('maintenance.pdf'), 'style' => 'ghost'],
                ['label' => 'Gastos del mes PDF', 'href' => route('maintenance.expenses.monthly.pdf', ['expense_month' => $expenseMonth->format('Y-m')]), 'style' => 'primary'],
            ],
            'expenseMotives' => $expenseMotives,
            'expenseSheetTitle' => 'Detalle de gastos realizados del 1 al '.$expenseMonth->copy()->endOfMonth()->format('d').' '.$expenseMonth->translatedFormat('F \\d\\e Y'),
            'expenseSheetRows' => $expenses->map(fn (MaintenanceExpense $expense) => [
                'date' => optional($expense->spent_at)->format('d/m/Y'),
                'motive' => $expense->concept,
                'group' => $expense->expense_group === 'fixed' ? 'Fijo' : 'No fijo',
                'amount' => '$'.number_format((float) $expense->amount, 2),
                'observations' => $expense->observations ?: 'Sin observaciones',
                'document_name' => $expense->document_name ?: 'Sin documento',
                'document_url' => filled($expense->document_path) ? route('maintenance.expenses.document', $expense) : null,
            ])->all(),
            'variableExpenseSheetRows' => $expenses
                ->where('expense_group', 'variable')
                ->map(fn (MaintenanceExpense $expense) => [
                    'date' => optional($expense->spent_at)->format('d/m/Y'),
                    'motive' => $expense->concept,
                    'amount' => '$'.number_format((float) $expense->amount, 2),
                    'observations' => $expense->observations ?: 'Sin observaciones',
                ])->values()->all(),
            'expenseSheetTotal' => '$'.number_format($totalMonthlyExpenses, 2),
            'variableExpenseSheetTotal' => '$'.number_format($variableTotal, 2),
        ]);
    }

    public function pendingQuoteRequestsCount(): JsonResponse
    {
        return response()->json([
            'count' => QuoteRequest::query()->where('status', QuoteRequest::STATUS_RECEIVED)->count(),
        ]);
    }

    public function quoteRequests(): View
    {
        $q = trim((string) request('q', ''));
        $statusFilter = (string) request('status', 'all');
        $allowedStatuses = [
            'all',
            QuoteRequest::STATUS_RECEIVED,
            QuoteRequest::STATUS_ACCEPTED,
            QuoteRequest::STATUS_DENIED,
        ];

        if (! in_array($statusFilter, $allowedStatuses, true)) {
            $statusFilter = 'all';
        }

        $quoteRequests = QuoteRequest::query()
            ->with(['condominiumProfile', 'decidedBy'])
            ->when($statusFilter !== 'all', fn ($query) => $query->where('status', $statusFilter))
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($searchQuery) use ($q) {
                    $searchQuery
                        ->where('quote_number', 'like', "%{$q}%")
                        ->orWhere('client_name', 'like', "%{$q}%")
                        ->orWhere('client_email', 'like', "%{$q}%")
                        ->orWhere('client_phone', 'like', "%{$q}%")
                        ->orWhere('property_location', 'like', "%{$q}%")
                        ->orWhere('monthly_budget', 'like', "%{$q}%")
                        ->orWhere('apartment_count', 'like', "%{$q}%")
                        ->orWhere('comment', 'like', "%{$q}%")
                        ->orWhere('consultation_date', 'like', "%{$q}%")
                        ->orWhere('source', 'like', "%{$q}%")
                        ->orWhere('condominium_name', 'like', "%{$q}%")
                        ->orWhere('contact_name', 'like', "%{$q}%")
                        ->orWhere('contact_email', 'like', "%{$q}%")
                        ->orWhere('contact_phone', 'like', "%{$q}%")
                        ->orWhere('service_type', 'like', "%{$q}%")
                        ->orWhere('external_reference', 'like', "%{$q}%")
                        ->orWhere('source_system', 'like', "%{$q}%");
                });
            })
            ->orderByRaw("case when status = 'received' then 0 when status = 'accepted' then 1 else 2 end")
            ->latest()
            ->get();

        $summary = [
            [
                'label' => 'Total',
                'value' => (string) QuoteRequest::query()->count(),
                'meta' => 'Solicitudes recibidas',
                'tone' => 'primary',
            ],
            [
                'label' => 'Pendientes',
                'value' => (string) QuoteRequest::query()->where('status', QuoteRequest::STATUS_RECEIVED)->count(),
                'meta' => 'Requieren respuesta',
                'tone' => 'warning',
            ],
            [
                'label' => 'Aceptadas',
                'value' => (string) QuoteRequest::query()->where('status', QuoteRequest::STATUS_ACCEPTED)->count(),
                'meta' => 'Aprobadas por administración',
                'tone' => 'success',
            ],
            [
                'label' => 'Negadas',
                'value' => (string) QuoteRequest::query()->where('status', QuoteRequest::STATUS_DENIED)->count(),
                'meta' => 'No proceden',
                'tone' => 'danger',
            ],
        ];

        return $this->page('quote-requests', [
            'headline' => 'Consultas del Formulario Boleo',
            'subheadline' => 'Revisa las consultas recibidas desde el website y registra si se aceptan o se niegan.',
            'summary' => $summary,
            'quoteRequests' => $quoteRequests,
            'statusFilter' => $statusFilter,
            'statusOptions' => [
                'all' => 'Todas',
                QuoteRequest::STATUS_RECEIVED => 'Pendientes',
                QuoteRequest::STATUS_ACCEPTED => 'Aceptadas',
                QuoteRequest::STATUS_DENIED => 'Negadas',
            ],
        ]);
    }

    public function acceptQuoteRequest(Request $request, QuoteRequest $quoteRequest): RedirectResponse
    {
        return $this->decideQuoteRequest(
            $request,
            $quoteRequest,
            QuoteRequest::STATUS_ACCEPTED,
            'Consulta del formulario aceptada correctamente.'
        );
    }

    public function denyQuoteRequest(Request $request, QuoteRequest $quoteRequest): RedirectResponse
    {
        return $this->decideQuoteRequest(
            $request,
            $quoteRequest,
            QuoteRequest::STATUS_DENIED,
            'Consulta del formulario negada correctamente.'
        );
    }

    public function destroyQuoteRequest(QuoteRequest $quoteRequest): RedirectResponse
    {
        $this->ensureAdmin();

        $quoteRequest->delete();

        return redirect()
            ->route('quote-requests')
            ->with('status', 'Consulta del formulario eliminada correctamente.');
    }

    public function storeProvider(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        Provider::create($data);

        return redirect()
            ->route('maintenance')
            ->with('status', 'Proveedor agregado correctamente.');
    }

    public function storeMaintenanceTask(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'area' => ['nullable', 'string', 'max:150'],
            'provider_id' => ['nullable', 'exists:providers,id'],
            'last_cost' => ['nullable', 'numeric', 'min:0'],
            'due_date' => ['nullable', 'date'],
            'status' => ['required', Rule::in(['Pendiente', 'En proceso', 'Finalizado'])],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $task = MaintenanceTask::create([
            ...$data,
            'last_cost' => $data['last_cost'] ?? 0,
        ]);

        $this->notifyAssistantAboutMaintenanceTask($task);

        return redirect()
            ->route('maintenance')
            ->with('status', 'Tarea de mantenimiento registrada correctamente.');
    }

    public function storeMaintenanceExpense(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'spent_at' => ['required', 'date'],
            'expense_group' => ['required', Rule::in(['fixed', 'variable'])],
            'category' => ['required', 'string', 'max:100'],
            'report_month' => ['required', 'date_format:Y-m'],
            'concept' => ['required', 'string', 'max:150'],
            'provider_id' => ['nullable', 'exists:providers,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'document' => ['nullable', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png,webp'],
            'observations' => ['nullable', 'string', 'max:2000'],
        ]);

        $documentPath = null;
        $documentName = null;

        if ($request->hasFile('document')) {
            $documentPath = $request->file('document')->store('maintenance-expenses', 'local');
            $documentName = $request->file('document')->getClientOriginalName();
        }

        MaintenanceExpense::create([
            'spent_at' => $data['spent_at'],
            'expense_group' => $data['expense_group'],
            'category' => $data['category'],
            'report_month' => Carbon::createFromFormat('Y-m', $data['report_month'])->startOfMonth()->toDateString(),
            'concept' => $data['concept'],
            'provider_id' => $data['provider_id'] ?? null,
            'amount' => $data['amount'],
            'document_path' => $documentPath,
            'document_name' => $documentName,
            'observations' => $data['observations'] ?? null,
        ]);

        return redirect()
            ->route('maintenance', ['expense_month' => $data['report_month']])
            ->with('status', 'Gasto de mantenimiento registrado correctamente.');
    }

    public function maintenancePdf(): Response
    {
        $tasks = MaintenanceTask::query()->with('provider')->orderBy('status')->orderBy('due_date')->get();
        $expenses = MaintenanceExpense::query()->with('provider')->latest('spent_at')->take(20)->get();
        $lines = [
            'Reporte de Mantenimiento Boleo',
            '',
            'Tareas registradas:',
            '',
        ];

        foreach ($tasks as $task) {
            $lines[] = $task->title.' - '.($task->area ?: 'Sin área').' - '.$task->status.' - '.($task->provider?->name ?? 'Sin proveedor');
        }

        if ($tasks->isEmpty()) {
            $lines[] = 'Sin tareas registradas.';
        }

        $lines[] = '';
        $lines[] = 'Gastos recientes:';
        $lines[] = '';

        foreach ($expenses as $expense) {
            $lines[] = optional($expense->spent_at)->format('d/m/Y').' - '.$expense->category.' - '.$expense->concept.' - $'.number_format((float) $expense->amount, 2);
        }

        if ($expenses->isEmpty()) {
            $lines[] = 'Sin gastos registrados.';
        }

        return $this->pdfResponse('reporte-mantenimiento-boleo.pdf', $lines, true);
    }

    public function maintenanceMonthlyExpensesPdf(Request $request): Response
    {
        $expenseMonth = $this->resolveExpenseMonth($request->string('expense_month')->toString());
        $expenses = MaintenanceExpense::query()->with('provider')->latest('spent_at')->get()
            ->filter(fn (MaintenanceExpense $expense) => $this->expenseMonthKey($expense) === $expenseMonth->format('Y-m'))
            ->values();

        $lines = [
            'Reporte Mensual de Gastos Boleo',
            '',
            'Mes: '.$expenseMonth->translatedFormat('F Y'),
            'Total: $'.number_format((float) $expenses->sum('amount'), 2),
            '',
        ];

        foreach ($expenses as $expense) {
            $lines[] = optional($expense->spent_at)->format('d/m/Y')
                .' - '.$expense->category
                .' - '.$expense->concept
                .' - '.($expense->provider?->name ?? 'Sin proveedor')
                .' - $'.number_format((float) $expense->amount, 2);
        }

        if ($expenses->isEmpty()) {
            $lines[] = 'Sin gastos registrados para este mes.';
        }

        return $this->pdfResponse('reporte-gastos-mensual-boleo.pdf', $lines, true);
    }

    public function maintenanceExpenseReceiptPdf(MaintenanceExpense $expense): Response
    {
        $expense->load('provider');

        return $this->pdfResponse('recibo-gasto-'.$expense->id.'.pdf', [
            'Recibo de Gasto Boleo',
            '',
            'Fecha: '.optional($expense->spent_at)->format('d/m/Y'),
            'Mes: '.optional($expense->report_month ?? $expense->spent_at)->translatedFormat('F Y'),
            'Tipo: '.($expense->expense_group === 'fixed' ? 'Gasto fijo' : 'Gasto no fijo'),
            'Categoria: '.$expense->category,
            'Concepto: '.$expense->concept,
            'Proveedor: '.($expense->provider?->name ?? 'Sin proveedor'),
            'Monto: $'.number_format((float) $expense->amount, 2),
            'Observaciones: '.($expense->observations ?: 'Sin observaciones'),
            'Documento adjunto: '.($expense->document_name ?: 'Sin documento'),
        ]);
    }

    public function maintenanceExpenseDocument(MaintenanceExpense $expense)
    {
        abort_unless($expense->document_path && Storage::disk('local')->exists($expense->document_path), 404);

        return response()->download(
            Storage::disk('local')->path($expense->document_path),
            $expense->document_name ?: basename($expense->document_path)
        );
    }

    public function billing(): View
    {
        if ($requestedBaseImport = $this->requestedBillingBaseImport()) {
            request()->session()->put('settings_condominium_profile_id', $requestedBaseImport->condominium_profile_id);
        }

        $explicitProfile = request()->validate([
            'condominium_profile_id' => ['nullable', 'integer', 'exists:condominium_profiles,id'],
        ])['condominium_profile_id'] ?? null;
        if ($explicitProfile) {
            request()->session()->put('settings_condominium_profile_id', $explicitProfile);
        }
        $profile = $this->profile();
        $q = trim((string) request('q', ''));
        $profileResolvedFromResidentQuery = false;

        if (! $explicitProfile && request()->has('condominium')) {
            $searchedProfile = $this->profileFromCondominiumQuery(trim((string) request('condominium')), $profile);

            if (
                $q !== ''
                && ! $this->queryIsAmbiguousUnitCode($q)
                && (! $searchedProfile || ! $this->profileHasResidentSearchMatch($searchedProfile, $q))
            ) {
                $residentProfile = $this->profileFromResidentSearchQuery($q);

                if ($residentProfile) {
                    $searchedProfile = $residentProfile;
                    $profileResolvedFromResidentQuery = true;
                }
            }

            if ($searchedProfile && $searchedProfile->id !== $profile->id) {
                request()->session()->put('settings_condominium_profile_id', $searchedProfile->id);
                $profile = $searchedProfile;
            }
        }

        if (! $explicitProfile && ! $profileResolvedFromResidentQuery && ! request()->filled('condominium') && $fallbackProfile = $this->fallbackBillingProfile($profile)) {
            request()->session()->put('settings_condominium_profile_id', $fallbackProfile->id);
            $profile = $fallbackProfile;
        }

        $activeBaseImport = $this->activeBillingBaseImport($profile);
        $condominiumQuery = $profileResolvedFromResidentQuery
            ? (filled($profile->commercial_name) ? (string) $profile->commercial_name : trim((string) request('condominium', '')))
            : trim((string) request('condominium', $profile->commercial_name));
        $reportMonth = $this->resolveExpenseMonth(request('month'));
        $importedAccounts = ImportedResidentAccount::query()
            ->with('billingBaseImport')
            ->where('condominium_profile_id', $profile->id)
            ->when($activeBaseImport, fn ($query) => $query->where('billing_base_import_id', $activeBaseImport->id))
            ->latest('imported_at')
            ->get();
        $matchingImportedAccounts = $this->matchingImportedAccountsForResidentSearch($importedAccounts, $q);
        $matchingImportedUnitIds = $matchingImportedAccounts
            ->pluck('unit_id')
            ->filter()
            ->unique()
            ->values()
            ->all();
        $units = Unit::query()
            ->where('condominium_profile_id', $profile->id)
            ->with([
                'payments' => fn ($query) => $query->latest('paid_at'),
                'residentReceipts' => fn ($query) => $query
                    ->where('condominium_profile_id', $profile->id)
                    ->orderByDesc('period_year')
                    ->orderByDesc('period_month'),
            ])
            ->when($q !== '', function ($query) use ($q, $matchingImportedUnitIds) {
                $query->where(function ($unitQuery) use ($q, $matchingImportedUnitIds) {
                    $unitQuery->where('unit_number', 'like', "%{$q}%")
                        ->orWhere('tower', 'like', "%{$q}%")
                        ->orWhere('sub_tower', 'like', "%{$q}%")
                        ->orWhere('owner_name', 'like', "%{$q}%")
                        ->orWhere('owner_email', 'like', "%{$q}%")
                        ->orWhere('owner_phone_primary', 'like', "%{$q}%")
                        ->orWhere('owner_phone_secondary', 'like', "%{$q}%")
                        ->orWhere('tenant_name', 'like', "%{$q}%")
                        ->orWhere('tenant_email', 'like', "%{$q}%")
                        ->orWhere('tenant_phone_primary', 'like', "%{$q}%")
                        ->orWhere('tenant_phone_secondary', 'like', "%{$q}%")
                        ->orWhere('parking_assignment', 'like', "%{$q}%")
                        ->orWhere('roof_garden', 'like', "%{$q}%")
                        ->orWhere('vehicle_tag', 'like', "%{$q}%")
                        ->orWhere('pedestrian_tag', 'like', "%{$q}%")
                        ->orWhere('storage_assignment', 'like', "%{$q}%")
                        ->orWhere('pet', 'like', "%{$q}%");

                    if ($matchingImportedUnitIds !== []) {
                        $unitQuery->orWhereIn('id', $matchingImportedUnitIds);
                    }
                });
            })
            ->orderBy('tower')
            ->orderBy('unit_number')
            ->get();

        if ($q !== '') {
            $units = $this->sortUnitsByResidentSearchRelevance($units, $q);
        }

        $billingRows = $this->buildBillingRows($units, $profile, $reportMonth)->keyBy('id');
        $billingBaseImports = BillingBaseImport::query()
            ->where('condominium_profile_id', $profile->id)
            ->latest('imported_at')
            ->limit(10)
            ->get();
        $condominiumProfiles = CondominiumProfile::query()
            ->orderByRaw('commercial_name is null')
            ->orderBy('commercial_name')
            ->orderBy('id')
            ->get();
        $condominiumReceiptUnitCount = Unit::query()
            ->where('condominium_profile_id', $profile->id)
            ->count();
        $condominiumReceiptDefaultPeriod = $this->nextCondominiumReceiptPeriod($profile);
        $condominiumReceiptDeletePeriod = $this->latestCondominiumReceiptPeriod($profile) ?? $condominiumReceiptDefaultPeriod;
        $billingBaseHeaders = BillingBaseSchema::headersForProfile($profile);
        $billingBaseKeyFields = BillingBaseSchema::keyFields();
        $billingBaseExtraFields = BillingBaseSchema::editableExtraHeaders($billingBaseHeaders);
        $importedAccountsGrid = ImportedResidentAccount::query()
            ->where('condominium_profile_id', $profile->id)
            ->when($activeBaseImport, fn ($query) => $query->where('billing_base_import_id', $activeBaseImport->id))
            ->orderByRaw('source_row_number is null')
            ->orderBy('source_row_number')
            ->orderBy('unit_number')
            ->get();
        $billingBaseGridHeaders = $importedAccountsGrid
            ->flatMap(fn (ImportedResidentAccount $account): array => array_keys($account->raw_payload ?? []))
            ->unique()
            ->values()
            ->all();
        $billingBaseGridHeaders = $billingBaseGridHeaders !== [] ? $billingBaseGridHeaders : $billingBaseHeaders;
        $editingImportedAccount = request()->integer('edit_base_account')
            ? ImportedResidentAccount::query()
                ->with('unit')
                ->where('condominium_profile_id', $profile->id)
                ->find(request()->integer('edit_base_account'))
            : null;
        $editingImportedAccountLetterBody = $editingImportedAccount
            ? ($editingImportedAccount->custom_letter_text ?: AccountStatusLetterPdf::bodyTextFor(
                $profile,
                $editingImportedAccount,
                $editingImportedAccount->unit ? $this->paymentFrequencyForUnit($editingImportedAccount->unit, $profile) : 'mensual'
            ))
            : '';
        $editingImportedAccountColumns = $editingImportedAccount
            ? collect($editingImportedAccount->raw_payload ?? [])
                ->map(fn (mixed $value, string $key): array => [
                    'key' => $key,
                    'value' => (string) $value,
                ])
                ->values()
                ->all()
            : [];
        $importedByUnit = $importedAccounts
            ->filter(fn (ImportedResidentAccount $account): bool => filled($account->unit_id))
            ->keyBy('unit_id');

        $selectedAccountId = request()->integer('account');
        $selectedImportedAccountByRequest = $selectedAccountId > 0
            ? ($importedAccounts->firstWhere('id', $selectedAccountId) ?? ImportedResidentAccount::query()
                ->with('billingBaseImport')
                ->where('condominium_profile_id', $profile->id)
                ->find($selectedAccountId))
            : null;
        $selectedImportedAccount = $selectedImportedAccountByRequest
            ?? ($q !== '' ? $matchingImportedAccounts->first() : null);
        $selectedUnitId = request()->integer('unit') ?: (int) ($selectedImportedAccount?->unit_id ?? 0);
        $selectedUnit = $selectedUnitId ? $units->firstWhere('id', $selectedUnitId) : null;

        if (! $selectedUnit && $selectedUnitId > 0) {
            $selectedUnit = Unit::query()
                ->with([
                    'payments' => fn ($query) => $query->latest('paid_at'),
                    'residentReceipts' => fn ($query) => $query
                        ->where('condominium_profile_id', $profile->id)
                        ->orderByDesc('period_year')
                        ->orderByDesc('period_month'),
                ])
                ->where(function ($query) use ($profile, $explicitProfile): void {
                    $query->where('condominium_profile_id', $profile->id);
                    if (! $explicitProfile) {
                        $query->orWhereNull('condominium_profile_id');
                    }
                })
                ->find($selectedUnitId);
        }

        if (! $selectedUnit && $selectedImportedAccount && blank($selectedImportedAccount->unit_id)) {
            $matchedUnit = $this->matchUnitForImportedAccount(
                (string) $selectedImportedAccount->unit_number,
                (string) $selectedImportedAccount->tower,
                (string) $selectedImportedAccount->owner_name,
                $profile
            );

            if ($matchedUnit) {
                $selectedUnit = Unit::query()
                    ->with([
                        'payments' => fn ($query) => $query->latest('paid_at'),
                        'residentReceipts' => fn ($query) => $query
                            ->where('condominium_profile_id', $profile->id)
                            ->orderByDesc('period_year')
                            ->orderByDesc('period_month'),
                    ])
                    ->find($matchedUnit->id);
                $selectedUnitId = $selectedUnit?->id ?? 0;
            }
        }

        $selectedUnit ??= $units->first();
        $selectedImportedAccount = $selectedImportedAccount
            ?? ($selectedUnit
                ? ($importedByUnit->get($selectedUnit->id) ?? $this->findImportedAccountForUnit($importedAccounts, $selectedUnit))
                : null);
        $selectedSummary = $selectedUnit
            ? ($billingRows->get($selectedUnit->id) ?? $this->billingSnapshot($selectedUnit, $profile, $reportMonth))
            : null;
        $selectedAccountSummary = $selectedImportedAccount
            ? $this->billingSnapshotFromImportedAccount(
                $selectedImportedAccount,
                $selectedUnit,
                $selectedSummary,
                $this->accountStatusLetterCutoffPeriod()
            )
            : $selectedSummary;
        $selectedExcelStatementRows = $this->residentAccountStatementRows(
            $selectedImportedAccount,
            $selectedUnit,
            (float) ($selectedAccountSummary['fee_amount'] ?? 0)
        );
        $searchReceiptRows = $this->reportStatementRows($selectedImportedAccount, $selectedUnit, $profile);
        $searchReceiptTotals = collect(['ordinaria', 'extraordinaria'])->mapWithKeys(fn (string $type): array => [
            $type => round($searchReceiptRows->filter(fn (array $row): bool => ($row['receipt_type'] ?? (filled($row['period_month'] ?? null) ? 'ordinaria' : 'extraordinaria')) === $type)
                ->sum(fn (array $row): float => $this->statementRowPendingAmount($row)), 2),
        ]);
        $requestedReceiptYear = request()->integer('receipt_year');
        $selectedUnitReceipts = $selectedUnit
            ? $selectedUnit->residentReceipts
                ->where('condominium_profile_id', $profile->id)
                ->sortBy(fn (ResidentReceipt $receipt): string => sprintf('%04d-%02d', $receipt->period_year, $receipt->period_month))
                ->values()
            : collect();
        $receiptYear = $requestedReceiptYear ?: (int) ($selectedUnitReceipts->max('period_year') ?: now()->year);
        $usesImportedStatement = $selectedExcelStatementRows !== []
            && ! ($selectedUnitReceipts->isNotEmpty() && $this->isTotalOnlyStatement($selectedExcelStatementRows));
        $selectedExcelStatementRows = $usesImportedStatement
            ? $this->statementRowsWithReceiptState($selectedExcelStatementRows, $selectedUnitReceipts)
            : $selectedExcelStatementRows;
        $selectedExcelStatementRows = $usesImportedStatement
            ? $this->sortStatementRowsForTable($selectedExcelStatementRows)
            : $selectedExcelStatementRows;
        $selectedExcelStatementSummary = ResidentAccountStatement::summary(array_values(array_filter(
            $selectedExcelStatementRows,
            fn (array $row): bool => $this->statementRowIsDueAsOf($row, $this->accountStatusLetterCutoffPeriod())
        )));
        $selectedReceiptForPayment = $selectedUnitReceipts->first(
            fn (ResidentReceipt $receipt): bool => max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0) > 0
        ) ?? $selectedUnitReceipts->first();
        $receiptSummary = $usesImportedStatement
            ? $selectedExcelStatementSummary
            : $this->residentReceiptSummary($selectedUnitReceipts);

        if ($usesImportedStatement && $selectedAccountSummary !== null) {
            $currentPendingAmount = $selectedImportedAccount
                ? $this->importedAccountCurrentPendingAmount(
                    $selectedImportedAccount,
                    $selectedUnit,
                    (float) ($selectedAccountSummary['fee_amount'] ?? 0),
                    $this->accountStatusLetterCutoffPeriod()
                )
                : (float) $receiptSummary['pending_amount'];
            $selectedAccountSummary['pending_amount'] = $currentPendingAmount;
            $selectedAccountSummary['status_label'] = $currentPendingAmount > 0
                ? 'Deudor'
                : 'Al corriente';
        }

        $transactions = $selectedUnit
            ? $selectedUnit->payments->map(fn (Payment $payment) => [
                'id' => $payment->id,
                'concept' => $payment->concept,
                'date' => optional($payment->paid_at)->format('d M Y'),
                'amount' => '$'.number_format((float) $payment->amount, 2),
                'status' => $payment->status,
                'method' => $payment->payment_method ? ucfirst($payment->payment_method) : '--',
                'payment_type' => $payment->payment_type ? ucfirst($payment->payment_type) : '--',
                'receipt' => $payment->resident_receipt_id,
            ])->all()
            : [];

        $recentResidentPayments = Payment::query()
            ->with('unit')
            ->latest('paid_at')
            ->take(8)
            ->get()
            ->map(fn (Payment $payment) => [
                'resident' => $payment->unit?->owner_name ?? 'Sin residente',
                'unit' => trim(($payment->unit?->tower ?? '').' - '.($payment->unit?->unit_number ?? ''), ' -'),
                'concept' => $payment->concept,
                'date' => optional($payment->paid_at)->format('d M Y'),
                'amount' => '$'.number_format((float) $payment->amount, 2),
            ])->all();

        $reportCutoffPeriod = $this->accountStatusLetterCutoffPeriod();
        $residentRows = $units->map(function (Unit $unit) use ($billingRows, $importedByUnit, $importedAccounts, $profile, $reportCutoffPeriod) {
            $summary = $billingRows->get($unit->id);
            $imported = $importedByUnit->get($unit->id) ?? $this->findImportedAccountForUnit($importedAccounts, $unit);
            $excelRows = $this->residentAccountStatementRows($imported, $unit, (float) ($summary['fee_amount'] ?? 0));
            $receiptSummary = $excelRows !== []
                ? ResidentAccountStatement::summary(array_values(array_filter($excelRows, fn (array $row): bool => $this->statementRowIsDueAsOf($row, $this->accountStatusLetterCutoffPeriod()))))
                : $this->residentReceiptSummary($unit->residentReceipts->where('condominium_profile_id', $profile->id));
            $displayPendingAmount = $imported
                ? $this->importedAccountCurrentPendingAmount(
                    $imported,
                    $unit,
                    (float) ($summary['fee_amount'] ?? 0),
                    $reportCutoffPeriod
                )
                : (float) ($summary['pending_amount'] ?? 0);

            return [
                'id' => $unit->id,
                'unit_id' => $unit->id,
                'account_id' => $imported?->id,
                'name' => $unit->owner_name,
                'email' => $unit->owner_email,
                'unit' => trim($unit->tower.' - '.$unit->unit_number, ' -'),
                'status' => $imported
                    ? $this->importedAccountStatusLabel(
                        $imported,
                        $unit,
                        (float) ($summary['fee_amount'] ?? 0),
                        $reportCutoffPeriod
                    )
                    : $summary['status_label'],
                'balance' => '$'.number_format($displayPendingAmount, 2),
                'paid' => '$'.number_format((float) $summary['paid_amount'], 2),
                'last_payment' => optional($unit->payments->first()?->paid_at)->format('d M Y') ?: 'Sin registro',
                'imported_account_id' => $imported?->id,
                'receipt_balance' => '$'.number_format((float) $receiptSummary['pending_amount'], 2),
                'receipt_meta' => $receiptSummary['total'] > 0
                    ? $receiptSummary['paid_count'].' pagado(s), '.$receiptSummary['partial_count'].' parcial(es), '.$receiptSummary['pending_count'].' pendiente(s)'
                    : 'Sin recibos',
            ];
        })->toBase();
        $listedImportedAccountIds = $residentRows
            ->pluck('account_id')
            ->filter()
            ->all();
        $listedUnitIds = $residentRows
            ->pluck('unit_id')
            ->filter()
            ->all();
        $importedOnlyRows = $importedAccounts
            ->reject(fn (ImportedResidentAccount $account): bool => in_array($account->id, $listedImportedAccountIds, true)
                || (filled($account->unit_id) && in_array((int) $account->unit_id, $listedUnitIds, true)))
            ->when($q !== '', fn (Collection $accounts) => $accounts->filter(
                fn (ImportedResidentAccount $account): bool => $this->importedAccountMatchesQuery($account, $q)
            ))
            ->map(function (ImportedResidentAccount $account) use ($reportCutoffPeriod): array {
                $excelRows = $this->residentAccountStatementRows($account);
                $receiptSummary = $excelRows !== [] ? ResidentAccountStatement::summary(array_values(array_filter($excelRows, fn (array $row): bool => $this->statementRowIsDueAsOf($row, $this->accountStatusLetterCutoffPeriod())))) : null;
                $displayPendingAmount = $this->importedAccountCurrentPendingAmount(
                    $account,
                    null,
                    0,
                    $reportCutoffPeriod
                );

                return [
                    'id' => null,
                    'unit_id' => null,
                    'account_id' => $account->id,
                    'name' => $account->owner_name,
                    'email' => $this->importedAccountEmail($account),
                    'unit' => trim($account->tower.' - '.$account->unit_number, ' -') ?: 'Sin unidad',
                    'status' => $this->importedAccountStatusLabel(
                        $account,
                        null,
                        0,
                        $reportCutoffPeriod
                    ),
                    'balance' => '$'.number_format($displayPendingAmount, 2),
                    'paid' => '--',
                    'last_payment' => 'Base histórica',
                    'imported_account_id' => $account->id,
                    'receipt_balance' => $receiptSummary ? '$'.number_format((float) $receiptSummary['pending_amount'], 2) : '--',
                    'receipt_meta' => $receiptSummary
                        ? $receiptSummary['paid_count'].' pagado(s), '.$receiptSummary['partial_count'].' parcial(es), '.$receiptSummary['pending_count'].' pendiente(s)'
                        : 'Sin unidad vinculada',
                ];
            });
        $allResidentRows = $residentRows->merge($importedOnlyRows)->values();
        $residents = $allResidentRows->all();
        $condominiumLetterRows = $allResidentRows
            ->map(function (array $row) use ($reportMonth): array {
                $letterHref = null;

                if (filled($row['unit_id'] ?? null)) {
                    $letterHref = route('billing.letters.unit', array_filter([
                        'unit' => $row['unit_id'],
                        'account' => $row['account_id'] ?? null,
                        'month' => $reportMonth->format('Y-m'),
                    ], fn ($value): bool => filled($value)));
                } elseif (filled($row['account_id'] ?? null)) {
                    $letterHref = route('billing.letters.show', $row['account_id']);
                }

                return [
                    'account_id' => $row['account_id'],
                    'billing_base_import_id' => $row['billing_base_import_id'] ?? null,
                    'unit' => $row['unit'] ?: 'Sin unidad',
                    'name' => $row['name'] ?: 'Sin residente',
                    'status' => $row['status'] ?: 'Sin estatus',
                    'balance' => $row['balance'] ?? '--',
                    'href' => $letterHref,
                ];
            })
            ->filter(fn (array $row): bool => filled($row['href']))
            ->values();
        $condominiumLetterStats = [
            'total' => $condominiumLetterRows->count(),
            'debt' => $condominiumLetterRows->where('status', 'Deudor')->count(),
            'no_debt' => $condominiumLetterRows->where('status', 'Al corriente')->count(),
        ];

        return $this->page('billing', [
            'headline' => 'Módulo de Cobranza',
            'subheadline' => 'Buscador de condominio y departamento, recibos, estados de cuenta y reportes.',
            'residents' => $residents,
            'searchReceiptTotals' => $searchReceiptTotals,
            'account' => [
                'name' => $selectedAccountSummary['owner_name'] ?? '',
                'email' => $selectedAccountSummary['owner_email'] ?? '',
                'location' => $selectedAccountSummary['unit_label'] ?? '',
                'role' => $selectedUnit?->unit_type ?? '',
                'last_payment' => optional($selectedUnit?->payments->first()?->paid_at)->format('d M, Y') ?: '--',
                'method' => 'Registro manual',
                'source' => $selectedImportedAccount ? 'Base histórica importada' : ($selectedUnit ? 'Unidad registrada' : ''),
                'balance' => $selectedAccountSummary ? '$'.number_format((float) $selectedAccountSummary['pending_amount'], 2) : '--',
                'paid' => $selectedAccountSummary ? '$'.number_format((float) $selectedAccountSummary['paid_amount'], 2) : '--',
                'fee' => $selectedAccountSummary ? '$'.number_format((float) $selectedAccountSummary['fee_amount'], 2) : '--',
                'fee_raw' => $selectedAccountSummary ? (float) $selectedAccountSummary['fee_amount'] : 0,
                'status' => $selectedAccountSummary['status_label'] ?? '--',
            ],
            'transactions' => $transactions,
            'billingUnits' => $units,
            'selectedUnitId' => $selectedUnit?->id,
            'receiptYear' => $receiptYear,
            'receiptDefaultAmount' => $this->residentReceiptDefaultAmount($selectedAccountSummary, $receiptYear),
            'residentReceipts' => $this->residentReceiptRows($selectedUnitReceipts),
            'selectedUnitReceipts' => $this->residentReceiptRows($selectedUnitReceipts),
            'receiptSummary' => $receiptSummary,
            'selectedReceiptApplyUrl' => $selectedReceiptForPayment ? route('billing.receipts.apply-form', $selectedReceiptForPayment) : null,
            'excelStatementRows' => $selectedExcelStatementRows,
            'usesImportedStatement' => $usesImportedStatement,
            'billingPeriod' => $this->billingPeriodLabel($reportMonth),
            'debtorsCount' => $importedAccounts->isNotEmpty()
                ? $importedAccounts->filter(fn (ImportedResidentAccount $account): bool => $this->importedAccountCurrentPendingAmount($account) > 0)->count()
                : $billingRows->where('pending_amount', '>', 0)->count(),
            'condominiumQuery' => $condominiumQuery,
            'selectedCondominiumProfileId' => $profile->id,
            'condominiumName' => $profile->commercial_name,
            'condominiumProfiles' => $condominiumProfiles,
            'condominiumReceiptPeriods' => $this->condominiumReceiptDefaultPeriods($profile),
            'condominiumReceiptDefaultPeriod' => $condominiumReceiptDefaultPeriod,
            'condominiumReceiptDeletePeriod' => $condominiumReceiptDeletePeriod,
            'condominiumReceiptDefaultAmount' => number_format(
                $this->condominiumReceiptDefaultAmount($profile, (int) Str::before($condominiumReceiptDefaultPeriod, '-')),
                2,
                '.',
                ''
            ),
            'condominiumReceiptUnitCount' => $condominiumReceiptUnitCount,
            'recentResidentPayments' => $recentResidentPayments,
            'importedAccountsCount' => $importedAccounts->count(),
            'activeBaseImport' => $activeBaseImport,
            'billingBaseImports' => $billingBaseImports,
            'importedAccountsPreview' => $importedAccounts,
            'billingBaseHeaders' => $billingBaseHeaders,
            'billingBaseKeyFields' => $billingBaseKeyFields,
            'billingBaseExtraFields' => $billingBaseExtraFields,
            'billingBaseGridHeaders' => $billingBaseGridHeaders,
            'importedAccountsGrid' => $importedAccountsGrid,
            'editingImportedAccount' => $editingImportedAccount,
            'selectedImportedAccount' => $selectedImportedAccount,
            'condominiumLetterRows' => $condominiumLetterRows,
            'condominiumLetterStats' => $condominiumLetterStats,
            'letterTemplates' => [
                'debt' => $this->billingLetterTemplatePath($profile, 'adeudo') !== null,
                'debt_custom' => filled($profile->debt_letter_template_path),
                'no_debt' => $this->billingLetterTemplatePath($profile, 'no_adeudo') !== null,
                'no_debt_custom' => filled($profile->no_debt_letter_template_path),
                'signature_custom' => filled($profile->report_signature_path),
            ],
            'reportCommands' => array_values(array_filter([
                $selectedImportedAccount ? [
                    'label' => 'Recibos Ordinarios',
                    'href' => route('billing.receipts-summary', ['account' => $selectedImportedAccount, 'type' => 'ordinarias']),
                    'style' => 'light',
                ] : null,
                $selectedImportedAccount ? [
                    'label' => 'Recibos Extraordinarios',
                    'href' => route('billing.receipts-summary', ['account' => $selectedImportedAccount, 'type' => 'extraordinarias']),
                    'style' => 'ghost-light',
                ] : null,
            ])),
        ]);
    }

    public function storePayment(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'unit_id' => ['required', 'exists:units,id'],
            'resident_receipt_id' => ['nullable', 'integer', 'exists:resident_receipts,id'],
            'concept' => ['required', 'string', 'max:150'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['nullable', Rule::in(['transferencia', 'efectivo'])],
            'payment_type' => ['nullable', Rule::in(['total', 'parcial'])],
            'paid_at' => ['required', 'date'],
        ]);
        $unit = Unit::query()->findOrFail($data['unit_id']);
        $profile = $this->profileForUnit($unit);
        $receipt = null;

        if (filled($data['resident_receipt_id'] ?? null)) {
            $receipt = ResidentReceipt::query()
                ->where('unit_id', $data['unit_id'])
                ->find($data['resident_receipt_id']);

            if (! $receipt || (int) $receipt->condominium_profile_id !== (int) $profile->id) {
                throw ValidationException::withMessages([
                    'resident_receipt_id' => 'El recibo seleccionado no pertenece a esta unidad.',
                ]);
            }

            $this->profileForReceipt($receipt);
        }

        $duplicateExists = Payment::query()
            ->where('unit_id', $data['unit_id'])
            ->where('concept', $data['concept'])
            ->where('amount', $data['amount'])
            ->whereDate('paid_at', $data['paid_at'])
            ->exists();

        if ($duplicateExists) {
            return redirect()
                ->route('billing', ['unit' => $data['unit_id']])
                ->withErrors([
                    'concept' => 'Ya existe un pago igual registrado para esta unidad en la misma fecha.',
                ]);
        }

        Payment::create([
            ...$data,
            'resident_receipt_id' => $receipt?->id,
            'status' => 'Completado',
        ]);

        if ($receipt) {
            $receipt->amount_paid = (float) $receipt->amount_paid + (float) $data['amount'];
            $receipt->save();
        }

        $this->adjustImportedAccountDebtForUnit($unit, -1 * (float) $data['amount'], $profile);

        return redirect()
            ->route('billing', ['unit' => $data['unit_id']])
            ->with('status', 'Pago registrado correctamente.');
    }

    public function showImportedStatementPayment(Request $request): View|RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'unit' => ['required', 'integer', 'exists:units,id'],
            'account' => ['required', 'integer', 'exists:imported_resident_accounts,id'],
            'key' => ['nullable', 'string', 'max:255'],
            'concept' => ['required', 'string', 'max:150'],
            'receipt_year' => ['nullable', 'integer', 'between:2017,2100'],
            'condominium_profile_id' => ['nullable', 'integer', 'exists:condominium_profiles,id'],
        ]);

        [$unit, $profile, $account, $row] = $this->importedStatementPaymentContext($request, $data);
        $pendingAmount = (float) ($row['debt_raw'] ?? 0);

        if ($pendingAmount <= 0) {
            return redirect()
                ->to($this->importedStatementPaymentBackUrl($request, $unit, $account, (int) ($data['receipt_year'] ?? now()->year)))
                ->withErrors([
                    'payment_type' => 'Este concepto ya no tiene saldo pendiente por aplicar.',
                ]);
        }

        return $this->page('imported-payment', [
            'headline' => 'Aplicar pago importado',
            'subheadline' => 'Captura los datos del pago para este concepto de la base histórica.',
            'unit' => $unit,
            'importedAccount' => $account,
            'paymentConcept' => (string) $row['name'],
            'payloadKey' => (string) ($row['payload_key'] ?? ''),
            'pendingAmount' => $pendingAmount,
            'receiptYear' => (int) ($data['receipt_year'] ?? now()->year),
            'selectedCondominiumProfileId' => $profile->id,
            'unitLabel' => trim(($unit->tower ?? '').' - '.($unit->unit_number ?? ''), ' -') ?: 'Sin unidad',
            'summaryAccount' => $request->integer('summary_account') ?: null,
            'summaryType' => $request->input('summary_type'),
            'backUrl' => $this->importedStatementPaymentBackUrl($request, $unit, $account, (int) ($data['receipt_year'] ?? now()->year)),
        ]);
    }

    public function applyImportedStatementPayment(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'unit' => ['required', 'integer', 'exists:units,id'],
            'account' => ['required', 'integer', 'exists:imported_resident_accounts,id'],
            'key' => ['nullable', 'string', 'max:255'],
            'concept' => ['required', 'string', 'max:150'],
            'receipt_year' => ['nullable', 'integer', 'between:2017,2100'],
            'condominium_profile_id' => ['nullable', 'integer', 'exists:condominium_profiles,id'],
            'amount_due' => ['required', 'numeric', 'min:0.01'],
            'payment_date' => \App\Support\PaymentWindow::rules(),
            'paid_at' => \App\Support\PaymentWindow::rules(),
            'payment_method' => ['required', Rule::in(['transferencia', 'efectivo'])],
            'payment_type' => ['required', Rule::in(['total', 'parcial'])],
            'partial_amount' => ['nullable', 'numeric', 'min:0.01', 'required_if:payment_type,parcial'],
        ]);

        [$unit, , $account, $row] = $this->importedStatementPaymentContext($request, $data);
        $pendingAmount = (float) ($row['debt_raw'] ?? 0);
        $backUrl = $this->importedStatementPaymentBackUrl($request, $unit, $account, (int) ($data['receipt_year'] ?? now()->year));

        if ($pendingAmount <= 0) {
            return redirect()
                ->to($backUrl)
                ->withErrors([
                    'payment_type' => 'Este concepto ya no tiene saldo pendiente por aplicar.',
                ]);
        }

        $this->validatePaymentConfirmation($data, $pendingAmount);

        $amount = $data['payment_type'] === 'total'
            ? $pendingAmount
            : (float) $data['partial_amount'];

        if ($data['payment_type'] === 'parcial' && $amount > $pendingAmount) {
            throw ValidationException::withMessages([
                'partial_amount' => 'El monto parcial no puede ser mayor al saldo pendiente del concepto.',
            ]);
        }

        $concept = (string) $row['name'];
        $duplicateExists = Payment::query()
            ->where('unit_id', $unit->id)
            ->whereNull('resident_receipt_id')
            ->where('concept', $concept)
            ->where('amount', $amount)
            ->whereDate('paid_at', $data['paid_at'])
            ->exists();

        if ($duplicateExists) {
            return redirect()
                ->to($backUrl)
                ->withErrors([
                    'concept' => 'Ya existe un pago igual registrado para este concepto en la misma fecha.',
                ]);
        }

        Payment::query()->create([
            'unit_id' => $unit->id,
            'resident_receipt_id' => null,
            'concept' => $concept,
            'amount' => $amount,
            'status' => 'Completado',
            'payment_method' => $data['payment_method'],
            'payment_type' => $data['payment_type'],
            'payment_date' => $data['payment_date'],
            'paid_at' => $data['paid_at'],
        ]);

        $this->adjustImportedAccountDebt($account, -1 * $amount);

        return redirect()
            ->to($backUrl)
            ->with('status', 'Pago aplicado al concepto importado correctamente.');
    }

    public function unapplyImportedStatementPayment(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'unit' => ['required', 'integer', 'exists:units,id'],
            'account' => ['required', 'integer', 'exists:imported_resident_accounts,id'],
            'key' => ['nullable', 'string', 'max:255'],
            'concept' => ['required', 'string', 'max:150'],
            'receipt_year' => ['nullable', 'integer', 'between:2017,2100'],
            'condominium_profile_id' => ['nullable', 'integer', 'exists:condominium_profiles,id'],
        ]);

        [$unit, , $account, $row] = $this->importedStatementPaymentContext($request, $data);
        $concept = (string) $row['name'];
        $payments = Payment::query()
            ->where('unit_id', $unit->id)
            ->whereNull('resident_receipt_id')
            ->where('concept', $concept)
            ->get();
        $reversedAmount = (float) $payments->sum('amount');
        $backUrl = $this->importedStatementPaymentBackUrl($request, $unit, $account, (int) ($data['receipt_year'] ?? now()->year));

        if ($reversedAmount <= 0) {
            return redirect()
                ->to($backUrl)
                ->withErrors([
                    'payment_type' => 'Este concepto no tiene pagos aplicados para desaplicar.',
                ]);
        }

        Payment::query()
            ->whereKey($payments->pluck('id')->all())
            ->delete();

        $this->adjustImportedAccountDebt($account, $reversedAmount);

        return redirect()
            ->to($backUrl)
            ->with('status', 'Pago desaplicado. El concepto importado volvió a pendiente.');
    }

    public function updateImportedStatementConcept(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'unit' => ['required', 'integer', 'exists:units,id'],
            'account' => ['required', 'integer', 'exists:imported_resident_accounts,id'],
            'key' => ['nullable', 'string', 'max:255'],
            'concept' => ['required', 'string', 'max:150'],
            'receipt_year' => ['nullable', 'integer', 'between:2017,2100'],
            'condominium_profile_id' => ['nullable', 'integer', 'exists:condominium_profiles,id'],
            'amount_due' => ['required', 'numeric', 'min:0'],
        ]);

        [, , $account, $row] = $this->importedStatementPaymentContext($request, $data);
        $payloadKey = (string) ($row['payload_key'] ?? '');

        abort_unless($payloadKey !== '', 404);

        $currentDebt = (float) ($row['debt_raw'] ?? 0);
        $newDebt = (float) $data['amount_due'];
        $delta = $newDebt - $currentDebt;

        $rawPayload = $account->raw_payload ?? [];
        $rawPayload[$payloadKey] = $newDebt;
        $account->raw_payload = $rawPayload;
        $account->save();

        if (abs($delta) >= 0.01) {
            $this->adjustImportedAccountDebt($account, $delta);
        }

        $backUrl = $this->importedStatementPaymentBackUrl(
            $request,
            Unit::query()->findOrFail($data['unit']),
            $account,
            (int) ($data['receipt_year'] ?? now()->year)
        );

        return redirect()
            ->to($backUrl)
            ->with('status', 'Concepto actualizado correctamente.');
    }

    public function storeCondominiumExtraordinaryReceipt(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'condominium_profile_id' => ['required', 'integer', 'exists:condominium_profiles,id'],
            'unit_selection' => ['nullable', Rule::in(['all', 'select'])],
            'unit_ids' => ['nullable', 'array'],
            'unit_ids.*' => ['integer', 'exists:units,id'],
            'concept' => ['required', 'string', 'max:150'],
            'amount_due' => ['required', 'numeric', 'min:0.01'],
        ]);

        $profile = CondominiumProfile::query()->findOrFail((int) $data['condominium_profile_id']);
        $request->session()->put('settings_condominium_profile_id', $profile->id);

        $concept = trim($data['concept']);
        $payloadKey = 'EXTRA: '.$concept;
        $amount = (float) $data['amount_due'];
        $unitSelection = $data['unit_selection'] ?? 'all';
        $selectedUnitIds = $unitSelection === 'select' ? array_map('intval', $data['unit_ids'] ?? []) : [];

        if ($unitSelection === 'select' && $selectedUnitIds === []) {
            throw ValidationException::withMessages([
                'unit_ids' => 'Selecciona al menos un departamento.',
            ]);
        }

        $accounts = $this->condominiumImportedAccountsForExtraordinaryReceipts($profile)
            ->when(
                $selectedUnitIds !== [],
                fn (Collection $accounts): Collection => $accounts->filter(
                    fn (ImportedResidentAccount $account): bool => in_array($account->unit_id, $selectedUnitIds, true)
                )
            );

        $backUrl = route('billing', array_filter([
            'condominium' => $profile->commercial_name,
        ], fn ($value): bool => filled($value))).'#recibos-condominio';

        if ($accounts->isEmpty()) {
            return redirect()
                ->to($backUrl)
                ->withErrors([
                    'condominium_profile_id' => 'Este condominio no tiene cuentas importadas para agregar la cuota.',
                ]);
        }

        $addedCount = 0;
        $skippedCount = 0;

        foreach ($accounts as $account) {
            $rawPayload = $account->raw_payload ?? [];

            if (array_key_exists($payloadKey, $rawPayload)) {
                $skippedCount++;

                continue;
            }

            $rawPayload[$payloadKey] = $amount;
            $account->raw_payload = $rawPayload;
            $account->save();

            $this->adjustImportedAccountDebt($account, $amount);
            $addedCount++;
        }

        if ($addedCount === 0) {
            return redirect()
                ->to($backUrl)
                ->withErrors([
                    'concept' => 'Ese concepto ya estaba agregado en las cuentas seleccionadas; no se duplicó.',
                ]);
        }

        $message = $skippedCount > 0
            ? "Cuota agregada a {$addedCount} cuenta(s). {$skippedCount} ya la tenían y no se duplicó."
            : "Cuota agregada a {$addedCount} cuenta(s).";

        return redirect()
            ->to($backUrl)
            ->with('status', $message);
    }

    public function deleteCondominiumExtraordinaryReceipt(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'condominium_profile_id' => ['required', 'integer', 'exists:condominium_profiles,id'],
            'concept' => ['required', 'string', 'max:150'],
        ]);

        $profile = CondominiumProfile::query()->findOrFail((int) $data['condominium_profile_id']);
        $request->session()->put('settings_condominium_profile_id', $profile->id);

        $concept = trim($data['concept']);
        $payloadKey = 'EXTRA: '.$concept;
        $accounts = $this->condominiumImportedAccountsForExtraordinaryReceipts($profile);

        $backUrl = route('billing', array_filter([
            'condominium' => $profile->commercial_name,
        ], fn ($value): bool => filled($value))).'#recibos-condominio';

        $matchedCount = 0;
        $deletedCount = 0;
        $skippedCount = 0;

        foreach ($accounts as $account) {
            $rawPayload = $account->raw_payload ?? [];

            if (! array_key_exists($payloadKey, $rawPayload)) {
                continue;
            }

            $matchedCount++;
            $paidAmount = (float) collect($this->accountReceiptRows($account))
                ->firstWhere('payload_key', $payloadKey)['imported_payment_paid_raw'] ?? 0.0;

            if ($paidAmount > 0) {
                $skippedCount++;

                continue;
            }

            $amount = (float) $rawPayload[$payloadKey];
            unset($rawPayload[$payloadKey]);
            $account->raw_payload = $rawPayload;
            $account->save();

            if ($amount > 0) {
                $this->adjustImportedAccountDebt($account, -$amount);
            }

            $deletedCount++;
        }

        if ($matchedCount === 0) {
            return redirect()
                ->to($backUrl)
                ->withErrors([
                    'concept' => 'No hay cuotas extraordinarias con ese concepto para borrar.',
                ]);
        }

        $message = $skippedCount > 0
            ? "Cuotas eliminadas: {$deletedCount}. No se pudieron borrar {$skippedCount} por tener pagos aplicados."
            : "Cuotas eliminadas: {$deletedCount}.";

        return redirect()
            ->to($backUrl)
            ->with('status', $message);
    }

    public function condominiumUnitsForReceiptsJson(CondominiumProfile $profile): JsonResponse
    {
        $this->ensureAdmin();

        $units = Unit::query()
            ->where('condominium_profile_id', $profile->id)
            ->orderBy('tower')
            ->orderBy('unit_number')
            ->get(['id', 'tower', 'unit_number', 'owner_name'])
            ->map(fn (Unit $unit): array => [
                'id' => $unit->id,
                'label' => trim(
                    trim(($unit->tower ?: '').' '.$unit->unit_number).
                    ($unit->owner_name ? ' · '.$unit->owner_name : '')
                ),
            ])
            ->values();

        return response()->json(['units' => $units]);
    }

    private function condominiumImportedAccountsForExtraordinaryReceipts(CondominiumProfile $profile): Collection
    {
        $activeBaseImport = $this->activeBillingBaseImport($profile);

        return ImportedResidentAccount::query()
            ->where('condominium_profile_id', $profile->id)
            ->when($activeBaseImport, fn ($query) => $query->where('billing_base_import_id', $activeBaseImport->id))
            ->get();
    }

    private function uniqueExtraordinaryPayloadKey(ImportedResidentAccount $account, string $concept): string
    {
        $payload = $account->raw_payload ?? [];
        $key = 'EXTRA: '.$concept;
        $suffix = 2;

        while (array_key_exists($key, $payload)) {
            $key = 'EXTRA: '.$concept.' '.$suffix;
            $suffix++;
        }

        return $key;
    }

    public function showSelectedStatementRowsPayment(Request $request): View|RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'unit' => ['required', 'integer', 'exists:units,id'],
            'account' => ['required', 'integer', 'exists:imported_resident_accounts,id'],
            'selected_rows' => ['required', 'array', 'min:1'],
            'selected_rows.*' => ['required', 'string', 'max:100', 'distinct'],
            'receipt_year' => ['nullable', 'integer', 'between:2017,2100'],
            'condominium_profile_id' => ['nullable', 'integer', 'exists:condominium_profiles,id'],
        ]);

        $context = $this->selectedStatementRowsPaymentContext($request, $data);

        if ($context['pending_amount'] <= 0) {
            return redirect()
                ->to($this->receiptActionRedirectUrl($request, $context['back_url']))
                ->withErrors([
                    'selected_rows' => 'Selecciona al menos un registro con saldo pendiente.',
                ]);
        }

        return $this->page('bulk-payment', [
            'headline' => 'Aplicar pago a selección',
            'subheadline' => 'Captura los datos del pago para abonar los registros seleccionados.',
            'bulkPaymentAction' => route('billing.statement.bulk-apply'),
            'bulkPaymentHiddenFields' => [
                'summary_account' => $request->integer('summary_account') ?: '',
                'summary_type' => $request->input('summary_type', ''),
                'unit' => $context['unit']->id,
                'account' => $context['account']->id,
                'receipt_year' => $context['receipt_year'],
                'condominium_profile_id' => $context['profile']->id,
            ],
            'bulkPaymentSelectionField' => 'selected_rows',
            'bulkPaymentSelectionValues' => $context['selected_values'],
            'bulkPaymentItems' => $context['items'],
            'bulkPaymentTitle' => 'Selección de '.$context['items']->count().' registro(s)',
            'bulkPaymentSubject' => $context['unit']->owner_name ?: $context['account']->owner_name,
            'bulkPaymentLocation' => trim(($context['unit']->tower ?? '').' - '.($context['unit']->unit_number ?? ''), ' -') ?: 'Sin unidad',
            'pendingAmount' => $context['pending_amount'],
            'backUrl' => $context['back_url'],
        ]);
    }

    public function applySelectedStatementRows(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'unit' => ['required', 'integer', 'exists:units,id'],
            'account' => ['required', 'integer', 'exists:imported_resident_accounts,id'],
            'selected_rows' => ['required', 'array', 'min:1'],
            'selected_rows.*' => ['required', 'string', 'max:100', 'distinct'],
            'receipt_year' => ['nullable', 'integer', 'between:2017,2100'],
            'condominium_profile_id' => ['nullable', 'integer', 'exists:condominium_profiles,id'],
            'amount_due' => ['required', 'numeric', 'min:0.01'],
            'payment_date' => \App\Support\PaymentWindow::rules(),
            'paid_at' => \App\Support\PaymentWindow::rules(),
            'payment_method' => ['required', Rule::in(['transferencia', 'efectivo'])],
            'payment_type' => ['required', Rule::in(['total', 'parcial'])],
            'partial_amount' => ['nullable', 'numeric', 'min:0.01', 'required_if:payment_type,parcial'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $context = $this->selectedStatementRowsPaymentContext($request, $data);
        $appliedCount = 0;
        $appliedTotal = 0.0;
        $remainingAmount = $this->bulkPaymentRequestedAmount($data, $context['pending_amount']);
        $account = $context['account'];

        foreach ($context['items'] as $row) {
            if ($remainingAmount <= 0) {
                break;
            }

            $pendingAmount = (float) $row['pending_amount'];
            $amount = min($pendingAmount, $remainingAmount);
            if (filled($row['period_year'] ?? null) && filled($row['period_month'] ?? null)) {
                $receipt = ResidentReceipt::query()->firstOrCreate([
                    'condominium_profile_id' => $context['profile']->id,
                    'unit_id' => $context['unit']->id,
                    'period_year' => (int) $row['period_year'],
                    'period_month' => (int) $row['period_month'],
                ], [
                    'amount_due' => max((float) ($row['exigible_raw'] ?? 0), $pendingAmount),
                ]);

                $appliedAmount = $this->applyReceiptPaymentAmount(
                    $receipt,
                    $amount,
                    (string) $data['payment_date'],
                    (string) $data['paid_at'],
                    (string) $data['payment_method'],
                    $context['profile'],
                    $data['notes'] ?? null
                );
            } else {
                $concept = trim((string) ($row['name'] ?? ''));

                if ($concept === '') {
                    continue;
                }

                Payment::query()->create([
                    'unit_id' => $context['unit']->id,
                    'resident_receipt_id' => null,
                    'concept' => $concept,
                    'amount' => $amount,
                    'status' => 'Completado',
                    'payment_method' => $data['payment_method'],
                    'payment_type' => $amount >= $pendingAmount ? 'total' : 'parcial',
                    'payment_date' => $data['payment_date'],
                    'paid_at' => $data['paid_at'],
                ]);

                $this->adjustImportedAccountDebt($account, -1 * $amount);
                $appliedAmount = $amount;
            }

            if ($appliedAmount <= 0) {
                continue;
            }

            $account->refresh();
            $appliedCount++;
            $appliedTotal += $appliedAmount;
            $remainingAmount -= $appliedAmount;
        }

        if ($appliedCount === 0) {
            return redirect()
                ->to($this->receiptActionRedirectUrl($request, $context['back_url']))
                ->withErrors([
                    'selected_rows' => 'Selecciona al menos un registro con saldo pendiente.',
                ]);
        }

        return redirect()
            ->to($this->receiptActionRedirectUrl($request, $context['back_url']))
            ->with('status', 'Abonos aplicados: '.$appliedCount.' registro(s) por $'.number_format($appliedTotal, 2).'.');
    }

    public function unapplySelectedStatementRows(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'unit' => ['required', 'integer', 'exists:units,id'],
            'account' => ['required', 'integer', 'exists:imported_resident_accounts,id'],
            'selected_rows' => ['required', 'array', 'min:1'],
            'selected_rows.*' => ['required', 'string', 'max:100', 'distinct'],
            'receipt_year' => ['nullable', 'integer', 'between:2017,2100'],
            'condominium_profile_id' => ['nullable', 'integer', 'exists:condominium_profiles,id'],
        ]);

        $context = $this->selectedStatementRowsUnapplyContext($request, $data);
        $unappliedCount = 0;
        $unappliedTotal = 0.0;
        $account = $context['account'];

        foreach ($context['items'] as $row) {
            if (filled($row['receipt_id'] ?? null)) {
                $receipt = ResidentReceipt::query()
                    ->where('condominium_profile_id', $context['profile']->id)
                    ->where('unit_id', $context['unit']->id)
                    ->find((int) $row['receipt_id']);

                $reversedAmount = $receipt
                    ? $this->unapplyReceiptPayments($receipt, $context['profile'])
                    : 0.0;
            } else {
                $concept = trim((string) ($row['name'] ?? ''));

                if ($concept === '') {
                    continue;
                }

                $payments = Payment::query()
                    ->where('unit_id', $context['unit']->id)
                    ->whereNull('resident_receipt_id')
                    ->where('concept', $concept)
                    ->get();
                $reversedAmount = (float) $payments->sum('amount');

                if ($reversedAmount <= 0) {
                    continue;
                }

                Payment::query()
                    ->whereKey($payments->pluck('id')->all())
                    ->delete();

                $this->adjustImportedAccountDebt($account, $reversedAmount);
            }

            if ($reversedAmount <= 0) {
                continue;
            }

            $account->refresh();
            $unappliedCount++;
            $unappliedTotal += $reversedAmount;
        }

        if ($unappliedCount === 0) {
            return redirect()
                ->to($this->receiptActionRedirectUrl($request, $context['back_url']))
                ->withErrors([
                    'selected_rows' => 'Selecciona al menos un registro con pago aplicado.',
                ]);
        }

        return redirect()
            ->to($this->receiptActionRedirectUrl($request, $context['back_url']))
            ->with('status', 'Pagos desaplicados: '.$unappliedCount.' registro(s) por $'.number_format($unappliedTotal, 2).'.');
    }

    public function storeResidentReceipt(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $this->validateResidentReceipt($request);
        $unit = Unit::query()->findOrFail($data['unit_id']);
        $profile = $this->profileForUnit($unit);

        ResidentReceipt::query()->updateOrCreate([
            'condominium_profile_id' => $profile->id,
            'unit_id' => $unit->id,
            'period_year' => $data['period_year'],
            'period_month' => $data['period_month'],
        ], [
            'amount_due' => $data['amount_due'],
            'amount_paid' => $data['amount_paid'] ?? 0,
            'notes' => $data['notes'] ?? null,
        ]);

        return redirect()
            ->to($this->receiptActionRedirectUrl($request, route('billing', [
                'unit' => $unit->id,
                'receipt_year' => $data['period_year'],
            ]).'#recibos-condomino'))
            ->with('status', 'Recibo del condomino guardado correctamente.');
    }

    public function storeCondominiumResidentReceipts(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'condominium_profile_id' => ['required', 'integer', 'exists:condominium_profiles,id'],
            'unit_selection' => ['nullable', Rule::in(['all', 'select'])],
            'unit_ids' => ['nullable', 'array'],
            'unit_ids.*' => ['integer', 'exists:units,id'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $profile = CondominiumProfile::query()->findOrFail((int) $data['condominium_profile_id']);
        $request->session()->put('settings_condominium_profile_id', $profile->id);

        $periods = $this->condominiumReceiptPeriodsFromRequest($request);

        $invalidPeriod = $periods->first(
            fn (array $period): bool => $period['period_year'] < 2017 || $period['period_year'] > 2100
        );

        if ($invalidPeriod !== null) {
            throw ValidationException::withMessages([
                'periods' => 'Los meses deben estar entre 2017 y 2100.',
            ]);
        }

        $unitSelection = $data['unit_selection'] ?? 'all';
        $selectedUnitIds = $unitSelection === 'select' ? array_map('intval', $data['unit_ids'] ?? []) : [];

        if ($unitSelection === 'select' && $selectedUnitIds === []) {
            throw ValidationException::withMessages([
                'unit_ids' => 'Selecciona al menos un departamento.',
            ]);
        }

        $units = Unit::query()
            ->where('condominium_profile_id', $profile->id)
            ->when($selectedUnitIds !== [], fn ($query) => $query->whereIn('id', $selectedUnitIds))
            ->orderBy('tower')
            ->orderBy('unit_number')
            ->get();

        $backUrl = route('billing', array_filter([
            'condominium' => $profile->commercial_name,
            'unit' => $units->first()?->id,
            'receipt_year' => $periods->last()['period_year'] ?? now()->year,
        ], fn ($value): bool => filled($value))).'#recibos-condominio';

        if ($units->isEmpty()) {
            return redirect()
                ->to($backUrl)
                ->withErrors([
                    'condominium_profile_id' => 'Este condominio no tiene unidades registradas para crear recibos.',
                ]);
        }

        $createdCount = 0;
        $existingCount = 0;
        $notes = trim((string) ($data['notes'] ?? '')) ?: null;

        foreach ($units as $unit) {
            foreach ($periods as $period) {
                $scheduledFee = $unit->monthlyFeeAt(Carbon::create($period['period_year'], $period['period_month'], 1));
                $receipt = ResidentReceipt::query()->firstOrCreate([
                    'condominium_profile_id' => $profile->id,
                    'unit_id' => $unit->id,
                    'period_year' => $period['period_year'],
                    'period_month' => $period['period_month'],
                ], [
                    'amount_due' => $scheduledFee ?? $period['amount_due'],
                    'fee_adjusted' => $scheduledFee !== null,
                    'amount_paid' => 0,
                    'notes' => $notes,
                ]);

                if ($receipt->wasRecentlyCreated) {
                    $createdCount++;
                } else {
                    $existingCount++;
                }
            }
        }

        $message = $createdCount > 0
            ? 'Recibos creados: '.$createdCount.'. Existentes sin duplicar: '.$existingCount.'.'
            : ($periods->count() === 1
                ? 'No se crearon recibos nuevos; ese mes ya existía para las unidades del condominio.'
                : 'No se crearon recibos nuevos; esos meses ya existían para las unidades del condominio.');

        return redirect()
            ->to($backUrl)
            ->with('status', $message);
    }

    public function deleteCondominiumResidentReceiptMonth(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'condominium_profile_id' => ['required', 'integer', 'exists:condominium_profiles,id'],
        ]);
        $periods = $this->condominiumReceiptDeletePeriodsFromRequest($request);
        $invalidPeriod = $periods->first(
            fn (array $period): bool => $period['period_year'] < 2017 || $period['period_year'] > 2100
        );

        if ($invalidPeriod !== null) {
            throw ValidationException::withMessages([
                'periods' => 'Los meses deben estar entre 2017 y 2100.',
            ]);
        }

        $profile = CondominiumProfile::query()->findOrFail((int) $data['condominium_profile_id']);
        $request->session()->put('settings_condominium_profile_id', $profile->id);

        $units = Unit::query()
            ->where('condominium_profile_id', $profile->id)
            ->orderBy('tower')
            ->orderBy('unit_number')
            ->get();
        $backUrl = route('billing', array_filter([
            'condominium' => $profile->commercial_name,
            'unit' => $units->first()?->id,
            'receipt_year' => $periods->last()['period_year'] ?? now()->year,
        ], fn ($value): bool => filled($value))).'#recibos-condominio';

        $receipts = ResidentReceipt::query()
            ->withCount('payments')
            ->where('condominium_profile_id', $profile->id)
            ->where(function ($query) use ($periods): void {
                foreach ($periods as $period) {
                    $query->orWhere(function ($periodQuery) use ($period): void {
                        $periodQuery
                            ->where('period_year', (int) $period['period_year'])
                            ->where('period_month', (int) $period['period_month']);
                    });
                }
            })
            ->get();

        if ($receipts->isEmpty()) {
            return redirect()
                ->to($backUrl)
                ->withErrors([
                    'period' => $periods->count() === 1
                        ? 'No hay recibos para borrar en ese mes.'
                        : 'No hay recibos para borrar en esos meses.',
                ]);
        }

        $deletableReceipts = $receipts
            ->filter(fn (ResidentReceipt $receipt): bool => (int) $receipt->payments_count === 0 && (float) $receipt->amount_paid <= 0)
            ->values();

        if ($deletableReceipts->isEmpty()) {
            return redirect()
                ->to($backUrl)
                ->withErrors([
                    'period' => $periods->count() === 1
                        ? 'No se puede borrar ese mes porque todos los recibos tienen pagos o abonos aplicados.'
                        : 'No se pueden borrar esos meses porque todos los recibos tienen pagos o abonos aplicados.',
                ]);
        }

        ResidentReceipt::query()
            ->whereKey($deletableReceipts->pluck('id')->all())
            ->delete();

        $skippedCount = $receipts->count() - $deletableReceipts->count();
        $periodLabel = $periods->count() === 1
            ? Carbon::create((int) $periods->first()['period_year'], (int) $periods->first()['period_month'], 1)
                ->locale('es_MX')
                ->translatedFormat('F Y')
            : $periods->count().' meses seleccionados';
        $message = 'Recibos borrados de '.$periodLabel.': '.$deletableReceipts->count().'.';

        if ($skippedCount > 0) {
            $message .= ' No se borraron '.$skippedCount.' con pagos o abonos.';
        }

        return redirect()
            ->to($backUrl)
            ->with('status', $message);
    }

    public function showApplyPeriodReceiptForm(Request $request): View
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'unit' => ['required', 'integer', 'exists:units,id'],
            'year' => ['required', 'integer', 'between:2017,2100'],
            'month' => ['required', 'integer', 'between:1,12'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'condominium_profile_id' => ['nullable', 'integer', 'exists:condominium_profiles,id'],
        ]);

        $unit = Unit::query()->findOrFail($data['unit']);
        $profile = $this->profileForPeriodReceiptRequest($request, $unit);

        $receipt = ResidentReceipt::query()->firstOrCreate([
            'condominium_profile_id' => $profile->id,
            'unit_id' => $unit->id,
            'period_year' => $data['year'],
            'period_month' => $data['month'],
        ], [
            'amount_due' => $data['amount'] ?? $this->residentReceiptDefaultAmount(null, (int) $data['year']),
        ]);

        return $this->showResidentReceiptPayment($request, $receipt);
    }

    public function updatePeriodReceipt(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'unit' => ['required', 'integer', 'exists:units,id'],
            'year' => ['required', 'integer', 'between:2017,2100'],
            'month' => ['required', 'integer', 'between:1,12'],
            'amount_due' => ['required', 'numeric', 'min:0.01'],
            'amount_paid' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'condominium_profile_id' => ['nullable', 'integer', 'exists:condominium_profiles,id'],
        ]);

        $unit = Unit::query()->findOrFail($data['unit']);
        $profile = $this->profileForPeriodReceiptRequest($request, $unit);

        $receipt = ResidentReceipt::query()->firstOrCreate([
            'condominium_profile_id' => $profile->id,
            'unit_id' => $unit->id,
            'period_year' => $data['year'],
            'period_month' => $data['month'],
        ], [
            'amount_due' => $data['amount_due'],
        ]);

        $receipt->amount_due = $data['amount_due'];

        if (array_key_exists('amount_paid', $data)) {
            $receipt->amount_paid = $data['amount_paid'] ?? 0;
        }

        $receipt->notes = $data['notes'] ?? null;
        $receipt->save();

        return redirect()
            ->to($this->receiptActionRedirectUrl($request, route('billing', [
                'unit' => $unit->id,
                'receipt_year' => $data['year'],
            ]).'#recibos-condomino'))
            ->with('status', 'Recibo actualizado correctamente.');
    }

    public function showSelectedResidentReceiptsPayment(Request $request): View|RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'receipt_ids' => ['required', 'array', 'min:1'],
            'receipt_ids.*' => ['required', 'integer', 'distinct', 'exists:resident_receipts,id'],
            'receipt_year' => ['nullable', 'integer', 'between:2017,2100'],
        ]);

        $context = $this->selectedResidentReceiptsPaymentContext($request, $data);

        if ($context['pending_amount'] <= 0) {
            return redirect()
                ->to($this->receiptActionRedirectUrl($request, $context['back_url']))
                ->withErrors([
                    'receipt_ids' => 'Selecciona al menos un recibo con saldo pendiente.',
                ]);
        }

        return $this->page('bulk-payment', [
            'headline' => 'Aplicar pago a selección',
            'subheadline' => 'Captura los datos del pago para abonar los recibos seleccionados.',
            'bulkPaymentAction' => route('billing.receipts.bulk-apply'),
            'bulkPaymentHiddenFields' => [
                'summary_account' => $request->integer('summary_account') ?: '',
                'summary_type' => $request->input('summary_type', ''),
                'receipt_year' => $context['receipt_year'],
            ],
            'bulkPaymentSelectionField' => 'receipt_ids',
            'bulkPaymentSelectionValues' => $context['selected_values'],
            'bulkPaymentItems' => $context['items'],
            'bulkPaymentTitle' => 'Selección de '.$context['items']->count().' recibo(s)',
            'bulkPaymentSubject' => $context['unit']->owner_name ?: 'Condomino sin nombre',
            'bulkPaymentLocation' => trim(($context['unit']->tower ?? '').' - '.($context['unit']->unit_number ?? ''), ' -') ?: 'Sin unidad',
            'pendingAmount' => $context['pending_amount'],
            'backUrl' => $context['back_url'],
        ]);
    }

    public function applySelectedResidentReceipts(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'receipt_ids' => ['required', 'array', 'min:1'],
            'receipt_ids.*' => ['required', 'integer', 'distinct', 'exists:resident_receipts,id'],
            'receipt_year' => ['nullable', 'integer', 'between:2017,2100'],
            'amount_due' => ['required', 'numeric', 'min:0.01'],
            'payment_date' => \App\Support\PaymentWindow::rules(),
            'paid_at' => \App\Support\PaymentWindow::rules(),
            'payment_method' => ['required', Rule::in(['transferencia', 'efectivo'])],
            'payment_type' => ['required', Rule::in(['total', 'parcial'])],
            'partial_amount' => ['nullable', 'numeric', 'min:0.01', 'required_if:payment_type,parcial'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $context = $this->selectedResidentReceiptsPaymentContext($request, $data);

        $appliedCount = 0;
        $appliedTotal = 0.0;
        $remainingAmount = $this->bulkPaymentRequestedAmount($data, $context['pending_amount']);

        foreach ($context['receipts'] as $receipt) {
            if ($remainingAmount <= 0) {
                break;
            }

            $pendingAmount = max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0);
            $appliedAmount = $this->applyReceiptPaymentAmount(
                $receipt,
                min($pendingAmount, $remainingAmount),
                (string) $data['payment_date'],
                (string) $data['paid_at'],
                (string) $data['payment_method'],
                $context['profile'],
                $data['notes'] ?? null
            );

            if ($appliedAmount <= 0) {
                continue;
            }

            $appliedCount++;
            $appliedTotal += $appliedAmount;
            $remainingAmount -= $appliedAmount;
        }

        if ($appliedCount === 0) {
            return redirect()
                ->to($this->receiptActionRedirectUrl($request, $context['back_url']))
                ->withErrors([
                    'receipt_ids' => 'Selecciona al menos un recibo con saldo pendiente.',
                ]);
        }

        return redirect()
            ->to($this->receiptActionRedirectUrl($request, $context['back_url']))
            ->with('status', 'Abonos aplicados: '.$appliedCount.' recibo(s) por $'.number_format($appliedTotal, 2).'.');
    }

    public function unapplySelectedResidentReceipts(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'receipt_ids' => ['required', 'array', 'min:1'],
            'receipt_ids.*' => ['required', 'integer', 'distinct', 'exists:resident_receipts,id'],
            'receipt_year' => ['nullable', 'integer', 'between:2017,2100'],
        ]);

        $context = $this->selectedResidentReceiptsUnapplyContext($request, $data);
        $unappliedCount = 0;
        $unappliedTotal = 0.0;

        foreach ($context['receipts'] as $receipt) {
            $reversedAmount = $this->unapplyReceiptPayments($receipt, $context['profile']);

            if ($reversedAmount <= 0) {
                continue;
            }

            $unappliedCount++;
            $unappliedTotal += $reversedAmount;
        }

        if ($unappliedCount === 0) {
            return redirect()
                ->to($this->receiptActionRedirectUrl($request, $context['back_url']))
                ->withErrors([
                    'receipt_ids' => 'Selecciona al menos un recibo con pago aplicado.',
                ]);
        }

        return redirect()
            ->to($this->receiptActionRedirectUrl($request, $context['back_url']))
            ->with('status', 'Pagos desaplicados: '.$unappliedCount.' recibo(s) por $'.number_format($unappliedTotal, 2).'.');
    }

    public function updateResidentReceipt(Request $request, ResidentReceipt $receipt): RedirectResponse
    {
        $this->ensureAdmin();
        $this->profileForReceipt($receipt);

        $data = $request->validate([
            'amount_due' => ['required', 'numeric', 'min:0.01'],
            'amount_paid' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $updates = [
            'amount_due' => $data['amount_due'],
            'notes' => $data['notes'] ?? null,
        ];

        if (array_key_exists('amount_paid', $data)) {
            $updates['amount_paid'] = $data['amount_paid'] ?? 0;
        }

        $receipt->update($updates);

        return redirect()
            ->to($this->receiptActionRedirectUrl($request, route('billing', [
                'unit' => $receipt->unit_id,
                'receipt_year' => $receipt->period_year,
            ]).'#recibos-condomino'))
            ->with('status', 'Recibo actualizado correctamente.');
    }

    public function showResidentReceiptPayment(Request $request, ResidentReceipt $receipt): View
    {
        $this->ensureAdmin();
        $this->profileForReceipt($receipt);

        $receipt->load(['unit', 'payments']);
        $pendingAmount = max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0);

        return $this->page('receipt-payment', [
            'headline' => 'Aplicar pago a recibo',
            'subheadline' => 'Captura los datos del pago para cambiar el estatus del recibo.',
            'receipt' => $receipt,
            'receiptPeriodLabel' => $this->residentReceiptPeriodLabel($receipt),
            'pendingAmount' => $pendingAmount,
            'summaryAccount' => $request->integer('summary_account') ?: null,
            'summaryType' => $request->input('summary_type'),
            'backUrl' => $this->receiptActionRedirectUrl($request, route('billing', [
                'unit' => $receipt->unit_id,
                'receipt_year' => $receipt->period_year,
            ]).'#recibos-condomino'),
        ]);
    }

    public function applyResidentReceiptPayment(Request $request, ResidentReceipt $receipt): RedirectResponse
    {
        $this->ensureAdmin();
        $profile = $this->profileForReceipt($receipt);

        $data = $request->validate([
            'amount_due' => ['required', 'numeric', 'min:0.01'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'payment_date' => \App\Support\PaymentWindow::rules(),
            'paid_at' => \App\Support\PaymentWindow::rules(),
            'payment_method' => ['required', Rule::in(['transferencia', 'efectivo'])],
            'payment_type' => ['required', Rule::in(['total', 'parcial'])],
            'partial_amount' => ['nullable', 'numeric', 'min:0.01', 'required_if:payment_type,parcial'],
        ]);

        $pendingAmount = max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0);

        if ($pendingAmount <= 0) {
            return redirect()
                ->to($this->receiptActionRedirectUrl($request, route('billing', [
                    'unit' => $receipt->unit_id,
                    'receipt_year' => $receipt->period_year,
                ]).'#recibos-condomino'))
                ->withErrors([
                    'payment_type' => 'Este recibo ya no tiene saldo pendiente por aplicar.',
                ]);
        }

        $amount = $data['payment_type'] === 'total'
            ? $pendingAmount
            : (float) $data['partial_amount'];

        if ($data['payment_type'] === 'parcial' && $amount > $pendingAmount) {
            throw ValidationException::withMessages([
                'partial_amount' => 'El monto parcial no puede ser mayor al saldo pendiente del recibo.',
            ]);
        }

        $this->validatePaymentConfirmation($data, $pendingAmount);
        $receipt->notes = $data['notes'] ?? $receipt->notes;

        $methodLabel = $data['payment_method'] === 'transferencia' ? 'transferencia' : 'efectivo';
        $typeLabel = $data['payment_type'] === 'total' ? 'total' : 'parcial';

        Payment::query()->create([
            'unit_id' => $receipt->unit_id,
            'resident_receipt_id' => $receipt->id,
            'concept' => 'Abono '.$typeLabel.' de '.$this->residentReceiptPeriodLabel($receipt).' por '.$methodLabel,
            'amount' => $amount,
            'status' => 'Completado',
            'payment_method' => $data['payment_method'],
            'payment_type' => $data['payment_type'],
            'payment_date' => $data['payment_date'],
            'paid_at' => $data['paid_at'],
        ]);

        $receipt->amount_paid = (float) $receipt->amount_paid + $amount;
        $receipt->save();

        if ($receipt->unit) {
            $this->adjustImportedAccountDebtForUnit($receipt->unit, -1 * $amount, $profile);
        }

        return redirect()
            ->to($this->receiptActionRedirectUrl($request, route('billing', [
                'unit' => $receipt->unit_id,
                'receipt_year' => $receipt->period_year,
            ]).'#recibos-condomino'))
            ->with('status', 'Pago aplicado al recibo correctamente.');
    }

    public function unapplyResidentReceiptPayment(Request $request, ResidentReceipt $receipt): RedirectResponse
    {
        $this->ensureAdmin();
        $profile = $this->profileForReceipt($receipt);
        $this->unapplyReceiptPayments($receipt, $profile);

        return redirect()
            ->to($this->receiptActionRedirectUrl($request, route('billing', [
                'unit' => $receipt->unit_id,
                'receipt_year' => $receipt->period_year,
            ]).'#recibos-condomino'))
            ->with('status', 'Pago desaplicado. El recibo volvió a pendiente.');
    }

    public function deleteResidentReceipt(ResidentReceipt $receipt): RedirectResponse
    {
        $this->ensureAdmin();
        $this->profileForReceipt($receipt);

        $unitId = $receipt->unit_id;
        $year = $receipt->period_year;
        $receipt->delete();

        return redirect()
            ->to(route('billing', [
                'unit' => $unitId,
                'receipt_year' => $year,
            ]).'#recibos-condomino')
            ->with('status', 'Recibo eliminado correctamente.');
    }

    public function residentReceiptPdf(ResidentReceipt $receipt): Response
    {
        abort_unless($receipt->condominium_profile_id === $this->profile()->id, 404);

        $receipt->load(['unit', 'payments']);
        $pendingAmount = max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0);
        $lines = [
            'Recibo de Condominio Boleo',
            '',
            'Periodo: '.$this->residentReceiptPeriodLabel($receipt),
            'Unidad: '.trim(($receipt->unit?->tower ?? '').' '.($receipt->unit?->unit_number ?? '')),
            'Condómino: '.($receipt->unit?->owner_name ?? 'Sin dato'),
            'Correo: '.($receipt->unit?->owner_email ?? 'Sin correo vinculado'),
            'Cantidad a pagar: $'.number_format((float) $receipt->amount_due, 2),
            'Abonado: $'.number_format((float) $receipt->amount_paid, 2),
            'Pendiente: $'.number_format($pendingAmount, 2),
            'Estatus: '.$this->residentReceiptStatusLabel($receipt->status),
        ];

        if (filled($receipt->notes)) {
            $lines[] = 'Notas: '.$receipt->notes;
        }

        $lines[] = '';
        $lines[] = 'Pagos aplicados:';

        foreach ($receipt->payments as $payment) {
            $lines[] = optional($payment->paid_at)->format('d/m/Y').' - '.$payment->concept.' - $'.number_format((float) $payment->amount, 2);
        }

        if ($receipt->payments->isEmpty()) {
            $lines[] = 'Sin pagos aplicados a este recibo.';
        }

        return $this->pdfResponse(
            'recibo-condomino-'.$receipt->unit_id.'-'.$receipt->period_year.'-'.$receipt->period_month.'.pdf',
            $lines
        );
    }

    public function importBillingBase(Request $request, BillingExcelImporter $importer): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'base_file' => ['required', 'file', 'max:102400'],
            'condominium_profile_id' => ['nullable', 'integer', Rule::exists('condominium_profiles', 'id')],
        ]);

        $path = null;
        $baseImport = null;

        try {
            $profile = filled($data['condominium_profile_id'] ?? null)
                ? CondominiumProfile::query()->findOrFail((int) $data['condominium_profile_id'])
                : $this->profile();
            $request->session()->put('settings_condominium_profile_id', $profile->id);

            $file = $data['base_file'];
            $fileHash = hash_file('sha256', $file->getRealPath());
            $existingImport = $this->findExistingBillingBaseImport($profile, $fileHash);

            if ($existingImport) {
                $request->session()->put('settings_condominium_profile_id', $profile->id);

                $existingPath = $existingImport->stored_path && Storage::disk('documents')->exists($existingImport->stored_path)
                    ? Storage::disk('documents')->path($existingImport->stored_path)
                    : $file->getRealPath();

                $imported = $importer->import($existingPath, $profile, $existingImport);
                $existingImport->update([
                    'imported_rows' => $imported,
                    'status' => 'procesada',
                ]);

                return redirect()
                    ->to($this->billingConfigurationRedirectUrl($request, ['base_import' => $existingImport->id]))
                    ->with('status', "Ese Excel ya estaba cargado; se volvió a procesar con las reglas de lectura más recientes. Registros procesados: {$imported}.");
            }

            $path = $file->store('billing-imports', 'documents');
            $baseImport = BillingBaseImport::create([
                'condominium_profile_id' => $profile->id,
                'original_name' => $file->getClientOriginalName(),
                'stored_path' => $path,
                'file_hash' => $fileHash,
                'status' => 'cargada',
                'imported_at' => now(),
            ]);
            $imported = $importer->import(Storage::disk('documents')->path($path), $profile, $baseImport);
            $baseImport->update([
                'imported_rows' => $imported,
                'status' => 'procesada',
            ]);
        } catch (Throwable $exception) {
            report($exception);

            if ($baseImport) {
                $baseImport->update([
                    'status' => 'cargada',
                    'notes' => $exception->getMessage(),
                ]);
            }

            $redirect = $this->billingConfigurationRedirectUrl($request, array_filter([
                'base_import' => $baseImport?->id,
            ], fn ($value): bool => filled($value)));

            return redirect($redirect)
                ->withErrors([
                    'base_file' => 'El archivo se cargó correctamente en Boleo, pero no se pudo leer como tabla editable en este servidor. Revisa que Railway tenga habilitada la extensión ZIP de PHP o el paquete Node xlsx.',
                ]);
        }

        $request->session()->put('settings_condominium_profile_id', $profile->id);

        return redirect()
            ->to($this->billingConfigurationRedirectUrl($request, ['base_import' => $baseImport->id]))
            ->with('status', "Base de adeudos importada correctamente. Registros procesados: {$imported}.");
    }

    public function storeImportedResidentAccount(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $this->validateImportedAccountPayload($request);
        $profile = $this->profile();
        $unit = $this->syncUnitFromImportedAccountData($data, $profile);
        $baseImport = $this->manualBillingBaseImport($profile);

        ImportedResidentAccount::query()->updateOrCreate([
            'billing_base_import_id' => $baseImport->id,
            'unit_number' => $data['unit_number'],
            'tower' => $data['tower'],
        ], [
            'condominium_profile_id' => $profile->id,
            'billing_base_import_id' => $baseImport->id,
            'unit_id' => $unit?->id,
            'sub_tower' => $data['sub_tower'],
            'source_row_number' => null,
            'owner_name' => $data['owner_name'],
            'total_debt' => $data['total_debt'],
            'status' => $data['total_debt'] > 0 ? 'adeudo' : 'no_adeudo',
            'year_statuses' => $data['year_statuses'],
            'raw_payload' => $data['raw_payload'],
            'observations' => $data['observations'],
            'custom_letter_text' => $data['custom_letter_text'],
            'imported_at' => now(),
        ]);

        $baseImport->increment('imported_rows');

        return redirect()
            ->to($this->billingConfigurationRedirectUrl($request))
            ->with('status', 'Registro de cobranza guardado correctamente en Boleo.');
    }

    public function updateImportedResidentAccount(Request $request, ImportedResidentAccount $account): RedirectResponse
    {
        $this->ensureAdmin();
        abort_unless($account->condominium_profile_id === $this->profile()->id, 404);

        $data = $this->validateImportedAccountPayload($request, $account);
        $unit = $this->syncUnitFromImportedAccountData($data, $this->profile());
        $duplicateExists = ImportedResidentAccount::query()
            ->where('billing_base_import_id', $account->billing_base_import_id)
            ->where('unit_number', $data['unit_number'])
            ->where('tower', $data['tower'])
            ->whereKeyNot($account->id)
            ->exists();

        if ($duplicateExists) {
            return redirect()
                ->to($this->billingConfigurationRedirectUrl($request, ['edit_base_account' => $account->id]))
                ->withErrors([
                    'payload.DEPT' => 'Ya existe un registro con esa unidad y torre en la base de cobranza.',
                ]);
        }

        $account->update([
            'unit_id' => $unit?->id,
            'unit_number' => $data['unit_number'],
            'tower' => $data['tower'],
            'sub_tower' => $data['sub_tower'],
            'owner_name' => $data['owner_name'],
            'total_debt' => $data['total_debt'],
            'status' => $data['total_debt'] > 0 ? 'adeudo' : 'no_adeudo',
            'year_statuses' => $data['year_statuses'],
            'raw_payload' => $data['raw_payload'],
            'observations' => $data['observations'],
            'custom_letter_text' => $data['custom_letter_text'],
            'imported_at' => now(),
        ]);

        return redirect()
            ->to($this->billingConfigurationRedirectUrl($request))
            ->with('status', 'Registro de cobranza actualizado correctamente.');
    }

    public function deleteImportedResidentAccount(Request $request, ImportedResidentAccount $account): RedirectResponse
    {
        $this->ensureAdmin();
        abort_unless($account->condominium_profile_id === $this->profile()->id, 404);

        $profile = $account->condominiumProfile ?: $this->profile();
        $account->delete();

        if ($request->input('redirect_to') === 'units') {
            return redirect()
                ->to($this->unitsRouteUrl($profile, '#listado-residentes'))
                ->with('status', 'Residente eliminado correctamente.');
        }

        return redirect()
            ->to($this->billingConfigurationRedirectUrl($request))
            ->with('status', 'Registro de cobranza eliminado correctamente.');
    }

    public function storeBillingLetterTemplates(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'debt_letter_template' => ['nullable', 'file', 'mimes:pdf,docx', 'max:10240'],
            'no_debt_letter_template' => ['nullable', 'file', 'mimes:pdf,docx', 'max:10240'],
            'report_signature' => ['nullable', 'file', 'mimes:jpg,jpeg,png', 'max:5120'],
        ]);

        $profile = $this->profile();

        if ($request->hasFile('debt_letter_template')) {
            if ($profile->debt_letter_template_path) {
                Storage::disk('documents')->delete($profile->debt_letter_template_path);
            }

            $profile->debt_letter_template_path = $data['debt_letter_template']->store('billing-letter-templates', 'documents');
        }

        if ($request->hasFile('no_debt_letter_template')) {
            if ($profile->no_debt_letter_template_path) {
                Storage::disk('documents')->delete($profile->no_debt_letter_template_path);
            }

            $profile->no_debt_letter_template_path = $data['no_debt_letter_template']->store('billing-letter-templates', 'documents');
        }

        if ($request->hasFile('report_signature')) {
            if ($profile->report_signature_path) {
                Storage::disk('documents')->delete($profile->report_signature_path);
            }

            try {
                $profile->report_signature_path = ReportSignatureImage::store($data['report_signature']);
            } catch (Throwable $exception) {
                report($exception);

                throw ValidationException::withMessages([
                    'report_signature' => 'No se pudo procesar la firma. Sube una imagen PNG o JPG con la firma visible.',
                ]);
            }
        }

        $profile->save();

        return redirect()
            ->to($this->billingConfigurationRedirectUrl($request))
            ->with('status', 'Plantillas para reportes actualizadas correctamente.');
    }

    public function downloadBillingBaseImport(BillingBaseImport $baseImport): BinaryFileResponse
    {
        $this->ensureAdmin();
        abort_unless($baseImport->condominium_profile_id === $this->profile()->id, 404);
        abort_unless(Storage::disk('documents')->exists($baseImport->stored_path), 404);

        return response()->download(
            Storage::disk('documents')->path($baseImport->stored_path),
            $baseImport->original_name
        );
    }

    public function destroyBillingBaseImport(Request $request, BillingBaseImport $baseImport): RedirectResponse
    {
        $this->ensureAdmin();
        abort_unless($baseImport->condominium_profile_id === $this->profile()->id, 404);

        if ($baseImport->stored_path && Storage::disk('documents')->exists($baseImport->stored_path)) {
            Storage::disk('documents')->delete($baseImport->stored_path);
        }

        $baseImport->delete();

        return redirect()
            ->to($this->billingConfigurationRedirectUrl($request))
            ->with('status', 'Base importada eliminada correctamente.');
    }

    public function accountStatusLetterPdf(Request $request, ImportedResidentAccount $account): Response
    {
        abort_unless($account->condominium_profile_id === $this->profile()->id, 404);

        $profile = $this->profile();
        $period = $this->resolveAccountStatusLetterReferencePeriod($request->string('month')->toString());
        $cutoffPeriod = $this->accountStatusLetterCutoffPeriod($period);
        $unit = $account->unit_id
            ? Unit::query()->with(['payments', 'residentReceipts'])->find($account->unit_id)
            : null;
        $summary = $unit ? $this->billingSnapshot($unit, $profile) : null;
        $monthlyFee = (float) ($summary['fee_amount'] ?? 0);
        $letterStatus = $this->requestedLetterStatus(
            $request,
            $this->importedAccountStatusKey($account, $unit, $monthlyFee, $cutoffPeriod)
        );

        return $this->accountStatusLetterResponse($profile, $account, $letterStatus, $unit, $cutoffPeriod, $monthlyFee);
    }

    public function importedAccountReceiptsSummary(ImportedResidentAccount $account, string $type): View
    {
        abort_unless($account->condominium_profile_id === $this->profile()->id, 404);
        abort_unless(in_array($type, ['ordinarias', 'extraordinarias'], true), 404);

        $allRows = $this->accountReceiptRows($account);

        if ($type === 'ordinarias') {
            $rows = array_values(array_filter(
                $allRows,
                fn (array $row): bool => ($row['receipt_type'] ?? (filled($row['period_month'] ?? null) ? 'ordinaria' : 'extraordinaria')) === 'ordinaria'
            ));
        } else {
            $rows = array_values(array_filter(
                $allRows,
                fn (array $row): bool => ($row['receipt_type'] ?? (filled($row['period_month'] ?? null) ? 'ordinaria' : 'extraordinaria')) === 'extraordinaria'
                    && (
                        (float) ($row['debt_raw'] ?? 0) > 0
                        || (float) ($row['imported_payment_paid_raw'] ?? 0) > 0
                    )
            ));
        }

        $total = collect($rows)->filter(fn (array $row): bool => $this->statementRowIsDueAsOf($row, $this->accountStatusLetterCutoffPeriod()))->sum(fn (array $row): float => $this->statementRowPendingAmount($row));

        return $this->page('receipts-summary', [
            'headline' => $type === 'ordinarias' ? 'Recibos ordinarios' : 'Recibos extraordinarios',
            'subheadline' => $type === 'ordinarias'
                ? 'Cuotas ordinarias de esta cuenta, pagadas y pendientes.'
                : 'Cuotas extraordinarias de esta cuenta.',
            'receiptType' => $type,
            'account' => $account,
            'rows' => $rows,
            'total' => $total,
            'backUrl' => route('billing', array_filter([
                'unit' => $account->unit_id,
                'account' => $account->id,
            ], fn ($value) => filled($value))),
        ]);
    }

    private function accountReceiptRows(ImportedResidentAccount $account): array
    {
        if (! $account->unit_id) {
            return [];
        }

        $profile = $this->profile();
        $unit = Unit::query()->with(['payments', 'residentReceipts'])->find($account->unit_id);

        if (! $unit) {
            return [];
        }

        $summary = $this->billingSnapshot($unit, $profile);
        $monthlyFee = (float) ($summary['fee_amount'] ?? 0);

        $rows = $this->residentAccountStatementRows($account, $unit, $monthlyFee);
        $receipts = $unit->residentReceipts->where('condominium_profile_id', $profile->id)->values();

        if ($rows !== [] && $receipts->isNotEmpty()) {
            $rows = $this->statementRowsWithReceiptState($rows, $receipts);
        }

        $receiptYear = (int) (collect($rows)->max('period_year') ?: now()->year);

        return array_map(function (array $row) use ($unit, $account, $profile, $receiptYear): array {
            $row['unit_id'] = $unit->id;
            $row['account_id'] = $account->id;
            $row['condominium_profile_id'] = $profile->id;
            $row['receipt_year'] = $receiptYear;
            $row['selection_key'] = $this->statementRowSelectionKey($row);
            $row['bulk_apply_amount_raw'] = $this->statementRowPendingAmount($row);
            $row['bulk_unapply_amount_raw'] = $this->statementRowUnapplyAmount($row);
            $row['payment_information'] = $this->paymentInformation($unit->payments->filter(
                fn (Payment $payment): bool => (filled($row['receipt_id'] ?? null) && (int) $payment->resident_receipt_id === (int) $row['receipt_id'])
                    || in_array($payment->id, $row['imported_payment_ids'] ?? [], true)
            ));

            return $row;
        }, $this->sortStatementRowsForTable($rows));
    }

    public function unitAccountStatusLetterPdf(Request $request, Unit $unit): Response
    {
        $profile = $this->profile();

        abort_unless(blank($unit->condominium_profile_id) || (int) $unit->condominium_profile_id === (int) $profile->id, 404);

        $unit->loadMissing(['payments', 'residentReceipts']);

        $period = $this->resolveAccountStatusLetterReferencePeriod($request->string('month')->toString());
        $summary = $this->billingSnapshot($unit, $profile, $period);
        $importedAccount = $this->importedAccountForBillingRequest($request, $unit, $profile);

        abort_unless(! $importedAccount || $this->importedAccountBelongsToUnit($importedAccount, $unit), 404);

        $account = $importedAccount ?? $this->letterAccountFromUnit($unit, $profile, $summary);
        $cutoffPeriod = $this->accountStatusLetterCutoffPeriod($period);
        $monthlyFee = (float) ($summary['fee_amount'] ?? 0);
        $letterStatus = $this->requestedLetterStatus(
            $request,
            $importedAccount
                ? $this->importedAccountStatusKey($importedAccount, $unit, $monthlyFee, $cutoffPeriod)
                : ((float) $summary['pending_amount'] > 0 ? 'adeudo' : 'no_adeudo')
        );

        return $this->accountStatusLetterResponse($profile, $account, $letterStatus, $unit, $cutoffPeriod, $monthlyFee);
    }

    public function bulkAccountStatusLetters(Request $request): BinaryFileResponse|RedirectResponse
    {
        $this->ensureAdmin();

        $profile = $this->profile();
        $period = $this->resolveAccountStatusLetterReferencePeriod($request->string('month')->toString());
        $statusFilter = in_array($request->query('status'), ['adeudo', 'no_adeudo'], true)
            ? (string) $request->query('status')
            : 'all';
        $letterItems = $this->letterDownloadItems($profile, $period, $statusFilter);

        if ($letterItems->isEmpty()) {
            return redirect()
                ->to($this->billingConfigurationRedirectUrl($request))
                ->withErrors([
                    'letters' => 'No hay departamentos o cuentas disponibles para generar cartas.',
                ]);
        }

        $zipPath = tempnam(sys_get_temp_dir(), 'boleo-cartas-');

        if ($zipPath === false) {
            return redirect()
                ->to($this->billingConfigurationRedirectUrl($request))
                ->withErrors([
                    'letters' => 'No fue posible preparar la descarga masiva de cartas.',
                ]);
        }

        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::OVERWRITE) !== true) {
            @unlink($zipPath);

            return redirect()
                ->to($this->billingConfigurationRedirectUrl($request))
                ->withErrors([
                    'letters' => 'No fue posible crear el archivo ZIP de cartas.',
                ]);
        }

        $usedFilenames = [];
        $addedLetters = 0;

        foreach ($letterItems as $item) {
            try {
                /** @var ImportedResidentAccount $account */
                $account = $item['account'];
                $letterStatus = $item['status'];
                $templatePath = $letterStatus === 'adeudo'
                    ? $this->billingLetterTemplatePath($profile, 'adeudo')
                    : $this->billingLetterTemplatePath($profile, 'no_adeudo');
                $unit = $account->unit_id ? Unit::query()->find($account->unit_id) : null;
                $paymentFrequency = $letterStatus === 'adeudo' ? 'mensual' : $this->paymentFrequencyForUnit($unit, $profile);
                $summary = $unit ? $this->billingSnapshot($unit, $profile, $period) : null;
                $letterAccount = $this->accountForStatusLetter(
                    $account,
                    $unit,
                    (float) ($summary['fee_amount'] ?? 0),
                    $this->accountStatusLetterCutoffPeriod($period)
                );
                $pdf = new AccountStatusLetterPdf($profile, $letterAccount, $templatePath, $letterStatus, $paymentFrequency);
                $filename = $this->uniqueZipFilename(
                    $usedFilenames,
                    $this->accountStatusLetterFilename($account, $letterStatus)
                );

                if ($zip->addFromString($filename, $pdf->render())) {
                    $addedLetters++;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $zip->close();

        if ($addedLetters === 0) {
            @unlink($zipPath);

            return redirect()
                ->to($this->billingConfigurationRedirectUrl($request))
                ->withErrors([
                    'letters' => 'No fue posible generar ninguna carta para la descarga masiva.',
                ]);
        }

        $filenameParts = array_filter([
            'cartas-condominio',
            Str::slug($profile->commercial_name ?: 'boleo'),
            $statusFilter === 'all' ? null : $statusFilter,
            $period->format('Y-m'),
        ]);
        $filename = implode('-', $filenameParts).'.zip';

        return response()->download($zipPath, $filename, [
            'Content-Type' => 'application/zip',
        ])->deleteFileAfterSend(true);
    }

    private function accountStatusLetterResponse(
        CondominiumProfile $profile,
        ImportedResidentAccount $account,
        string $letterStatus,
        ?Unit $unit = null,
        ?Carbon $cutoffPeriod = null,
        float $monthlyFee = 0,
    ): Response {
        $templatePath = $letterStatus === 'adeudo'
            ? $this->billingLetterTemplatePath($profile, 'adeudo')
            : $this->billingLetterTemplatePath($profile, 'no_adeudo');
        $paymentFrequency = $letterStatus === 'adeudo' ? 'mensual' : $this->paymentFrequencyForUnit($unit, $profile);
        $letterAccount = $this->accountForStatusLetter(
            $account,
            $unit,
            $monthlyFee,
            $cutoffPeriod ?? $this->accountStatusLetterCutoffPeriod()
        );
        $pdf = new AccountStatusLetterPdf($profile, $letterAccount, $templatePath, $letterStatus, $paymentFrequency);
        $filename = $this->accountStatusLetterFilename($account, $letterStatus);
        $disposition = request()->boolean('inline') ? 'inline' : 'attachment';

        return response($pdf->render(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
        ]);
    }

    /**
     * Detecta si una unidad cubrió el año en curso con un solo pago anual
     * (los 12 recibos del año pagados, todos con la misma fecha de pago) en
     * vez de abonos mes con mes.
     */
    private function paymentFrequencyForUnit(?Unit $unit, CondominiumProfile $profile): string
    {
        if (! $unit) {
            return 'mensual';
        }

        $year = (int) now()->year;

        $receipts = ResidentReceipt::query()
            ->where('condominium_profile_id', $profile->id)
            ->where('unit_id', $unit->id)
            ->where('period_year', $year)
            ->with('payments')
            ->get();

        if ($receipts->count() < 12 || $receipts->contains(fn (ResidentReceipt $receipt): bool => $receipt->status !== 'pagado')) {
            return 'mensual';
        }

        $paymentDates = $receipts
            ->flatMap(fn (ResidentReceipt $receipt) => $receipt->payments)
            ->map(fn (Payment $payment): ?string => optional($payment->payment_date ?? $payment->paid_at)->toDateString())
            ->filter()
            ->unique();

        return $paymentDates->count() === 1 ? 'anual' : 'mensual';
    }

    private function requestedLetterStatus(Request $request, string $defaultStatus): string
    {
        return in_array($request->query('template'), ['adeudo', 'no_adeudo'], true)
            ? (string) $request->query('template')
            : ($defaultStatus === 'adeudo' ? 'adeudo' : 'no_adeudo');
    }

    private function importedAccountBelongsToUnit(ImportedResidentAccount $account, Unit $unit): bool
    {
        if (filled($account->unit_id) && (int) $account->unit_id === (int) $unit->id) {
            return true;
        }

        $sameUnit = trim((string) $account->unit_number) === trim((string) $unit->unit_number);
        $sameTower = blank($account->tower) || trim((string) $account->tower) === trim((string) $unit->tower);

        return $sameUnit && $sameTower;
    }

    private function letterAccountFromUnit(Unit $unit, CondominiumProfile $profile, array $summary): ImportedResidentAccount
    {
        $pendingAmount = (float) ($summary['pending_amount'] ?? 0);
        $account = new ImportedResidentAccount([
            'condominium_profile_id' => $profile->id,
            'unit_id' => $unit->id,
            'unit_number' => $unit->unit_number,
            'tower' => $unit->tower,
            'sub_tower' => $unit->sub_tower,
            'owner_name' => $unit->owner_name ?: 'Sin residente',
            'total_debt' => $pendingAmount,
            'status' => $pendingAmount > 0 ? 'adeudo' : 'no_adeudo',
            'raw_payload' => [
                'DEPT' => $unit->unit_number,
                'TORRE' => $unit->tower,
                'NOMBRE' => $unit->owner_name,
                'CORREO' => $unit->owner_email,
                'CUOTA DEL PERIODO' => (string) ($summary['fee_amount'] ?? 0),
                'PAGADO EN PERIODO' => (string) ($summary['paid_amount'] ?? 0),
                'TOTAL ADEUDO' => (string) $pendingAmount,
            ],
            'observations' => 'Carta generada desde el departamento registrado en Boleo.',
            'imported_at' => now(),
        ]);
        $account->setRelation('unit', $unit);

        return $account;
    }

    private function letterDownloadItems(CondominiumProfile $profile, Carbon $period, string $statusFilter = 'all'): Collection
    {
        $cutoffPeriod = $this->accountStatusLetterCutoffPeriod($period);
        $activeBaseImport = $this->activeBillingBaseImport($profile);
        $importedAccounts = ImportedResidentAccount::query()
            ->with('billingBaseImport')
            ->where('condominium_profile_id', $profile->id)
            ->when($activeBaseImport, fn ($query) => $query->where('billing_base_import_id', $activeBaseImport->id))
            ->orderBy('tower')
            ->orderBy('unit_number')
            ->get();
        $importedByUnit = $importedAccounts
            ->filter(fn (ImportedResidentAccount $account): bool => filled($account->unit_id))
            ->keyBy('unit_id');
        $units = Unit::query()
            ->where('condominium_profile_id', $profile->id)
            ->with(['payments', 'residentReceipts'])
            ->orderBy('tower')
            ->orderBy('unit_number')
            ->get();
        $items = collect();
        $usedImportedAccountIds = [];

        foreach ($units as $unit) {
            $summary = $this->billingSnapshot($unit, $profile, $period);
            $importedAccount = $importedByUnit->get($unit->id) ?? $this->findImportedAccountForUnit($importedAccounts, $unit);
            $account = $importedAccount ?? $this->letterAccountFromUnit($unit, $profile, $summary);
            $letterStatus = $importedAccount
                ? $this->importedAccountStatusKey($importedAccount, $unit, (float) ($summary['fee_amount'] ?? 0), $cutoffPeriod)
                : ((float) $summary['pending_amount'] > 0 ? 'adeudo' : 'no_adeudo');

            if ($statusFilter !== 'all' && $letterStatus !== $statusFilter) {
                if ($importedAccount?->id) {
                    $usedImportedAccountIds[] = $importedAccount->id;
                }

                continue;
            }

            if ($importedAccount?->id) {
                $usedImportedAccountIds[] = $importedAccount->id;
            }

            $items->push([
                'account' => $account,
                'status' => $letterStatus,
            ]);
        }

        $importedAccounts
            ->reject(fn (ImportedResidentAccount $account): bool => in_array($account->id, $usedImportedAccountIds, true))
            ->each(function (ImportedResidentAccount $account) use ($items, $statusFilter, $cutoffPeriod): void {
                $letterStatus = $this->importedAccountStatusKey($account, null, 0, $cutoffPeriod);

                if ($statusFilter !== 'all' && $letterStatus !== $statusFilter) {
                    return;
                }

                $items->push([
                    'account' => $account,
                    'status' => $letterStatus,
                ]);
            });

        return $items->values();
    }

    private function accountStatusLetterFilename(ImportedResidentAccount $account, string $letterStatus): string
    {
        $prefix = $letterStatus === 'adeudo' ? 'carta-adeudo-' : 'carta-no-adeudo-';
        $unitLabel = trim((string) $account->unit_number)
            ?: trim(collect([$account->tower, $account->unit_id])->filter()->implode('-'));
        $slug = Str::slug($unitLabel !== '' ? $unitLabel : 'sin-unidad');

        return $prefix.($slug ?: 'sin-unidad').'.pdf';
    }

    private function uniqueZipFilename(array &$usedFilenames, string $filename): string
    {
        $candidate = $filename;
        $base = pathinfo($filename, PATHINFO_FILENAME);
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $counter = 2;

        while (isset($usedFilenames[$candidate])) {
            $candidate = $base.'-'.$counter.($extension ? '.'.$extension : '');
            $counter++;
        }

        $usedFilenames[$candidate] = true;

        return $candidate;
    }

    public function billingPdf(Request $request): Response
    {
        $profile = $this->profile();
        $period = $this->resolveExpenseMonth($request->string('month')->toString());
        $unit = Unit::query()->with('payments')->find($request->integer('unit'));
        $importedAccount = $this->importedAccountForBillingRequest($request, $unit, $profile);

        if (! $unit && $importedAccount?->unit_id) {
            $unit = Unit::query()->with('payments')->find($importedAccount->unit_id);
        }

        $summary = $unit ? $this->billingSnapshot($unit, $profile, $period) : null;
        $summary = $importedAccount
            ? $this->billingSnapshotFromImportedAccount(
                $importedAccount,
                $unit,
                $summary,
                $this->accountStatusLetterCutoffPeriod($period)
            )
            : $summary;
        $unitLabel = $summary['unit_label'] ?? ($unit ? trim($unit->tower.' '.$unit->unit_number) : 'Sin seleccionar');
        $ownerName = $summary['owner_name'] ?? ($unit?->owner_name ?: 'Sin dato');
        $ownerEmail = $summary['owner_email'] ?? ($unit?->owner_email ?: 'Sin correo vinculado');
        $lines = [
            'Estado de Cuenta Boleo',
            '',
            'Periodo: '.$this->billingPeriodLabel($period),
            'Unidad: '.$unitLabel,
            'Propietario: '.$ownerName,
            'Correo vinculado: '.$ownerEmail,
            'Cuota mensual: '.($summary ? '$'.number_format((float) $summary['fee_amount'], 2) : '--'),
            'Pagado en el periodo: '.($summary ? '$'.number_format((float) $summary['paid_amount'], 2) : '--'),
            'Saldo pendiente: '.($summary ? '$'.number_format((float) $summary['pending_amount'], 2) : '--'),
            'Estatus: '.($summary['status_label'] ?? 'Sin dato'),
            '',
        ];

        if ($importedAccount) {
            $lines[] = 'Base Excel: '.($importedAccount->billingBaseImport?->original_name ?: 'Registro importado en Boleo');
            $lines[] = 'Saldo total en Excel: $'.number_format((float) $importedAccount->total_debt, 2);

            if (filled($importedAccount->observations)) {
                $lines[] = 'Observaciones Excel: '.$importedAccount->observations;
            }

            $excelDetail = $this->selectedExcelDetailLines($importedAccount, $period);

            if ($excelDetail !== []) {
                $lines[] = '';
                $lines[] = 'Detalle tomado del Excel:';
                array_push($lines, ...$excelDetail);
            }

            $lines[] = '';
        }

        foreach (($unit?->payments ?? collect()) as $payment) {
            $lines[] = optional($payment->paid_at)->format('d/m/Y').' - '.$payment->concept.' - $'.number_format((float) $payment->amount, 2);
        }

        if (! $unit || $unit->payments->isEmpty()) {
            $lines[] = 'Sin pagos registrados.';
        }

        return $this->pdfResponse('estado-cuenta-boleo.pdf', $lines, true);
    }

    public function residentMonthlyReportPdf(Request $request): Response
    {
        $period = $this->resolveExpenseMonth($request->string('month')->toString());
        $profile = $this->profile();
        $unit = Unit::query()
            ->with(['payments' => fn ($query) => $query->latest('paid_at')])
            ->findOrFail($request->integer('unit'));
        $importedAccount = $this->importedAccountForBillingRequest($request, $unit, $profile);

        $summary = $this->billingSnapshot($unit, $profile, $period);
        $summary = $importedAccount
            ? $this->billingSnapshotFromImportedAccount(
                $importedAccount,
                $unit,
                $summary,
                $this->accountStatusLetterCutoffPeriod($period)
            )
            : $summary;
        $payments = $unit->payments
            ->filter(fn (Payment $payment) => $payment->paid_at?->format('Y-m') === $period->format('Y-m'))
            ->values();
        $expenses = $this->monthlyExpenses($period);
        $statementRows = ResidentAccountStatement::rows($importedAccount, (float) ($summary['fee_amount'] ?? 0));

        $pdf = new ResidentMonthlyReportPdf(
            $profile,
            $unit,
            $period,
            $summary,
            $expenses,
            $payments,
            $importedAccount,
            $statementRows
        );

        return response($pdf->render(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="reporte-mensual-residente-'.$unit->id.'-'.$period->format('Y-m').'.pdf"',
        ]);
    }

    public function paymentReceiptPdf(Payment $payment): Response
    {
        $payment->load('unit');

        $lines = [
            'Recibo de Pago Boleo',
            '',
            'Fecha: '.optional($payment->paid_at)->format('d/m/Y'),
            'Unidad: '.trim(($payment->unit?->tower ?? '').' '.($payment->unit?->unit_number ?? '')),
            'Residente: '.($payment->unit?->owner_name ?? 'Sin dato'),
            'Correo: '.($payment->unit?->owner_email ?? 'Sin correo vinculado'),
            'Concepto: '.$payment->concept,
            'Monto: $'.number_format((float) $payment->amount, 2),
            'Estatus: '.$payment->status,
        ];

        return $this->pdfResponse('recibo-pago-'.$payment->id.'.pdf', $lines);
    }

    public function billingReportPdf(): Response
    {
        $period = $this->resolveExpenseMonth(request('month'));
        $hasImportedAccounts = $this->hasImportedAccountsForCurrentProfile();
        $rows = $this->importedAccountsForReport('no_adeudo');

        if (! $hasImportedAccounts) {
            $rows = $this->buildBillingRows(Unit::query()->where(fn ($query) => $query->where('condominium_profile_id', $this->profile()->id)->orWhereNull('condominium_profile_id'))->with(['payments', 'residentReceipts'])->orderBy('tower')->orderBy('unit_number')->get(), $this->profile(), $period)
                ->where('pending_amount', '<=', 0)
                ->values();
        }

        $lines = [
            'Reporte de No Adeudores Boleo',
            '',
            'Periodo: '.$this->billingPeriodLabel($period),
            '',
        ];

        foreach ($rows as $row) {
            $lines[] = "{$row['unit_label']} - {$row['owner_name']} - Sin adeudo";
        }

        if ($rows->isEmpty()) {
            $lines[] = 'No hay no adeudores en el periodo actual.';
        }

        return $this->pdfResponse('reporte-no-adeudores-boleo.pdf', $lines, true);
    }

    public function debtorsReportPdf(): Response
    {
        $period = $this->resolveExpenseMonth(request('month'));
        $hasImportedAccounts = $this->hasImportedAccountsForCurrentProfile();
        $rows = $this->importedAccountsForReport('adeudo');

        if (! $hasImportedAccounts) {
            $rows = $this->buildBillingRows(Unit::query()->where(fn ($query) => $query->where('condominium_profile_id', $this->profile()->id)->orWhereNull('condominium_profile_id'))->with(['payments', 'residentReceipts'])->orderBy('tower')->orderBy('unit_number')->get(), $this->profile(), $period)
                ->where('pending_amount', '>', 0)
                ->values();
        }

        $lines = [
            'Reporte de Deudores Boleo',
            '',
            'Periodo: '.$this->billingPeriodLabel($period),
            '',
        ];

        foreach ($rows as $row) {
            $lines[] = "{$row['unit_label']} - {$row['owner_name']} - Correo: {$row['owner_email']} - Pendiente: $"
                .number_format((float) $row['pending_amount'], 2);
        }

        if ($rows->isEmpty()) {
            $lines[] = 'No hay deudores en el periodo actual.';
        }

        return $this->pdfResponse('reporte-deudores-boleo.pdf', $lines, true);
    }

    public function settings(): View
    {
        return $this->settingsView('settings');
    }

    public function altas(): View
    {
        return $this->settingsView('altas');
    }

    private function settingsView(string $page): View
    {
        if ($requestedBaseImport = $this->requestedBillingBaseImport()) {
            request()->session()->put('settings_condominium_profile_id', $requestedBaseImport->condominium_profile_id);
        }

        $condominiumQuery = trim((string) request('condominium_q', ''));
        $isNewCondominium = request()->boolean('new_condominium');
        $requestedProfileId = request()->integer('condominium_profile_id');

        if ($isNewCondominium) {
            request()->session()->forget('settings_condominium_profile_id');
        } elseif ($requestedProfileId > 0) {
            request()->session()->put('settings_condominium_profile_id', $requestedProfileId);
        }

        $profile = $this->settingsProfile($isNewCondominium);

        if (! $isNewCondominium && $requestedProfileId === 0 && $condominiumQuery === '') {
            if ($fallbackProfile = $this->fallbackBillingProfile($profile)) {
                request()->session()->put('settings_condominium_profile_id', $fallbackProfile->id);
                $profile = $fallbackProfile;
            }
        }

        $defaultAdministrator = $this->defaultAdministrator();
        $feeTypeOptions = [
            'standard' => 'Estándar',
            'indiviso' => 'Indiviso',
        ];
        $adminTypeOptions = [
            'professional' => 'Profesional',
            'condomino' => 'Condómino',
        ];
        $condominiumProfiles = CondominiumProfile::query()
            ->when($condominiumQuery !== '', function ($query) use ($condominiumQuery) {
                $query->where('commercial_name', 'like', "%{$condominiumQuery}%")
                    ->orWhere('address', 'like', "%{$condominiumQuery}%")
                    ->orWhere('tax_id', 'like', "%{$condominiumQuery}%");
            })
            ->orderByRaw("case when trim(coalesce(commercial_name, '')) = '' then 1 else 0 end")
            ->orderBy('commercial_name')
            ->orderBy('id')
            ->get();

        if ($condominiumQuery !== '' && $requestedProfileId === 0 && ! $isNewCondominium && $condominiumProfiles->isNotEmpty()) {
            request()->session()->put('settings_condominium_profile_id', $condominiumProfiles->first()->id);
            $profile = $this->settingsProfile(false);
        }

        $movingSchedule = $this->splitOperatingSchedule($profile->moving_hours);
        $workSchedule = $this->splitOperatingSchedule($profile->work_hours);
        $meetingSchedule = $this->splitOperatingSchedule($profile->meeting_hours);

        $q = trim((string) request('q', ''));
        $users = User::query()
            ->with('condominiumProfile')
            ->when($q !== '', function ($query) use ($q) {
                $query->where('name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%")
                    ->orWhere('role', 'like', "%{$q}%");
            })
            ->where('name', 'not like', 'Usuario Playwright%')
            ->where('email', 'not like', 'playwright-%')
            ->orderByRaw("case when role = 'admin' then 0 else 1 end")
            ->orderBy('name')
            ->get();

        $editingUserId = request()->integer('edit_user');
        $editingUser = $editingUserId ? $users->firstWhere('id', $editingUserId) : null;
        $selectedUser = $editingUser;
        $selectedUserProfile = $selectedUser?->condominiumProfile ?: $profile;
        $linkedUnits = $selectedUser
            ? Unit::query()
                ->where('owner_email', $selectedUser->email)
                ->orWhere('owner_name', $selectedUser->name)
                ->orderBy('tower')
                ->orderBy('unit_number')
                ->get()
            : collect();
        $assemblyMinutes = AssemblyMinute::query()
            ->where('condominium_profile_id', $profile->id)
            ->latest('assembly_date')
            ->latest('created_at')
            ->get();
        $billingConfigurationContext = $this->billingConfigurationContext(
            $profile,
            $this->resolveExpenseMonth(request('month')),
            'settings'
        );

        return $this->page($page, [
            'headline' => $page === 'altas' ? 'Altas' : 'Ajustes del Condominio',
            'condominiumProfiles' => $condominiumProfiles,
            'condominiumQuery' => $condominiumQuery,
            'selectedCondominiumProfile' => $profile->exists ? $profile : null,
            'selectedUserCondominium' => $selectedUserProfile,
            'subheadline' => $page === 'altas'
                ? 'Registro y administración de usuarios del portal.'
                : 'Información general, cuenta para depósitos, infraestructura y administración.',
            'identity' => [
                'commercial_name' => $profile->commercial_name,
                'tax_id' => $profile->tax_id,
                'address' => $profile->address,
                'latitude' => $profile->latitude,
                'longitude' => $profile->longitude,
                'ordinary_fee_amount' => $profile->ordinary_fee_amount,
                'fee_type' => $profile->fee_type,
                'fee_type_label' => $feeTypeOptions[$profile->fee_type] ?? null,
                'departments_count' => $profile->departments_count,
                'parking_spaces_count' => $profile->parking_spaces_count,
                'storage_rooms_count' => $profile->storage_rooms_count,
                'clothesline_cages_count' => $profile->clothesline_cages_count,
                'security_booth' => $profile->security_booth,
                'admin_type' => $profile->admin_type,
                'admin_type_label' => $adminTypeOptions[$profile->admin_type] ?? null,
                'admin_name' => $profile->admin_name ?: $defaultAdministrator['name'],
                'assistant_admin_names' => $profile->assistant_admin_names,
                'assistant_admin_phone' => $profile->assistant_admin_phone,
                'admin_registration_path' => $profile->admin_registration_path,
                'admin_email' => $profile->admin_email ?: $defaultAdministrator['email'],
                'admin_phone' => $profile->admin_phone ?: $defaultAdministrator['phone'],
            ],
            'infrastructureForm' => [
                'elevators_enabled' => $profile->elevators_enabled,
                'elevators_count' => $profile->elevators_count,
                'cisterns_enabled' => $profile->cisterns_enabled,
                'cisterns_count' => $profile->cisterns_count,
                'water_tanks_enabled' => $profile->water_tanks_enabled,
                'water_tanks_count' => $profile->water_tanks_count,
                'hydropneumatics_enabled' => $profile->hydropneumatics_enabled,
                'hydropneumatics_count' => $profile->hydropneumatics_count,
                'pool_enabled' => $profile->pool_enabled,
                'wading_pool_enabled' => $profile->wading_pool_enabled,
                'event_hall_enabled' => $profile->event_hall_enabled,
                'roof_garden_enabled' => $profile->roof_garden_enabled,
                'yoga_room_enabled' => $profile->yoga_room_enabled,
                'game_room_enabled' => $profile->game_room_enabled,
                'gym_enabled' => $profile->gym_enabled,
                'grill_enabled' => $profile->grill_enabled,
            ],
            'infrastructure' => [
                ['name' => 'Elevadores', 'active' => $profile->elevators_enabled, 'meta' => $profile->elevators_count.' registrados'],
                ['name' => 'Cisternas', 'active' => $profile->cisterns_enabled, 'meta' => $profile->cisterns_count.' registradas'],
                ['name' => 'Tinacos', 'active' => $profile->water_tanks_enabled, 'meta' => $profile->water_tanks_count.' registrados'],
                ['name' => 'Hidroneumáticos', 'active' => $profile->hydropneumatics_enabled, 'meta' => $profile->hydropneumatics_count.' registrados'],
                ['name' => 'Alberca', 'active' => $profile->pool_enabled, 'meta' => $profile->pool_enabled ? 'Disponible' : 'No disponible'],
                ['name' => 'Chapoteadero', 'active' => $profile->wading_pool_enabled, 'meta' => $profile->wading_pool_enabled ? 'Disponible' : 'No disponible'],
                ['name' => 'Salón de eventos', 'active' => $profile->event_hall_enabled, 'meta' => $profile->event_hall_enabled ? 'Disponible' : 'No disponible'],
                ['name' => 'Roof garden', 'active' => $profile->roof_garden_enabled, 'meta' => $profile->roof_garden_enabled ? 'Disponible' : 'No disponible'],
                ['name' => 'Salón de yoga', 'active' => $profile->yoga_room_enabled, 'meta' => $profile->yoga_room_enabled ? 'Disponible' : 'No disponible'],
                ['name' => 'Salón de juegos', 'active' => $profile->game_room_enabled, 'meta' => $profile->game_room_enabled ? 'Disponible' : 'No disponible'],
                ['name' => 'GYM', 'active' => $profile->gym_enabled, 'meta' => $profile->gym_enabled ? 'Disponible' : 'No disponible'],
                ['name' => 'Asador', 'active' => $profile->grill_enabled, 'meta' => $profile->grill_enabled ? 'Disponible' : 'No disponible'],
            ],
            'operations' => [
                'moving_hours' => $profile->moving_hours,
                'moving_hours_day' => $movingSchedule['day'],
                'moving_hours_start' => $movingSchedule['start'],
                'moving_hours_end' => $movingSchedule['end'],
                'work_hours' => $profile->work_hours,
                'work_hours_day' => $workSchedule['day'],
                'work_hours_start' => $workSchedule['start'],
                'work_hours_end' => $workSchedule['end'],
                'meeting_hours' => $profile->meeting_hours,
                'meeting_hours_day' => $meetingSchedule['day'],
                'meeting_hours_start' => $meetingSchedule['start'],
                'meeting_hours_end' => $meetingSchedule['end'],
                'regulations_path' => $profile->regulations_path,
                'parking_map_path' => $profile->parking_map_path,
                'property_regime_path' => $profile->property_regime_path,
                'cleaning_staff_name' => $profile->cleaning_staff_name,
                'cleaning_staff_phone' => $profile->cleaning_staff_phone,
                'cleaning_staff_contact' => $profile->cleaning_staff_contact,
                'cleaning_instructions_path' => $profile->cleaning_instructions_path,
                'cleaning_permits_path' => $profile->cleaning_permits_path,
                'security_staff_name' => $profile->security_staff_name,
                'security_staff_phone' => $profile->security_staff_phone,
                'security_staff_contact' => $profile->security_staff_contact,
                'security_instructions_path' => $profile->security_instructions_path,
                'security_permits_path' => $profile->security_permits_path,
            ],
            'documentStatus' => [
                'regulations' => filled($profile->regulations_path),
                'parking_map' => filled($profile->parking_map_path),
                'property_regime' => filled($profile->property_regime_path),
                'cleaning_instructions' => filled($profile->cleaning_instructions_path),
                'cleaning_permits' => filled($profile->cleaning_permits_path),
                'security_instructions' => filled($profile->security_instructions_path),
                'security_permits' => filled($profile->security_permits_path),
            ],
            'operationRecords' => $this->operationRecords($profile),
            'banking' => [
                'bank' => $profile->bank,
                'holder' => $profile->account_holder,
                'account_type' => $profile->bank_account_type,
                'account' => $profile->account_number,
                'clabe' => $profile->clabe,
            ],
            'assemblyMinutes' => $assemblyMinutes,
            'users' => $users,
            'editingUser' => $editingUser,
            'selectedUser' => $selectedUser,
            'selectedUserUnits' => $linkedUnits,
            'adminTypeOptions' => $adminTypeOptions,
            'assistantAdminOptions' => [
                'Alondra Velázquez Hernández' => '5525403862',
                'Rene Alberto Solano' => '7228378509',
            ],
            'scheduleOptions' => [
                'Lunes a viernes' => 'Lunes a viernes',
                'Lunes a sabado' => 'Lunes a sabado',
                'Domingo' => 'Domingo',
            ],
            'scheduleDayOptions' => $this->scheduleDayOptions(),
            'timeOptions' => $this->timeOptions(),
            'roleOptions' => [
                'admin' => 'Administrador',
                'user' => 'Auxiliar',
                'resident' => 'Residente',
            ],
            'feeTypeOptions' => [
                'standard' => 'Estándar',
                'indiviso' => 'Indiviso',
            ],
            'defaultAdministrator' => $defaultAdministrator,
            ...$billingConfigurationContext,
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $saveSection = $request->input('save_section') === 'identity' ? 'identity' : 'all';
        $rules = [
            'condominium_profile_id' => ['nullable', 'integer', 'exists:condominium_profiles,id'],
            'commercial_name' => ['required', 'string', 'max:150'],
            'tax_id' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'ordinary_fee_amount' => ['required', 'numeric', 'min:0'],
            'fee_type' => ['required', Rule::in(['standard', 'indiviso'])],
            'departments_count' => ['required', 'integer', 'min:0'],
            'parking_spaces_count' => ['required', 'integer', 'min:0'],
            'storage_rooms_count' => ['required', 'integer', 'min:0'],
            'clothesline_cages_count' => ['required', 'integer', 'min:0'],
            'security_booth' => ['nullable', 'boolean'],
            'admin_type' => ['nullable', Rule::in(['professional', 'condomino'])],
            'admin_name' => ['nullable', 'string', 'max:150'],
            'assistant_admin_names' => ['nullable', 'string', 'max:500'],
            'assistant_admin_phone' => ['nullable', 'string', 'max:60'],
            'admin_registration_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
            'admin_registration_documents' => ['nullable', 'array'],
            'admin_registration_documents.*' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'admin_email' => ['nullable', 'email', 'max:255'],
            'admin_phone' => ['nullable', 'string', 'max:30'],
            'elevators_enabled' => ['nullable', 'boolean'],
            'elevators_count' => ['required', 'integer', 'min:0'],
            'cisterns_enabled' => ['nullable', 'boolean'],
            'cisterns_count' => ['required', 'integer', 'min:0'],
            'water_tanks_enabled' => ['nullable', 'boolean'],
            'water_tanks_count' => ['required', 'integer', 'min:0'],
            'hydropneumatics_enabled' => ['nullable', 'boolean'],
            'hydropneumatics_count' => ['required', 'integer', 'min:0'],
            'pool_enabled' => ['nullable', 'boolean'],
            'wading_pool_enabled' => ['nullable', 'boolean'],
            'event_hall_enabled' => ['nullable', 'boolean'],
            'roof_garden_enabled' => ['nullable', 'boolean'],
            'yoga_room_enabled' => ['nullable', 'boolean'],
            'game_room_enabled' => ['nullable', 'boolean'],
            'gym_enabled' => ['nullable', 'boolean'],
            'grill_enabled' => ['nullable', 'boolean'],
            'moving_hours_day' => ['nullable', 'string', Rule::in(array_keys($this->scheduleDayOptions()))],
            'moving_hours_start' => ['nullable', 'string', Rule::in($this->timeOptions()), 'required_with:moving_hours_end'],
            'moving_hours_end' => ['nullable', 'string', Rule::in($this->timeOptions()), 'required_with:moving_hours_start'],
            'work_hours_day' => ['nullable', 'string', Rule::in(array_keys($this->scheduleDayOptions()))],
            'work_hours_start' => ['nullable', 'string', Rule::in($this->timeOptions()), 'required_with:work_hours_end'],
            'work_hours_end' => ['nullable', 'string', Rule::in($this->timeOptions()), 'required_with:work_hours_start'],
            'meeting_hours_day' => ['nullable', 'string', Rule::in(array_keys($this->scheduleDayOptions()))],
            'meeting_hours_start' => ['nullable', 'string', Rule::in($this->timeOptions()), 'required_with:meeting_hours_end'],
            'meeting_hours_end' => ['nullable', 'string', Rule::in($this->timeOptions()), 'required_with:meeting_hours_start'],
            'regulations_file' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
            'parking_map_file' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'property_regime_file' => ['nullable', 'file', 'mimes:pdf', 'max:102400'],
            'cleaning_staff_name' => ['nullable', 'string', 'max:150'],
            'cleaning_staff_phone' => ['nullable', 'string', 'max:60'],
            'cleaning_staff_contact' => ['nullable', 'string', 'max:255'],
            'cleaning_instructions_file' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'cleaning_permits_file' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'security_staff_name' => ['nullable', 'string', 'max:150'],
            'security_staff_phone' => ['nullable', 'string', 'max:60'],
            'security_staff_contact' => ['nullable', 'string', 'max:255'],
            'security_instructions_file' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'security_permits_file' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'bank' => ['nullable', 'string', 'max:150'],
            'account_holder' => ['nullable', 'string', 'max:150'],
            'bank_account_type' => ['nullable', 'string', 'max:100'],
            'account_number' => ['nullable', 'string', 'max:100'],
            'clabe' => ['nullable', 'string', 'max:100'],
        ];

        if ($saveSection === 'identity') {
            $rules = collect($rules)->only([
                'condominium_profile_id',
                'commercial_name',
                'tax_id',
                'address',
                'latitude',
                'longitude',
                'ordinary_fee_amount',
                'fee_type',
                'departments_count',
                'parking_spaces_count',
                'storage_rooms_count',
                'clothesline_cages_count',
                'security_booth',
                'admin_type',
                'admin_name',
                'assistant_admin_names',
                'assistant_admin_phone',
                'admin_registration_file',
                'admin_registration_documents',
                'admin_registration_documents.*',
                'admin_email',
                'admin_phone',
            ])->all();
        }

        $data = $request->validateWithBag('settingsProfile', $rules);

        $profile = filled($data['condominium_profile_id'] ?? null)
            ? CondominiumProfile::query()->findOrFail((int) $data['condominium_profile_id'])
            : new CondominiumProfile($this->defaultCondominiumProfileValues());
        $defaultAdministrator = $this->defaultAdministrator();
        $assistantAdminOptions = $this->assistantAdminOptions();

        unset($data['condominium_profile_id']);

        $data['admin_name'] = trim((string) ($data['admin_name'] ?: $defaultAdministrator['name']));
        $data['admin_email'] = trim((string) ($data['admin_email'] ?: $defaultAdministrator['email']));
        $data['admin_phone'] = trim((string) ($data['admin_phone'] ?: $defaultAdministrator['phone']));

        if (filled($data['assistant_admin_names'] ?? null) && blank($data['assistant_admin_phone'] ?? null)) {
            $data['assistant_admin_phone'] = $assistantAdminOptions[$data['assistant_admin_names']] ?? '';
        }

        $data['moving_hours'] = $this->joinOperatingSchedule(
            $data['moving_hours_day'] ?? null,
            $data['moving_hours_start'] ?? null,
            $data['moving_hours_end'] ?? null
        );
        $data['work_hours'] = $this->joinOperatingSchedule(
            $data['work_hours_day'] ?? null,
            $data['work_hours_start'] ?? null,
            $data['work_hours_end'] ?? null
        );
        $data['meeting_hours'] = $this->joinOperatingSchedule(
            $data['meeting_hours_day'] ?? null,
            $data['meeting_hours_start'] ?? null,
            $data['meeting_hours_end'] ?? null
        );
        unset(
            $data['moving_hours_day'],
            $data['moving_hours_start'],
            $data['moving_hours_end'],
            $data['work_hours_day'],
            $data['work_hours_start'],
            $data['work_hours_end'],
            $data['meeting_hours_day'],
            $data['meeting_hours_start'],
            $data['meeting_hours_end']
        );

        if ($request->hasFile('admin_registration_file')) {
            if (filled($profile->admin_registration_path) && Storage::disk('documents')->exists($profile->admin_registration_path)) {
                Storage::disk('documents')->delete($profile->admin_registration_path);
            }

            $data['admin_registration_path'] = $request->file('admin_registration_file')->store('admin-registrations', 'documents');
        }

        unset($data['admin_registration_file']);

        if (filled($data['address'] ?? null)) {
            $resolvedCoordinates = $this->resolveCoordinatesForAddress((string) $data['address']);

            if ($resolvedCoordinates !== null) {
                $data['latitude'] = $resolvedCoordinates['latitude'];
                $data['longitude'] = $resolvedCoordinates['longitude'];
            }
        }

        $storedDocuments = collect($profile->admin_registration_documents ?? []);

        foreach ($this->adminRegistrationDocumentOptions() as $key => $label) {
            if (! $request->hasFile("admin_registration_documents.$key")) {
                continue;
            }

            $existingPath = data_get($storedDocuments->get($key), 'path');
            if ($existingPath && Storage::disk('documents')->exists($existingPath)) {
                Storage::disk('documents')->delete($existingPath);
            }

            $uploaded = $request->file("admin_registration_documents.$key");
            $storedDocuments->put($key, [
                'label' => $label,
                'name' => $uploaded->getClientOriginalName(),
                'path' => $uploaded->store('admin-registration-documents', 'documents'),
            ]);
        }

        $data['admin_registration_documents'] = $storedDocuments->all();

        if ($request->hasFile('regulations_file')) {
            if (filled($profile->regulations_path) && Storage::disk('documents')->exists($profile->regulations_path)) {
                Storage::disk('documents')->delete($profile->regulations_path);
            }

            $data['regulations_path'] = $request->file('regulations_file')->store('regulations', 'documents');
        }

        if ($request->hasFile('parking_map_file')) {
            if (filled($profile->parking_map_path) && Storage::disk('documents')->exists($profile->parking_map_path)) {
                Storage::disk('documents')->delete($profile->parking_map_path);
            }

            $data['parking_map_path'] = $request->file('parking_map_file')->store('parking-maps', 'documents');
        }

        if ($request->hasFile('property_regime_file')) {
            if (filled($profile->property_regime_path) && Storage::disk('documents')->exists($profile->property_regime_path)) {
                Storage::disk('documents')->delete($profile->property_regime_path);
            }

            $data['property_regime_path'] = $request->file('property_regime_file')->store('property-regime', 'documents');
        }

        if ($request->hasFile('cleaning_instructions_file')) {
            if (filled($profile->cleaning_instructions_path) && Storage::disk('documents')->exists($profile->cleaning_instructions_path)) {
                Storage::disk('documents')->delete($profile->cleaning_instructions_path);
            }

            $data['cleaning_instructions_path'] = $request->file('cleaning_instructions_file')->store('cleaning-instructions', 'documents');
        }

        if ($request->hasFile('cleaning_permits_file')) {
            if (filled($profile->cleaning_permits_path) && Storage::disk('documents')->exists($profile->cleaning_permits_path)) {
                Storage::disk('documents')->delete($profile->cleaning_permits_path);
            }

            $data['cleaning_permits_path'] = $request->file('cleaning_permits_file')->store('cleaning-permits', 'documents');
        }

        if ($request->hasFile('security_instructions_file')) {
            if (filled($profile->security_instructions_path) && Storage::disk('documents')->exists($profile->security_instructions_path)) {
                Storage::disk('documents')->delete($profile->security_instructions_path);
            }

            $data['security_instructions_path'] = $request->file('security_instructions_file')->store('security-instructions', 'documents');
        }

        if ($request->hasFile('security_permits_file')) {
            if (filled($profile->security_permits_path) && Storage::disk('documents')->exists($profile->security_permits_path)) {
                Storage::disk('documents')->delete($profile->security_permits_path);
            }

            $data['security_permits_path'] = $request->file('security_permits_file')->store('security-permits', 'documents');
        }

        unset(
            $data['regulations_file'],
            $data['parking_map_file'],
            $data['property_regime_file'],
            $data['cleaning_instructions_file'],
            $data['cleaning_permits_file'],
            $data['security_instructions_file'],
            $data['security_permits_file']
        );

        $payload = [
            ...$data,
            'security_booth' => $request->boolean('security_booth'),
        ];

        if ($saveSection !== 'identity') {
            $payload = [
                ...$payload,
                'elevators_enabled' => $request->boolean('elevators_enabled'),
                'cisterns_enabled' => $request->boolean('cisterns_enabled'),
                'water_tanks_enabled' => $request->boolean('water_tanks_enabled'),
                'hydropneumatics_enabled' => $request->boolean('hydropneumatics_enabled'),
                'pool_enabled' => $request->boolean('pool_enabled'),
                'wading_pool_enabled' => $request->boolean('wading_pool_enabled'),
                'event_hall_enabled' => $request->boolean('event_hall_enabled'),
                'roof_garden_enabled' => $request->boolean('roof_garden_enabled'),
                'yoga_room_enabled' => $request->boolean('yoga_room_enabled'),
                'game_room_enabled' => $request->boolean('game_room_enabled'),
                'gym_enabled' => $request->boolean('gym_enabled'),
                'grill_enabled' => $request->boolean('grill_enabled'),
            ];
        }

        $payload = $this->normalizeCondominiumTextFields($payload);
        $profile->fill($payload)->save();

        $request->session()->put('settings_condominium_profile_id', $profile->id);

        return redirect()
            ->route('settings', ['condominium_profile_id' => $profile->id])
            ->with('status', $saveSection === 'identity'
                ? 'La identidad del condominio se guardó correctamente.'
                : 'Toda la información del condominio se guardó correctamente.');
    }

    public function updateInfrastructure(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validateWithBag('settingsInfrastructure', [
            'elevators_enabled' => ['nullable', 'boolean'],
            'elevators_count' => ['required', 'integer', 'min:0'],
            'cisterns_enabled' => ['nullable', 'boolean'],
            'cisterns_count' => ['required', 'integer', 'min:0'],
            'water_tanks_enabled' => ['nullable', 'boolean'],
            'water_tanks_count' => ['required', 'integer', 'min:0'],
            'hydropneumatics_enabled' => ['nullable', 'boolean'],
            'hydropneumatics_count' => ['required', 'integer', 'min:0'],
            'pool_enabled' => ['nullable', 'boolean'],
            'wading_pool_enabled' => ['nullable', 'boolean'],
            'event_hall_enabled' => ['nullable', 'boolean'],
            'roof_garden_enabled' => ['nullable', 'boolean'],
            'yoga_room_enabled' => ['nullable', 'boolean'],
            'game_room_enabled' => ['nullable', 'boolean'],
            'gym_enabled' => ['nullable', 'boolean'],
            'grill_enabled' => ['nullable', 'boolean'],
        ]);

        $this->profile()->update([
            ...$data,
            'elevators_enabled' => $request->boolean('elevators_enabled'),
            'cisterns_enabled' => $request->boolean('cisterns_enabled'),
            'water_tanks_enabled' => $request->boolean('water_tanks_enabled'),
            'hydropneumatics_enabled' => $request->boolean('hydropneumatics_enabled'),
            'pool_enabled' => $request->boolean('pool_enabled'),
            'wading_pool_enabled' => $request->boolean('wading_pool_enabled'),
            'event_hall_enabled' => $request->boolean('event_hall_enabled'),
            'roof_garden_enabled' => $request->boolean('roof_garden_enabled'),
            'yoga_room_enabled' => $request->boolean('yoga_room_enabled'),
            'game_room_enabled' => $request->boolean('game_room_enabled'),
            'gym_enabled' => $request->boolean('gym_enabled'),
            'grill_enabled' => $request->boolean('grill_enabled'),
        ]);

        return redirect()
            ->route('settings', ['condominium_profile_id' => $this->profile()->id])
            ->with('status', 'Infraestructura actualizada correctamente.');
    }

    public function destroyCondominiumProfile(Request $request, CondominiumProfile $profile): RedirectResponse
    {
        $this->ensureAdmin();

        $this->deleteCondominiumProfileWithFiles($profile);

        if ((int) $request->session()->get('settings_condominium_profile_id') === $profile->id) {
            $request->session()->forget('settings_condominium_profile_id');
        }

        return redirect()
            ->route('settings')
            ->with('status', 'Condominio eliminado correctamente.');
    }

    public function bulkDestroyCondominiumProfiles(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'condominium_ids' => ['required', 'array', 'min:1'],
            'condominium_ids.*' => ['integer', 'exists:condominium_profiles,id'],
        ]);

        $profiles = CondominiumProfile::query()->whereKey($data['condominium_ids'])->get();
        $deletedCount = $profiles->count();
        $selectedProfileId = (int) $request->session()->get('settings_condominium_profile_id');

        foreach ($profiles as $profile) {
            $this->deleteCondominiumProfileWithFiles($profile);

            if ($selectedProfileId === $profile->id) {
                $request->session()->forget('settings_condominium_profile_id');
            }
        }

        return redirect()
            ->route('settings')
            ->with('status', $deletedCount === 1
                ? 'Condominio eliminado correctamente.'
                : "{$deletedCount} condominios eliminados correctamente.");
    }

    private function deleteCondominiumProfileWithFiles(CondominiumProfile $profile): void
    {
        $this->deleteProfileFiles($profile);
        $profile->assemblyMinutes()->get()->each(function (AssemblyMinute $minute): void {
            if (filled($minute->document_path) && Storage::disk('documents')->exists($minute->document_path)) {
                Storage::disk('documents')->delete($minute->document_path);
            }

            if (filled($minute->convocation_path) && Storage::disk('documents')->exists($minute->convocation_path)) {
                Storage::disk('documents')->delete($minute->convocation_path);
            }
        });
        $profile->delete();
    }

    public function adminRegistrationDocument(?string $document = null): BinaryFileResponse
    {
        $profile = $this->profile();

        if ($document !== null) {
            $stored = data_get($profile->admin_registration_documents ?? [], $document);
            $path = is_array($stored) ? ($stored['path'] ?? null) : null;

            abort_if(! filled($path) || ! Storage::disk('documents')->exists($path), 404);

            return response()->file(Storage::disk('documents')->path($path), [
                'Content-Type' => 'application/pdf',
            ]);
        }

        abort_if(! filled($profile->admin_registration_path) || ! Storage::disk('documents')->exists($profile->admin_registration_path), 404);

        return response()->file(Storage::disk('documents')->path($profile->admin_registration_path));
    }

    public function updateOperations(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validateWithBag('settingsOperations', [
            'moving_hours_day' => ['nullable', 'string', Rule::in(array_keys($this->scheduleDayOptions()))],
            'moving_hours_start' => ['nullable', 'string', Rule::in($this->timeOptions()), 'required_with:moving_hours_end'],
            'moving_hours_end' => ['nullable', 'string', Rule::in($this->timeOptions()), 'required_with:moving_hours_start'],
            'work_hours_day' => ['nullable', 'string', Rule::in(array_keys($this->scheduleDayOptions()))],
            'work_hours_start' => ['nullable', 'string', Rule::in($this->timeOptions()), 'required_with:work_hours_end'],
            'work_hours_end' => ['nullable', 'string', Rule::in($this->timeOptions()), 'required_with:work_hours_start'],
            'meeting_hours_day' => ['nullable', 'string', Rule::in(array_keys($this->scheduleDayOptions()))],
            'meeting_hours_start' => ['nullable', 'string', Rule::in($this->timeOptions()), 'required_with:meeting_hours_end'],
            'meeting_hours_end' => ['nullable', 'string', Rule::in($this->timeOptions()), 'required_with:meeting_hours_start'],
            'regulations_file' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
            'parking_map_file' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'property_regime_file' => ['nullable', 'file', 'mimes:pdf', 'max:102400'],
            'cleaning_staff_name' => ['nullable', 'string', 'max:150'],
            'cleaning_staff_phone' => ['nullable', 'string', 'max:60'],
            'cleaning_staff_contact' => ['nullable', 'string', 'max:255'],
            'cleaning_instructions_file' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'cleaning_permits_file' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'security_staff_name' => ['nullable', 'string', 'max:150'],
            'security_staff_phone' => ['nullable', 'string', 'max:60'],
            'security_staff_contact' => ['nullable', 'string', 'max:255'],
            'security_instructions_file' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'security_permits_file' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
        ]);

        $profile = $this->profile();
        $data['moving_hours'] = $this->joinOperatingSchedule(
            $data['moving_hours_day'] ?? null,
            $data['moving_hours_start'] ?? null,
            $data['moving_hours_end'] ?? null
        );
        $data['work_hours'] = $this->joinOperatingSchedule(
            $data['work_hours_day'] ?? null,
            $data['work_hours_start'] ?? null,
            $data['work_hours_end'] ?? null
        );
        $data['meeting_hours'] = $this->joinOperatingSchedule(
            $data['meeting_hours_day'] ?? null,
            $data['meeting_hours_start'] ?? null,
            $data['meeting_hours_end'] ?? null
        );
        unset(
            $data['moving_hours_day'],
            $data['moving_hours_start'],
            $data['moving_hours_end'],
            $data['work_hours_day'],
            $data['work_hours_start'],
            $data['work_hours_end'],
            $data['meeting_hours_day'],
            $data['meeting_hours_start'],
            $data['meeting_hours_end']
        );

        if ($request->hasFile('regulations_file')) {
            if (filled($profile->regulations_path) && Storage::disk('documents')->exists($profile->regulations_path)) {
                Storage::disk('documents')->delete($profile->regulations_path);
            }

            $data['regulations_path'] = $request->file('regulations_file')->store('regulations', 'documents');
        }

        if ($request->hasFile('parking_map_file')) {
            if (filled($profile->parking_map_path) && Storage::disk('documents')->exists($profile->parking_map_path)) {
                Storage::disk('documents')->delete($profile->parking_map_path);
            }

            $data['parking_map_path'] = $request->file('parking_map_file')->store('parking-maps', 'documents');
        }

        if ($request->hasFile('property_regime_file')) {
            if (filled($profile->property_regime_path) && Storage::disk('documents')->exists($profile->property_regime_path)) {
                Storage::disk('documents')->delete($profile->property_regime_path);
            }

            $data['property_regime_path'] = $request->file('property_regime_file')->store('property-regime', 'documents');
        }

        if ($request->hasFile('cleaning_instructions_file')) {
            if (filled($profile->cleaning_instructions_path) && Storage::disk('documents')->exists($profile->cleaning_instructions_path)) {
                Storage::disk('documents')->delete($profile->cleaning_instructions_path);
            }

            $data['cleaning_instructions_path'] = $request->file('cleaning_instructions_file')->store('cleaning-instructions', 'documents');
        }

        if ($request->hasFile('cleaning_permits_file')) {
            if (filled($profile->cleaning_permits_path) && Storage::disk('documents')->exists($profile->cleaning_permits_path)) {
                Storage::disk('documents')->delete($profile->cleaning_permits_path);
            }

            $data['cleaning_permits_path'] = $request->file('cleaning_permits_file')->store('cleaning-permits', 'documents');
        }

        if ($request->hasFile('security_instructions_file')) {
            if (filled($profile->security_instructions_path) && Storage::disk('documents')->exists($profile->security_instructions_path)) {
                Storage::disk('documents')->delete($profile->security_instructions_path);
            }

            $data['security_instructions_path'] = $request->file('security_instructions_file')->store('security-instructions', 'documents');
        }

        if ($request->hasFile('security_permits_file')) {
            if (filled($profile->security_permits_path) && Storage::disk('documents')->exists($profile->security_permits_path)) {
                Storage::disk('documents')->delete($profile->security_permits_path);
            }

            $data['security_permits_path'] = $request->file('security_permits_file')->store('security-permits', 'documents');
        }

        unset(
            $data['regulations_file'],
            $data['parking_map_file'],
            $data['property_regime_file'],
            $data['cleaning_instructions_file'],
            $data['cleaning_permits_file'],
            $data['security_instructions_file'],
            $data['security_permits_file']
        );

        $profile->update($this->normalizeCondominiumTextFields($data));

        return redirect()
            ->route('settings', ['condominium_profile_id' => $profile->id])
            ->with('status', 'Operación del condominio actualizada correctamente.');
    }

    public function regulationsDocument(): BinaryFileResponse
    {
        $profile = $this->profile();

        abort_if(! filled($profile->regulations_path) || ! Storage::disk('documents')->exists($profile->regulations_path), 404);

        return response()->file(
            Storage::disk('documents')->path($profile->regulations_path),
            ['Content-Type' => 'application/pdf']
        );
    }

    public function settingsDocument(string $type): BinaryFileResponse
    {
        $profile = $this->profile();

        $path = match ($type) {
            'parking-map' => $profile->parking_map_path,
            'property-regime' => $profile->property_regime_path,
            'cleaning-instructions' => $profile->cleaning_instructions_path,
            'cleaning-permits' => $profile->cleaning_permits_path,
            'security-instructions' => $profile->security_instructions_path,
            'security-permits' => $profile->security_permits_path,
            default => null,
        };

        abort_if(! filled($path) || ! Storage::disk('documents')->exists($path), 404);

        return response()->file(Storage::disk('documents')->path($path), [
            'Content-Type' => 'application/pdf',
        ]);
    }

    public function publicSettingsDocument(CondominiumProfile $profile, string $type): BinaryFileResponse
    {
        $path = match ($type) {
            'regulations' => $profile->regulations_path,
            'parking-map' => $profile->parking_map_path,
            'property-regime' => $profile->property_regime_path,
            default => null,
        };

        abort_if(! filled($path) || ! Storage::disk('documents')->exists($path), 404);

        return response()->file(Storage::disk('documents')->path($path), [
            'Content-Type' => 'application/pdf',
        ]);
    }

    public function destroyOperationRecord(string $type): RedirectResponse
    {
        $this->ensureAdmin();

        $profile = $this->profile();
        $updates = [];

        if (in_array($type, ['moving-hours', 'work-hours', 'meeting-hours'], true)) {
            $updates[match ($type) {
                'moving-hours' => 'moving_hours',
                'work-hours' => 'work_hours',
                'meeting-hours' => 'meeting_hours',
            }] = '';
        } else {
            $field = match ($type) {
                'regulations' => 'regulations_path',
                'parking-map' => 'parking_map_path',
                'property-regime' => 'property_regime_path',
                default => null,
            };

            abort_if($field === null, 404);

            $path = $profile->{$field};
            if (filled($path) && Storage::disk('documents')->exists($path)) {
                Storage::disk('documents')->delete($path);
            }

            $updates[$field] = '';
        }

        $profile->update($updates);

        return redirect()
            ->route('settings', ['condominium_profile_id' => $profile->id])
            ->with('status', 'Registro de horarios y reglamento eliminado correctamente.');
    }

    public function updateBanking(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validateWithBag('settingsBanking', [
            'bank' => ['nullable', 'string', 'max:150'],
            'account_holder' => ['nullable', 'string', 'max:150'],
            'bank_account_type' => ['nullable', 'string', 'max:100'],
            'account_number' => ['nullable', 'string', 'max:100'],
            'clabe' => ['nullable', 'string', 'max:100'],
        ]);

        $this->profile()->update($data);

        return redirect()
            ->route('settings', ['condominium_profile_id' => $this->profile()->id])
            ->with('status', 'Cuenta de depósito actualizada correctamente.');
    }

    public function bankingWordDocument(): Response
    {
        $profile = $this->profile();

        return $this->pdfResponse('datos-bancarios-condominio.pdf', [
            'Datos de la cuenta para depositar las cuotas de mantenimiento',
            'Condominio: '.($profile->commercial_name ?: 'Sin capturar'),
            'Institución bancaria: '.($profile->bank ?: 'Sin capturar'),
            'Titular de la cuenta: '.($profile->account_holder ?: 'Sin capturar'),
            'Tipo de cuenta: '.($profile->bank_account_type ?: 'Sin capturar'),
            'Número de cuenta: '.($profile->account_number ?: 'Sin capturar'),
            'CLABE: '.($profile->clabe ?: 'Sin capturar'),
        ]);
    }

    public function storeAssemblyMinute(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validateWithBag('settingsMinutes', [
            'condominium_profile_id' => ['nullable', 'integer', 'exists:condominium_profiles,id'],
            'title' => ['required', 'string', 'max:180'],
            'assembly_date' => ['nullable', 'date'],
            'document_file' => ['nullable', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png,webp', 'max:20480'],
            'convocation_file' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
        ]);

        if ($request->hasFile('document_file')) {
            $data['document_path'] = $request->file('document_file')->store('assembly-minutes', 'documents');
        }

        if ($request->hasFile('convocation_file')) {
            $data['convocation_path'] = $request->file('convocation_file')->store('assembly-convocations', 'documents');
        }

        unset($data['document_file'], $data['convocation_file']);
        $profile = filled($data['condominium_profile_id'] ?? null)
            ? CondominiumProfile::query()->findOrFail((int) $data['condominium_profile_id'])
            : $this->profile();

        $data['condominium_profile_id'] = $profile->id;
        $request->session()->put('settings_condominium_profile_id', $profile->id);

        AssemblyMinute::query()->create($data);

        return redirect()
            ->route('settings', ['condominium_profile_id' => $profile->id])
            ->with('status', 'Minuta de asamblea guardada correctamente.');
    }

    public function assemblyMinuteDocument(AssemblyMinute $minute): BinaryFileResponse
    {
        $profile = $this->profile();

        abort_if($minute->condominium_profile_id !== $profile->id, 404);
        abort_if(! filled($minute->document_path) || ! Storage::disk('documents')->exists($minute->document_path), 404);

        return response()->file(Storage::disk('documents')->path($minute->document_path));
    }

    public function assemblyMinuteConvocation(AssemblyMinute $minute): BinaryFileResponse
    {
        $profile = $this->profile();

        abort_if($minute->condominium_profile_id !== $profile->id, 404);
        abort_if(! filled($minute->convocation_path) || ! Storage::disk('documents')->exists($minute->convocation_path), 404);

        return response()->file(Storage::disk('documents')->path($minute->convocation_path), [
            'Content-Type' => 'application/pdf',
        ]);
    }

    public function destroyAssemblyMinute(AssemblyMinute $minute): RedirectResponse
    {
        $this->ensureAdmin();

        if (filled($minute->document_path) && Storage::disk('documents')->exists($minute->document_path)) {
            Storage::disk('documents')->delete($minute->document_path);
        }

        if (filled($minute->convocation_path) && Storage::disk('documents')->exists($minute->convocation_path)) {
            Storage::disk('documents')->delete($minute->convocation_path);
        }

        $minute->delete();

        return redirect()
            ->route('settings', ['condominium_profile_id' => $minute->condominium_profile_id])
            ->with('status', 'Minuta de asamblea eliminada correctamente.');
    }

    public function storeUser(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validateWithBag('settingsUsers', [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'max:30', 'unique:users,phone'],
            'role' => ['required', Rule::in(['admin', 'user', 'resident'])],
            'condominium_profile_id' => [
                Rule::requiredIf(fn () => $request->input('role') === 'resident'),
                'nullable',
                'integer',
                'exists:condominium_profiles,id',
            ],
            'password' => ['required', 'confirmed', 'min:6'],
        ]);

        User::query()->create([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'],
            'role' => $data['role'],
            'condominium_profile_id' => $data['condominium_profile_id'] ?? null,
            'password' => Hash::make($data['password']),
            'access_approved_at' => now(),
        ]);

        return redirect()
            ->route('altas')
            ->with('status', 'Cuenta creada correctamente.');
    }

    public function updateUser(Request $request, User $user): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validateWithBag('settingsUsers', [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['required', 'string', 'max:30', Rule::unique('users', 'phone')->ignore($user->id)],
            'role' => ['required', Rule::in(['admin', 'user', 'resident'])],
            'condominium_profile_id' => [
                Rule::requiredIf(fn () => $request->input('role') === 'resident'),
                'nullable',
                'integer',
                'exists:condominium_profiles,id',
            ],
            'password' => ['nullable', 'confirmed', 'min:6'],
        ]);

        $payload = [
            'access_approved_at' => now(),
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'],
            'role' => $data['role'],
            'condominium_profile_id' => $data['condominium_profile_id'] ?? null,
        ];

        if (! empty($data['password'])) {
            $payload['password'] = Hash::make($data['password']);
        }

        $user->update($payload);

        return redirect()
            ->route('altas')
            ->with('status', 'Cuenta actualizada correctamente.');
    }

    public function destroyUser(User $user): RedirectResponse
    {
        $this->ensureAdmin();

        if (Auth::id() === $user->id) {
            return redirect()
                ->route('altas')
                ->withErrors([
                    'email' => 'No puedes eliminar tu propia cuenta mientras estas conectado.',
                ]);
        }

        if ($user->role === 'resident') {
            $this->purgeResidentData($user);
        }

        if ($user->role === 'admin') {
            $this->purgeCondominiumData();
        }

        $user->delete();

        return redirect()
            ->route('altas')
            ->with('status', 'Cuenta eliminada correctamente.');
    }

    private function page(string $page, array $payload): View
    {
        return view('portal.page', array_merge($payload, [
            'page' => $page,
            'navigation' => $this->navigation(),
            'searchQuery' => request('q', ''),
            'currentUser' => Auth::user(),
            'canManage' => Auth::user()?->isAdmin() ?? false,
        ]));
    }

    private function navigation(): array
    {
        $groups = [
            [
                'section' => 'Vista general',
                'items' => [
                    ['key' => 'dashboard', 'label' => 'Dashboard', 'route' => 'dashboard', 'description' => 'Resumen general'],
                    [
                        'key' => 'accept-payments',
                        'label' => 'Aceptar pagos',
                        'route' => 'accept-payments',
                        'description' => 'Comprobantes de residentes',
                        'badge' => PaymentProof::query()->where('status', PaymentProof::STATUS_PENDIENTE)->count(),
                    ],
                ],
            ],
            [
                'section' => 'Comunidad',
                'items' => [
                    [
                        'key' => 'units',
                        'label' => 'Residentes',
                        'route' => 'units',
                        'description' => 'Unidades y personas',
                        'children' => [
                            ['label' => 'Unidades', 'href' => '#captura-residentes'],
                            ['label' => 'Listado de Departamentos', 'href' => '#listado-residentes'],
                        ],
                    ],
                    ['key' => 'amenities', 'label' => 'Amenidades', 'route' => 'amenities', 'description' => 'Reservas y espacios'],
                ],
            ],
            [
                'section' => 'Operación',
                'items' => [
                    ['key' => 'maintenance', 'label' => 'Mantenimiento', 'route' => 'maintenance', 'description' => 'Tareas y gastos'],
                    [
                        'key' => 'quote-requests',
                        'label' => 'Cotización',
                        'route' => 'quote-requests',
                        'description' => 'Formulario web',
                        'badge' => QuoteRequest::query()->where('status', QuoteRequest::STATUS_RECEIVED)->count(),
                    ],
                    ['key' => 'billing', 'label' => 'Finanzas', 'route' => 'billing', 'description' => 'Pagos y reportes'],
                ],
            ],
            [
                'section' => 'Administración',
                'items' => [
                    ['key' => 'altas', 'label' => 'Altas', 'route' => 'altas', 'description' => 'Usuarios y accesos'],
                    [
                        'key' => 'settings',
                        'label' => 'Configuración',
                        'route' => 'settings',
                        'description' => 'Condominio, bases y cartas',
                        'children' => [
                            ['label' => 'Base importada', 'href' => '#base-historica-cartas'],
                            ['label' => 'Base histórica', 'href' => '#base-historica-cartas'],
                            ['label' => 'Cartas', 'href' => '#base-historica-cartas'],
                        ],
                    ],
                ],
            ],
        ];

        return Auth::user()?->isAdmin()
            ? $groups
            : array_values(array_filter($groups, fn (array $group): bool => $group['section'] !== 'Administración'));
    }

    private function decideQuoteRequest(Request $request, QuoteRequest $quoteRequest, string $status, string $message): RedirectResponse
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'decision_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $quoteRequest->update([
            'status' => $status,
            'decision_notes' => trim((string) ($data['decision_notes'] ?? '')) ?: null,
            'decided_at' => now(),
            'decided_by' => Auth::id(),
        ]);

        return redirect()
            ->route('quote-requests')
            ->with('status', $message);
    }

    private function validateUnit(Request $request, ?Unit $unit = null): array
    {
        $data = $request->validate([
            'condominium' => ['nullable', 'string', 'max:150'],
            'unit_number' => ['required', 'string', 'max:50'],
            'tower' => ['required', 'string', 'max:100'],
            'sub_tower' => ['nullable', 'string', 'max:100'],
            'unit_type' => ['nullable', 'string', 'max:100'],
            'owner_name' => ['required', 'string', 'max:150'],
            'owner_email' => ['nullable', 'email', 'max:255'],
            'owner_phone_primary' => ['nullable', 'string', 'max:40'],
            'owner_phone_secondary' => ['nullable', 'string', 'max:40'],
            'tenant_name' => ['nullable', 'string', 'max:150'],
            'tenant_email' => ['nullable', 'email', 'max:255'],
            'tenant_phone_primary' => ['nullable', 'string', 'max:40'],
            'tenant_phone_secondary' => ['nullable', 'string', 'max:40'],
            'ordinary_fee' => ['nullable', 'numeric', 'min:0'],
            'indiviso_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'extraordinary_fee' => ['nullable', 'numeric', 'min:0'],
            'parking_rent' => ['nullable', 'numeric', 'min:0'],
            'storage_rent' => ['nullable', 'numeric', 'min:0'],
            'parking_spots' => ['nullable', 'integer', 'min:0'],
            'parking_assignment' => ['nullable', 'string', 'max:100'],
            'roof_garden' => ['nullable', 'string', 'max:100'],
            'vehicle_tag' => ['nullable', 'string', 'max:100'],
            'pedestrian_tag' => ['nullable', 'string', 'max:100'],
            'storage_rooms' => ['nullable', 'integer', 'min:0'],
            'storage_assignment' => ['nullable', 'string', 'max:100'],
            'pet' => ['nullable', 'string', 'max:150'],
            'clothesline_cages' => ['nullable', 'integer', 'min:0'],
            'fee' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', 'in:Pagado,Atrasado,Vacante'],
        ]);

        foreach ([
            'condominium',
            'sub_tower',
            'unit_type',
            'owner_email',
            'owner_phone_primary',
            'owner_phone_secondary',
            'tenant_name',
            'tenant_email',
            'tenant_phone_primary',
            'tenant_phone_secondary',
            'parking_assignment',
            'roof_garden',
            'vehicle_tag',
            'pedestrian_tag',
            'storage_assignment',
            'pet',
        ] as $field) {
            $data[$field] = trim((string) ($data[$field] ?? ''));
        }

        $data['unit_type'] = $data['unit_type'] ?: ($unit?->unit_type ?: 'Departamento');

        foreach (['ordinary_fee', 'indiviso_percentage', 'extraordinary_fee', 'parking_rent', 'storage_rent', 'fee'] as $field) {
            $data[$field] = $data[$field] ?? ($unit ? (float) $unit->{$field} : 0);
        }

        $data['parking_spots'] = $data['parking_spots'] ?? (filled($data['parking_assignment']) ? 1 : 0);
        $data['storage_rooms'] = $data['storage_rooms'] ?? (filled($data['storage_assignment']) ? 1 : 0);
        $data['clothesline_cages'] = $data['clothesline_cages'] ?? ($unit?->clothesline_cages ?? 0);
        $data['status'] = $data['status'] ?? ($unit?->status ?: 'Pagado');
        unset($data['condominium']);

        return $data;
    }

    private function condominiumRouteParams(CondominiumProfile $profile): array
    {
        return filled($profile->commercial_name)
            ? ['condominium' => $profile->commercial_name]
            : [];
    }

    private function unitsRouteUrl(CondominiumProfile $profile, string $fragment = ''): string
    {
        return route('units', $this->condominiumRouteParams($profile)).$fragment;
    }

    private function displayCondominiumName(CondominiumProfile $profile, string $condominiumQuery, bool $condominiumMatches): string
    {
        if (filled($profile->commercial_name)) {
            return $profile->commercial_name;
        }

        if ($condominiumMatches && filled($condominiumQuery)) {
            return $condominiumQuery;
        }

        return 'Sin configurar';
    }

    private function condominiumCharacteristics(CondominiumProfile $profile, Collection $units, Collection $importedAccounts, string $displayName): array
    {
        $profileUnits = Unit::query()
            ->where('condominium_profile_id', $profile->id)
            ->get([
                'id',
                'parking_spots',
                'parking_assignment',
                'storage_rooms',
                'storage_assignment',
                'roof_garden',
            ]);

        if ($profileUnits->isEmpty() && $units->isNotEmpty()) {
            $profileUnits = $units;
        }

        $departmentsCount = max(
            (int) $profile->departments_count,
            $profileUnits->count(),
            $this->importedAccountUnitCount($importedAccounts)
        );
        $parkingCount = max(
            (int) $profile->parking_spaces_count,
            (int) $profileUnits->sum('parking_spots'),
            $profileUnits->filter(fn (Unit $unit): bool => filled($unit->parking_assignment))->count(),
            $this->importedAccountsWithPayloadValue($importedAccounts, $this->residentPayloadAliases('parking_assignment'))
        );
        $storageCount = max(
            (int) $profile->storage_rooms_count,
            (int) $profileUnits->sum('storage_rooms'),
            $profileUnits->filter(fn (Unit $unit): bool => filled($unit->storage_assignment))->count(),
            $this->importedAccountsWithPayloadValue($importedAccounts, $this->residentPayloadAliases('storage_assignment'))
        );
        $hasRoofGarden = (bool) $profile->roof_garden_enabled
            || $profileUnits->contains(fn (Unit $unit): bool => filled($unit->roof_garden))
            || $this->importedAccountsWithPayloadValue($importedAccounts, $this->residentPayloadAliases('roof_garden')) > 0;

        return [
            ['label' => 'Condominio', 'value' => $displayName],
            ['label' => 'Departamentos', 'value' => (string) $departmentsCount],
            ['label' => 'Cajones totales', 'value' => (string) $parkingCount],
            ['label' => 'Bodegas', 'value' => (string) $storageCount],
            ['label' => 'Roof garden', 'value' => $hasRoofGarden ? 'Sí' : 'No'],
            ['label' => 'Caseta', 'value' => $profile->security_booth ? 'Sí' : 'No'],
        ];
    }

    private function importedAccountUnitCount(Collection $importedAccounts): int
    {
        return $importedAccounts
            ->map(fn (ImportedResidentAccount $account): string => trim((string) $account->tower).'|'.trim((string) $account->unit_number))
            ->filter(fn (string $key): bool => $key !== '|')
            ->unique()
            ->count();
    }

    private function importedAccountsWithPayloadValue(Collection $importedAccounts, array $aliases): int
    {
        return $importedAccounts
            ->filter(fn (ImportedResidentAccount $account): bool => $this->importedPayloadValue($account, $aliases) !== '')
            ->count();
    }

    private function importedPayloadValue(ImportedResidentAccount $account, array $aliases): string
    {
        foreach ($account->raw_payload ?? [] as $header => $value) {
            if (! $this->hasMeaningfulImportedPayloadValue($value)) {
                continue;
            }

            $normalizedHeader = $this->normalizePayloadHeader((string) $header);

            foreach ($aliases as $alias) {
                if (str_contains($normalizedHeader, $this->normalizePayloadHeader($alias))) {
                    return trim((string) $value);
                }
            }
        }

        return '';
    }

    private function hasMeaningfulImportedPayloadValue(mixed $value): bool
    {
        $value = trim((string) $value);

        if ($value === '') {
            return false;
        }

        return ! in_array($this->normalizePayloadHeader($value), ['#N/A', 'N/A', 'NA', 'NO', 'SIN', 'SIN ASIGNAR', '0'], true);
    }

    private function residentUnitInventory(Unit $unit): string
    {
        return collect([
            $unit->parking_spots.' cajón(es)',
            filled($unit->parking_assignment) ? 'Cajón: '.$unit->parking_assignment : null,
            $unit->storage_rooms.' bodega(s)',
            filled($unit->storage_assignment) ? 'Bodega: '.$unit->storage_assignment : null,
            filled($unit->roof_garden) ? 'Roof garden: '.$unit->roof_garden : null,
        ])->filter()->implode(' | ');
    }

    private function residentUnitDetails(Unit $unit): string
    {
        return collect([
            filled($unit->sub_tower) ? 'Sub torre: '.$unit->sub_tower : null,
            filled($unit->owner_phone_primary) ? 'Tel. dueño: '.$unit->owner_phone_primary : null,
            filled($unit->owner_phone_secondary) ? 'Tel. dueño 2: '.$unit->owner_phone_secondary : null,
            filled($unit->tenant_name) ? 'Inquilino: '.$unit->tenant_name : null,
            filled($unit->tenant_email) ? 'Correo inquilino: '.$unit->tenant_email : null,
            filled($unit->tenant_phone_primary) ? 'Tel. inquilino: '.$unit->tenant_phone_primary : null,
            filled($unit->tenant_phone_secondary) ? 'Tel. inquilino 2: '.$unit->tenant_phone_secondary : null,
            filled($unit->vehicle_tag) ? 'TAG vehicular: '.$unit->vehicle_tag : null,
            filled($unit->pedestrian_tag) ? 'TAG peatonal: '.$unit->pedestrian_tag : null,
            filled($unit->pet) ? 'Mascota: '.$unit->pet : null,
        ])->filter()->implode(' | ');
    }

    private function billingConfigurationContext(CondominiumProfile $profile, Carbon $reportMonth, string $routePrefix = 'settings'): array
    {
        $activeBaseImport = $this->activeBillingBaseImport($profile);
        $billingBaseImports = BillingBaseImport::query()
            ->where('condominium_profile_id', $profile->id)
            ->latest('imported_at')
            ->limit(10)
            ->get();
        $billingBaseHeaders = BillingBaseSchema::headersForProfile($profile);
        $billingBaseKeyFields = BillingBaseSchema::keyFields();
        $billingBaseExtraFields = BillingBaseSchema::editableExtraHeaders($billingBaseHeaders);
        $importedAccounts = ImportedResidentAccount::query()
            ->with('billingBaseImport')
            ->where('condominium_profile_id', $profile->id)
            ->when($activeBaseImport, fn ($query) => $query->where('billing_base_import_id', $activeBaseImport->id))
            ->latest('imported_at')
            ->get();
        $importedAccountsGrid = ImportedResidentAccount::query()
            ->where('condominium_profile_id', $profile->id)
            ->when($activeBaseImport, fn ($query) => $query->where('billing_base_import_id', $activeBaseImport->id))
            ->orderByRaw('source_row_number is null')
            ->orderBy('source_row_number')
            ->orderBy('unit_number')
            ->get();
        $billingBaseGridHeaders = $importedAccountsGrid
            ->flatMap(fn (ImportedResidentAccount $account): array => array_keys($account->raw_payload ?? []))
            ->unique()
            ->values()
            ->all();
        $billingBaseGridHeaders = $billingBaseGridHeaders !== [] ? $billingBaseGridHeaders : $billingBaseHeaders;
        $editingImportedAccount = request()->integer('edit_base_account')
            ? ImportedResidentAccount::query()
                ->with('unit')
                ->where('condominium_profile_id', $profile->id)
                ->find(request()->integer('edit_base_account'))
            : null;
        $editingImportedAccountLetterBody = $editingImportedAccount
            ? ($editingImportedAccount->custom_letter_text ?: AccountStatusLetterPdf::bodyTextFor(
                $profile,
                $editingImportedAccount,
                $editingImportedAccount->unit ? $this->paymentFrequencyForUnit($editingImportedAccount->unit, $profile) : 'mensual'
            ))
            : '';
        $editingImportedAccountColumns = $editingImportedAccount
            ? collect($editingImportedAccount->raw_payload ?? [])
                ->map(fn (mixed $value, string $key): array => [
                    'key' => $key,
                    'value' => (string) $value,
                ])
                ->values()
                ->all()
            : [];
        $units = Unit::query()
            ->where('condominium_profile_id', $profile->id)
            ->with('payments')
            ->orderBy('tower')
            ->orderBy('unit_number')
            ->get();
        $billingRows = $this->buildBillingRows($units, $profile, $reportMonth)->keyBy('id');
        $reportCutoffPeriod = $this->accountStatusLetterCutoffPeriod($reportMonth);
        $importedByUnit = $importedAccounts
            ->filter(fn (ImportedResidentAccount $account): bool => filled($account->unit_id))
            ->keyBy('unit_id');
        $residentRows = $units->map(function (Unit $unit) use ($billingRows, $importedByUnit, $importedAccounts, $reportCutoffPeriod) {
            $summary = $billingRows->get($unit->id);
            $imported = $importedByUnit->get($unit->id) ?? $this->findImportedAccountForUnit($importedAccounts, $unit);

            return [
                'unit_id' => $unit->id,
                'account_id' => $imported?->id,
                'billing_base_import_id' => $imported?->billing_base_import_id,
                'name' => $unit->owner_name,
                'unit' => trim($unit->tower.' - '.$unit->unit_number, ' -'),
                'matched_active_base' => $imported !== null,
                'status' => $imported
                    ? $this->importedAccountStatusLabel($imported, $unit, (float) ($summary['fee_amount'] ?? 0), $reportCutoffPeriod)
                    : ($summary['status_label'] ?? $unit->status),
                'balance' => '$'.number_format(
                    (float) ($imported
                        ? $this->importedAccountCurrentPendingAmount(
                            $imported,
                            $unit,
                            (float) ($summary['fee_amount'] ?? 0),
                            $reportCutoffPeriod
                        )
                        : ($summary['pending_amount'] ?? 0)),
                    2
                ),
            ];
        });

        if ($activeBaseImport) {
            $residentRows = $residentRows->filter(fn (array $row): bool => $row['matched_active_base']);
        }

        $residentRows = $residentRows->toBase();
        $listedImportedAccountIds = $residentRows
            ->pluck('account_id')
            ->filter()
            ->all();
        $listedUnitIds = $residentRows
            ->pluck('unit_id')
            ->filter()
            ->all();
        $importedOnlyRows = $importedAccounts
            ->reject(fn (ImportedResidentAccount $account): bool => in_array($account->id, $listedImportedAccountIds, true)
                || (filled($account->unit_id) && in_array((int) $account->unit_id, $listedUnitIds, true)))
            ->map(fn (ImportedResidentAccount $account): array => [
                'unit_id' => null,
                'account_id' => $account->id,
                'billing_base_import_id' => $account->billing_base_import_id,
                'name' => $account->owner_name,
                'unit' => trim($account->tower.' - '.$account->unit_number, ' -') ?: 'Sin unidad',
                'status' => $this->importedAccountStatusLabel($account, null, 0, $reportCutoffPeriod),
                'balance' => '$'.number_format(
                    $this->importedAccountCurrentPendingAmount($account, null, 0, $reportCutoffPeriod),
                    2
                ),
            ])
            ->toBase();
        $letterAccountRoute = $routePrefix.'.letters.show';
        $letterUnitRoute = $routePrefix.'.letters.unit';
        $condominiumLetterRows = $residentRows
            ->merge($importedOnlyRows)
            ->map(function (array $row) use ($reportMonth, $letterAccountRoute, $letterUnitRoute): array {
                $letterHref = null;

                if (filled($row['unit_id'] ?? null)) {
                    $letterHref = route($letterUnitRoute, array_filter([
                        'unit' => $row['unit_id'],
                        'account' => $row['account_id'] ?? null,
                        'month' => $reportMonth->format('Y-m'),
                    ], fn ($value): bool => filled($value)));
                } elseif (filled($row['account_id'] ?? null)) {
                    $letterHref = route($letterAccountRoute, $row['account_id']);
                }

                return [
                    'account_id' => $row['account_id'] ?? null,
                    'billing_base_import_id' => $row['billing_base_import_id'] ?? null,
                    'unit' => $row['unit'] ?: 'Sin unidad',
                    'name' => $row['name'] ?: 'Sin residente',
                    'status' => $row['status'] ?: 'Sin estatus',
                    'balance' => $row['balance'] ?? '--',
                    'href' => $letterHref,
                ];
            })
            ->filter(fn (array $row): bool => filled($row['href']))
            ->values();

        return [
            'importedAccountsCount' => $importedAccounts->count(),
            'activeBaseImport' => $activeBaseImport,
            'billingBaseImports' => $billingBaseImports,
            'importedAccountsPreview' => $importedAccounts,
            'billingBaseHeaders' => $billingBaseHeaders,
            'billingBaseKeyFields' => $billingBaseKeyFields,
            'billingBaseExtraFields' => $billingBaseExtraFields,
            'billingBaseGridHeaders' => $billingBaseGridHeaders,
            'importedAccountsGrid' => $importedAccountsGrid,
            'editingImportedAccount' => $editingImportedAccount,
            'editingImportedAccountLetterBody' => $editingImportedAccountLetterBody,
            'editingImportedAccountColumns' => $editingImportedAccountColumns,
            'condominiumLetterRows' => $condominiumLetterRows,
            'condominiumLetterStats' => [
                'total' => $condominiumLetterRows->count(),
                'debt' => $condominiumLetterRows->where('status', 'Deudor')->count(),
                'no_debt' => $condominiumLetterRows->where('status', 'Al corriente')->count(),
            ],
            'letterTemplates' => [
                'debt' => $this->billingLetterTemplatePath($profile, 'adeudo') !== null,
                'debt_custom' => filled($profile->debt_letter_template_path),
                'no_debt' => $this->billingLetterTemplatePath($profile, 'no_adeudo') !== null,
                'no_debt_custom' => filled($profile->no_debt_letter_template_path),
                'signature_custom' => filled($profile->report_signature_path),
            ],
        ];
    }

    private function buildBillingRows(Collection $units, CondominiumProfile $profile, ?Carbon $period = null): Collection
    {
        return $units->map(fn (Unit $unit) => $this->billingSnapshot($unit, $profile, $period));
    }

    private function importedAccountsForReport(string $status): Collection
    {
        $profile = $this->profile();
        $activeBaseImport = $this->activeBillingBaseImport($profile);
        $cutoffPeriod = $this->accountStatusLetterCutoffPeriod();

        return ImportedResidentAccount::query()
            ->where('condominium_profile_id', $profile->id)
            ->when($activeBaseImport, fn ($query) => $query->where('billing_base_import_id', $activeBaseImport->id))
            ->orderBy('tower')
            ->orderBy('unit_number')
            ->get()
            ->map(function (ImportedResidentAccount $account) use ($cutoffPeriod): array {
                $rawPayload = $account->raw_payload ?? [];
                $email = collect($rawPayload)
                    ->first(fn (mixed $value, string $key): bool => str_contains(mb_strtoupper($key, 'UTF-8'), 'CORREO') && filled($value));
                $pendingAmount = $this->importedAccountCurrentPendingAmount($account, null, 0, $cutoffPeriod);

                return [
                    'unit_label' => trim(collect([$account->tower, $account->unit_number])->filter()->implode(' ')) ?: 'Sin unidad',
                    'owner_name' => $account->owner_name ?: 'Sin nombre',
                    'owner_email' => $email ?: 'Sin correo vinculado',
                    'pending_amount' => $pendingAmount,
                    'fee_amount' => 0,
                    'paid_amount' => 0,
                    'status_label' => $pendingAmount > 0 ? 'Adeudo' : 'Sin adeudo',
                ];
            })
            ->when($status === 'adeudo', fn (Collection $accounts) => $accounts->filter(fn (array $account): bool => (float) $account['pending_amount'] > 0)->values())
            ->when($status === 'no_adeudo', fn (Collection $accounts) => $accounts->filter(fn (array $account): bool => (float) $account['pending_amount'] <= 0)->values())
            ->values();
    }

    private function hasImportedAccountsForCurrentProfile(): bool
    {
        return ImportedResidentAccount::query()
            ->where('condominium_profile_id', $this->profile()->id)
            ->exists();
    }

    private function billingConfigurationRedirectUrl(Request $request, array $parameters = []): string
    {
        $routeName = (string) $request->route()?->getName();
        $shouldReturnToSettings = $request->input('redirect_to') === 'settings'
            || str_starts_with($routeName, 'settings.');
        $url = route($shouldReturnToSettings ? 'settings' : 'billing', $parameters);

        return $shouldReturnToSettings ? $url.'#base-historica-cartas' : $url;
    }

    private function receiptActionRedirectUrl(Request $request, string $fallbackUrl): string
    {
        $accountId = $request->integer('summary_account');
        $type = (string) $request->input('summary_type');
        if (! $accountId) {
            $refererPath = parse_url((string) $request->headers->get('referer'), PHP_URL_PATH) ?: '';
            if (preg_match('~/cobranza/cartas/(\d+)/recibos/(ordinarias|extraordinarias)$~', $refererPath, $match)) {
                $accountId = (int) $match[1];
                $type = $match[2];
            }
        }
        if ($accountId) {
            abort_unless(ImportedResidentAccount::where('condominium_profile_id', $this->profile()->id)->whereKey($accountId)->exists(), 404);
        }

        if ($accountId > 0 && in_array($type, ['ordinarias', 'extraordinarias'], true)) {
            return route('billing.receipts-summary', ['account' => $accountId, 'type' => $type]);
        }

        return $fallbackUrl;
    }

    private function requestedBillingBaseImport(): ?BillingBaseImport
    {
        if (! (Auth::user()?->isAdmin() ?? false)) {
            return null;
        }

        $baseImportId = request()->integer('base_import');

        if ($baseImportId <= 0) {
            return null;
        }

        return BillingBaseImport::query()->find($baseImportId);
    }

    private function activeBillingBaseImport(CondominiumProfile $profile): ?BillingBaseImport
    {
        $requestedBaseImportId = request()->integer('base_import');

        if ($requestedBaseImportId > 0) {
            $requestedBaseImport = BillingBaseImport::query()
                ->where('condominium_profile_id', $profile->id)
                ->find($requestedBaseImportId);

            if ($requestedBaseImport) {
                return $requestedBaseImport;
            }
        }

        return BillingBaseImport::query()
            ->where('condominium_profile_id', $profile->id)
            ->latest('imported_at')
            ->latest('id')
            ->first();
    }

    private function findExistingBillingBaseImport(CondominiumProfile $profile, string $fileHash): ?BillingBaseImport
    {
        $existingImport = BillingBaseImport::query()
            ->where('condominium_profile_id', $profile->id)
            ->where('file_hash', $fileHash)
            ->first();

        if ($existingImport) {
            return $existingImport;
        }

        return BillingBaseImport::query()
            ->where('condominium_profile_id', $profile->id)
            ->whereNull('file_hash')
            ->where('stored_path', '!=', '')
            ->get()
            ->first(function (BillingBaseImport $baseImport) use ($fileHash): bool {
                if (! Storage::disk('documents')->exists($baseImport->stored_path)) {
                    return false;
                }

                $storedHash = hash_file('sha256', Storage::disk('documents')->path($baseImport->stored_path));

                if (! hash_equals($storedHash, $fileHash)) {
                    return false;
                }

                $baseImport->update(['file_hash' => $storedHash]);

                return true;
            });
    }

    private function fallbackBillingProfile(CondominiumProfile $profile): ?CondominiumProfile
    {
        if (! (Auth::user()?->isAdmin() ?? false) || $this->profileHasBillingBase($profile)) {
            return null;
        }

        $latestImport = BillingBaseImport::query()
            ->latest('imported_at')
            ->latest('id')
            ->first();

        if (! $latestImport || $latestImport->condominium_profile_id === $profile->id) {
            return null;
        }

        return CondominiumProfile::query()->find($latestImport->condominium_profile_id);
    }

    private function profileFromCondominiumQuery(string $query, CondominiumProfile $currentProfile): ?CondominiumProfile
    {
        $query = trim($query);

        if ($query === '') {
            return null;
        }

        $normalizedQuery = $this->normalizeCondominiumLookup($query);

        if (
            $this->profileMatchesCondominiumLookup($currentProfile, $normalizedQuery)
        ) {
            return $currentProfile;
        }

        $directMatch = CondominiumProfile::query()
            ->where(function ($profileQuery) use ($query) {
                $profileQuery->where('commercial_name', 'like', "%{$query}%")
                    ->orWhere('address', 'like', "%{$query}%")
                    ->orWhere('tax_id', 'like', "%{$query}%");
            })
            ->orderByRaw('case when commercial_name = ? then 0 else 1 end', [$query])
            ->orderByRaw("case when commercial_name = '' then 1 else 0 end")
            ->orderBy('commercial_name')
            ->orderBy('id')
            ->first();

        if ($directMatch) {
            return $directMatch;
        }

        return CondominiumProfile::query()
            ->orderByRaw("case when commercial_name = '' then 1 else 0 end")
            ->orderBy('commercial_name')
            ->orderBy('id')
            ->get()
            ->first(fn (CondominiumProfile $profile): bool => $this->profileMatchesCondominiumLookup($profile, $normalizedQuery));
    }

    private function normalizeCondominiumLookup(string $value): string
    {
        $value = Str::ascii(mb_strtolower($value, 'UTF-8'));
        $value = preg_replace('/\bll\b/u', 'ii', $value) ?: $value;
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?: $value;

        return collect(explode(' ', $value))
            ->map(fn (string $token): string => trim($token))
            ->filter(fn (string $token): bool => $token !== '' && ! in_array($token, ['de', 'del', 'la', 'el', 'los', 'las'], true))
            ->implode(' ');
    }

    private function profileMatchesCondominiumLookup(CondominiumProfile $profile, string $normalizedNeedle): bool
    {
        if ($normalizedNeedle === '') {
            return false;
        }

        $haystacks = collect([
            $profile->commercial_name,
            $profile->address,
            $profile->tax_id,
        ])
            ->map(fn (?string $value): string => $this->normalizeCondominiumLookup((string) $value))
            ->filter();
        $needleTokens = collect(explode(' ', $normalizedNeedle))->filter()->values();

        return $haystacks->contains(function (string $haystack) use ($normalizedNeedle, $needleTokens): bool {
            if ($haystack === $normalizedNeedle || str_contains($haystack, $normalizedNeedle)) {
                return true;
            }

            return $needleTokens->isNotEmpty()
                && $needleTokens->every(fn (string $token): bool => str_contains($haystack, $token));
        });
    }

    private function profileHasResidentSearchMatch(CondominiumProfile $profile, string $query): bool
    {
        $query = trim($query);

        if ($query === '') {
            return true;
        }

        $activeBaseImport = $this->activeBillingBaseImport($profile);
        $importedAccountMatches = ImportedResidentAccount::query()
            ->where('condominium_profile_id', $profile->id)
            ->when($activeBaseImport, fn ($accountQuery) => $accountQuery->where('billing_base_import_id', $activeBaseImport->id))
            ->get()
            ->contains(fn (ImportedResidentAccount $account): bool => $this->importedAccountMatchesQuery($account, $query));

        if ($importedAccountMatches) {
            return true;
        }

        return Unit::query()
            ->where('condominium_profile_id', $profile->id)
            ->get()
            ->contains(fn (Unit $unit): bool => $this->unitMatchesResidentSearchQuery($unit, $query));
    }

    /**
     * A bare department/unit number (e.g. "101") is ambiguous across condominiums that
     * share numbering schemes, so it should never override an explicitly chosen condo.
     * Only distinctive queries (names, emails, etc.) are allowed to jump condominiums.
     */
    private function queryIsAmbiguousUnitCode(string $query): bool
    {
        return preg_match('/^[0-9]+$/', trim($query)) === 1;
    }

    private function profileFromResidentSearchQuery(string $query): ?CondominiumProfile
    {
        $query = trim($query);

        if ($query === '') {
            return null;
        }

        $importedAccount = $this->matchingImportedAccountsForResidentSearch(
            ImportedResidentAccount::query()
                ->with('condominiumProfile')
                ->latest('imported_at')
                ->latest('id')
                ->get(),
            $query
        )->first();

        if ($importedAccount?->condominiumProfile) {
            return $importedAccount->condominiumProfile;
        }

        $unit = $this->sortUnitsByResidentSearchRelevance(
            Unit::query()
                ->with('condominiumProfile')
                ->whereNotNull('condominium_profile_id')
                ->latest('id')
                ->get()
                ->filter(fn (Unit $unit): bool => $this->unitMatchesResidentSearchQuery($unit, $query)),
            $query
        )->first();

        return $unit?->condominiumProfile;
    }

    private function unitMatchesResidentSearchQuery(Unit $unit, string $query): bool
    {
        $needle = mb_strtolower(trim($query), 'UTF-8');

        if ($needle === '') {
            return true;
        }

        $values = collect([
            $unit->unit_number,
            $unit->tower,
            $unit->sub_tower,
            $unit->unit_type,
            $unit->owner_name,
            $unit->owner_email,
            $unit->owner_phone_primary,
            $unit->owner_phone_secondary,
            $unit->tenant_name,
            $unit->tenant_email,
            $unit->tenant_phone_primary,
            $unit->tenant_phone_secondary,
            $unit->parking_assignment,
            $unit->roof_garden,
            $unit->vehicle_tag,
            $unit->pedestrian_tag,
            $unit->storage_assignment,
            $unit->pet,
        ]);

        return $values->contains(function (mixed $value) use ($needle): bool {
            return filled($value)
                && str_contains(mb_strtolower((string) $value, 'UTF-8'), $needle);
        });
    }

    private function matchingImportedAccountsForResidentSearch(Collection $accounts, string $query): Collection
    {
        $query = trim($query);

        if ($query === '') {
            return collect();
        }

        return $this->sortImportedAccountsByResidentSearchRelevance(
            $accounts->filter(fn (ImportedResidentAccount $account): bool => $this->importedAccountMatchesQuery($account, $query)),
            $query
        );
    }

    private function sortImportedAccountsByResidentSearchRelevance(Collection $accounts, string $query): Collection
    {
        return $accounts
            ->sort(function (ImportedResidentAccount $first, ImportedResidentAccount $second) use ($query): int {
                $scoreComparison = $this->importedAccountResidentSearchScore($second, $query)
                    <=> $this->importedAccountResidentSearchScore($first, $query);

                if ($scoreComparison !== 0) {
                    return $scoreComparison;
                }

                $firstRow = $first->source_row_number === null ? PHP_INT_MAX : (int) $first->source_row_number;
                $secondRow = $second->source_row_number === null ? PHP_INT_MAX : (int) $second->source_row_number;
                $rowComparison = $firstRow <=> $secondRow;

                if ($rowComparison !== 0) {
                    return $rowComparison;
                }

                return (int) $first->id <=> (int) $second->id;
            })
            ->values();
    }

    private function sortUnitsByResidentSearchRelevance(Collection $units, string $query): Collection
    {
        return $units
            ->sort(function (Unit $first, Unit $second) use ($query): int {
                $scoreComparison = $this->unitResidentSearchScore($second, $query)
                    <=> $this->unitResidentSearchScore($first, $query);

                if ($scoreComparison !== 0) {
                    return $scoreComparison;
                }

                $towerComparison = strnatcasecmp((string) $first->tower, (string) $second->tower);

                if ($towerComparison !== 0) {
                    return $towerComparison;
                }

                return strnatcasecmp((string) $first->unit_number, (string) $second->unit_number);
            })
            ->values();
    }

    private function importedAccountResidentSearchScore(ImportedResidentAccount $account, string $query): int
    {
        $needle = $this->normalizeResidentSearchText($query);

        if ($needle === '') {
            return 0;
        }

        $unitNumber = $this->normalizeResidentSearchText((string) $account->unit_number);
        $payloadUnitNumber = $this->normalizeResidentSearchText(
            $this->importedPayloadValue($account, $this->residentPayloadAliases('unit_number'))
        );
        $unitLabel = $this->normalizeResidentSearchText(
            collect([$account->tower, $account->unit_number])->filter()->implode(' ')
        );
        $ownerName = $this->normalizeResidentSearchText((string) $account->owner_name);
        $payloadOwnerName = $this->normalizeResidentSearchText(
            $this->importedPayloadValue($account, $this->residentPayloadAliases('owner_name'))
        );
        $ownerEmail = $this->normalizeResidentSearchText(
            $this->importedPayloadValue($account, $this->residentPayloadAliases('owner_email'))
        );
        $tower = $this->normalizeResidentSearchText((string) $account->tower);
        $subTower = $this->normalizeResidentSearchText((string) $account->sub_tower);

        if (
            $this->residentSearchTextEquals($needle, $unitLabel)
            || $this->residentSearchTextEquals($needle, $unitNumber)
            || $this->residentSearchTextEquals($needle, $payloadUnitNumber)
        ) {
            return 1000;
        }

        if ($this->residentSearchTextContains($unitNumber, $needle) || $this->residentSearchTextContains($payloadUnitNumber, $needle)) {
            return 900;
        }

        if ($this->residentSearchTextEquals($needle, $ownerName) || $this->residentSearchTextEquals($needle, $payloadOwnerName)) {
            return 800;
        }

        if ($this->residentSearchTextContains($ownerName, $needle) || $this->residentSearchTextContains($payloadOwnerName, $needle)) {
            return 700;
        }

        if ($this->residentSearchTextContains($ownerEmail, $needle)) {
            return 650;
        }

        if ($this->residentSearchTextEquals($needle, $tower) || $this->residentSearchTextEquals($needle, $subTower)) {
            return 600;
        }

        if ($this->residentSearchTextContains($tower, $needle) || $this->residentSearchTextContains($subTower, $needle)) {
            return 500;
        }

        return $this->importedAccountMatchesQuery($account, $query) ? 100 : 0;
    }

    private function unitResidentSearchScore(Unit $unit, string $query): int
    {
        $needle = $this->normalizeResidentSearchText($query);

        if ($needle === '') {
            return 0;
        }

        $unitNumber = $this->normalizeResidentSearchText((string) $unit->unit_number);
        $unitLabel = $this->normalizeResidentSearchText(
            collect([$unit->tower, $unit->unit_number])->filter()->implode(' ')
        );
        $ownerName = $this->normalizeResidentSearchText((string) $unit->owner_name);
        $ownerEmail = $this->normalizeResidentSearchText((string) $unit->owner_email);
        $tower = $this->normalizeResidentSearchText((string) $unit->tower);
        $subTower = $this->normalizeResidentSearchText((string) $unit->sub_tower);

        if ($this->residentSearchTextEquals($needle, $unitLabel) || $this->residentSearchTextEquals($needle, $unitNumber)) {
            return 1000;
        }

        if ($this->residentSearchTextContains($unitNumber, $needle)) {
            return 900;
        }

        if ($this->residentSearchTextEquals($needle, $ownerName)) {
            return 800;
        }

        if ($this->residentSearchTextContains($ownerName, $needle)) {
            return 700;
        }

        if ($this->residentSearchTextContains($ownerEmail, $needle)) {
            return 650;
        }

        if ($this->residentSearchTextEquals($needle, $tower) || $this->residentSearchTextEquals($needle, $subTower)) {
            return 600;
        }

        if ($this->residentSearchTextContains($tower, $needle) || $this->residentSearchTextContains($subTower, $needle)) {
            return 500;
        }

        return $this->unitMatchesResidentSearchQuery($unit, $query) ? 100 : 0;
    }

    private function normalizeResidentSearchText(string $value): string
    {
        $value = Str::ascii(mb_strtolower(trim($value), 'UTF-8'));
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?: $value;

        return preg_replace('/\s+/', ' ', trim($value)) ?: '';
    }

    private function residentSearchTextEquals(string $needle, string $candidate): bool
    {
        if ($needle === '' || $candidate === '') {
            return false;
        }

        return $needle === $candidate
            || str_replace(' ', '', $needle) === str_replace(' ', '', $candidate);
    }

    private function residentSearchTextContains(string $candidate, string $needle): bool
    {
        return $candidate !== '' && $needle !== '' && str_contains($candidate, $needle);
    }

    private function profileHasBillingBase(CondominiumProfile $profile): bool
    {
        return BillingBaseImport::query()
            ->where('condominium_profile_id', $profile->id)
            ->exists()
            || ImportedResidentAccount::query()
                ->where('condominium_profile_id', $profile->id)
                ->exists();
    }

    private function findImportedAccountForUnit(Collection $accounts, Unit $unit): ?ImportedResidentAccount
    {
        return $accounts->first(function (ImportedResidentAccount $account) use ($unit): bool {
            $sameUnit = trim((string) $account->unit_number) === trim((string) $unit->unit_number);
            $sameTower = blank($account->tower) || trim((string) $account->tower) === trim((string) $unit->tower);

            return $sameUnit && $sameTower;
        });
    }

    private function importedAccountForBillingRequest(Request $request, ?Unit $unit, CondominiumProfile $profile): ?ImportedResidentAccount
    {
        $accountId = $request->integer('account');

        if ($accountId > 0) {
            return ImportedResidentAccount::query()
                ->with('billingBaseImport')
                ->where('condominium_profile_id', $profile->id)
                ->findOrFail($accountId);
        }

        if (! $unit) {
            return null;
        }

        $activeBaseImport = $this->activeBillingBaseImport($profile);
        $accounts = ImportedResidentAccount::query()
            ->with('billingBaseImport')
            ->where('condominium_profile_id', $profile->id)
            ->when($activeBaseImport, fn ($query) => $query->where('billing_base_import_id', $activeBaseImport->id))
            ->latest('imported_at')
            ->get();

        return $accounts->first(fn (ImportedResidentAccount $account): bool => (int) $account->unit_id === (int) $unit->id)
            ?? $this->findImportedAccountForUnit($accounts, $unit);
    }

    private function billingSnapshotFromImportedAccount(
        ImportedResidentAccount $account,
        ?Unit $unit,
        ?array $fallback = null,
        ?Carbon $cutoffPeriod = null
    ): array {
        $feeAmount = (float) ($fallback['fee_amount'] ?? 0);
        $pendingAmount = $this->importedAccountCurrentPendingAmount($account, $unit, $feeAmount, $cutoffPeriod);

        return [
            'id' => $unit?->id ?? $account->unit_id ?? $account->id,
            'unit_label' => trim($account->tower.' - '.$account->unit_number, ' -') ?: ($fallback['unit_label'] ?? 'Sin unidad'),
            'owner_name' => $account->owner_name ?: ($fallback['owner_name'] ?? $unit?->owner_name ?? 'Sin dato'),
            'owner_email' => $this->importedAccountEmail($account, $unit),
            'fee_amount' => $feeAmount,
            'indiviso_percentage' => (float) ($fallback['indiviso_percentage'] ?? 0),
            'paid_amount' => (float) ($fallback['paid_amount'] ?? 0),
            'pending_amount' => $pendingAmount,
            'status_label' => $this->importedAccountStatusLabel($account, $unit, $feeAmount, $cutoffPeriod),
        ];
    }

    private function importedAccountStatusLabel(
        ImportedResidentAccount $account,
        ?Unit $unit = null,
        float $monthlyFee = 0,
        ?Carbon $cutoffPeriod = null
    ): string {
        return $this->importedAccountStatusKey($account, $unit, $monthlyFee, $cutoffPeriod) === 'adeudo'
            ? 'Deudor'
            : 'Al corriente';
    }

    private function importedAccountStatusKey(
        ImportedResidentAccount $account,
        ?Unit $unit = null,
        float $monthlyFee = 0,
        ?Carbon $cutoffPeriod = null
    ): string {
        return $this->importedAccountCurrentPendingAmount($account, $unit, $monthlyFee, $cutoffPeriod) > 0
            ? 'adeudo'
            : 'no_adeudo';
    }

    private function importedAccountCurrentPendingAmount(
        ImportedResidentAccount $account,
        ?Unit $unit = null,
        float $monthlyFee = 0,
        ?Carbon $cutoffPeriod = null
    ): float {
        $cutoffPeriod ??= now('America/Mexico_City')->startOfMonth()->subMonthNoOverflow();

        if (! $unit) {
            $unit = $account->relationLoaded('unit') ? $account->unit : null;
        }

        if (! $unit && filled($account->unit_id)) {
            $unit = Unit::query()
                ->with(['payments', 'residentReceipts'])
                ->find((int) $account->unit_id);
        }

        $rows = $this->residentAccountStatementRows($account, $unit, $monthlyFee);

        if ($rows === []) {
            return (float) $account->total_debt;
        }

        $receipts = $this->residentReceiptsForUnit($unit, (int) $account->condominium_profile_id);

        if ($this->isTotalOnlyStatement($rows) && $receipts->isNotEmpty()) {
            return $receipts
                ->filter(fn (ResidentReceipt $receipt): bool => $this->residentReceiptIsDueAsOf($receipt, $cutoffPeriod))
                ->sum(fn (ResidentReceipt $receipt): float => max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0));
        }

        $rows = $this->statementRowsWithLoadedReceiptState($rows, $unit, (int) $account->condominium_profile_id);

        return collect($rows)
            ->filter(fn (array $row): bool => $this->statementRowIsDueAsOf($row, $cutoffPeriod))
            ->sum(fn (array $row): float => $this->statementRowPendingAmount($row));
    }

    private function statementRowsWithLoadedReceiptState(array $rows, ?Unit $unit, int $profileId): array
    {
        if ($rows === [] || ! $unit) {
            return $rows;
        }

        $receipts = $this->residentReceiptsForUnit($unit, $profileId);

        return $receipts->isEmpty()
            ? $rows
            : $this->statementRowsWithReceiptState($rows, $receipts);
    }

    private function residentReceiptsForUnit(?Unit $unit, int $profileId): Collection
    {
        if (! $unit) {
            return collect();
        }

        return $unit->relationLoaded('residentReceipts')
            ? $unit->residentReceipts->where('condominium_profile_id', $profileId)->values()
            : ResidentReceipt::query()
                ->where('condominium_profile_id', $profileId)
                ->where('unit_id', $unit->id)
                ->get();
    }

    private function statementRowIsDueAsOf(array $row, Carbon $cutoffPeriod): bool
    {
        if (blank($row['period_year'] ?? null)) {
            return true;
        }
        if (blank($row['period_month'] ?? null)) {
            return (int) $row['period_year'] <= $cutoffPeriod->year;
        }

        $period = Carbon::create((int) $row['period_year'], (int) $row['period_month'], 1)->startOfMonth();

        return $period->format('Y-m') <= $cutoffPeriod->format('Y-m');
    }

    private function residentReceiptIsDueAsOf(ResidentReceipt $receipt, Carbon $cutoffPeriod): bool
    {
        $period = Carbon::create((int) $receipt->period_year, (int) $receipt->period_month, 1)->startOfMonth();

        return $period->format('Y-m') <= $cutoffPeriod->format('Y-m');
    }

    private function accountStatusLetterCutoffPeriod(?Carbon $period = null): Carbon
    {
        $reference = ($period ?? now('America/Mexico_City'))->copy()->startOfMonth();

        return $reference->copy()->subMonthNoOverflow()->startOfMonth();
    }

    private function resolveAccountStatusLetterReferencePeriod(?string $month): Carbon
    {
        if (is_string($month) && preg_match('/^\d{4}-\d{2}$/', $month) === 1) {
            return Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        }

        return now('America/Mexico_City')->startOfMonth();
    }

    private function accountForStatusLetter(
        ImportedResidentAccount $account,
        ?Unit $unit,
        float $monthlyFee,
        Carbon $cutoffPeriod
    ): ImportedResidentAccount {
        $rows = $this->residentAccountStatementRows($account, $unit, $monthlyFee);

        if ($rows === []) {
            return $this->replicateImportedAccountForLetter(
                $account,
                (float) $account->total_debt,
                $account->raw_payload ?? []
            );
        }

        $profileId = (int) $account->condominium_profile_id;
        $receipts = $this->residentReceiptsForUnit($unit, $profileId);

        if ($this->isTotalOnlyStatement($rows) && $receipts->isNotEmpty()) {
            $dueReceipts = $receipts
                ->filter(fn (ResidentReceipt $receipt): bool => $this->residentReceiptIsDueAsOf($receipt, $cutoffPeriod))
                ->values();
            $totalDebt = (float) $dueReceipts->sum(
                fn (ResidentReceipt $receipt): float => max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0)
            );
            $rawPayload = $this->nonTotalDebtRawPayload($account->raw_payload ?? []);

            foreach ($dueReceipts as $receipt) {
                $pendingAmount = max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0);

                if ($pendingAmount <= 0 && (float) $receipt->amount_due <= 0 && (float) $receipt->amount_paid <= 0) {
                    continue;
                }

                $rawPayload[sprintf('%04d-%02d', (int) $receipt->period_year, (int) $receipt->period_month)] = $this->formatDebtPayloadAmount($pendingAmount);
            }

            $rawPayload['TOTAL ADEUDO'] = $this->formatDebtPayloadAmount($totalDebt);

            return $this->replicateImportedAccountForLetter($account, $totalDebt, $rawPayload);
        }

        $rows = $this->statementRowsWithLoadedReceiptState($rows, $unit, $profileId);
        $dueRows = collect($rows)
            ->filter(fn (array $row): bool => $this->statementRowIsDueAsOf($row, $cutoffPeriod))
            ->values();
        $totalDebt = (float) $dueRows->sum(fn (array $row): float => $this->statementRowPendingAmount($row));
        $rawPayload = $this->letterRawPayloadForStatementRows($account, $rows, $dueRows, $totalDebt);

        return $this->replicateImportedAccountForLetter($account, $totalDebt, $rawPayload);
    }

    private function letterRawPayloadForStatementRows(
        ImportedResidentAccount $account,
        array $rows,
        Collection $dueRows,
        float $totalDebt
    ): array {
        $statementKeys = collect($rows)
            ->pluck('payload_key')
            ->filter(fn (mixed $key): bool => filled($key))
            ->mapWithKeys(fn (mixed $key): array => [(string) $key => true]);
        $dueRowsByPayloadKey = $dueRows
            ->filter(fn (array $row): bool => filled($row['payload_key'] ?? null))
            ->keyBy(fn (array $row): string => (string) $row['payload_key']);
        $rawPayload = [];

        foreach (($account->raw_payload ?? []) as $header => $value) {
            $payloadKey = (string) $header;

            if ($this->isTotalDebtPayloadHeader($payloadKey)) {
                continue;
            }

            if ($statementKeys->has($payloadKey)) {
                $row = $dueRowsByPayloadKey->get($payloadKey);

                if (! $row) {
                    continue;
                }

                $pendingAmount = $this->statementRowPendingAmount($row);
                $isAnnualTablePeriod = filled($row['period_year'] ?? null);

                if ($pendingAmount <= 0 && ! $isAnnualTablePeriod) {
                    continue;
                }

                $filteredPayloadKey = filled($row['period_year'] ?? null) && filled($row['period_month'] ?? null)
                    ? sprintf('%04d-%02d', (int) $row['period_year'], (int) $row['period_month'])
                    : $payloadKey;
                $rawPayload[$filteredPayloadKey] = $this->formatDebtPayloadAmount($pendingAmount);

                continue;
            }

            $rawPayload[$payloadKey] = $value;
        }

        foreach ($dueRows as $row) {
            if (! (bool) ($row['generated'] ?? false) || blank($row['period_year'] ?? null) || blank($row['period_month'] ?? null)) {
                continue;
            }

            $pendingAmount = $this->statementRowPendingAmount($row);

            if ($pendingAmount <= 0 && (float) ($row['exigible_raw'] ?? 0) <= 0 && (float) ($row['paid_raw'] ?? 0) <= 0) {
                continue;
            }

            $rawPayload[sprintf('%04d-%02d', (int) $row['period_year'], (int) $row['period_month'])] = $this->formatDebtPayloadAmount($pendingAmount);
        }

        $rawPayload['TOTAL ADEUDO'] = $this->formatDebtPayloadAmount($totalDebt);

        return $rawPayload;
    }

    private function nonTotalDebtRawPayload(array $rawPayload): array
    {
        return collect($rawPayload)
            ->reject(fn (mixed $value, string $header): bool => $this->isTotalDebtPayloadHeader($header))
            ->all();
    }

    private function isTotalDebtPayloadHeader(string $header): bool
    {
        $normalizedHeader = $this->normalizePayloadHeader($header);

        return collect($this->totalDebtPayloadAliases())
            ->contains(fn (string $needle): bool => str_contains($normalizedHeader, $this->normalizePayloadHeader($needle)));
    }

    private function formatDebtPayloadAmount(float $amount): string
    {
        return number_format(max($amount, 0), 2, '.', '');
    }

    private function replicateImportedAccountForLetter(ImportedResidentAccount $account, float $totalDebt, array $rawPayload): ImportedResidentAccount
    {
        $letterAccount = $account->replicate();
        $letterAccount->setAttribute($account->getKeyName(), $account->getKey());
        $letterAccount->forceFill([
            'total_debt' => $totalDebt,
            'status' => $totalDebt > 0 ? 'adeudo' : 'no_adeudo',
            'raw_payload' => $rawPayload,
        ]);
        $letterAccount->exists = $account->exists;
        $letterAccount->setRelations($account->getRelations());

        return $letterAccount;
    }

    private function importedAccountEmail(ImportedResidentAccount $account, ?Unit $unit = null): string
    {
        $email = collect($account->raw_payload ?? [])
            ->first(function (mixed $value, string $key): bool {
                $normalizedKey = $this->normalizePayloadHeader($key);
                $isTenantField = str_contains($normalizedKey, 'INQUILINO');

                return filled($value)
                    && ! $isTenantField
                    && (str_contains($normalizedKey, 'CORREO') || str_contains($normalizedKey, 'EMAIL'));
            });

        return filled($email) ? (string) $email : ($unit?->owner_email ?: 'Sin correo vinculado');
    }

    private function importedAccountMatchesQuery(ImportedResidentAccount $account, string $query): bool
    {
        $needle = mb_strtolower(trim($query), 'UTF-8');

        if ($needle === '') {
            return true;
        }

        $values = collect([
            $account->unit_number,
            $account->tower,
            $account->sub_tower,
            $account->owner_name,
            $account->observations,
            ...array_values($account->raw_payload ?? []),
        ]);

        return $values->contains(function (mixed $value) use ($needle): bool {
            return filled($value)
                && str_contains(mb_strtolower((string) $value, 'UTF-8'), $needle);
        });
    }

    private function billingLetterTemplatePath(CondominiumProfile $profile, string $letterStatus): ?string
    {
        $storedPath = $letterStatus === 'adeudo'
            ? $profile->debt_letter_template_path
            : $profile->no_debt_letter_template_path;

        if ($storedPath && Storage::disk('documents')->exists($storedPath)) {
            return $storedPath;
        }

        $defaultPath = base_path(
            $letterStatus === 'adeudo'
                ? 'resources/docx/billing/carta-adeudo.docx'
                : 'resources/docx/billing/carta-no-adeudo.docx'
        );

        return is_file($defaultPath) ? $defaultPath : null;
    }

    private function billingLetterTemplateFullPath(?string $templatePath): ?string
    {
        if (! $templatePath) {
            return null;
        }

        if (! str_starts_with($templatePath, DIRECTORY_SEPARATOR) && Storage::disk('documents')->exists($templatePath)) {
            return Storage::disk('documents')->path($templatePath);
        }

        return is_file($templatePath) ? $templatePath : null;
    }

    private function selectedExcelDetailLines(ImportedResidentAccount $account, Carbon $period): array
    {
        $periodKeys = collect([
            $period->format('Y-m'),
            $period->format('Y-n'),
            $period->format('m/Y'),
            $period->format('n/Y'),
            $period->format('Y'),
        ])->map(fn (string $key): string => $this->normalizePayloadHeader($key))->all();

        return collect($account->raw_payload ?? [])
            ->filter(fn (mixed $value): bool => filled($value))
            ->filter(function (mixed $value, string $key) use ($periodKeys): bool {
                $normalizedKey = $this->normalizePayloadHeader($key);

                return in_array($normalizedKey, $periodKeys, true)
                    || str_contains($normalizedKey, 'ADEUDO')
                    || str_contains($normalizedKey, 'SALDO')
                    || str_contains($normalizedKey, 'ESTATUS')
                    || str_contains($normalizedKey, 'OBSERVACIONES');
            })
            ->map(fn (mixed $value, string $key): string => $key.': '.$value)
            ->take(12)
            ->values()
            ->all();
    }

    private function validateImportedAccountPayload(Request $request, ?ImportedResidentAccount $account = null): array
    {
        $validated = $request->validate([
            'payload' => [$account ? 'sometimes' : 'required_without:columns', 'array'],
            'payload.*' => ['nullable', 'string', 'max:5000'],
            'columns' => ['nullable', 'array'],
            'columns.*.key' => ['nullable', 'string', 'max:255'],
            'columns.*.value' => ['nullable', 'string', 'max:5000'],
            'custom_letter_text' => ['nullable', 'string', 'max:20000'],
            'period_year' => ['nullable', 'integer', 'between:2017,2100', 'required_with:period_month,period_amount'],
            'period_month' => ['nullable', 'integer', 'between:1,12', 'required_with:period_year,period_amount'],
            'period_amount' => ['nullable', 'numeric', 'min:0', 'required_with:period_year,period_month'],
            'period_closes_year' => ['nullable', 'boolean'],
        ]);

        $profile = $this->profile();
        $usingColumnsEditor = filled($validated['columns'] ?? null);
        $incomingPayloadSource = $usingColumnsEditor
            ? collect($validated['columns'])->mapWithKeys(function (array $column): array {
                $key = trim((string) ($column['key'] ?? ''));

                if ($key === '') {
                    return [];
                }

                return [$key => trim((string) ($column['value'] ?? ''))];
            })
            : collect($validated['payload'] ?? ($account?->raw_payload ?? []))
                ->mapWithKeys(fn ($value, string|int $key): array => [trim((string) $key) => trim((string) $value)]);
        $incomingPayload = $incomingPayloadSource->all();
        $baseHeaders = $usingColumnsEditor
            ? array_keys($incomingPayload)
            : ($account?->raw_payload
                ? array_keys($account->raw_payload)
                : BillingBaseSchema::headersForProfile($profile));
        $headers = collect($baseHeaders)
            ->merge(collect($incomingPayload)->keys()->filter(
                fn (string $key): bool => filled($incomingPayload[$key] ?? null) || in_array($key, $baseHeaders, true)
            ))
            ->unique()
            ->values()
            ->all();
        $payload = [];

        foreach ($headers as $header) {
            $payload[$header] = trim((string) ($incomingPayload[$header] ?? ''));
        }

        $unitKey = $this->findPayloadHeader($payload, $this->residentPayloadAliases('unit_number')) ?? 'DEPT';
        $nameKey = $this->findPayloadHeader($payload, $this->residentPayloadAliases('owner_name'), ['INQUILINO'])
            ?? $this->findPayloadHeader($payload, ['CONDOMINIO'])
            ?? 'Nombre';
        $towerKey = $this->findPayloadHeader($payload, $this->residentPayloadAliases('tower')) ?? 'Torre';
        $subTowerKey = $this->findPayloadHeader($payload, $this->residentPayloadAliases('sub_tower')) ?? 'Sub Torre';
        $totalDebtKey = $this->findPayloadHeader($payload, $this->totalDebtPayloadAliases()) ?? 'TOTAL ADEUDO';

        $unitNumber = trim((string) ($payload[$unitKey] ?? ''));
        $ownerName = trim((string) ($payload[$nameKey] ?? ''));

        if ($unitNumber === '') {
            throw ValidationException::withMessages([
                "payload.{$unitKey}" => 'La unidad o departamento es obligatorio para guardar el renglón.',
            ]);
        }

        if ($ownerName === '') {
            throw ValidationException::withMessages([
                "payload.{$nameKey}" => 'El nombre del residente es obligatorio para guardar el renglón.',
            ]);
        }

        $payload[$unitKey] = $unitNumber;
        $payload[$nameKey] = $ownerName;
        $payload[$towerKey] = trim((string) ($payload[$towerKey] ?? ''));
        $payload[$subTowerKey] = trim((string) ($payload[$subTowerKey] ?? ''));
        $payload[$totalDebtKey] = (string) $this->moneyValue($payload[$totalDebtKey] ?? 0);

        if (
            filled($validated['period_year'] ?? null)
            || filled($validated['period_month'] ?? null)
            || filled($validated['period_amount'] ?? null)
        ) {
            $periodKey = sprintf('%d-%02d', (int) $validated['period_year'], (int) $validated['period_month']);
            $periodAmount = $this->moneyValue($validated['period_amount']);
            $previousPeriodAmount = $this->moneyValue($payload[$periodKey] ?? 0);

            if (! array_key_exists($periodKey, $payload)) {
                $payload = $this->insertPayloadBeforeHeader($payload, $periodKey, '', $totalDebtKey);
            }

            $payload[$periodKey] = (string) $periodAmount;

            if ($request->boolean('period_closes_year') || (int) $validated['period_month'] === 12) {
                $yearKey = (string) (int) $validated['period_year'];
                $statusKey = $this->findPayloadHeader($payload, ['ESTATUS']);

                if (! array_key_exists($yearKey, $payload)) {
                    $payload = $this->insertPayloadBeforeHeader($payload, $yearKey, '', $statusKey ?: $totalDebtKey);
                }

                $payload[$yearKey] = (string) $periodAmount;
            }

            $payload[$totalDebtKey] = (string) max(
                0,
                $this->moneyValue($payload[$totalDebtKey]) - $previousPeriodAmount + $periodAmount
            );
        }

        $yearStatuses = collect($payload)
            ->filter(fn ($value, string $key): bool => preg_match('/^20\d{2}$/', $key) === 1 && filled($value))
            ->all();
        $observations = collect($payload)
            ->filter(fn ($value, string $key): bool => str_contains($key, 'OBSERVACIONES') && filled($value))
            ->implode(' ');

        return [
            'unit_number' => $payload[$unitKey],
            'tower' => $payload[$towerKey],
            'sub_tower' => $payload[$subTowerKey] ?: null,
            'owner_name' => $payload[$nameKey],
            'total_debt' => $this->moneyValue($payload[$totalDebtKey]),
            'year_statuses' => $yearStatuses,
            'raw_payload' => $payload,
            'observations' => $observations ?: null,
            'custom_letter_text' => trim((string) ($validated['custom_letter_text'] ?? '')) ?: null,
        ];
    }

    private function findPayloadHeader(array $payload, array $needles, array $excludeNeedles = []): ?string
    {
        foreach ([true, false] as $requireValue) {
            foreach ($payload as $header => $value) {
                if ($requireValue && blank($value)) {
                    continue;
                }

                $normalizedHeader = $this->normalizePayloadHeader((string) $header);
                $excluded = collect($excludeNeedles)
                    ->contains(fn (string $needle): bool => str_contains($normalizedHeader, $this->normalizePayloadHeader($needle)));

                if ($excluded) {
                    continue;
                }

                foreach ($needles as $needle) {
                    if (str_contains($normalizedHeader, $this->normalizePayloadHeader($needle))) {
                        return (string) $header;
                    }
                }
            }
        }

        return null;
    }

    private function insertPayloadBeforeHeader(array $payload, string $newHeader, string $newValue, string $beforeHeader): array
    {
        $updated = [];
        $inserted = false;

        foreach ($payload as $header => $value) {
            if (! $inserted && $header === $beforeHeader) {
                $updated[$newHeader] = $newValue;
                $inserted = true;
            }

            $updated[$header] = $value;
        }

        if (! $inserted) {
            $updated[$newHeader] = $newValue;
        }

        return $updated;
    }

    private function normalizePayloadHeader(string $header): string
    {
        return preg_replace('/\s+/', ' ', Str::ascii(mb_strtoupper(trim($header), 'UTF-8'))) ?: '';
    }

    private function residentPayloadAliases(string $field): array
    {
        return match ($field) {
            'tower' => ['TORRE'],
            'sub_tower' => ['SUB TORRE', 'SUBTORRE', 'SUB-TORRE'],
            'unit_number' => ['DEPT', 'DEPTO', 'DEPARTAMENTO', 'UNIDAD'],
            'owner_name' => ['NOMBRE DUENO', 'NOMBRE DUEÑO', 'NOMBRE PROPIETARIO', 'PROPIETARIO', 'CONDOMINO', 'CONDÓMINO', 'NOMBRE', 'N O M B R E', 'RESIDENTE'],
            'owner_email' => ['CORREO ELECTRONICO DUENO', 'CORREO ELECTRÓNICO DUEÑO', 'CORREO DUENO', 'CORREO DUEÑO', 'CORREO PROPIETARIO', 'EMAIL PROPIETARIO', 'CORREO ELECTRONICO', 'CORREO ELECTRÓNICO', 'CORREO', 'EMAIL', 'E-MAIL', 'MAIL'],
            'owner_phone_primary' => ['TELEFONO 1 DUENO', 'TELÉFONO 1 DUEÑO', 'TELEFONO DUENO 1', 'TELÉFONO DUEÑO 1', 'TELEFONO PROPIETARIO 1', 'TELEFONO 1', 'TELÉFONO 1', 'TEL 1', 'TELEFONO', 'TELÉFONO', 'TEL'],
            'owner_phone_secondary' => ['TELEFONO 2 DUENO', 'TELÉFONO 2 DUEÑO', 'TELEFONO DUENO 2', 'TELÉFONO DUEÑO 2', 'TELEFONO PROPIETARIO 2', 'TELEFONO 2', 'TELÉFONO 2', 'TEL 2'],
            'tenant_name' => ['NOMBRE INQUILINO', 'NOMBRE ARRENDATARIO', 'ARRENDATARIO', 'POSEEDOR'],
            'tenant_email' => ['CORREO ELECTRONICO INQUILINO', 'CORREO ELECTRÓNICO INQUILINO', 'CORREO INQUILINO', 'EMAIL INQUILINO', 'E-MAIL INQUILINO'],
            'tenant_phone_primary' => ['TELEFONO 1 INQUILINO', 'TELÉFONO 1 INQUILINO', 'TELEFONO INQUILINO 1', 'TEL INQUILINO 1'],
            'tenant_phone_secondary' => ['TELEFONO 2 INQUILINO', 'TELÉFONO 2 INQUILINO', 'TELEFONO INQUILINO 2', 'TEL INQUILINO 2'],
            'parking_assignment' => ['CAJON DE ESTACIONAMIENTO', 'CAJÓN DE ESTACIONAMIENTO', 'CAJON ESTACIONAMIENTO', 'CAJÓN ESTACIONAMIENTO', 'CAJON DE ESTACIONAMENITO', 'CAJON ESTACIONAMENITO', 'ESTACIONAMIENTO'],
            'roof_garden' => ['ROOF GARDEN', 'ROOF'],
            'vehicle_tag' => ['TAG VEHICULO', 'TAG VEHÍCULO', 'TAG VEHICULAR', 'TAG AUTO'],
            'pedestrian_tag' => ['TAG PEATONAL', 'TAG PEATON'],
            'storage_assignment' => ['BODEGA'],
            'pet' => ['MASCOTA', 'MASCOTAS'],
            default => [],
        };
    }

    private function totalDebtPayloadAliases(): array
    {
        return ['TOTAL ADEUDO', 'ADEUDO TOTAL', 'ADEUDO FINAL', 'SALDO FINAL', 'SALDO'];
    }

    private function manualBillingBaseImport(CondominiumProfile $profile): BillingBaseImport
    {
        return BillingBaseImport::query()->firstOrCreate([
            'condominium_profile_id' => $profile->id,
            'original_name' => 'Base creada desde Boleo',
            'status' => 'manual',
        ], [
            'stored_path' => '',
            'imported_rows' => 0,
            'imported_at' => now(),
        ]);
    }

    private function matchUnitForImportedAccount(string $unitNumber, string $tower, string $ownerName, CondominiumProfile $profile): ?Unit
    {
        return Unit::query()
            ->where('condominium_profile_id', $profile->id)
            ->where('unit_number', $unitNumber)
            ->when($tower !== '', fn ($query) => $query->where('tower', $tower))
            ->first();
    }

    private function syncUnitFromImportedAccountData(array $data, CondominiumProfile $profile): Unit
    {
        $unit = $this->matchUnitForImportedAccount($data['unit_number'], $data['tower'], $data['owner_name'], $profile);
        $payloadValue = function (array $needles, array $excludeNeedles = []) use ($data): ?string {
            return collect($data['raw_payload'])
                ->first(function (mixed $value, string $key) use ($needles, $excludeNeedles): bool {
                    if (blank($value)) {
                        return false;
                    }

                    $normalizedHeader = $this->normalizePayloadHeader($key);
                    $excluded = collect($excludeNeedles)
                        ->contains(fn (string $needle): bool => str_contains($normalizedHeader, $this->normalizePayloadHeader($needle)));

                    if ($excluded) {
                        return false;
                    }

                    return collect($needles)
                        ->contains(fn (string $needle): bool => str_contains($normalizedHeader, $this->normalizePayloadHeader($needle)));
                });
        };
        $email = $payloadValue($this->residentPayloadAliases('owner_email'), ['INQUILINO']);
        $currentFee = $unit ? (float) $unit->fee : 0.0;
        $parkingAssignment = $payloadValue($this->residentPayloadAliases('parking_assignment')) ?: $unit?->parking_assignment ?: '';
        $storageAssignment = $payloadValue($this->residentPayloadAliases('storage_assignment')) ?: $unit?->storage_assignment ?: '';
        $parkingSpots = (int) ($unit?->parking_spots ?? 0);
        $storageRooms = (int) ($unit?->storage_rooms ?? 0);
        $values = [
            'condominium_profile_id' => $profile->id,
            'tower' => $data['tower'],
            'sub_tower' => $data['sub_tower'] ?: $unit?->sub_tower ?: '',
            'unit_type' => $unit?->unit_type ?: 'Departamento',
            'owner_name' => $data['owner_name'],
            'owner_email' => $email ?: $unit?->owner_email,
            'owner_phone_primary' => $payloadValue($this->residentPayloadAliases('owner_phone_primary'), ['INQUILINO']) ?: $unit?->owner_phone_primary ?: '',
            'owner_phone_secondary' => $payloadValue($this->residentPayloadAliases('owner_phone_secondary'), ['INQUILINO']) ?: $unit?->owner_phone_secondary ?: '',
            'tenant_name' => $payloadValue($this->residentPayloadAliases('tenant_name')) ?: $unit?->tenant_name ?: '',
            'tenant_email' => $payloadValue($this->residentPayloadAliases('tenant_email')) ?: $unit?->tenant_email ?: '',
            'tenant_phone_primary' => $payloadValue($this->residentPayloadAliases('tenant_phone_primary')) ?: $unit?->tenant_phone_primary ?: '',
            'tenant_phone_secondary' => $payloadValue($this->residentPayloadAliases('tenant_phone_secondary')) ?: $unit?->tenant_phone_secondary ?: '',
            'ordinary_fee' => $unit ? (float) $unit->ordinary_fee : 0,
            'indiviso_percentage' => $unit ? (float) $unit->indiviso_percentage : 0,
            'extraordinary_fee' => $unit ? (float) $unit->extraordinary_fee : 0,
            'parking_rent' => $unit ? (float) $unit->parking_rent : 0,
            'storage_rent' => $unit ? (float) $unit->storage_rent : 0,
            'parking_spots' => max($parkingSpots, $parkingAssignment !== '' ? 1 : 0),
            'parking_assignment' => $parkingAssignment,
            'roof_garden' => $payloadValue($this->residentPayloadAliases('roof_garden')) ?: $unit?->roof_garden ?: '',
            'vehicle_tag' => $payloadValue($this->residentPayloadAliases('vehicle_tag')) ?: $unit?->vehicle_tag ?: '',
            'pedestrian_tag' => $payloadValue($this->residentPayloadAliases('pedestrian_tag')) ?: $unit?->pedestrian_tag ?: '',
            'storage_rooms' => max($storageRooms, $storageAssignment !== '' ? 1 : 0),
            'storage_assignment' => $storageAssignment,
            'pet' => $payloadValue($this->residentPayloadAliases('pet')) ?: $unit?->pet ?: '',
            'clothesline_cages' => $unit?->clothesline_cages ?? 0,
            'fee' => $currentFee,
            'status' => $data['total_debt'] > 0 ? 'Atrasado' : 'Pagado',
        ];

        if ($unit) {
            $unit->update($values);

            return $unit;
        }

        return Unit::query()->create([
            'unit_number' => $data['unit_number'],
            ...$values,
        ]);
    }

    private function syncImportedAccountTotalDebtPayload(ImportedResidentAccount $account, float $totalDebt): array
    {
        $payload = $account->raw_payload ?? [];
        $totalDebtKey = $this->findPayloadHeader($payload, $this->totalDebtPayloadAliases()) ?? 'TOTAL ADEUDO';
        $payload[$totalDebtKey] = (string) $totalDebt;

        return $payload;
    }

    private function profileForPeriodReceiptRequest(Request $request, Unit $unit): CondominiumProfile
    {
        $requestedProfileId = $request->integer('condominium_profile_id');

        if ($requestedProfileId <= 0) {
            return $this->profileForUnit($unit);
        }

        $profile = CondominiumProfile::query()->findOrFail($requestedProfileId);
        $unitBelongsToProfile = blank($unit->condominium_profile_id)
            || (int) $unit->condominium_profile_id === (int) $profile->id;
        $importedAccountMatchesProfile = ImportedResidentAccount::query()
            ->where('condominium_profile_id', $profile->id)
            ->where(function ($query) use ($unit): void {
                $query->where('unit_id', $unit->id)
                    ->orWhere(function ($unitQuery) use ($unit): void {
                        $unitQuery->where('unit_number', $unit->unit_number)
                            ->where(function ($towerQuery) use ($unit): void {
                                $towerQuery->whereNull('tower')
                                    ->orWhere('tower', '')
                                    ->orWhere('tower', $unit->tower);
                            });
                    });
            })
            ->exists();

        abort_unless($unitBelongsToProfile || $importedAccountMatchesProfile, 404);

        $request->session()->put('settings_condominium_profile_id', $profile->id);

        return $profile;
    }

    private function adjustImportedAccountDebtForUnit(Unit $unit, float $amountDelta, ?CondominiumProfile $profile = null): void
    {
        $profile ??= $this->profile();
        $activeBaseImport = $this->activeBillingBaseImport($profile);
        $importedAccount = $this->findImportedAccountForUnit(
            ImportedResidentAccount::query()
                ->where('condominium_profile_id', $profile->id)
                ->when($activeBaseImport, fn ($query) => $query->where('billing_base_import_id', $activeBaseImport->id))
                ->get(),
            $unit
        );

        if (! $importedAccount) {
            return;
        }

        $this->adjustImportedAccountDebt($importedAccount, $amountDelta);
    }

    private function adjustImportedAccountDebt(ImportedResidentAccount $importedAccount, float $amountDelta): void
    {
        $newDebt = max(0, (float) $importedAccount->total_debt + $amountDelta);
        $rawPayload = $this->syncImportedAccountTotalDebtPayload($importedAccount, $newDebt);

        $importedAccount->update([
            'total_debt' => $newDebt,
            'status' => $newDebt > 0 ? 'adeudo' : 'no_adeudo',
            'raw_payload' => $rawPayload,
        ]);
    }

    private function moneyValue(mixed $value): float
    {
        return (float) str_replace([',', '$', ' '], '', (string) $value);
    }

    private function validateResidentReceipt(Request $request): array
    {
        return $request->validate([
            'unit_id' => ['required', 'integer', 'exists:units,id'],
            'period_year' => ['required', 'integer', 'between:2017,2100'],
            'period_month' => ['required', 'integer', 'between:1,12'],
            'amount_due' => ['required', 'numeric', 'min:0.01'],
            'amount_paid' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
    }

    private function condominiumReceiptPeriodsFromRequest(Request $request): Collection
    {
        if ($request->has('periods')) {
            $data = $request->validate([
                'periods' => ['required', 'array', 'min:1'],
                'periods.*.period' => ['required', 'date_format:Y-m'],
                'periods.*.amount_due' => ['required', 'numeric', 'min:0.01'],
            ]);

            return collect($data['periods'])
                ->map(fn (array $period): array => $this->condominiumReceiptPeriodPayload(
                    (string) $period['period'],
                    (float) $period['amount_due']
                ))
                ->unique(fn (array $period): string => $period['period_year'].'-'.$period['period_month'])
                ->sortBy(fn (array $period): string => sprintf('%04d-%02d', $period['period_year'], $period['period_month']))
                ->values();
        }

        $receiptMode = $request->input('receipt_mode', 'single');

        $data = $request->validate([
            'receipt_mode' => ['nullable', Rule::in(['single', 'range'])],
            'period' => [
                Rule::requiredIf(fn () => $receiptMode === 'single'),
                'nullable',
                'date_format:Y-m',
            ],
            'start_period' => [
                Rule::requiredIf(fn () => $receiptMode === 'range'),
                'nullable',
                'date_format:Y-m',
            ],
            'end_period' => [
                Rule::requiredIf(fn () => $receiptMode === 'range'),
                'nullable',
                'date_format:Y-m',
            ],
            'condominium_amount_due' => ['required', 'numeric', 'min:0.01'],
        ]);

        $amountDue = (float) $data['condominium_amount_due'];

        if ($receiptMode === 'single') {
            return collect([
                $this->condominiumReceiptPeriodPayload((string) $data['period'], $amountDue),
            ]);
        }

        $startPeriod = Carbon::createFromFormat('Y-m-d', $data['start_period'].'-01')->startOfMonth();
        $endPeriod = Carbon::createFromFormat('Y-m-d', $data['end_period'].'-01')->startOfMonth();

        if ($startPeriod->greaterThan($endPeriod)) {
            throw ValidationException::withMessages([
                'end_period' => 'El periodo final no puede ser anterior al periodo inicial.',
            ]);
        }

        $periods = collect();

        for ($period = $startPeriod->copy(); $period->lte($endPeriod); $period->addMonth()) {
            $periods->push([
                'period_year' => (int) $period->year,
                'period_month' => (int) $period->month,
                'amount_due' => $amountDue,
            ]);
        }

        return $periods;
    }

    private function condominiumReceiptDeletePeriodsFromRequest(Request $request): Collection
    {
        if ($request->has('periods')) {
            $data = $request->validate([
                'periods' => ['required', 'array', 'min:1'],
                'periods.*' => ['required', 'date_format:Y-m'],
            ]);

            return collect($data['periods'])
                ->map(fn (string $period): array => $this->condominiumReceiptPeriodPayload($period, 0))
                ->unique(fn (array $period): string => $period['period_year'].'-'.$period['period_month'])
                ->sortBy(fn (array $period): string => sprintf('%04d-%02d', $period['period_year'], $period['period_month']))
                ->values();
        }

        $deleteMode = $request->input('delete_mode', 'single');
        $data = $request->validate([
            'delete_mode' => ['nullable', Rule::in(['single', 'range'])],
            'period' => [
                Rule::requiredIf(fn (): bool => $deleteMode === 'single'),
                'nullable',
                'date_format:Y-m',
            ],
            'start_period' => [
                Rule::requiredIf(fn (): bool => $deleteMode === 'range'),
                'nullable',
                'date_format:Y-m',
            ],
            'end_period' => [
                Rule::requiredIf(fn (): bool => $deleteMode === 'range'),
                'nullable',
                'date_format:Y-m',
            ],
        ]);

        if (($data['delete_mode'] ?? 'single') === 'single') {
            return collect([
                $this->condominiumReceiptPeriodPayload((string) $data['period'], 0),
            ]);
        }

        $startPeriod = Carbon::createFromFormat('Y-m-d', $data['start_period'].'-01')->startOfMonth();
        $endPeriod = Carbon::createFromFormat('Y-m-d', $data['end_period'].'-01')->startOfMonth();

        if ($startPeriod->greaterThan($endPeriod)) {
            throw ValidationException::withMessages([
                'end_period' => 'El periodo final no puede ser anterior al periodo inicial.',
            ]);
        }

        $periods = collect();

        for ($period = $startPeriod->copy(); $period->lte($endPeriod); $period->addMonth()) {
            $periods->push([
                'period_year' => (int) $period->year,
                'period_month' => (int) $period->month,
                'amount_due' => 0,
            ]);
        }

        return $periods;
    }

    private function condominiumReceiptPeriodPayload(string $period, float $amountDue): array
    {
        $date = Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfMonth();

        return [
            'period_year' => (int) $date->year,
            'period_month' => (int) $date->month,
            'amount_due' => $amountDue,
        ];
    }

    private function residentAccountStatementRows(?ImportedResidentAccount $account, ?Unit $unit = null, float $monthlyFee = 0): array
    {
        $rows = ResidentAccountStatement::rows($account, $monthlyFee);

        if ($rows === []) {
            return [];
        }

        if (! $unit || ! $account) {
            return array_map(fn (array $row): array => [
                ...$row,
                'imported_payment_paid_raw' => 0,
                'imported_payment_ids' => [],
            ], $rows);
        }

        $unit->loadMissing('payments');
        $paymentsByConcept = $unit->payments
            ->filter(fn (Payment $payment): bool => blank($payment->resident_receipt_id))
            ->groupBy(fn (Payment $payment): string => (string) $payment->concept);

        return array_map(function (array $row) use ($paymentsByConcept): array {
            $row['imported_payment_paid_raw'] = 0;
            $row['imported_payment_ids'] = [];

            if (filled($row['period_month'] ?? null)) {
                return $row;
            }

            $concept = (string) ($row['name'] ?? '');

            if ($concept === '') {
                return $row;
            }

            $payments = $paymentsByConcept->get($concept, collect());
            $appliedAmount = (float) $payments->sum('amount');

            if ($appliedAmount <= 0) {
                return $row;
            }

            $originalDebt = max((float) ($row['debt_raw'] ?? 0), 0);
            $originalPaid = max((float) ($row['paid_raw'] ?? 0), 0);
            $exigible = max((float) ($row['exigible_raw'] ?? 0), $originalDebt + $originalPaid);
            $paid = min($originalPaid + $appliedAmount, $exigible);
            $debt = max($originalDebt - $appliedAmount, 0);
            $status = $debt <= 0
                ? 'PAGADO'
                : ($paid > 0 ? 'PARCIAL' : 'PENDIENTE');

            $row['status'] = $status;
            $row['status_key'] = Str::lower($status);
            $row['paid_raw'] = $paid;
            $row['debt_raw'] = $debt;
            $row['paid'] = '$'.number_format($paid, 2);
            $row['debt'] = $debt > 0 ? '$'.number_format($debt, 2) : '-';
            $row['imported_payment_paid_raw'] = $appliedAmount;
            $row['imported_payment_ids'] = $payments->pluck('id')->values()->all();

            return $row;
        }, $rows);
    }

    private function selectedStatementRowsPaymentContext(Request $request, array $data): array
    {
        $unit = Unit::query()->with('payments')->findOrFail($data['unit']);
        $profile = $this->profileForPeriodReceiptRequest($request, $unit);
        $account = ImportedResidentAccount::query()
            ->where('condominium_profile_id', $profile->id)
            ->findOrFail($data['account']);

        abort_unless($this->importedAccountBelongsToUnit($account, $unit), 404);

        $selectedKeys = array_flip($data['selected_rows']);
        $summary = $this->billingSnapshot($unit, $profile);
        $rows = $this->residentAccountStatementRows($account, $unit, (float) ($summary['fee_amount'] ?? 0));
        $receipts = ResidentReceipt::query()
            ->where('condominium_profile_id', $profile->id)
            ->where('unit_id', $unit->id)
            ->get();
        $rows = $this->statementRowsWithReceiptState($rows, $receipts);
        $items = collect($rows)
            ->map(function (array $row): array {
                $pendingAmount = $this->statementRowPendingAmount($row);

                return [
                    ...$row,
                    'selection_key' => $this->statementRowSelectionKey($row),
                    'pending_amount' => $pendingAmount,
                    'label' => (string) ($row['name'] ?? 'Registro sin nombre'),
                    'amount' => '$'.number_format($pendingAmount, 2),
                ];
            })
            ->filter(fn (array $row): bool => isset($selectedKeys[$row['selection_key']]) && (float) $row['pending_amount'] > 0)
            ->values();

        return [
            'unit' => $unit,
            'profile' => $profile,
            'account' => $account,
            'receipt_year' => (int) ($data['receipt_year'] ?? now()->year),
            'items' => $items,
            'selected_values' => $items->pluck('selection_key')->all(),
            'pending_amount' => (float) $items->sum('pending_amount'),
            'back_url' => $this->importedStatementPaymentBackUrl($request, $unit, $account, (int) ($data['receipt_year'] ?? now()->year)),
        ];
    }

    private function selectedStatementRowsUnapplyContext(Request $request, array $data): array
    {
        $unit = Unit::query()->with('payments')->findOrFail($data['unit']);
        $profile = $this->profileForPeriodReceiptRequest($request, $unit);
        $account = ImportedResidentAccount::query()
            ->where('condominium_profile_id', $profile->id)
            ->findOrFail($data['account']);

        abort_unless($this->importedAccountBelongsToUnit($account, $unit), 404);

        $selectedKeys = array_flip($data['selected_rows']);
        $summary = $this->billingSnapshot($unit, $profile);
        $rows = $this->residentAccountStatementRows($account, $unit, (float) ($summary['fee_amount'] ?? 0));
        $receipts = ResidentReceipt::query()
            ->where('condominium_profile_id', $profile->id)
            ->where('unit_id', $unit->id)
            ->get();
        $rows = $this->statementRowsWithReceiptState($rows, $receipts);
        $items = collect($rows)
            ->map(function (array $row): array {
                return [
                    ...$row,
                    'selection_key' => $this->statementRowSelectionKey($row),
                    'unapply_amount' => $this->statementRowUnapplyAmount($row),
                ];
            })
            ->filter(fn (array $row): bool => isset($selectedKeys[$row['selection_key']]) && (float) $row['unapply_amount'] > 0)
            ->values();

        return [
            'unit' => $unit,
            'profile' => $profile,
            'account' => $account,
            'items' => $items,
            'unapply_amount' => (float) $items->sum('unapply_amount'),
            'back_url' => $this->importedStatementPaymentBackUrl($request, $unit, $account, (int) ($data['receipt_year'] ?? now()->year)),
        ];
    }

    private function selectedResidentReceiptsPaymentContext(Request $request, array $data): array
    {
        $receipts = ResidentReceipt::query()
            ->with('unit')
            ->whereKey($data['receipt_ids'])
            ->orderBy('period_year')
            ->orderBy('period_month')
            ->get();

        abort_unless($receipts->isNotEmpty(), 404);
        abort_unless($receipts->pluck('condominium_profile_id')->unique()->count() === 1, 404);
        abort_unless($receipts->pluck('unit_id')->unique()->count() === 1, 404);

        $profile = CondominiumProfile::query()->findOrFail((int) $receipts->first()->condominium_profile_id);
        $request->session()->put('settings_condominium_profile_id', $profile->id);

        $items = $receipts
            ->map(function (ResidentReceipt $receipt): array {
                $pendingAmount = max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0);

                return [
                    'id' => $receipt->id,
                    'label' => $this->residentReceiptPeriodLabel($receipt),
                    'pending_amount' => $pendingAmount,
                    'amount' => '$'.number_format($pendingAmount, 2),
                ];
            })
            ->filter(fn (array $row): bool => (float) $row['pending_amount'] > 0)
            ->values();

        $receiptYear = (int) ($data['receipt_year'] ?? $receipts->first()->period_year);

        return [
            'receipts' => $receipts,
            'profile' => $profile,
            'unit' => $receipts->first()->unit,
            'receipt_year' => $receiptYear,
            'items' => $items,
            'selected_values' => $items->pluck('id')->all(),
            'pending_amount' => (float) $items->sum('pending_amount'),
            'back_url' => route('billing', [
                'unit' => $receipts->first()->unit_id,
                'receipt_year' => $receiptYear,
            ]).'#recibos-condomino',
        ];
    }

    private function selectedResidentReceiptsUnapplyContext(Request $request, array $data): array
    {
        $receipts = ResidentReceipt::query()
            ->with(['unit', 'payments'])
            ->whereKey($data['receipt_ids'])
            ->orderBy('period_year')
            ->orderBy('period_month')
            ->get();

        abort_unless($receipts->isNotEmpty(), 404);
        abort_unless($receipts->pluck('condominium_profile_id')->unique()->count() === 1, 404);
        abort_unless($receipts->pluck('unit_id')->unique()->count() === 1, 404);

        $profile = CondominiumProfile::query()->findOrFail((int) $receipts->first()->condominium_profile_id);
        $request->session()->put('settings_condominium_profile_id', $profile->id);
        $receiptYear = (int) ($data['receipt_year'] ?? $receipts->first()->period_year);

        return [
            'receipts' => $receipts->filter(fn (ResidentReceipt $receipt): bool => (float) $receipt->amount_paid > 0)->values(),
            'profile' => $profile,
            'unit' => $receipts->first()->unit,
            'receipt_year' => $receiptYear,
            'back_url' => route('billing', [
                'unit' => $receipts->first()->unit_id,
                'receipt_year' => $receiptYear,
            ]).'#recibos-condomino',
        ];
    }

    private function statementRowsWithReceiptState(array $rows, Collection $receipts): array
    {
        $receiptsByPeriod = $receipts->keyBy(
            fn (ResidentReceipt $receipt): string => $receipt->period_year.'-'.$receipt->period_month
        );
        $seenPeriods = [];

        $rows = array_map(function (array $row) use ($receiptsByPeriod, &$seenPeriods): array {
            if (blank($row['period_year'] ?? null) || blank($row['period_month'] ?? null)) {
                return $row;
            }

            $periodKey = $row['period_year'].'-'.$row['period_month'];
            $seenPeriods[$periodKey] = true;
            $periodReceipt = $receiptsByPeriod->get($row['period_year'].'-'.$row['period_month']);

            $row['receipt_id'] = $periodReceipt?->id;
            $row['receipt_notes'] = $periodReceipt?->notes;
            $row['receipt_paid_raw'] = (float) ($periodReceipt->amount_paid ?? 0);

            if (! $periodReceipt) {
                $pending = $this->statementRowPendingAmount($row);

                if ($pending > 0) {
                    $row['status_key'] = 'pendiente';
                    $row['status'] = 'PENDIENTE';
                    $row['debt'] = '$'.number_format($pending, 2);
                    $row['debt_raw'] = $pending;
                }

                return $row;
            }

            $originalPending = $this->statementRowPendingAmount($row);
            $paid = (float) $periodReceipt->amount_paid;
            $pending = max((float) $periodReceipt->amount_due - $paid, 0);

            if (! $periodReceipt->fee_adjusted && ! (bool) ($row['generated'] ?? false) && $pending > $originalPending) {
                return $row;
            }

            $row['exigible_raw'] = (float) $periodReceipt->amount_due;
            $row['exigible'] = '$'.number_format((float) $periodReceipt->amount_due, 2);
            $row['status_key'] = $periodReceipt->status;
            $row['status'] = mb_strtoupper($periodReceipt->status, 'UTF-8');
            $row['paid'] = '$'.number_format($paid, 2);
            $row['paid_raw'] = $paid;
            $row['debt'] = $pending > 0 ? '$'.number_format($pending, 2) : '-';
            $row['debt_raw'] = $pending;

            return $row;
        }, $rows);

        $receiptOnlyRows = $receipts
            ->filter(fn (ResidentReceipt $receipt): bool => ! isset($seenPeriods[$receipt->period_year.'-'.$receipt->period_month]))
            ->map(fn (ResidentReceipt $receipt): array => $this->residentReceiptStatementRow($receipt))
            ->values()
            ->all();

        if ($receiptOnlyRows === []) {
            return $rows;
        }

        $rows = array_merge($rows, $receiptOnlyRows);
        usort($rows, fn (array $first, array $second): int => $this->statementRowSortKey($first) <=> $this->statementRowSortKey($second));

        return $rows;
    }

    private function residentReceiptStatementRow(ResidentReceipt $receipt): array
    {
        $paid = (float) $receipt->amount_paid;
        $pending = max((float) $receipt->amount_due - $paid, 0);

        return [
            'name' => Carbon::create($receipt->period_year, $receipt->period_month, 1)
                ->locale('es_MX')
                ->translatedFormat('M-y'),
            'status' => mb_strtoupper($receipt->status, 'UTF-8'),
            'status_key' => $receipt->status,
            'period_year' => $receipt->period_year,
            'period_month' => $receipt->period_month,
            'generated' => true,
            'payload_key' => null,
            'receipt_type' => 'ordinaria',
            'receipt_id' => $receipt->id,
            'receipt_notes' => $receipt->notes,
            'receipt_paid_raw' => $paid,
            'exigible_raw' => (float) $receipt->amount_due,
            'paid_raw' => $paid,
            'debt_raw' => $pending,
            'exigible' => '$'.number_format((float) $receipt->amount_due, 2),
            'paid' => '$'.number_format($paid, 2),
            'debt' => $pending > 0 ? '$'.number_format($pending, 2) : '-',
        ];
    }

    private function statementRowSortKey(array $row): int
    {
        if (filled($row['period_year'] ?? null) && filled($row['period_month'] ?? null)) {
            return ((int) $row['period_year'] * 100) + (int) $row['period_month'];
        }

        return 999999;
    }

    private function sortStatementRowsForTable(array $rows): array
    {
        usort($rows, function (array $first, array $second): int {
            $pendingComparison = $this->statementRowAttentionRank($first) <=> $this->statementRowAttentionRank($second);

            if ($pendingComparison !== 0) {
                return $pendingComparison;
            }

            return $this->statementRowDisplaySortKey($second) <=> $this->statementRowDisplaySortKey($first);
        });

        return $rows;
    }

    private function statementRowAttentionRank(array $row): int
    {
        $status = Str::lower((string) ($row['status_key'] ?? ''));
        $debt = max((float) ($row['debt_raw'] ?? 0), 0);

        return $debt > 0 || in_array($status, ['pendiente', 'parcial'], true) ? 0 : 1;
    }

    private function statementRowDisplaySortKey(array $row): int
    {
        if (filled($row['period_year'] ?? null) && filled($row['period_month'] ?? null)) {
            return ((int) $row['period_year'] * 100) + (int) $row['period_month'];
        }

        if (filled($row['period_year'] ?? null)) {
            return (int) $row['period_year'] * 100;
        }

        if (preg_match('/(20\d{2})/', (string) ($row['name'] ?? ''), $matches) === 1) {
            return ((int) $matches[1] * 100) + 99;
        }

        return 999999;
    }

    private function statementRowSelectionKey(array $row): string
    {
        if (filled($row['period_year'] ?? null) && filled($row['period_month'] ?? null)) {
            return 'period:'.((int) $row['period_year']).':'.((int) $row['period_month']);
        }

        return 'imported:'.md5(trim((string) ($row['payload_key'] ?? '')).'|'.trim((string) ($row['name'] ?? '')));
    }

    private function statementRowPendingAmount(array $row): float
    {
        $debt = max((float) ($row['debt_raw'] ?? 0), 0);

        if (filled($row['period_year'] ?? null) && filled($row['period_month'] ?? null)) {
            $exigible = max((float) ($row['exigible_raw'] ?? 0), 0);
            $paid = max((float) ($row['paid_raw'] ?? $row['receipt_paid_raw'] ?? 0), 0);

            return max($debt, $exigible - $paid);
        }

        return $debt;
    }

    private function statementRowUnapplyAmount(array $row): float
    {
        if (filled($row['period_year'] ?? null) && filled($row['period_month'] ?? null)) {
            return max((float) ($row['receipt_paid_raw'] ?? 0), 0);
        }

        return max((float) ($row['imported_payment_paid_raw'] ?? 0), 0);
    }

    private function validatePaymentConfirmation(array $data, float $pendingAmount): void
    {
        if (abs((float) $data['amount_due'] - $pendingAmount) >= 0.005) {
            throw ValidationException::withMessages([
                'amount_due' => 'Captura el saldo pendiente exacto. Para abonar menos, selecciona Parcial e indica el monto parcial.',
            ]);
        }
    }

    private function bulkPaymentRequestedAmount(array $data, float $pendingAmount): float
    {
        $this->validatePaymentConfirmation($data, $pendingAmount);
        if (($data['payment_type'] ?? 'total') === 'total') {
            return $pendingAmount;
        }

        $amount = (float) ($data['partial_amount'] ?? 0);

        if ($amount > $pendingAmount) {
            throw ValidationException::withMessages([
                'partial_amount' => 'El monto parcial no puede ser mayor al saldo pendiente seleccionado.',
            ]);
        }

        return $amount;
    }

    private function applyReceiptOutstandingBalance(
        ResidentReceipt $receipt,
        string $paymentDate,
        string $paymentMethod,
        CondominiumProfile $profile
    ): float {
        $pendingAmount = max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0);

        return $this->applyReceiptPaymentAmount($receipt, $pendingAmount, $paymentDate, $paymentDate, $paymentMethod, $profile);
    }

    private function applyReceiptPaymentAmount(
        ResidentReceipt $receipt,
        float $amount,
        string $paymentDate,
        string $paidAt,
        string $paymentMethod,
        CondominiumProfile $profile,
        ?string $notes = null
    ): float {
        $receipt->loadMissing('unit');
        $pendingAmount = max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0);
        $appliedAmount = min(max($amount, 0), $pendingAmount);

        if ($appliedAmount <= 0) {
            return 0.0;
        }

        $paymentType = $appliedAmount >= $pendingAmount ? 'total' : 'parcial';
        $methodLabel = $paymentMethod === 'transferencia' ? 'transferencia' : 'efectivo';
        $typeLabel = $paymentType === 'total' ? 'total' : 'parcial';

        Payment::query()->create([
            'unit_id' => $receipt->unit_id,
            'resident_receipt_id' => $receipt->id,
            'concept' => 'Abono '.$typeLabel.' de '.$this->residentReceiptPeriodLabel($receipt).' por '.$methodLabel,
            'amount' => $appliedAmount,
            'status' => 'Completado',
            'payment_method' => $paymentMethod,
            'payment_type' => $paymentType,
            'payment_date' => $paymentDate,
            'paid_at' => $paidAt,
        ]);

        $receipt->amount_paid = (float) $receipt->amount_paid + $appliedAmount;

        if (filled($notes)) {
            $receipt->notes = trim((string) $notes);
        }

        $receipt->save();

        if ($receipt->unit) {
            $this->adjustImportedAccountDebtForUnit($receipt->unit, -1 * $appliedAmount, $profile);
        }

        return $appliedAmount;
    }

    private function unapplyReceiptPayments(ResidentReceipt $receipt, CondominiumProfile $profile): float
    {
        $receipt->loadMissing(['unit', 'payments']);
        $clearedAmount = max((float) $receipt->amount_paid, 0);
        $reversedAmount = (float) $receipt->payments->sum('amount');

        if ($reversedAmount > 0 && $receipt->unit) {
            $this->adjustImportedAccountDebtForUnit($receipt->unit, $reversedAmount, $profile);
        }

        $receipt->payments()->delete();
        $receipt->amount_paid = 0;
        $receipt->notes = null;
        $receipt->save();

        return max($clearedAmount, $reversedAmount);
    }

    private function importedAccountPendingAmount(ImportedResidentAccount $account, ?Unit $unit = null, float $monthlyFee = 0): float
    {
        if (! $unit) {
            $unit = $account->relationLoaded('unit') ? $account->unit : null;
        }

        if (! $unit && filled($account->unit_id)) {
            $unit = Unit::query()->with('payments')->find((int) $account->unit_id);
        }

        $rows = $this->residentAccountStatementRows($account, $unit, $monthlyFee);

        if ($rows === []) {
            return (float) $account->total_debt;
        }

        return (float) ResidentAccountStatement::summary($rows)['pending_amount'];
    }

    private function importedStatementPaymentContext(Request $request, array $data): array
    {
        $unit = Unit::query()->with('payments')->findOrFail($data['unit']);
        $profile = $this->profileForPeriodReceiptRequest($request, $unit);
        $account = ImportedResidentAccount::query()
            ->where('condominium_profile_id', $profile->id)
            ->findOrFail($data['account']);

        abort_unless($this->importedAccountBelongsToUnit($account, $unit), 404);

        $row = $this->importedStatementPaymentRow(
            $account,
            $unit,
            trim((string) ($data['key'] ?? '')),
            trim((string) ($data['concept'] ?? ''))
        );

        abort_unless($row !== null, 404);

        return [$unit, $profile, $account, $row];
    }

    private function importedStatementPaymentRow(ImportedResidentAccount $account, Unit $unit, string $payloadKey, string $concept): ?array
    {
        return collect($this->residentAccountStatementRows($account, $unit))
            ->first(function (array $row) use ($payloadKey, $concept): bool {
                if (filled($row['period_month'] ?? null)) {
                    return false;
                }

                $matchesPayloadKey = $payloadKey !== ''
                    && (string) ($row['payload_key'] ?? '') === $payloadKey;
                $matchesConcept = $concept !== ''
                    && (string) ($row['name'] ?? '') === $concept;

                return $matchesPayloadKey || $matchesConcept;
            });
    }

    private function importedStatementPaymentBackUrl(Request $request, Unit $unit, ImportedResidentAccount $account, int $receiptYear): string
    {
        return $this->receiptActionRedirectUrl($request, route('billing', [
            'unit' => $unit->id,
            'account' => $account->id,
            'receipt_year' => $receiptYear,
        ]).'#recibos-condomino');
    }

    private function residentReceiptRows(Collection $receipts): array
    {
        return $receipts
            ->map(fn (ResidentReceipt $receipt): array => [
                'id' => $receipt->id,
                'period_year' => $receipt->period_year,
                'period_month' => $receipt->period_month,
                'period_label' => $this->residentReceiptPeriodLabel($receipt),
                'period_short_label' => Carbon::create($receipt->period_year, $receipt->period_month, 1)
                    ->locale('es_MX')
                    ->translatedFormat('M-y'),
                'amount_due_raw' => (float) $receipt->amount_due,
                'amount_paid_raw' => (float) $receipt->amount_paid,
                'pending_raw' => max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0),
                'amount_due' => '$'.number_format((float) $receipt->amount_due, 2),
                'amount_paid' => '$'.number_format((float) $receipt->amount_paid, 2),
                'pending' => '$'.number_format(max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0), 2),
                'status' => $receipt->status,
                'status_label' => $this->residentReceiptStatusLabel($receipt->status),
                'status_badge' => $this->residentReceiptStatusBadge($receipt->status),
                'notes' => $receipt->notes,
                'payment_information' => $this->paymentInformation($receipt->payments),
                'payment_count' => $receipt->payments_count ?? $receipt->payments->count(),
                'apply_url' => route('billing.receipts.apply-form', $receipt),
                'pdf_url' => route('billing.receipts.pdf', $receipt),
            ])
            ->values()
            ->all();
    }

    private function residentReceiptSummary(Collection $receipts): array
    {
        $receipts = $receipts->filter(fn (ResidentReceipt $receipt): bool => $this->residentReceiptIsDueAsOf($receipt, $this->accountStatusLetterCutoffPeriod()));

        return [
            'total' => $receipts->count(),
            'paid_count' => $receipts->where('status', 'pagado')->count(),
            'partial_count' => $receipts->where('status', 'parcial')->count(),
            'pending_count' => $receipts->where('status', 'pendiente')->count(),
            'pending_amount' => $receipts->sum(
                fn (ResidentReceipt $receipt): float => max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0)
            ),
        ];
    }

    private function residentReceiptDefaultAmount(?array $summary, int $year): float
    {
        if ($year >= 2018 && $year <= 2022) {
            return 380;
        }

        if ($year >= 2023 && $year <= 2025) {
            return 400;
        }

        if ($year === 2026) {
            return 500;
        }

        return (float) ($summary['fee_amount'] ?? 0);
    }

    private function condominiumReceiptDefaultPeriods(CondominiumProfile $profile): array
    {
        $targetMonth = Carbon::create(2027, 3, 1)->startOfMonth();
        $startMonth = now()->startOfMonth();

        if ($startMonth->greaterThan($targetMonth)) {
            $startMonth = $targetMonth->copy();
        }

        $periods = [];

        for ($month = $startMonth->copy(); $month->lte($targetMonth); $month->addMonth()) {
            $periods[] = [
                'period' => $month->format('Y-m'),
                'label' => $month->copy()->locale('es_MX')->translatedFormat('F Y'),
                'amount_due' => number_format($this->condominiumReceiptDefaultAmount($profile, (int) $month->year), 2, '.', ''),
            ];
        }

        return $periods;
    }

    private function nextCondominiumReceiptPeriod(CondominiumProfile $profile): string
    {
        $maxPeriod = ResidentReceipt::query()
            ->where('condominium_profile_id', $profile->id)
            ->selectRaw('max(period_year * 100 + period_month) as period')
            ->value('period');

        if (! $maxPeriod) {
            return now()->startOfMonth()->format('Y-m');
        }

        $year = intdiv((int) $maxPeriod, 100);
        $month = (int) $maxPeriod % 100;

        return Carbon::create($year, $month, 1)
            ->addMonth()
            ->format('Y-m');
    }

    private function latestCondominiumReceiptPeriod(CondominiumProfile $profile): ?string
    {
        $maxPeriod = ResidentReceipt::query()
            ->where('condominium_profile_id', $profile->id)
            ->selectRaw('max(period_year * 100 + period_month) as period')
            ->value('period');

        if (! $maxPeriod) {
            return null;
        }

        $year = intdiv((int) $maxPeriod, 100);
        $month = (int) $maxPeriod % 100;

        return Carbon::create($year, $month, 1)->format('Y-m');
    }

    private function condominiumReceiptDefaultAmount(CondominiumProfile $profile, int $year): float
    {
        if ((float) $profile->ordinary_fee_amount > 0) {
            return (float) $profile->ordinary_fee_amount;
        }

        if ($year >= 2026) {
            return 500;
        }

        return $this->residentReceiptDefaultAmount(null, $year);
    }

    private function isTotalOnlyStatement(array $rows): bool
    {
        return count($rows) === 1 && mb_strtoupper((string) ($rows[0]['name'] ?? ''), 'UTF-8') === 'TOTAL ADEUDO';
    }

    private function residentReceiptPeriodLabel(ResidentReceipt $receipt): string
    {
        return Carbon::create($receipt->period_year, $receipt->period_month, 1)
            ->locale('es_MX')
            ->translatedFormat('F Y');
    }

    private function residentReceiptStatusLabel(string $status): string
    {
        return match ($status) {
            'pagado' => 'Pagado',
            'parcial' => 'Parcial',
            default => 'Pendiente',
        };
    }

    private function residentReceiptStatusBadge(string $status): string
    {
        return match ($status) {
            'pagado' => 'badge--success',
            'parcial' => 'badge--warning',
            default => 'badge--neutral',
        };
    }

    private function billingSnapshot(Unit $unit, CondominiumProfile $profile, ?Carbon $period = null): array
    {
        $period ??= now()->startOfMonth();
        $periodPayments = $unit->payments
            ->filter(fn (Payment $payment) => $payment->paid_at?->format('Y-m') === $period->format('Y-m'));

        $paidAmount = (float) $periodPayments->sum('amount');
        $baseFeeAmount = $profile->ordinary_fee_amount > 0
            ? (float) $profile->ordinary_fee_amount
            : (float) ($unit->ordinary_fee > 0 ? $unit->ordinary_fee : $unit->fee);

        $feeAmount = $profile->fee_type === 'indiviso'
            ? $baseFeeAmount * ((float) $unit->indiviso_percentage / 100)
            : (float) ($unit->ordinary_fee > 0 ? $unit->ordinary_fee : $baseFeeAmount);

        $feeAmount = $unit->monthlyFeeAt($period) ?? $feeAmount;

        $feeAmount += (float) $unit->extraordinary_fee;
        $feeAmount += (float) $unit->parking_rent;
        $feeAmount += (float) $unit->storage_rent;
        $cutoff = $this->accountStatusLetterCutoffPeriod($period)->min($this->accountStatusLetterCutoffPeriod());
        $paidThroughCutoffMonth = (float) $unit->payments
            ->filter(fn (Payment $payment): bool => $payment->status === 'Completado'
                && $payment->paid_at?->format('Y-m') === $cutoff->format('Y-m'))
            ->sum('amount');
        $pendingAmount = max($feeAmount - $paidThroughCutoffMonth, 0);
        $receipts = $unit->residentReceipts->where('condominium_profile_id', $profile->id);
        if ($receipts->isNotEmpty()) {
            $pendingAmount = (float) $receipts
                ->filter(fn (ResidentReceipt $receipt): bool => $this->residentReceiptIsDueAsOf($receipt, $cutoff))
                ->sum(fn (ResidentReceipt $receipt): float => max((float) $receipt->amount_due - (float) $receipt->amount_paid, 0));
        }

        return [
            'id' => $unit->id,
            'unit_label' => trim($unit->tower.' '.$unit->unit_number),
            'owner_name' => $unit->owner_name,
            'owner_email' => $unit->owner_email ?: 'Sin correo vinculado',
            'fee_amount' => $feeAmount,
            'indiviso_percentage' => (float) $unit->indiviso_percentage,
            'paid_amount' => $paidAmount,
            'pending_amount' => $pendingAmount,
            'status_label' => $pendingAmount > 0 ? 'Deudor' : 'Al corriente',
        ];
    }

    private function billingPeriodLabel(?Carbon $period = null): string
    {
        return ($period ?? now())->copy()->locale('es_MX')->translatedFormat('F Y');
    }

    private function profile(): CondominiumProfile
    {
        $selectedProfileId = (int) request()->session()->get('settings_condominium_profile_id', 0);

        if ($selectedProfileId > 0) {
            $selectedProfile = CondominiumProfile::query()->find($selectedProfileId);

            if ($selectedProfile) {
                return $selectedProfile;
            }

            request()->session()->forget('settings_condominium_profile_id');
        }

        $profile = $this->firstAvailableCondominiumProfile();

        if ($profile) {
            request()->session()->put('settings_condominium_profile_id', $profile->id);

            return $profile;
        }

        $profile = CondominiumProfile::query()->create([
            ...$this->defaultCondominiumProfileValues(),
            'commercial_name' => 'REAL DE BOLEO II',
        ]);
        request()->session()->put('settings_condominium_profile_id', $profile->id);

        return $profile;
    }

    private function profileForUnit(Unit $unit): CondominiumProfile
    {
        $profile = $unit->condominiumProfile
            ?: (filled($unit->condominium_profile_id) ? CondominiumProfile::query()->find((int) $unit->condominium_profile_id) : null)
            ?: $this->profile();

        request()->session()->put('settings_condominium_profile_id', $profile->id);

        return $profile;
    }

    private function profileForReceipt(ResidentReceipt $receipt): CondominiumProfile
    {
        $profile = $receipt->condominiumProfile
            ?: CondominiumProfile::query()->findOrFail($receipt->condominium_profile_id);

        request()->session()->put('settings_condominium_profile_id', $profile->id);

        return $profile;
    }

    private function settingsProfile(bool $isNewCondominium = false): CondominiumProfile
    {
        if ($isNewCondominium) {
            return new CondominiumProfile($this->defaultCondominiumProfileValues());
        }

        $selectedProfileId = (int) request()->session()->get('settings_condominium_profile_id', 0);

        if ($selectedProfileId > 0) {
            $selectedProfile = CondominiumProfile::query()->find($selectedProfileId);

            if ($selectedProfile) {
                return $selectedProfile;
            }

            request()->session()->forget('settings_condominium_profile_id');
        }

        return $this->firstAvailableCondominiumProfile()
            ?? new CondominiumProfile($this->defaultCondominiumProfileValues());
    }

    private function firstAvailableCondominiumProfile(): ?CondominiumProfile
    {
        return CondominiumProfile::query()
            ->orderByRaw("case when trim(coalesce(commercial_name, '')) = '' then 1 else 0 end")
            ->orderBy('commercial_name')
            ->orderBy('id')
            ->first();
    }

    private function mapTasks(Collection $tasks): array
    {
        return $tasks->map(fn (MaintenanceTask $task) => [
            'priority' => $task->status,
            'title' => $task->title,
            'ticket' => '#'.$task->id,
            'meta' => trim(($task->area ?: 'Sin área').' | '.($task->provider?->name ?? 'Sin proveedor').' | Último costo $'.number_format((float) $task->last_cost, 2)),
        ])->values()->all();
    }

    private function resolveExpenseMonth(?string $month): Carbon
    {
        if (is_string($month) && preg_match('/^\d{4}-\d{2}$/', $month) === 1) {
            return Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        }

        return now()->startOfMonth();
    }

    private function expenseMonthKey(MaintenanceExpense $expense): string
    {
        return optional($expense->report_month ?? $expense->spent_at)->format('Y-m') ?: now()->format('Y-m');
    }

    private function monthlyExpenses(Carbon $period): Collection
    {
        return MaintenanceExpense::query()
            ->with('provider')
            ->orderBy('spent_at')
            ->get()
            ->filter(fn (MaintenanceExpense $expense) => $this->expenseMonthKey($expense) === $period->format('Y-m'))
            ->values();
    }

    private function fixedExpenseCategories(): array
    {
        return [
            'Vigilancia',
            'Limpieza',
            'Servicio',
            'Administración',
            'Jardinería',
        ];
    }

    private function variableExpenseCategories(): array
    {
        return [
            'Mantenimiento',
            'Compra de focos',
            'Agua',
            'Pintura',
            'Material eléctrico',
            'Otro',
        ];
    }

    private function expenseMotives(): array
    {
        return [
            'Pago CFE',
            'Pago elevadores',
            'Liquidación de tarjeta de portón',
            'Recolección de basura',
            'Servicio de limpieza',
            'Servicio de seguridad diamante',
            'Servicio de administración',
            'Trabajos de impermeabilización',
            'Cableado de cámaras',
            'Material de cámaras',
            'Recibo de vigilancia',
        ];
    }

    private function notifyAssistantAboutMaintenanceTask(MaintenanceTask $task): void
    {
        $profile = $this->profile();

        if (! filled($profile->assistant_admin_names) && ! filled($profile->assistant_admin_phone)) {
            return;
        }

        $assistantUser = User::query()
            ->when(filled($profile->assistant_admin_phone), function ($query) use ($profile) {
                $query->where('phone', $profile->assistant_admin_phone);
            }, function ($query) use ($profile) {
                $query->where('name', $profile->assistant_admin_names);
            })
            ->first();

        if (! $assistantUser || ! filled($assistantUser->email)) {
            return;
        }

        Mail::raw(
            "Hola {$assistantUser->name},\n\nSe registró una nueva tarea en Boleo.\n\n".
            "Tarea: {$task->title}\n".
            'Área: '.($task->area ?: 'Sin área')."\n".
            'Estatus: '.$task->status."\n".
            'Fecha compromiso: '.(optional($task->due_date)->format('d/m/Y') ?: 'Sin fecha')."\n".
            'Último costo: $'.number_format((float) $task->last_cost, 2)."\n".
            'Notas: '.($task->notes ?: 'Sin notas')."\n\n".
            'Este aviso se envió al auxiliar vinculado al condominio.',
            fn ($message) => $message
                ->to($assistantUser->email)
                ->subject('Nueva tarea asignada para seguimiento')
        );
    }

    private function adminRegistrationDocumentOptions(): array
    {
        return [
            'elevadores' => 'Equipamiento principal - Elevadores',
            'cisternas' => 'Equipamiento principal - Cisternas',
            'tinacos' => 'Equipamiento principal - Tinacos',
            'hidroneumaticos' => 'Equipamiento principal - Hidroneumáticos',
            'alberca' => 'Amenidades e instalaciones comunes - Alberca',
            'chapoteadero' => 'Amenidades e instalaciones comunes - Chapoteadero',
            'salon-eventos' => 'Amenidades e instalaciones comunes - Salón de eventos',
            'roof-garden' => 'Amenidades e instalaciones comunes - Roof garden',
            'salon-yoga' => 'Amenidades e instalaciones comunes - Salón de yoga',
            'salon-juegos' => 'Amenidades e instalaciones comunes - Salón de juegos',
            'gym' => 'Amenidades e instalaciones comunes - GYM',
            'asador' => 'Amenidades e instalaciones comunes - Asador',
        ];
    }

    private function adminRegistrationDocumentVisibilityMap(): array
    {
        return [
            'elevadores' => 'elevators_enabled',
            'cisternas' => 'cisterns_enabled',
            'tinacos' => 'water_tanks_enabled',
            'hidroneumaticos' => 'hydropneumatics_enabled',
            'alberca' => 'pool_enabled',
            'chapoteadero' => 'wading_pool_enabled',
            'salon-eventos' => 'event_hall_enabled',
            'roof-garden' => 'roof_garden_enabled',
            'salon-yoga' => 'yoga_room_enabled',
            'salon-juegos' => 'game_room_enabled',
            'gym' => 'gym_enabled',
            'asador' => 'grill_enabled',
        ];
    }

    private function defaultAdministrator(): array
    {
        return [
            'name' => 'Administrador',
            'email' => 'Boleo54@yahoo.com.mx',
            'phone' => '5530707950',
        ];
    }

    private function timeOptions(): array
    {
        return [
            'NO HAY',
            '02:00',
            '03:00',
            '04:00',
            '05:00',
            '06:00',
            '07:00',
            '08:00',
            '09:00',
            '10:00',
            '11:00',
            '12:00',
            '13:00',
            '14:00',
            '15:00',
            '16:00',
            '17:00',
            '18:00',
            '19:00',
            '20:00',
            '21:00',
            '22:00',
        ];
    }

    private function scheduleDayOptions(): array
    {
        return [
            'Lunes a Viernes' => 'Lunes a Viernes',
            'Sábados' => 'Sábados',
            'Domingos y días festivos' => 'Domingos y días festivos',
        ];
    }

    private function operationRecords(CondominiumProfile $profile): array
    {
        $records = [];

        foreach ([
            'moving-hours' => ['label' => 'Horario para mudanza', 'value' => $profile->moving_hours],
            'work-hours' => ['label' => 'Horario de trabajo', 'value' => $profile->work_hours],
            'meeting-hours' => ['label' => 'Horario para reunión', 'value' => $profile->meeting_hours],
        ] as $type => $schedule) {
            if (filled($schedule['value'])) {
                $records[] = [
                    'type' => $type,
                    'category' => 'Horario',
                    'name' => $schedule['label'],
                    'detail' => $schedule['value'],
                    'view_url' => null,
                    'share_url' => null,
                ];
            }
        }

        foreach ([
            'regulations' => [
                'category' => 'Documento',
                'name' => 'Reglamento del condominio',
                'path' => $profile->regulations_path,
                'view_url' => route('settings.regulations.document'),
            ],
            'parking-map' => [
                'category' => 'Documento',
                'name' => 'Mapa de estacionamiento',
                'path' => $profile->parking_map_path,
                'view_url' => route('settings.documents.show', 'parking-map'),
            ],
            'property-regime' => [
                'category' => 'Documento',
                'name' => 'Régimen de propiedad y condominio',
                'path' => $profile->property_regime_path,
                'view_url' => route('settings.documents.show', 'property-regime'),
            ],
        ] as $type => $document) {
            if (filled($document['path'])) {
                $records[] = [
                    'type' => $type,
                    'category' => $document['category'],
                    'name' => $document['name'],
                    'detail' => basename((string) $document['path']),
                    'view_url' => $document['view_url'],
                    'share_url' => url(URL::signedRoute('public.settings.documents.show', [
                        'profile' => $profile,
                        'type' => $type,
                    ], null, false)),
                ];
            }
        }

        return $records;
    }

    private function splitOperatingSchedule(?string $value): array
    {
        $value = trim((string) $value);
        $value = str_replace(['Dias'], 'Días', $value);
        $normalizeDay = fn (string $day): string => match ($day) {
            'Sábados' => 'Sábados',
            'Domingos y días festivos' => 'Domingos y días festivos',
            default => $day,
        };

        if (preg_match('/^Días:\s*(.*?)\s*\|\s*Inicio:\s*(.*?)\s*\|\s*Final:\s*(.*?)$/u', $value, $matches) === 1) {
            return [
                'day' => $normalizeDay($matches[1]),
                'start' => $matches[2],
                'end' => $matches[3],
            ];
        }

        if (preg_match('/^(?:D[ií]as):\s*(.*?)\s*\|\s*Inicio:\s*(.*?)\s*\|\s*Final:\s*(.*?)$/', $value, $matches) === 1) {
            return [
                'day' => $normalizeDay($matches[1]),
                'start' => $matches[2],
                'end' => $matches[3],
            ];
        }

        if (preg_match('/^Inicio:\s*(.*?)\s*\|\s*Final:\s*(.*?)$/', $value, $matches) === 1) {
            return [
                'day' => '',
                'start' => $matches[1],
                'end' => $matches[2],
            ];
        }

        return [
            'day' => $normalizeDay($value),
            'start' => '',
            'end' => '',
        ];
    }

    private function joinOperatingSchedule(?string $day, ?string $start, ?string $end): string
    {
        $day = trim((string) $day);
        $start = trim((string) $start);
        $end = trim((string) $end);

        if ($day === '' && $start === '' && $end === '') {
            return '';
        }

        return "Días: {$day} | Inicio: {$start} | Final: {$end}";
    }

    private function normalizeCondominiumTextFields(array $data): array
    {
        foreach ([
            'commercial_name',
            'tax_id',
            'address',
            'fee_type',
            'admin_type',
            'admin_name',
            'assistant_admin_names',
            'assistant_admin_phone',
            'admin_email',
            'admin_phone',
            'moving_hours',
            'work_hours',
            'meeting_hours',
            'regulations_path',
            'cleaning_staff_name',
            'cleaning_staff_phone',
            'cleaning_staff_contact',
            'security_staff_name',
            'security_staff_phone',
            'security_staff_contact',
            'bank',
            'account_holder',
            'bank_account_type',
            'account_number',
            'clabe',
        ] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = trim((string) ($data[$field] ?? ''));
            }
        }

        return $data;
    }

    private function defaultCondominiumProfileValues(): array
    {
        return [
            'admin_name' => $this->defaultAdministrator()['name'],
            'admin_email' => $this->defaultAdministrator()['email'],
            'admin_phone' => $this->defaultAdministrator()['phone'],
        ];
    }

    private function assistantAdminOptions(): array
    {
        return [
            'Alondra Velázquez Hernández' => '5525403862',
            'Rene Alberto Solano' => '7228378509',
        ];
    }

    private function deleteProfileFiles(CondominiumProfile $profile): void
    {
        foreach (array_filter([
            $profile->admin_registration_path,
            $profile->regulations_path,
            $profile->parking_map_path,
            $profile->property_regime_path,
            $profile->cleaning_instructions_path,
            $profile->cleaning_permits_path,
            $profile->security_instructions_path,
            $profile->security_permits_path,
            $profile->debt_letter_template_path,
            $profile->no_debt_letter_template_path,
            $profile->report_signature_path,
        ]) as $path) {
            if (Storage::disk('documents')->exists($path)) {
                Storage::disk('documents')->delete($path);
            }
        }

        foreach (($profile->admin_registration_documents ?? []) as $document) {
            $path = is_array($document) ? ($document['path'] ?? null) : null;

            if ($path && Storage::disk('documents')->exists($path)) {
                Storage::disk('documents')->delete($path);
            }
        }
    }

    private function purgeResidentData(User $user): void
    {
        $linkedUnits = Unit::query()
            ->where('owner_email', $user->email)
            ->orWhere('owner_name', $user->name)
            ->get();

        foreach ($linkedUnits as $unit) {
            $unit->payments()->delete();
            $unit->delete();
        }

        $user->amenityReservations()->delete();
    }

    private function purgeCondominiumData(): void
    {
        $profile = CondominiumProfile::query()->find(1);

        if ($profile) {
            foreach (array_filter([
                $profile->admin_registration_path,
                $profile->regulations_path,
                $profile->parking_map_path,
                $profile->property_regime_path,
                $profile->cleaning_instructions_path,
                $profile->cleaning_permits_path,
                $profile->security_instructions_path,
                $profile->security_permits_path,
                $profile->debt_letter_template_path,
                $profile->no_debt_letter_template_path,
                $profile->report_signature_path,
            ]) as $path) {
                if (Storage::disk('documents')->exists($path)) {
                    Storage::disk('documents')->delete($path);
                }
            }

            foreach (($profile->admin_registration_documents ?? []) as $document) {
                $path = is_array($document) ? ($document['path'] ?? null) : null;

                if ($path && Storage::disk('documents')->exists($path)) {
                    Storage::disk('documents')->delete($path);
                }
            }
        }

        AssemblyMinute::query()->get()->each(function (AssemblyMinute $minute): void {
            if (filled($minute->document_path) && Storage::disk('documents')->exists($minute->document_path)) {
                Storage::disk('documents')->delete($minute->document_path);
            }

            if (filled($minute->convocation_path) && Storage::disk('documents')->exists($minute->convocation_path)) {
                Storage::disk('documents')->delete($minute->convocation_path);
            }
        });
        AssemblyMinute::query()->delete();

        MaintenanceExpense::query()->get()->each(function (MaintenanceExpense $expense): void {
            if (filled($expense->document_path) && Storage::disk('documents')->exists($expense->document_path)) {
                Storage::disk('documents')->delete($expense->document_path);
            }
        });
        MaintenanceExpense::query()->delete();

        MaintenanceTask::query()->delete();
        AmenityReservation::query()->delete();
        Amenity::query()->delete();
        Payment::query()->delete();
        Unit::query()->delete();
        Provider::query()->delete();

        if ($profile) {
            $profile->delete();
        }
    }

    private function resolveCoordinatesForAddress(string $address): ?array
    {
        $normalizedAddress = trim($address);

        if ($normalizedAddress === '') {
            return null;
        }

        try {
            $response = Http::timeout(8)
                ->acceptJson()
                ->withHeaders([
                    'User-Agent' => 'Boleo Condominium Portal/1.0',
                ])
                ->get('https://nominatim.openstreetmap.org/search', [
                    'format' => 'jsonv2',
                    'limit' => 1,
                    'q' => $normalizedAddress,
                ]);

            if (! $response->ok()) {
                return null;
            }

            $payload = $response->json();
            $first = is_array($payload) ? ($payload[0] ?? null) : null;

            if (! is_array($first) || ! isset($first['lat'], $first['lon'])) {
                return null;
            }

            return [
                'latitude' => (float) $first['lat'],
                'longitude' => (float) $first['lon'],
            ];
        } catch (Throwable) {
            return null;
        }
    }

    private function ensureAdmin(): void
    {
        abort_unless(Auth::user()?->isAdmin(), 403);
    }

    private function pdfResponse(string $filename, array $lines, bool $includeReportSignature = false): Response
    {
        $signaturePath = $includeReportSignature ? $this->profile()->report_signature_path : null;
        $content = (new SimpleLetterheadPdf($lines, $filename, $includeReportSignature, $signaturePath))->render();

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}

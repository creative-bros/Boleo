<?php

use App\Http\Controllers\PortalController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::get('/', [PortalController::class, 'login'])->name('login');
    Route::post('/acceder', [PortalController::class, 'authenticate'])->middleware('throttle:login')->name('authenticate');
    Route::get('/crear-cuenta', [PortalController::class, 'register'])->name('register');
    Route::post('/crear-cuenta', [PortalController::class, 'storeRegister'])->middleware('throttle:6,1')->name('register.store');
    Route::get('/recuperar-contrasena', [PortalController::class, 'forgotPassword'])->name('password.request');
    Route::post('/recuperar-contrasena', [PortalController::class, 'sendRecoveryMessage'])->middleware('throttle:recovery')->name('password.email');
    Route::get('/restablecer-contrasena/{token}', [PortalController::class, 'showResetPassword'])->name('password.reset');
    Route::post('/restablecer-contrasena', [PortalController::class, 'resetPassword'])->middleware('throttle:6,1')->name('password.update');
});

Route::get('/documentos/condominio/{profile}/{type}', [PortalController::class, 'publicSettingsDocument'])
    ->middleware('signed:relative')
    ->name('public.settings.documents.show');

Route::middleware(['auth', 'auth.session', 'portal.access'])->group(function (): void {
    Route::post('/salir', [PortalController::class, 'logout'])->name('logout');

    Route::get('/dashboard', [PortalController::class, 'dashboard'])->name('dashboard');
    Route::get('/unidades', [PortalController::class, 'units'])->name('units');
    Route::post('/unidades', [PortalController::class, 'storeUnit'])->name('units.store');
    Route::post('/unidades/importar', [PortalController::class, 'importResidentUnits'])->name('units.import');
    Route::patch('/unidades/{unit}/residente', [PortalController::class, 'updateResidentAccount'])->name('units.resident.update');
    Route::patch('/unidades/{unit}', [PortalController::class, 'updateUnit'])->name('units.update');
    Route::patch('/unidades/{unit}/estatus', [PortalController::class, 'updateUnitStatus'])->name('units.status');
    Route::patch('/unidades/cuota/modelo', [PortalController::class, 'updateFeeType'])->name('units.fee-type');
    Route::delete('/unidades/{unit}', [PortalController::class, 'destroyUnit'])->name('units.destroy');
    Route::get('/amenidades', [PortalController::class, 'amenities'])->name('amenities');
    Route::post('/amenidades', [PortalController::class, 'storeAmenity'])->name('amenities.store');
    Route::delete('/amenidades/{amenity}', [PortalController::class, 'destroyAmenity'])->name('amenities.destroy');
    Route::post('/amenidades/reservas', [PortalController::class, 'storeAmenityReservation'])->name('amenities.reservations.store');
    Route::patch('/amenidades/reservas/{reservation}', [PortalController::class, 'updateAmenityReservation'])->name('amenities.reservations.update');
    Route::patch('/amenidades/reservas/{reservation}/cancelar', [PortalController::class, 'cancelAmenityReservation'])->name('amenities.reservations.cancel');
    Route::delete('/amenidades/reservas/{reservation}', [PortalController::class, 'destroyAmenityReservation'])->name('amenities.reservations.destroy');
    Route::get('/mantenimiento', [PortalController::class, 'maintenance'])->name('maintenance');
    Route::post('/mantenimiento/proveedores', [PortalController::class, 'storeProvider'])->name('providers.store');
    Route::post('/mantenimiento/tareas', [PortalController::class, 'storeMaintenanceTask'])->name('maintenance.tasks.store');
    Route::post('/mantenimiento/gastos', [PortalController::class, 'storeMaintenanceExpense'])->name('maintenance.expenses.store');
    Route::get('/mantenimiento/reporte-pdf', [PortalController::class, 'maintenancePdf'])->name('maintenance.pdf');
    Route::get('/mantenimiento/gastos/reporte-mensual-pdf', [PortalController::class, 'maintenanceMonthlyExpensesPdf'])->name('maintenance.expenses.monthly.pdf');
    Route::get('/mantenimiento/gastos/{expense}/recibo-pdf', [PortalController::class, 'maintenanceExpenseReceiptPdf'])->name('maintenance.expenses.receipt.pdf');
    Route::get('/mantenimiento/gastos/{expense}/documento', [PortalController::class, 'maintenanceExpenseDocument'])->name('maintenance.expenses.document');
    Route::get('/cotizaciones', [PortalController::class, 'quoteRequests'])->name('quote-requests');
    Route::get('/cotizaciones/pendientes-conteo', [PortalController::class, 'pendingQuoteRequestsCount'])->name('quote-requests.pending-count');
    Route::patch('/cotizaciones/{quoteRequest}/aceptar', [PortalController::class, 'acceptQuoteRequest'])->name('quote-requests.accept');
    Route::patch('/cotizaciones/{quoteRequest}/negar', [PortalController::class, 'denyQuoteRequest'])->name('quote-requests.deny');
    Route::delete('/cotizaciones/{quoteRequest}', [PortalController::class, 'destroyQuoteRequest'])->name('quote-requests.destroy');
    Route::get('/cobranza/exportar', [PortalController::class, 'exportBillingReport'])->name('billing.export');
    Route::get('/cobranza', [PortalController::class, 'billing'])->name('billing');
    Route::post('/cobranza/pagos', [PortalController::class, 'storePayment'])->name('payments.store');
    Route::get('/cobranza/pagos/importado', [PortalController::class, 'showImportedStatementPayment'])->name('billing.imported-payments.apply-form');
    Route::patch('/cobranza/pagos/importado', [PortalController::class, 'applyImportedStatementPayment'])->name('billing.imported-payments.apply');
    Route::patch('/cobranza/pagos/importado/desaplicar', [PortalController::class, 'unapplyImportedStatementPayment'])->name('billing.imported-payments.unapply');
    Route::patch('/cobranza/pagos/importado/concepto', [PortalController::class, 'updateImportedStatementConcept'])->name('billing.imported-payments.update');
    Route::get('/cobranza/estado-importado/abonar-seleccion', [PortalController::class, 'showSelectedStatementRowsPayment'])->name('billing.statement.bulk-apply-form');
    Route::patch('/cobranza/estado-importado/abonar-seleccion', [PortalController::class, 'applySelectedStatementRows'])->name('billing.statement.bulk-apply');
    Route::patch('/cobranza/estado-importado/desaplicar-seleccion', [PortalController::class, 'unapplySelectedStatementRows'])->name('billing.statement.bulk-unapply');
    Route::post('/cobranza/recibos', [PortalController::class, 'storeResidentReceipt'])->name('billing.receipts.store');
    Route::post('/cobranza/recibos/condominio', [PortalController::class, 'storeCondominiumResidentReceipts'])->name('billing.receipts.condominium.store');
    Route::delete('/cobranza/recibos/condominio', [PortalController::class, 'deleteCondominiumResidentReceiptMonth'])->name('billing.receipts.condominium.delete-month');
    Route::post('/cobranza/recibos/condominio/extraordinaria', [PortalController::class, 'storeCondominiumExtraordinaryReceipt'])->name('billing.receipts.condominium.extraordinaria.store');
    Route::delete('/cobranza/recibos/condominio/extraordinaria', [PortalController::class, 'deleteCondominiumExtraordinaryReceipt'])->name('billing.receipts.condominium.extraordinaria.delete');
    Route::get('/cobranza/recibos/condominio/{profile}/unidades', [PortalController::class, 'condominiumUnitsForReceiptsJson'])->name('billing.receipts.condominium.units');
    Route::get('/cobranza/recibos/periodo', [PortalController::class, 'showApplyPeriodReceiptForm'])->name('billing.receipts.apply-period-form');
    Route::post('/cobranza/recibos/periodo/comentarios', [PortalController::class, 'updatePeriodReceipt'])->name('billing.receipts.update-period');
    Route::get('/cobranza/recibos/abonar-seleccion', [PortalController::class, 'showSelectedResidentReceiptsPayment'])->name('billing.receipts.bulk-apply-form');
    Route::patch('/cobranza/recibos/abonar-seleccion', [PortalController::class, 'applySelectedResidentReceipts'])->name('billing.receipts.bulk-apply');
    Route::patch('/cobranza/recibos/desaplicar-seleccion', [PortalController::class, 'unapplySelectedResidentReceipts'])->name('billing.receipts.bulk-unapply');
    Route::patch('/cobranza/recibos/{receipt}', [PortalController::class, 'updateResidentReceipt'])->name('billing.receipts.update');
    Route::get('/cobranza/recibos/{receipt}/aplicar', [PortalController::class, 'showResidentReceiptPayment'])->name('billing.receipts.apply-form');
    Route::patch('/cobranza/recibos/{receipt}/aplicar', [PortalController::class, 'applyResidentReceiptPayment'])->name('billing.receipts.apply');
    Route::patch('/cobranza/recibos/{receipt}/desaplicar', [PortalController::class, 'unapplyResidentReceiptPayment'])->name('billing.receipts.unapply');
    Route::delete('/cobranza/recibos/{receipt}', [PortalController::class, 'deleteResidentReceipt'])->name('billing.receipts.delete');
    Route::get('/cobranza/recibos/{receipt}/pdf', [PortalController::class, 'residentReceiptPdf'])->name('billing.receipts.pdf');
    Route::post('/cobranza/base-adeudos', [PortalController::class, 'importBillingBase'])->name('billing.import-base');
    Route::get('/cobranza/base-adeudos/{baseImport}/descargar', [PortalController::class, 'downloadBillingBaseImport'])->name('billing.import-base.download');
    Route::post('/cobranza/base-adeudos/registros', [PortalController::class, 'storeImportedResidentAccount'])->name('billing.imported-accounts.store');
    Route::put('/cobranza/base-adeudos/registros/{account}', [PortalController::class, 'updateImportedResidentAccount'])->name('billing.imported-accounts.update');
    Route::delete('/cobranza/base-adeudos/registros/{account}', [PortalController::class, 'deleteImportedResidentAccount'])->name('billing.imported-accounts.delete');
    Route::post('/cobranza/plantillas-cartas', [PortalController::class, 'storeBillingLetterTemplates'])->name('billing.letter-templates.store');
    Route::get('/cobranza/cartas-masivas', [PortalController::class, 'bulkAccountStatusLetters'])->name('billing.letters.bulk');
    Route::get('/cobranza/cartas/departamentos/{unit}', [PortalController::class, 'unitAccountStatusLetterPdf'])->name('billing.letters.unit');
    Route::get('/cobranza/cartas/{account}', [PortalController::class, 'accountStatusLetterPdf'])->name('billing.letters.show');
    Route::get('/cobranza/cartas/{account}/recibos/{type}', [PortalController::class, 'importedAccountReceiptsSummary'])
        ->whereIn('type', ['ordinarias', 'extraordinarias'])
        ->name('billing.receipts-summary');
    Route::get('/cobranza/estado-pdf', [PortalController::class, 'billingPdf'])->name('billing.pdf');
    Route::get('/cobranza/recibo/{payment}', [PortalController::class, 'paymentReceiptPdf'])->name('payments.receipt.pdf');
    Route::get('/cobranza/reporte-mensual-residente-pdf', [PortalController::class, 'residentMonthlyReportPdf'])->name('billing.resident.monthly.pdf');
    Route::get('/cobranza/reporte-pdf', [PortalController::class, 'billingReportPdf'])->name('billing.report.pdf');
    Route::get('/cobranza/deudores-pdf', [PortalController::class, 'debtorsReportPdf'])->name('billing.debtors.pdf');
    Route::get('/altas', [PortalController::class, 'altas'])->name('altas');
    Route::get('/configuracion', [PortalController::class, 'settings'])->name('settings');
    Route::post('/configuracion/perfil', [PortalController::class, 'updateSettings'])->name('settings.update');
    Route::delete('/configuracion/condominios', [PortalController::class, 'bulkDestroyCondominiumProfiles'])->name('settings.condominiums.bulk-destroy');
    Route::delete('/configuracion/condominios/{profile}', [PortalController::class, 'destroyCondominiumProfile'])->name('settings.condominiums.destroy');
    Route::get('/configuracion/registro-administrador/{document?}', [PortalController::class, 'adminRegistrationDocument'])->name('settings.admin-registration.document');
    Route::post('/configuracion/infraestructura', [PortalController::class, 'updateInfrastructure'])->name('settings.infrastructure.update');
    Route::post('/configuracion/operacion', [PortalController::class, 'updateOperations'])->name('settings.operations.update');
    Route::delete('/configuracion/operacion/{type}', [PortalController::class, 'destroyOperationRecord'])->name('settings.operations.destroy');
    Route::get('/configuracion/reglamento', [PortalController::class, 'regulationsDocument'])->name('settings.regulations.document');
    Route::get('/configuracion/documentos/{type}', [PortalController::class, 'settingsDocument'])->name('settings.documents.show');
    Route::post('/configuracion/bancario', [PortalController::class, 'updateBanking'])->name('settings.banking.update');
    Route::get('/configuracion/bancario/word', [PortalController::class, 'bankingWordDocument'])->name('settings.banking.word');
    Route::post('/configuracion/base-adeudos', [PortalController::class, 'importBillingBase'])->name('settings.import-base');
    Route::get('/configuracion/base-adeudos/{baseImport}/descargar', [PortalController::class, 'downloadBillingBaseImport'])->name('settings.import-base.download');
    Route::delete('/configuracion/base-adeudos/{baseImport}', [PortalController::class, 'destroyBillingBaseImport'])->name('settings.import-base.destroy');
    Route::post('/configuracion/base-adeudos/registros', [PortalController::class, 'storeImportedResidentAccount'])->name('settings.imported-accounts.store');
    Route::put('/configuracion/base-adeudos/registros/{account}', [PortalController::class, 'updateImportedResidentAccount'])->name('settings.imported-accounts.update');
    Route::delete('/configuracion/base-adeudos/registros/{account}', [PortalController::class, 'deleteImportedResidentAccount'])->name('settings.imported-accounts.delete');
    Route::post('/configuracion/plantillas-cartas', [PortalController::class, 'storeBillingLetterTemplates'])->name('settings.letter-templates.store');
    Route::get('/configuracion/cartas-masivas', [PortalController::class, 'bulkAccountStatusLetters'])->name('settings.letters.bulk');
    Route::get('/configuracion/cartas/departamentos/{unit}', [PortalController::class, 'unitAccountStatusLetterPdf'])->name('settings.letters.unit');
    Route::get('/configuracion/cartas/{account}', [PortalController::class, 'accountStatusLetterPdf'])->name('settings.letters.show');
    Route::post('/configuracion/minutas', [PortalController::class, 'storeAssemblyMinute'])->name('settings.minutes.store');
    Route::get('/configuracion/minutas/{minute}/documento', [PortalController::class, 'assemblyMinuteDocument'])->name('settings.minutes.document');
    Route::get('/configuracion/minutas/{minute}/convocatoria', [PortalController::class, 'assemblyMinuteConvocation'])->name('settings.minutes.convocation');
    Route::delete('/configuracion/minutas/{minute}', [PortalController::class, 'destroyAssemblyMinute'])->name('settings.minutes.destroy');
    Route::post('/configuracion/usuarios', [PortalController::class, 'storeUser'])->name('users.store');
    Route::patch('/configuracion/usuarios/{user}', [PortalController::class, 'updateUser'])->name('users.update');
    Route::delete('/configuracion/usuarios/{user}', [PortalController::class, 'destroyUser'])->name('users.destroy');
});

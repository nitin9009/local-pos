<?php

use App\Http\Controllers\Access\RoleEditorController;
use App\Http\Controllers\Access\RoleIndexController;
use App\Http\Controllers\Accounting\AccountsController;
use App\Http\Controllers\Accounting\FinancialYearsController;
use App\Http\Controllers\Accounting\LedgersController;
use App\Http\Controllers\Accounting\TrialBalanceController;
use App\Http\Controllers\Accounting\VouchersController;
use App\Http\Controllers\Counter\ShiftsController;
use App\Http\Controllers\Counter\WebCounterController;
use App\Http\Controllers\Counter\WebCounterReturnsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Devices\DevicesController;
use App\Http\Controllers\Invitations\AcceptInvitationController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\Masters\CustomerGroupsController;
use App\Http\Controllers\Masters\EInvoicingController;
use App\Http\Controllers\Masters\ImportsController;
use App\Http\Controllers\Masters\ItemCategoriesController;
use App\Http\Controllers\Masters\ItemsController;
use App\Http\Controllers\Masters\PartiesController;
use App\Http\Controllers\Masters\PriceListsController;
use App\Http\Controllers\Masters\TaxRatesController;
use App\Http\Controllers\Masters\UnitsController;
use App\Http\Controllers\NoticesController;
use App\Http\Controllers\People\InvitationsController as PeopleInvitations;
use App\Http\Controllers\People\PeopleController;
use App\Http\Controllers\Platform\PlatformSettingsController;
use App\Http\Controllers\Platform\SupportController;
use App\Http\Controllers\Platform\TenantsController;
use App\Http\Controllers\Sales\BillsController;
use App\Http\Controllers\Settings\BusinessSettingsController;
use App\Http\Controllers\Settings\CompaniesController;
use App\Http\Controllers\Settings\SetupController;
use App\Http\Controllers\Shifts\ShiftsPageController;
use App\Http\Controllers\Stock\OpeningStockController;
use App\Http\Controllers\Stock\StockAdjustmentsController;
use App\Http\Controllers\Stock\StockController;
use App\Http\Controllers\Stock\StockWriteDownsController;
use App\Http\Controllers\Support\SupportAccessController;
use App\Http\Controllers\Tenancy\TenantSelectionController;
use App\Http\Middleware\CheckAnonymiseFirst;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

// Interface language, signed in or not (ADR 0019).
Route::post('locale', LocaleController::class)->middleware('throttle:20,1')->name('locale.update');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // The signed-in user's own tenants (ADR 0019).
    Route::get('tenants', [TenantSelectionController::class, 'index'])->name('tenant.select');
    Route::post('tenants/{tenantId}', [TenantSelectionController::class, 'store'])
        ->whereUuid('tenantId')
        ->middleware('throttle:20,1')
        ->name('tenant.switch');

    // Tenant pages: a chosen tenant, then a permission (ADR 0018).
    Route::middleware('tenant')->group(function () {
        Route::get('roles', RoleIndexController::class)->middleware('can:roles.view')->name('roles.index');

        // The role editor (ADR 0018): RoleService applies the hierarchy.
        Route::middleware('can:roles.manage')->group(function () {
            Route::get('roles/new', [RoleEditorController::class, 'create'])->name('roles.create');
            Route::post('roles', [RoleEditorController::class, 'store'])->middleware('throttle:30,1')->name('roles.store');
            Route::get('roles/{role}/edit', [RoleEditorController::class, 'edit'])->whereUuid('role')->name('roles.edit');
            Route::put('roles/{role}', [RoleEditorController::class, 'update'])->whereUuid('role')->middleware('throttle:30,1')->name('roles.update');
            Route::post('roles/{role}/archive', [RoleEditorController::class, 'archive'])->whereUuid('role')->name('roles.archive');
        });

        // People (ADR 0018): listing needs users.view; changes users.manage,
        // then MembershipService applies the hierarchy.
        Route::get('people', [PeopleController::class, 'index'])->middleware('can:users.view')->name('people.index');
        Route::middleware('can:users.manage')->prefix('people/{membership}')->whereUuid('membership')->name('people.')->group(function () {
            Route::post('roles', [PeopleController::class, 'assignRole'])->middleware('throttle:30,1')->name('roles.assign');
            Route::post('roles/{assignment}/remove', [PeopleController::class, 'removeRole'])->whereUuid('assignment')->name('roles.remove');
            Route::post('deactivate', [PeopleController::class, 'deactivate'])->name('deactivate');
            Route::post('reactivate', [PeopleController::class, 'reactivate'])->name('reactivate');
            // Cashier PINs (ADR 0023): a temporary PIN shown once; unlock.
            Route::post('pin', [PeopleController::class, 'issuePin'])->middleware('throttle:20,1')->name('pin.issue');
            Route::post('pin/unlock', [PeopleController::class, 'unlockPin'])->name('pin.unlock');
        });
        Route::post('people/pins/reset-all', [PeopleController::class, 'resetAllPins'])
            ->middleware(['can:users.manage', 'throttle:5,1'])
            ->name('people.pins.reset-all');

        // The web counter (ADR 0035, W1): sales.bill somewhere for the page;
        // each action checks it at the counter concerned. The preview is
        // asked for as the bill changes, so its limit is generous.
        Route::middleware('can:sales.bill')->prefix('counter')->name('counter.')->group(function () {
            Route::get('/', [WebCounterController::class, 'show'])->name('show');
            Route::get('items', [WebCounterController::class, 'items'])->middleware('throttle:240,1')->name('items');
            Route::post('preview', [WebCounterController::class, 'preview'])->middleware('throttle:240,1')->name('preview');
            Route::post('invoices', [WebCounterController::class, 'save'])->middleware('throttle:60,1')->name('invoices.store');
            Route::get('upi-qr', [WebCounterController::class, 'upiQr'])->middleware('throttle:120,1')->name('upi-qr');
            Route::get('customers', [WebCounterController::class, 'customers'])->middleware('throttle:60,1')->name('customers');
            // "Print again" (A1b-1): a reprint of a document the user saved here, recorded first.
            Route::post('copies', [WebCounterController::class, 'copy'])->middleware('throttle:60,1')->name('copies.store');

            // Returns (W2b-1, ADR 0041): sales.return somewhere; each action
            // checks it at the counter. The preview is asked for as the
            // quantities change, so its limit is generous.
            Route::middleware('can:sales.return')->prefix('returns')->name('returns.')->group(function () {
                Route::get('bill', [WebCounterReturnsController::class, 'bill'])->middleware('throttle:60,1')->name('bill');
                Route::post('preview', [WebCounterReturnsController::class, 'preview'])->middleware('throttle:240,1')->name('preview');
                Route::post('/', [WebCounterReturnsController::class, 'save'])->middleware('throttle:60,1')->name('store');
                // W2b-2: an exchange makes a sale too, so the counter group's
                // can:sales.bill holds here as well, and each action checks both
                // at the counter.
                Route::get('customer', [WebCounterReturnsController::class, 'customer'])->middleware('throttle:60,1')->name('customer');
                Route::post('exchange', [WebCounterReturnsController::class, 'exchange'])->middleware('throttle:60,1')->name('exchange');
            });

            // Shifts (S5-1, ADR 0042): shifts.own somewhere to open, take
            // over, move cash and close; shifts.approve to approve. Each is
            // checked again at the counter.
            Route::middleware('can:shifts.own')->prefix('shifts')->name('shifts.')->group(function () {
                Route::post('/', [ShiftsController::class, 'open'])->middleware('throttle:30,1')->name('open');
                Route::post('take-over', [ShiftsController::class, 'takeOver'])->middleware('throttle:30,1')->name('take-over');
                Route::post('cash', [ShiftsController::class, 'moveCash'])->middleware('throttle:60,1')->name('cash');
                Route::post('close', [ShiftsController::class, 'close'])->middleware('throttle:30,1')->name('close');
            });
            Route::post('shifts/{shift}/approve', [ShiftsController::class, 'approve'])
                ->whereUuid('shift')
                ->middleware(['can:shifts.approve', 'throttle:30,1'])
                ->name('shifts.approve');
            // A bill with lines cleared unsaved, counted on the shift.
            Route::post('cleared-bills', [ShiftsController::class, 'clearedBill'])->middleware('throttle:120,1')->name('cleared-bills.store');
            // The counter's shift as the screen shows it, asked for again now
            // and then: a pay-out recorded on the Shifts page shows here (S5-2).
            Route::get('shift-state', [ShiftsController::class, 'state'])->middleware('throttle:120,1')->name('shifts.state');
        });

        // Shifts (S5-2, ADR 0042 amendment): viewShifts is shifts.approve or
        // shifts.own held somewhere. The page shows each branch's shifts as
        // the user may see them, and every action is checked again at the
        // shift's counter. The web counter uses the same JSON actions.
        Route::middleware('can:viewShifts')->prefix('shifts')->name('shifts.')->group(function () {
            Route::get('/', [ShiftsPageController::class, 'index'])->name('index');
            Route::get('{shift}/report', [ShiftsPageController::class, 'report'])->whereUuid('shift')->middleware('throttle:60,1')->name('report');
            Route::post('{shift}/pay', [ShiftsPageController::class, 'pay'])->whereUuid('shift')->middleware('throttle:30,1')->name('pay');
            Route::post('{shift}/moves/{move}/undo', [ShiftsPageController::class, 'undo'])->whereUuid(['shift', 'move'])->middleware('throttle:30,1')->name('undo');
            Route::post('{shift}/approve', [ShiftsPageController::class, 'approve'])->whereUuid('shift')->middleware(['can:shifts.approve', 'throttle:30,1'])->name('approve');
        });

        // Bills and credit notes (S8, ADR 0043): sales.view somewhere for the
        // lists, each branch, counter and document checked again in the
        // controller; a copy needs sales.reprint at the document's branch or
        // counter. The customer lookup is a POST, so a phone number stays
        // out of URLs and access logs.
        Route::middleware('can:sales.view')->prefix('bills')->name('bills.')->group(function () {
            Route::get('/', [BillsController::class, 'invoices'])->name('index');
            Route::get('credit-notes', [BillsController::class, 'creditNotes'])->name('credit-notes');
            Route::get('invoices/{invoice}', [BillsController::class, 'invoice'])->whereUuid('invoice')->name('invoice');
            Route::get('credit-notes/{note}', [BillsController::class, 'creditNote'])->whereUuid('note')->name('credit-note');
            Route::post('customers', [BillsController::class, 'customers'])->middleware('throttle:60,1')->name('customers');
            Route::post('invoices/{invoice}/copies', [BillsController::class, 'invoiceCopy'])->whereUuid('invoice')->middleware(['can:sales.reprint', 'throttle:60,1'])->name('invoice-copies');
            Route::post('credit-notes/{note}/copies', [BillsController::class, 'creditNoteCopy'])->whereUuid('note')->middleware(['can:sales.reprint', 'throttle:60,1'])->name('credit-note-copies');
        });

        // Counters and devices (ADR 0022): devices.manage somewhere for the
        // page; each change is checked again at the branch concerned.
        Route::middleware('can:devices.manage')->name('devices.')->group(function () {
            Route::get('devices', [DevicesController::class, 'index'])->name('index');
            Route::post('counters', [DevicesController::class, 'storeCounter'])->middleware('throttle:30,1')->name('counters.store');
            Route::put('counters/{counter}', [DevicesController::class, 'renameCounter'])->whereUuid('counter')->middleware('throttle:30,1')->name('counters.rename');
            Route::post('counters/{counter}/archive', [DevicesController::class, 'archiveCounter'])->whereUuid('counter')->name('counters.archive');
            Route::post('counters/{counter}/sign-up-codes', [DevicesController::class, 'createCode'])->whereUuid('counter')->middleware('throttle:10,1')->name('codes.store');
            Route::post('devices/{device}/approve', [DevicesController::class, 'approve'])->whereUuid('device')->middleware('throttle:20,1')->name('approve');
            Route::post('devices/{device}/reject', [DevicesController::class, 'reject'])->whereUuid('device')->name('reject');
            Route::post('devices/{device}/revoke', [DevicesController::class, 'revoke'])->whereUuid('device')->name('revoke');
            Route::post('devices/{device}/handover', [DevicesController::class, 'handover'])->whereUuid('device')->name('handover');
            // The quarantine (ADR 0039): devices.handover at the device's branch, in SyncHeldEntries.
            Route::post('devices/held/{held}/accept', [DevicesController::class, 'acceptHeld'])->whereUuid('held')->middleware('throttle:30,1')->name('held.accept');
            Route::post('devices/held/{held}/reject', [DevicesController::class, 'rejectHeld'])->whereUuid('held')->middleware('throttle:30,1')->name('held.reject');
            // Held counter bills (ADR 0044): devices.handover at the device's branch, in DeviceBillHolds.
            Route::post('devices/bills/{hold}/accept', [DevicesController::class, 'acceptBill'])->whereUuid('hold')->middleware('throttle:30,1')->name('bills.accept');
            Route::post('devices/bills/{hold}/reject', [DevicesController::class, 'rejectBill'])->whereUuid('hold')->middleware('throttle:30,1')->name('bills.reject');
            // Held counter pay-outs (S7b-3b): devices.handover at the counter's branch, in HeldPayOuts.
            Route::post('devices/pay-outs/{hold}/decide', [DevicesController::class, 'decidePayOut'])->whereUuid('hold')->middleware('throttle:30,1')->name('pay-outs.decide');
        });

        // The member's own notices (ADR 0023 amendment): self-service.
        Route::get('notices', [NoticesController::class, 'index'])->name('notices.index');
        Route::post('notices/read', [NoticesController::class, 'markAllRead'])->name('notices.read-all');
        Route::post('notices/{notice}/read', [NoticesController::class, 'markRead'])->whereUuid('notice')->name('notices.read');

        // Support access to this business (ADR 0024): see and end with
        // support.view; the owner approves (SupportAccess checks).
        Route::middleware('can:support.view')->prefix('support-access')->name('support-access.')->group(function () {
            Route::get('/', [SupportAccessController::class, 'index'])->name('index');
            Route::get('{session}', [SupportAccessController::class, 'show'])->whereUuid('session')->name('show');
            Route::post('{session}/approve', [SupportAccessController::class, 'approve'])->whereUuid('session')->middleware('throttle:10,1')->name('approve');
            Route::post('{session}/deny', [SupportAccessController::class, 'deny'])->whereUuid('session')->name('deny');
            Route::post('{session}/end', [SupportAccessController::class, 'end'])->whereUuid('session')->name('end');
            Route::post('elevations/{elevation}/approve', [SupportAccessController::class, 'approveElevation'])->whereUuid('elevation')->middleware('throttle:10,1')->name('elevations.approve');
            Route::post('elevations/{elevation}/deny', [SupportAccessController::class, 'denyElevation'])->whereUuid('elevation')->name('elevations.deny');
            Route::post('elevations/{elevation}/end', [SupportAccessController::class, 'endElevation'])->whereUuid('elevation')->name('elevations.end');
        });

        // Business settings (ADR 0025): see with settings.view; each change
        // is checked again against the setting's own permission and level.
        Route::get('business-settings', [BusinessSettingsController::class, 'index'])->middleware('can:settings.view')->name('business-settings.index');
        Route::middleware(['can:settings.manage', 'throttle:60,1'])->group(function () {
            Route::put('business-settings', [BusinessSettingsController::class, 'update'])->name('business-settings.update');
            Route::post('business-settings/reset', [BusinessSettingsController::class, 'reset'])->name('business-settings.reset');
            // The business profile: companies.manage at the company too, in CompanyService.
            Route::put('business-settings/profile/{company}', [BusinessSettingsController::class, 'profile'])->whereUuid('company')->name('business-settings.profile');
        });

        // Companies and branches (ADR 0045): see with companies.view; add a
        // company with companies.manage for the whole business, a branch
        // with branches.manage at its company (CompanyService checks both).
        Route::get('companies', [CompaniesController::class, 'index'])->middleware('can:companies.view')->name('companies.index');
        Route::post('companies', [CompaniesController::class, 'store'])->middleware(['can:companies.manage', 'throttle:30,1'])->name('companies.store');
        Route::post('companies/branches', [CompaniesController::class, 'storeBranch'])->middleware(['can:branches.manage', 'throttle:30,1'])->name('companies.branches.store');
        // A company's directors (ADR 0044 D2): companies.manage at the company, in CompanyDirectors.
        Route::post('companies/directors', [CompaniesController::class, 'storeDirector'])->middleware(['can:companies.manage', 'throttle:30,1'])->name('companies.directors.store');
        Route::post('companies/directors/{director}/archive', [CompaniesController::class, 'archiveDirector'])->whereUuid('director')->middleware(['can:companies.manage', 'throttle:30,1'])->name('companies.directors.archive');
        Route::post('companies/directors/{director}/restore', [CompaniesController::class, 'restoreDirector'])->whereUuid('director')->middleware(['can:companies.manage', 'throttle:30,1'])->name('companies.directors.restore');

        // Units and tax rates (ADR 0026): see with the view key; change with
        // the manage key, then a role for the whole business (MasterAccess).
        Route::get('units', [UnitsController::class, 'index'])->middleware('can:units.view')->name('units.index');
        Route::middleware(['can:units.manage', 'throttle:30,1'])->name('units.')->group(function () {
            Route::post('units', [UnitsController::class, 'store'])->name('store');
            Route::put('units/{unit}', [UnitsController::class, 'update'])->whereUuid('unit')->name('update');
            Route::post('units/{unit}/archive', [UnitsController::class, 'archive'])->whereUuid('unit')->name('archive');
            Route::post('units/{unit}/restore', [UnitsController::class, 'restore'])->whereUuid('unit')->name('restore');
            Route::post('unit-conversions', [UnitsController::class, 'storeConversion'])->name('conversions.store');
            Route::post('unit-conversions/{conversion}/archive', [UnitsController::class, 'archiveConversion'])->whereUuid('conversion')->name('conversions.archive');
        });
        Route::get('tax-rates', [TaxRatesController::class, 'index'])->middleware('can:taxes.view')->name('tax-rates.index');
        Route::middleware(['can:taxes.manage', 'throttle:30,1'])->prefix('tax-rates')->name('tax-rates.')->group(function () {
            Route::post('/', [TaxRatesController::class, 'store'])->name('store');
            Route::put('{taxRate}', [TaxRatesController::class, 'rename'])->whereUuid('taxRate')->name('rename');
            Route::post('{taxRate}/archive', [TaxRatesController::class, 'archive'])->whereUuid('taxRate')->name('archive');
            Route::post('{taxRate}/restore', [TaxRatesController::class, 'restore'])->whereUuid('taxRate')->name('restore');
            Route::post('{taxRate}/versions', [TaxRatesController::class, 'storeVersion'])->whereUuid('taxRate')->name('versions.store');
            Route::post('{taxRate}/history', [TaxRatesController::class, 'storeHistory'])->whereUuid('taxRate')->name('history.store');
            Route::put('versions/{version}', [TaxRatesController::class, 'updateVersion'])->whereUuid('version')->name('versions.update');
        });

        // The item master (ADR 0028): see with items.view; change with
        // items.manage, and ItemService asks for it for the whole business
        // for prices, tax, HSN and archiving.
        Route::middleware('can:items.view')->group(function () {
            Route::get('items', [ItemsController::class, 'index'])->name('items.index');
            Route::get('items/{item}', [ItemsController::class, 'edit'])->whereUuid('item')->name('items.edit');
            Route::get('item-categories', [ItemCategoriesController::class, 'index'])->name('item-categories.index');
        });
        Route::get('items/new', [ItemsController::class, 'create'])->middleware('can:items.manage')->name('items.create');
        Route::middleware(['can:items.manage', 'throttle:60,1'])->group(function () {
            Route::post('items', [ItemsController::class, 'store'])->name('items.store');
            Route::put('items/{item}', [ItemsController::class, 'update'])->whereUuid('item')->name('items.update');
            Route::post('items/{item}/archive', [ItemsController::class, 'archive'])->whereUuid('item')->name('items.archive');
            Route::post('items/{item}/restore', [ItemsController::class, 'restore'])->whereUuid('item')->name('items.restore');
            Route::post('items/{item}/variants', [ItemsController::class, 'storeVariant'])->whereUuid('item')->name('items.variants.store');
            Route::put('item-variants/{variant}', [ItemsController::class, 'updateVariant'])->whereUuid('variant')->name('items.variants.update');
            Route::post('item-variants/{variant}/archive', [ItemsController::class, 'archiveVariant'])->whereUuid('variant')->name('items.variants.archive');
            Route::post('item-variants/{variant}/restore', [ItemsController::class, 'restoreVariant'])->whereUuid('variant')->name('items.variants.restore');
            Route::post('items/{item}/packs', [ItemsController::class, 'storePack'])->whereUuid('item')->name('items.packs.store');
            Route::put('item-packs/{pack}', [ItemsController::class, 'updatePack'])->whereUuid('pack')->name('items.packs.update');
            Route::post('item-packs/{pack}/archive', [ItemsController::class, 'archivePack'])->whereUuid('pack')->name('items.packs.archive');
            Route::post('item-packs/{pack}/restore', [ItemsController::class, 'restorePack'])->whereUuid('pack')->name('items.packs.restore');
            Route::post('item-variants/{variant}/barcodes', [ItemsController::class, 'storeBarcode'])->whereUuid('variant')->name('items.barcodes.store');
            Route::post('item-barcodes/{barcode}/archive', [ItemsController::class, 'archiveBarcode'])->whereUuid('barcode')->name('items.barcodes.archive');
            Route::post('item-categories', [ItemCategoriesController::class, 'storeCategory'])->name('item-categories.store');
            Route::put('item-categories/{category}', [ItemCategoriesController::class, 'renameCategory'])->whereUuid('category')->name('item-categories.update');
            Route::post('item-categories/{category}/archive', [ItemCategoriesController::class, 'archiveCategory'])->whereUuid('category')->name('item-categories.archive');
            Route::post('item-categories/{category}/restore', [ItemCategoriesController::class, 'restoreCategory'])->whereUuid('category')->name('item-categories.restore');
            Route::post('brands', [ItemCategoriesController::class, 'storeBrand'])->name('brands.store');
            Route::put('brands/{brand}', [ItemCategoriesController::class, 'renameBrand'])->whereUuid('brand')->name('brands.update');
            Route::post('brands/{brand}/archive', [ItemCategoriesController::class, 'archiveBrand'])->whereUuid('brand')->name('brands.archive');
            Route::post('brands/{brand}/restore', [ItemCategoriesController::class, 'restoreBrand'])->whereUuid('brand')->name('brands.restore');
        });

        // Customers and suppliers (ADR 0029): see with parties.view; change
        // with parties.manage, and PartyService asks for it for the whole
        // business for credit and archiving, and for the owner to anonymise.
        Route::middleware('can:parties.view')->group(function () {
            Route::get('parties', [PartiesController::class, 'index'])->name('parties.index');
            Route::get('parties/{party}', [PartiesController::class, 'edit'])->whereUuid('party')->name('parties.edit');
            Route::get('customer-groups', [CustomerGroupsController::class, 'index'])->name('customer-groups.index');
        });
        Route::get('parties/new', [PartiesController::class, 'create'])->middleware('can:parties.manage')->name('parties.create');
        Route::middleware(['can:parties.manage', 'throttle:60,1'])->group(function () {
            Route::post('parties', [PartiesController::class, 'store'])->name('parties.store');
            Route::put('parties/{party}', [PartiesController::class, 'update'])->whereUuid('party')->name('parties.update');
            Route::post('parties/{party}/archive', [PartiesController::class, 'archive'])->whereUuid('party')->name('parties.archive');
            Route::post('parties/{party}/restore', [PartiesController::class, 'restore'])->whereUuid('party')->name('parties.restore');
            // It can't be undone, so it asks for the password again, as
            // turning off two-factor sign-in does: after checking that it
            // may be done, so nobody types a password only to be refused.
            Route::post('parties/{party}/anonymise', [PartiesController::class, 'anonymise'])->whereUuid('party')->middleware([CheckAnonymiseFirst::class, RequirePassword::class])->name('parties.anonymise');
            Route::post('customer-groups', [CustomerGroupsController::class, 'store'])->name('customer-groups.store');
            Route::put('customer-groups/{group}', [CustomerGroupsController::class, 'update'])->whereUuid('group')->name('customer-groups.update');
            Route::post('customer-groups/{group}/archive', [CustomerGroupsController::class, 'archive'])->whereUuid('group')->name('customer-groups.archive');
            Route::post('customer-groups/{group}/restore', [CustomerGroupsController::class, 'restore'])->whereUuid('group')->name('customer-groups.restore');
        });

        // Imports (ADR 0033): items and packs need items.manage, customers and
        // suppliers parties.manage, opening stock stock.adjust and opening
        // balances vouchers.post (somewhere: each branch or company is
        // checked again). Imports asks again, refuses support access, and
        // lets only the person who uploaded a file confirm it; each record's
        // own service checks its rights as it saves. The controller takes
        // the kind from the route's name.
        foreach (['items' => 'items.manage', 'parties' => 'parties.manage', 'opening_stock' => 'stock.adjust', 'opening_balances' => 'vouchers.post', 'packs' => 'items.manage'] as $kind => $permission) {
            Route::middleware("can:{$permission}")->prefix('imports/'.str_replace('_', '-', $kind))->name("imports.{$kind}.")->group(function () {
                Route::get('/', [ImportsController::class, 'index'])->name('index');
                Route::get('{import}', [ImportsController::class, 'show'])->whereUuid('import')->name('show');
                Route::post('/', [ImportsController::class, 'store'])->middleware('throttle:10,1')->name('store');
                Route::post('{import}/confirm', [ImportsController::class, 'confirm'])->whereUuid('import')->middleware('throttle:60,1')->name('confirm');
                Route::post('{import}/carry-on', [ImportsController::class, 'carryOn'])->whereUuid('import')->middleware('throttle:60,1')->name('carry-on');
            });
        }

        // Price lists (ADR 0030): see with price_lists.view; every change
        // needs price_lists.manage, which PriceListService asks for for the
        // whole business.
        Route::middleware('can:price_lists.view')->group(function () {
            Route::get('price-lists', [PriceListsController::class, 'index'])->name('price-lists.index');
            Route::get('price-lists/{list}', [PriceListsController::class, 'show'])->whereUuid('list')->name('price-lists.show');
        });
        Route::middleware(['can:price_lists.manage', 'throttle:60,1'])->group(function () {
            Route::post('price-lists', [PriceListsController::class, 'store'])->name('price-lists.store');
            Route::put('price-lists/{list}', [PriceListsController::class, 'update'])->whereUuid('list')->name('price-lists.update');
            Route::post('price-lists/{list}/archive', [PriceListsController::class, 'archive'])->whereUuid('list')->name('price-lists.archive');
            Route::post('price-lists/{list}/restore', [PriceListsController::class, 'restore'])->whereUuid('list')->name('price-lists.restore');
            Route::put('price-lists/{list}/items/{item}', [PriceListsController::class, 'updatePrices'])->whereUuid(['list', 'item'])->name('price-lists.prices.update');
            Route::post('price-lists/{list}/groups', [PriceListsController::class, 'storeGroup'])->whereUuid('list')->name('price-lists.groups.store');
            Route::post('price-lists/{list}/groups/{group}/remove', [PriceListsController::class, 'removeGroup'])->whereUuid(['list', 'group'])->name('price-lists.groups.remove');
        });

        // The books (ADR 0031): see with accounts.view; each change is
        // checked again at the company. Locking is for Admins only.
        Route::middleware('can:accounts.view')->group(function () {
            Route::get('accounts', [AccountsController::class, 'index'])->name('accounts.index');
            Route::get('financial-years', [FinancialYearsController::class, 'index'])->name('financial-years.index');
            Route::get('vouchers', [VouchersController::class, 'index'])->name('vouchers.index');
            Route::get('vouchers/{voucher}', [VouchersController::class, 'show'])->whereUuid('voucher')->name('vouchers.show');
            Route::get('accounts/{account}/ledger', [LedgersController::class, 'account'])->whereUuid('account')->name('ledgers.account');
            Route::get('parties/{party}/ledger', [LedgersController::class, 'party'])->whereUuid('party')->name('ledgers.party');
            Route::get('trial-balance', [TrialBalanceController::class, 'index'])->name('trial-balance.index');
        });
        // Posting (ADR 0031 §5): PostingService checks the permission at the
        // company again, and never posts for support access.
        Route::middleware('can:vouchers.post')->group(function () {
            Route::get('journals/create', [VouchersController::class, 'createJournal'])->name('journals.create');
            Route::get('opening-balances/create', [VouchersController::class, 'createOpening'])->name('opening-balances.create');
        });
        Route::middleware(['can:vouchers.post', 'throttle:60,1'])->group(function () {
            Route::post('journals', [VouchersController::class, 'storeJournal'])->name('journals.store');
            Route::post('opening-balances', [VouchersController::class, 'storeOpening'])->name('opening-balances.store');
        });
        // Opening stock and stock adjustments (ADR 0032): stock.adjust
        // somewhere for the form; the branch is checked again, and support
        // never posts.
        // The stock ledger's reads and the adjustments list (ADR 0032):
        // stock.view somewhere; the controllers list only branches where
        // the user holds it.
        Route::middleware('can:stock.view')->group(function () {
            Route::get('stock', [StockController::class, 'index'])->name('stock.index');
            Route::get('stock/variants/{variant}', [StockController::class, 'ledger'])->whereUuid('variant')->name('stock.ledger');
            Route::get('stock/adjustments', [StockAdjustmentsController::class, 'index'])->name('stock-adjustments.index');
            // A write-down run (ADR 0032, #121): stock.view at its branch, checked by the controller.
            Route::get('stock/write-downs/{writeDown}', [StockWriteDownsController::class, 'show'])->whereUuid('writeDown')->name('stock-write-downs.show');
        });
        // Writing stock down to net realisable value: stock.adjust somewhere; the service checks the branch and see_cost_and_margin.
        Route::get('stock/write-downs/create', [StockWriteDownsController::class, 'create'])->middleware('can:stock.adjust')->name('stock-write-downs.create');
        Route::post('stock/write-downs', [StockWriteDownsController::class, 'store'])->middleware(['can:stock.adjust', 'throttle:30,1'])->name('stock-write-downs.store');
        // Writing it back when NRV has risen (#121 part 2): the same rights.
        Route::get('stock/write-backs/create', [StockWriteDownsController::class, 'createBack'])->middleware('can:stock.adjust')->name('stock-write-backs.create');
        Route::post('stock/write-backs', [StockWriteDownsController::class, 'storeBack'])->middleware(['can:stock.adjust', 'throttle:30,1'])->name('stock-write-backs.store');
        Route::get('stock/adjustments/create', [StockAdjustmentsController::class, 'create'])->middleware('can:stock.adjust')->name('stock-adjustments.create');
        Route::post('stock/adjustments', [StockAdjustmentsController::class, 'store'])->middleware(['can:stock.adjust', 'throttle:60,1'])->name('stock-adjustments.store');
        Route::get('opening-stock', [OpeningStockController::class, 'create'])->middleware('can:stock.adjust')->name('opening-stock.create');
        Route::post('opening-stock', [OpeningStockController::class, 'store'])->middleware(['can:stock.adjust', 'throttle:60,1'])->name('opening-stock.store');
        Route::middleware(['can:vouchers.reverse', 'throttle:30,1'])->group(function () {
            Route::post('vouchers/{voucher}/reverse', [VouchersController::class, 'reverse'])->whereUuid('voucher')->name('vouchers.reverse');
        });
        Route::middleware(['can:accounts.manage', 'throttle:60,1'])->group(function () {
            Route::post('accounts', [AccountsController::class, 'store'])->name('accounts.store');
            Route::put('accounts/{account}', [AccountsController::class, 'update'])->whereUuid('account')->name('accounts.update');
            Route::post('accounts/{account}/archive', [AccountsController::class, 'archive'])->whereUuid('account')->name('accounts.archive');
            Route::post('accounts/{account}/restore', [AccountsController::class, 'restore'])->whereUuid('account')->name('accounts.restore');
            Route::post('account-groups', [AccountsController::class, 'storeGroup'])->name('account-groups.store');
            Route::put('account-groups/{group}', [AccountsController::class, 'renameGroup'])->whereUuid('group')->name('account-groups.update');
            Route::post('account-groups/{group}/archive', [AccountsController::class, 'archiveGroup'])->whereUuid('group')->name('account-groups.archive');
            Route::post('account-groups/{group}/restore', [AccountsController::class, 'restoreGroup'])->whereUuid('group')->name('account-groups.restore');
        });
        Route::middleware(['can:financial_years.manage', 'throttle:20,1'])->prefix('financial-years')->name('financial-years.')->group(function () {
            Route::post('open', [FinancialYearsController::class, 'open'])->name('open');
            Route::post('begin', [FinancialYearsController::class, 'changeBegin'])->name('begin');
            Route::post('annual-return', [FinancialYearsController::class, 'annualReturn'])->name('annual-return');
        });
        Route::middleware(['can:financial_years.lock', 'throttle:20,1'])->prefix('financial-years')->name('financial-years.')->group(function () {
            Route::post('lock', [FinancialYearsController::class, 'lock'])->name('lock');
            Route::post('unlock', [FinancialYearsController::class, 'unlock'])->name('unlock');
        });

        // E-invoicing coverage (ADR 0026 §6): see with taxes.view; declaring a
        // PAN's turnover needs taxes.manage at one of its companies.
        Route::get('e-invoicing', [EInvoicingController::class, 'index'])->middleware('can:taxes.view')->name('einvoicing.index');
        Route::post('e-invoicing/declarations', [EInvoicingController::class, 'store'])->middleware(['can:taxes.manage', 'throttle:30,1'])->name('einvoicing.declare');

        // The setup wizard skeleton (ADR 0025 §7).
        Route::middleware('can:settings.manage')->prefix('setup')->name('setup.')->group(function () {
            Route::get('/', [SetupController::class, 'show'])->name('show');
            Route::post('business', [SetupController::class, 'business'])->middleware('throttle:20,1')->name('business');
            Route::post('invoice', [SetupController::class, 'invoice'])->middleware('throttle:20,1')->name('invoice');
            Route::post('steps/{step}', [SetupController::class, 'complete'])->whereIn('step', ['printer', 'items'])->name('complete');
        });

        // Invitations to join this business (ADR 0020).
        Route::middleware('can:users.manage')->prefix('people/invitations')->name('people.invitations.')->group(function () {
            Route::get('/', [PeopleInvitations::class, 'index'])->name('index');
            Route::post('/', [PeopleInvitations::class, 'store'])->middleware('throttle:20,1')->name('store');
            Route::post('{invitation}/resend', [PeopleInvitations::class, 'resend'])->whereUuid('invitation')->middleware('throttle:20,1')->name('resend');
            Route::post('{invitation}/revoke', [PeopleInvitations::class, 'revoke'])->whereUuid('invitation')->name('revoke');
        });
    });

    // Support access, the Super Admin's side (ADR 0024).
    Route::middleware('can:platform.support.access')->prefix('platform')->name('platform.support.')->group(function () {
        Route::get('tenants/{tenant}/support', [SupportController::class, 'show'])->whereUuid('tenant')->name('show');
        Route::post('tenants/{tenant}/support', [SupportController::class, 'store'])->whereUuid('tenant')->middleware('throttle:support-action')->name('store');
        Route::post('tenants/{tenant}/support/{session}/enter', [SupportController::class, 'enter'])->whereUuid(['tenant', 'session'])->middleware('throttle:support-action')->name('enter');
        Route::post('support/step-up', [SupportController::class, 'stepUp'])->middleware('throttle:support-step-up')->name('step-up');
        Route::post('support/leave', [SupportController::class, 'leave'])->name('leave');
        Route::post('support/end', [SupportController::class, 'end'])->name('end');
        Route::post('support/elevations', [SupportController::class, 'requestElevation'])->middleware('throttle:support-action')->name('elevations.store');
    });

    // Platform defaults (ADR 0025).
    Route::middleware('can:platform.settings.manage')->prefix('platform')->name('platform.settings.')->group(function () {
        Route::get('settings', [PlatformSettingsController::class, 'index'])->name('index');
        Route::put('settings', [PlatformSettingsController::class, 'update'])->middleware('throttle:30,1')->name('update');
    });

    // Platform pages, for Super Admins (ADR 0012).
    Route::middleware('can:platform.tenants.manage')->prefix('platform')->name('platform.')->group(function () {
        Route::get('tenants', [TenantsController::class, 'index'])->name('tenants.index');
        Route::post('invitations', [TenantsController::class, 'store'])->middleware('throttle:20,1')->name('invitations.store');
        Route::post('invitations/{invitation}/resend', [TenantsController::class, 'resend'])->whereUuid('invitation')->middleware('throttle:20,1')->name('invitations.resend');
        Route::post('invitations/{invitation}/revoke', [TenantsController::class, 'revoke'])->whereUuid('invitation')->name('invitations.revoke');
    });
});

// Invitation links (ADR 0020): signed and expiring, open to guests, single use.
Route::middleware('signed')->prefix('invitations')->name('invitations.')->group(function () {
    Route::get('business/{invitation}', [AcceptInvitationController::class, 'showOwner'])->whereUuid('invitation')->name('owner.show');
    Route::post('business/{invitation}', [AcceptInvitationController::class, 'acceptOwner'])->whereUuid('invitation')->middleware('throttle:10,1')->name('owner.accept');
    Route::get('{tenant}/{invitation}', [AcceptInvitationController::class, 'showMember'])->whereUuid(['tenant', 'invitation'])->name('member.show');
    Route::post('{tenant}/{invitation}', [AcceptInvitationController::class, 'acceptMember'])->whereUuid(['tenant', 'invitation'])->middleware('throttle:10,1')->name('member.accept');
});

require __DIR__.'/settings.php';

// Recovery codes are shown once and never fetched (ADR 0017, amendments of
// 1 Dec 2026). Fortify registers GET user/two-factor-recovery-codes; remove
// it outright so it is a 404 for everyone, signed in or not, confirmed or
// not. Regenerating (POST) stays. Fortify's routes are registered before
// this file loads, and `route:cache` captures the collection without it.
$kept = new RouteCollection;
foreach (Route::getRoutes()->getRoutes() as $route) {
    if ($route->getName() !== 'two-factor.recovery-codes') {
        $kept->add($route);
    }
}
Route::setRoutes($kept);

// With only the POST left, a GET would be a 405. Answer 404 instead, to
// everyone, before any sign-in or password check.
Route::get('user/two-factor-recovery-codes', fn () => abort(404))->name('two-factor.recovery-codes.removed');

// Any other address: a 404 inside the web middleware, so ErrorPage has the
// shared props and a signed-in user keeps the sidebar. Every method but
// OPTIONS, so a POST to an address with no route is a 404 too, not a 405
// (`POST /register`, ADR 0012). It only refuses, so it skips the CSRF check:
// an unknown address is a 404, never "Page expired".
Route::match(['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], '{fallbackPlaceholder}', fn () => abort(404))
    ->where('fallbackPlaceholder', '.*')
    ->fallback()
    ->withoutMiddleware(PreventRequestForgery::class)
    ->name('not-found');

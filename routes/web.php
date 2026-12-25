<?php

use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\ReportExportController;
use App\Http\Controllers\Admin\SettlementController;
use App\Http\Controllers\Seller\SellerController;
use App\Http\Controllers\PromoShareController;
use App\Http\Controllers\TrackController;
use Illuminate\Support\Facades\Route;

// Public live tracking pages (no auth required)
// Delivery / moving must be declared before the ride route so the literal
// "delivery_moving" segment is never swallowed by the {token} wildcard.
Route::get('/track/delivery_moving/{token}', [TrackController::class, 'showDelivery'])->name('track.delivery');
Route::get('/track/{token}', [TrackController::class, 'show'])->name('track.show');

// Public promo coupon share page (no auth required) — the link passengers forward to friends.
Route::get('/promo/{code}', [PromoShareController::class, 'show'])->name('promo.show');

Route::get('/', function () {
    return redirect()->route('admin.login');
});

// Public "how to delete your account" page — the account-deletion URL that
// Google Play requires in the store listing.
Route::view('/delete-account', 'delete-account')->name('account.delete');

// Public Privacy Policy — the App Store / Play listing link and the app's
// PRIVACY_URL. Text: resources/legal/privacy-policy.md. The contact email is
// the same MAIL_FROM_ADDRESS the delete-account page shows.
Route::get('/privacy', function () {
    $email = e(config('mail.from.address'));
    $md = str_replace('{{CONTACT_EMAIL}}', "[{$email}](mailto:{$email})",
        file_get_contents(resource_path('legal/privacy-policy.md')));

    return response()
        ->view('legal', [
            'title' => 'Privacy Policy',
            'html'  => \Illuminate\Support\Str::markdown($md, ['html_input' => 'strip', 'allow_unsafe_links' => false]),
        ])
        ->header('Cache-Control', 'public, max-age=300');
})->name('legal.privacy');

// Public Terms of Service (TERMS_URL in the app). Users agree to them when they
// sign up; they state the zero-tolerance rule for objectionable content (App
// Store Guideline 1.2). Text: resources/legal/terms-of-service.md.
Route::get('/terms', function () {
    $email = e(config('mail.from.address'));
    $md = str_replace('{{CONTACT_EMAIL}}', "[{$email}](mailto:{$email})",
        file_get_contents(resource_path('legal/terms-of-service.md')));

    return response()
        ->view('legal', [
            'title' => 'Terms of Service',
            'html'  => \Illuminate\Support\Str::markdown($md, ['html_input' => 'strip', 'allow_unsafe_links' => false]),
        ])
        ->header('Cache-Control', 'public, max-age=300');
})->name('legal.terms');

Route::get('admin/login', [AdminController::class, 'showLogin'])->name('admin.login');
Route::post('admin/login', [AdminController::class, 'login'])->middleware('throttle:login')->name('admin.login.post');
Route::post('admin/logout', [AdminController::class, 'logout'])->name('admin.logout');

Route::prefix('admin')->middleware(\App\Http\Middleware\AdminAuth::class)->group(function () {
    Route::get('/', [AdminController::class, 'dashboard'])->name('admin.dashboard');

    // Notifications (header bell, realtime over Reverb)
    Route::get('notifications',                       [NotificationController::class, 'index'])->name('admin.notifications');
    Route::get('notifications/feed',                  [NotificationController::class, 'feed'])->name('admin.notifications.feed');
    Route::post('notifications/read-all',             [NotificationController::class, 'markAllRead'])->name('admin.notifications.read-all');
    Route::get('notifications/{notification}/open',   [NotificationController::class, 'open'])->name('admin.notifications.open');
    Route::post('broadcasting/auth',                  [NotificationController::class, 'broadcastAuth'])->name('admin.broadcasting.auth');

    // Driver Approvals
    Route::get('drivers', [AdminController::class, 'drivers'])->name('admin.drivers');
    Route::get('drivers/{driver}', [AdminController::class, 'showDriver'])->name('admin.drivers.show');
    Route::post('drivers/{driver}/approve', [AdminController::class, 'approveDriver'])->name('admin.drivers.approve');
    Route::post('drivers/{driver}/penalize', [AdminController::class, 'penalizeDriver'])->name('admin.drivers.penalize');
    Route::delete('drivers/{driver}/penalty', [AdminController::class, 'clearDriverPenalty'])->name('admin.drivers.penalty.clear');
    Route::post('drivers/{driver}/documents/{document}/review', [AdminController::class, 'reviewDocument'])->name('admin.drivers.documents.review');

    // Users — gated behind the "manage-users" Spatie permission
    Route::middleware('permission:manage-users')->group(function () {
        Route::get('users', [AdminController::class, 'users'])->name('admin.users');
        Route::post('users', [AdminController::class, 'storeUser'])->name('admin.users.store');
        Route::put('users/{user}', [AdminController::class, 'updateUser'])->name('admin.users.update');
        Route::delete('users/{user}', [AdminController::class, 'destroyUser'])->name('admin.users.destroy');
    });

    // Roles & Permissions — gated behind the "manage-roles" permission
    Route::middleware('permission:manage-roles')->group(function () {
        Route::get('roles', [AdminController::class, 'roles'])->name('admin.roles');
        Route::post('roles', [AdminController::class, 'storeRole'])->name('admin.roles.store');
        Route::put('roles/{role}', [AdminController::class, 'updateRole'])->name('admin.roles.update');
        Route::delete('roles/{role}', [AdminController::class, 'destroyRole'])->name('admin.roles.destroy');
        Route::post('roles/assign', [AdminController::class, 'assignRole'])->name('admin.roles.assign');
    });

    // Vehicles
    Route::get('vehicles', [AdminController::class, 'vehicles'])->name('admin.vehicles');
    Route::post('vehicles', [AdminController::class, 'storeVehicle'])->name('admin.vehicles.store');
    Route::put('vehicles/{vehicle}', [AdminController::class, 'updateVehicle'])->name('admin.vehicles.update');
    Route::delete('vehicles/{vehicle}', [AdminController::class, 'destroyVehicle'])->name('admin.vehicles.destroy');
    Route::post('vehicles/{vehicle}/images', [AdminController::class, 'storeVehicleImage'])->name('admin.vehicles.images.store');
    Route::delete('vehicles/{vehicle}/images', [AdminController::class, 'destroyVehicleImage'])->name('admin.vehicles.images.destroy');

    // Rides
    Route::get('rides', [AdminController::class, 'rides'])->name('admin.rides');
    Route::get('rides/{ride}', [AdminController::class, 'showRide'])->name('admin.rides.show');
    Route::post('rides', [AdminController::class, 'storeRide'])->name('admin.rides.store');
    Route::put('rides/{ride}', [AdminController::class, 'updateRide'])->name('admin.rides.update');
    Route::delete('rides/{ride}', [AdminController::class, 'destroyRide'])->name('admin.rides.destroy');

    // Deliveries
    Route::get('deliveries', [AdminController::class, 'deliveries'])->name('admin.deliveries');
    Route::get('deliveries/{delivery}', [AdminController::class, 'showDelivery'])->name('admin.deliveries.show');
    Route::post('deliveries', [AdminController::class, 'storeDelivery'])->name('admin.deliveries.store');
    Route::put('deliveries/{delivery}', [AdminController::class, 'updateDelivery'])->name('admin.deliveries.update');
    Route::delete('deliveries/{delivery}', [AdminController::class, 'destroyDelivery'])->name('admin.deliveries.destroy');
    Route::post('deliveries/{delivery}/assign', [AdminController::class, 'assignDelivery'])->name('admin.deliveries.assign');
    Route::post('deliveries/{delivery}/complete', [AdminController::class, 'completeDelivery'])->name('admin.deliveries.complete');

    // Marketplace
    Route::get('marketplace', [AdminController::class, 'marketplace'])->name('admin.marketplace');
    Route::post('marketplace', [AdminController::class, 'storeMarketplace'])->name('admin.marketplace.store');
    Route::put('marketplace/{item}', [AdminController::class, 'updateMarketplace'])->name('admin.marketplace.update');
    Route::delete('marketplace/{item}', [AdminController::class, 'destroyMarketplace'])->name('admin.marketplace.destroy');
    Route::delete('marketplace-images/{image}', [AdminController::class, 'destroyMarketplaceImage'])->name('admin.marketplace.images.destroy');

    // Marketplace Orders
    Route::get('marketplace-orders', [AdminController::class, 'marketplaceOrders'])->name('admin.marketplace-orders');
    Route::post('marketplace-orders/{order}/confirm', [AdminController::class, 'confirmMarketplaceOrder'])->name('admin.marketplace-orders.confirm');
    Route::post('marketplace-orders/{order}/complete', [AdminController::class, 'completeMarketplaceOrder'])->name('admin.marketplace-orders.complete');
    Route::post('marketplace-orders/{order}/cancel', [AdminController::class, 'cancelMarketplaceOrder'])->name('admin.marketplace-orders.cancel');

    // Car Rentals
    Route::get('car-rentals', [AdminController::class, 'carRentals'])->name('admin.car-rentals');
    Route::post('car-rentals/{rental}/confirm', [AdminController::class, 'confirmCarRental'])->name('admin.car-rentals.confirm');
    Route::post('car-rentals/{rental}/complete', [AdminController::class, 'completeCarRental'])->name('admin.car-rentals.complete');
    Route::post('car-rentals/{rental}/cancel', [AdminController::class, 'cancelCarRental'])->name('admin.car-rentals.cancel');

    // Ride Pricing
    Route::get('ride-pricing', [AdminController::class, 'ridePricing'])->name('admin.ride-pricing');
    Route::put('ride-pricing/{pricing}', [AdminController::class, 'updateRidePricing'])->name('admin.ride-pricing.update');
    Route::post('ride-pricing/settings', [AdminController::class, 'updatePricingSettings'])->name('admin.ride-pricing.settings');
    Route::post('ride-pricing/holidays', [AdminController::class, 'storeHolidayPricing'])->name('admin.ride-pricing.holidays.store');
    Route::delete('ride-pricing/holidays/{holiday}', [AdminController::class, 'destroyHolidayPricing'])->name('admin.ride-pricing.holidays.destroy');

    // Moving Fare Pricing
    Route::get('moving-fare', [AdminController::class, 'movingFare'])->name('admin.moving-fare');
    Route::post('moving-fare', [AdminController::class, 'updateMovingFare'])->name('admin.moving-fare.update');
    Route::post('moving-fare/floor-tiers', [AdminController::class, 'storeMovingFloorFeeTier'])->name('admin.moving-fare.floor-tiers.store');
    Route::delete('moving-fare/floor-tiers/{tier}', [AdminController::class, 'destroyMovingFloorFeeTier'])->name('admin.moving-fare.floor-tiers.destroy');

    // Package Delivery Fare Pricing
    Route::get('delivery-fare', [AdminController::class, 'deliveryFare'])->name('admin.delivery-fare');
    Route::post('delivery-fare', [AdminController::class, 'updateDeliveryFare'])->name('admin.delivery-fare.update');

    // Admin Chat
    Route::get('chat', [AdminController::class, 'adminChat'])->name('admin.chat');
    Route::get('chat/{conversation}/messages', [AdminController::class, 'adminChatMessages'])->name('admin.chat.messages');
    Route::post('chat/start', [AdminController::class, 'adminChatStart'])->name('admin.chat.start');
    Route::post('chat/{conversation}/send', [AdminController::class, 'adminChatSend'])->name('admin.chat.send');

    // Surge Zones
    Route::get('surge-zones', [AdminController::class, 'surgeZones'])->name('admin.surge-zones');
    Route::post('surge-zones', [AdminController::class, 'storeSurgeZone'])->name('admin.surge-zones.store');
    Route::put('surge-zones/{surgeZone}', [AdminController::class, 'updateSurgeZone'])->name('admin.surge-zones.update');
    Route::post('surge-zones/{surgeZone}/toggle', [AdminController::class, 'toggleSurgeZone'])->name('admin.surge-zones.toggle');
    Route::delete('surge-zones/{surgeZone}', [AdminController::class, 'destroySurgeZone'])->name('admin.surge-zones.destroy');

    // Charging Stations
    Route::get('charging-stations', [AdminController::class, 'chargingStations'])->name('admin.charging-stations');
    Route::post('charging-stations', [AdminController::class, 'storeChargingStation'])->name('admin.charging-stations.store');
    Route::put('charging-stations/{station}', [AdminController::class, 'updateChargingStation'])->name('admin.charging-stations.update');
    Route::delete('charging-stations/{station}', [AdminController::class, 'destroyChargingStation'])->name('admin.charging-stations.destroy');

    // Support
    Route::get('support', [AdminController::class, 'support'])->name('admin.support');
    Route::post('support', [AdminController::class, 'storeSupport'])->name('admin.support.store');
    Route::get('support/{ticket}', [AdminController::class, 'showSupport'])->name('admin.support.show');
    Route::put('support/{ticket}', [AdminController::class, 'updateSupport'])->name('admin.support.update');
    Route::post('support/{ticket}/reply', [AdminController::class, 'replySupport'])->name('admin.support.reply');
    Route::delete('support/{ticket}', [AdminController::class, 'destroySupport'])->name('admin.support.destroy');

    // User reports (chat / trip / rating reports from the app)
    Route::get('user-reports', [\App\Http\Controllers\Admin\UserReportController::class, 'index'])->name('admin.user-reports');
    Route::get('user-reports/{report}', [\App\Http\Controllers\Admin\UserReportController::class, 'show'])->name('admin.user-reports.show');
    Route::put('user-reports/{report}', [\App\Http\Controllers\Admin\UserReportController::class, 'update'])->name('admin.user-reports.update');
    Route::post('user-reports/{report}/suspend', [\App\Http\Controllers\Admin\UserReportController::class, 'suspend'])->name('admin.user-reports.suspend');
    Route::post('users/{user}/unsuspend', [\App\Http\Controllers\Admin\UserReportController::class, 'unsuspend'])->name('admin.users.unsuspend');

    // Safety
    Route::get('safety', [AdminController::class, 'safety'])->name('admin.safety');
    Route::post('safety', [AdminController::class, 'storeSafety'])->name('admin.safety.store');
    Route::get('safety/{incident}', [AdminController::class, 'showSafety'])->name('admin.safety.show');
    Route::put('safety/{incident}', [AdminController::class, 'updateSafety'])->name('admin.safety.update');
    Route::post('safety/{incident}/resolution', [AdminController::class, 'updateSafetyResolution'])->name('admin.safety.resolution');
    Route::delete('safety/{incident}', [AdminController::class, 'destroySafety'])->name('admin.safety.destroy');

    // Transactions
    Route::get('transactions', [AdminController::class, 'transactions'])->name('admin.transactions');
    Route::post('transactions/confirm-bulk', [AdminController::class, 'confirmTransactionBulk'])->name('admin.transactions.confirm-bulk');
    Route::post('transactions/{transaction}/confirm', [AdminController::class, 'confirmTransaction'])->name('admin.transactions.confirm');
    Route::post('transactions/{transaction}/cancel', [AdminController::class, 'cancelTransaction'])->name('admin.transactions.cancel');

    // Companies
    Route::get('companies', [AdminController::class, 'companies'])->name('admin.companies');
    Route::post('companies', [AdminController::class, 'storeCompany'])->name('admin.companies.store');
    Route::get('companies/{company}', [AdminController::class, 'showCompany'])->name('admin.companies.show');
    Route::put('companies/{company}', [AdminController::class, 'updateCompany'])->name('admin.companies.update');
    Route::delete('companies/{company}', [AdminController::class, 'destroyCompany'])->name('admin.companies.destroy');

    // Wallet & Transactions
    Route::get('wallet', [AdminController::class, 'walletTransactions'])->name('admin.wallet');
    Route::post('wallet/salary', [AdminController::class, 'paySalary'])->name('admin.wallet.salary');
    Route::post('wallet/credit', [AdminController::class, 'adminCredit'])->name('admin.wallet.credit');

    // Top-up Requests
    Route::get('topups', [AdminController::class, 'topups'])->name('admin.topups');
    Route::post('topups/{topup}/approve', [AdminController::class, 'approveTopUp'])->name('admin.topups.approve');
    Route::post('topups/{topup}/reject', [AdminController::class, 'rejectTopUp'])->name('admin.topups.reject');

    // Fare Management
    Route::get('fare-management', [AdminController::class, 'fareManagement'])->name('admin.fare-management');
    Route::post('fare-management', [AdminController::class, 'updateFareManagement'])->name('admin.fare-management.update');

    // Driver Withdrawal Payouts
    Route::get('withdrawals', [AdminController::class, 'withdrawals'])->name('admin.withdrawals');
    Route::get('withdrawals/export', [AdminController::class, 'exportWithdrawals'])->name('admin.withdrawals.export');
    Route::post('withdrawals/bulk-approve', [AdminController::class, 'bulkApproveWithdrawals'])->name('admin.withdrawals.bulk-approve');
    Route::post('withdrawals/bulk-reject', [AdminController::class, 'bulkRejectWithdrawals'])->name('admin.withdrawals.bulk-reject');
    Route::post('withdrawals/{withdrawal}/approve', [AdminController::class, 'approveWithdrawal'])->name('admin.withdrawals.approve');
    Route::post('withdrawals/{withdrawal}/reject', [AdminController::class, 'rejectWithdrawal'])->name('admin.withdrawals.reject');

    // Promotional Banners
    Route::get('banners', [AdminController::class, 'banners'])->name('admin.banners');
    Route::post('banners', [AdminController::class, 'storeBanner'])->name('admin.banners.store');
    Route::put('banners/{banner}', [AdminController::class, 'updateBanner'])->name('admin.banners.update');
    Route::delete('banners/{banner}', [AdminController::class, 'destroyBanner'])->name('admin.banners.destroy');

    // Promo Events (push notification announcements)
    Route::get('promo-events', [AdminController::class, 'promoEvents'])->name('admin.promo-events');
    Route::post('promo-events', [AdminController::class, 'storePromoEvent'])->name('admin.promo-events.store');
    Route::put('promo-events/{event}', [AdminController::class, 'updatePromoEvent'])->name('admin.promo-events.update');
    Route::delete('promo-events/{event}', [AdminController::class, 'destroyPromoEvent'])->name('admin.promo-events.destroy');

    // Promo Coupons (discount codes)
    Route::get('promo-coupons', [AdminController::class, 'promoCoupons'])->name('admin.promo-coupons');
    Route::post('promo-coupons', [AdminController::class, 'storePromoCoupon'])->name('admin.promo-coupons.store');
    Route::put('promo-coupons/{coupon}', [AdminController::class, 'updatePromoCoupon'])->name('admin.promo-coupons.update');
    Route::delete('promo-coupons/{coupon}', [AdminController::class, 'destroyPromoCoupon'])->name('admin.promo-coupons.destroy');

    // Airport Zones
    Route::get('airport-zones', [AdminController::class, 'airportZones'])->name('admin.airport-zones');
    Route::post('airport-zones', [AdminController::class, 'storeAirportZone'])->name('admin.airport-zones.store');
    Route::put('airport-zones/{zone}', [AdminController::class, 'updateAirportZone'])->name('admin.airport-zones.update');
    Route::delete('airport-zones/{zone}', [AdminController::class, 'destroyAirportZone'])->name('admin.airport-zones.destroy');

    // Reports
    Route::get('operations-report',  [AdminController::class, 'operationsReport'])->name('admin.operations-report');
    Route::get('report/orders',       [AdminController::class, 'reportOrders'])->name('admin.report.orders');
    Route::get('report/drivers',      [AdminController::class, 'reportDrivers'])->name('admin.report.drivers');
    Route::get('report/partners',     [AdminController::class, 'reportPartners'])->name('admin.report.partners');
    Route::get('report/customers',    [AdminController::class, 'reportCustomers'])->name('admin.report.customers');
    Route::get('report/financial',    [AdminController::class, 'reportFinancial'])->name('admin.report.financial');
    Route::get('report/wallet',       [AdminController::class, 'reportWallet'])->name('admin.report.wallet');
    Route::get('report/withdrawals',  [AdminController::class, 'reportWithdrawals'])->name('admin.report.withdrawals');
    Route::get('report/commission',   [AdminController::class, 'reportCommission'])->name('admin.report.commission');
    Route::get('report/performance',  [AdminController::class, 'reportPerformance'])->name('admin.report.performance');
    Route::get('report/driver-ranking', [AdminController::class, 'reportDriverRanking'])->name('admin.report.driver-ranking');
    Route::get('report/analytics',    [AdminController::class, 'reportAnalytics'])->name('admin.report.analytics');

    // Report Exports
    Route::get('export/operations',     [ReportExportController::class, 'operations'])->name('admin.export.operations');
    Route::get('export/orders',         [ReportExportController::class, 'orders'])->name('admin.export.orders');
    Route::get('export/drivers',        [ReportExportController::class, 'drivers'])->name('admin.export.drivers');
    Route::get('export/partners',       [ReportExportController::class, 'partners'])->name('admin.export.partners');
    Route::get('export/customers',      [ReportExportController::class, 'customers'])->name('admin.export.customers');
    Route::get('export/financial',      [ReportExportController::class, 'financial'])->name('admin.export.financial');
    Route::get('export/wallet',         [ReportExportController::class, 'wallet'])->name('admin.export.wallet');
    Route::get('export/withdrawals',    [ReportExportController::class, 'withdrawals'])->name('admin.export.withdrawals');
    Route::get('export/commission',     [ReportExportController::class, 'commission'])->name('admin.export.commission');
    Route::get('export/performance',    [ReportExportController::class, 'performance'])->name('admin.export.performance');
    Route::get('export/driver-ranking', [ReportExportController::class, 'driverRanking'])->name('admin.export.driver-ranking');
    Route::get('export/analytics',      [ReportExportController::class, 'analytics'])->name('admin.export.analytics');

    // Payment Settlements
    Route::get('settlements',                                    [SettlementController::class, 'index'])->name('admin.settlements.index');
    Route::get('settlements/create',                             [SettlementController::class, 'create'])->name('admin.settlements.create');
    Route::get('settlements/preview',                            [SettlementController::class, 'preview'])->name('admin.settlements.preview');
    Route::get('settlements/export',                             [SettlementController::class, 'export'])->name('admin.settlements.export');
    Route::post('settlements',                                   [SettlementController::class, 'store'])->name('admin.settlements.store');
    Route::post('settlements/bulk-approve',                      [SettlementController::class, 'bulkApprove'])->name('admin.settlements.bulk-approve');
    Route::post('settlements/bulk-process',                      [SettlementController::class, 'bulkProcess'])->name('admin.settlements.bulk-process');
    Route::get('settlements/{settlement}',                       [SettlementController::class, 'show'])->name('admin.settlements.show');
    Route::get('settlements/{settlement}/receipt',               [SettlementController::class, 'receipt'])->name('admin.settlements.receipt');
    Route::get('settlements/{settlement}/receipt/pdf',           [SettlementController::class, 'receiptPdf'])->name('admin.settlements.receipt.pdf');
    Route::patch('settlements/{settlement}/approve',             [SettlementController::class, 'approve'])->name('admin.settlements.approve');
    Route::patch('settlements/{settlement}/reject',              [SettlementController::class, 'reject'])->name('admin.settlements.reject');
    Route::patch('settlements/{settlement}/processing',          [SettlementController::class, 'markProcessing'])->name('admin.settlements.processing');
    Route::patch('settlements/{settlement}/paid',                [SettlementController::class, 'markPaid'])->name('admin.settlements.paid');
    Route::patch('settlements/{settlement}/failed',              [SettlementController::class, 'markFailed'])->name('admin.settlements.failed');
    Route::patch('settlements/{settlement}/cancel',              [SettlementController::class, 'cancel'])->name('admin.settlements.cancel');
    Route::delete('settlements/{settlement}',                    [SettlementController::class, 'destroy'])->name('admin.settlements.destroy');

    // Partner registrations & packages (Passenger app)
    Route::get('partners',                             [\App\Http\Controllers\Admin\PartnerAdminController::class, 'partners'])->name('admin.partners');
    Route::post('partners/{profile}/approve',         [\App\Http\Controllers\Admin\PartnerAdminController::class, 'approve'])->name('admin.partners.approve');
    Route::post('partners/{profile}/reject',          [\App\Http\Controllers\Admin\PartnerAdminController::class, 'reject'])->name('admin.partners.reject');
    Route::post('partners/{profile}/suspend',         [\App\Http\Controllers\Admin\PartnerAdminController::class, 'suspend'])->name('admin.partners.suspend');
    Route::get('partner-packages',                     [\App\Http\Controllers\Admin\PartnerAdminController::class, 'packages'])->name('admin.partner-packages');
    Route::get('partner-deliveries',                   [\App\Http\Controllers\Admin\PartnerAdminController::class, 'deliveries'])->name('admin.partner-deliveries');
    Route::post('partner-deliveries/{delivery}/office',   [\App\Http\Controllers\Admin\PartnerAdminController::class, 'receiveAtOffice'])->name('admin.partner-deliveries.office');
    Route::post('partner-deliveries/{delivery}/complete', [\App\Http\Controllers\Admin\PartnerAdminController::class, 'completeDelivery'])->name('admin.partner-deliveries.complete');
    Route::post('partner-packages/{delivery}/confirm', [\App\Http\Controllers\Admin\PartnerAdminController::class, 'confirmPackage'])->name('admin.partner-packages.confirm');
    Route::post('partner-packages/assign',               [\App\Http\Controllers\Admin\PartnerAdminController::class, 'assignPackages'])->name('admin.partner-packages.assign');
    Route::post('partner-packages/return-to-shop',       [\App\Http\Controllers\Admin\PartnerAdminController::class, 'returnPackagesToShop'])->name('admin.partner-packages.return');

    // Daily closing (accountant): drivers → partners → finish day
    Route::get('daily-closing',                              [\App\Http\Controllers\Admin\DailyClosingController::class, 'index'])->name('admin.daily-closing');
    Route::post('daily-closing/drivers/{driver}',           [\App\Http\Controllers\Admin\DailyClosingController::class, 'closeDriver'])->name('admin.daily-closing.driver.close');
    Route::post('daily-closing/drivers/{driver}/reopen',    [\App\Http\Controllers\Admin\DailyClosingController::class, 'reopenDriver'])->name('admin.daily-closing.driver.reopen');
    Route::post('daily-closing/partners/{partner}',         [\App\Http\Controllers\Admin\DailyClosingController::class, 'closePartner'])->name('admin.daily-closing.partner.close');
    Route::post('daily-closing/partners/{partner}/reopen',  [\App\Http\Controllers\Admin\DailyClosingController::class, 'reopenPartner'])->name('admin.daily-closing.partner.reopen');
    Route::post('daily-closing/finish',                      [\App\Http\Controllers\Admin\DailyClosingController::class, 'finish'])->name('admin.daily-closing.finish');

    // Daily Partner statements (successful / unsuccessful)
    Route::get('partner-statements',                       [\App\Http\Controllers\PartnerStatementController::class, 'adminIndex'])->name('admin.partner-statements');
    Route::get('partner-statements/drivers/cash',          [\App\Http\Controllers\PartnerStatementController::class, 'adminDriverCash'])->name('admin.partner-statements.drivers');
    Route::get('partner-statements/overview/print',        [\App\Http\Controllers\PartnerStatementController::class, 'adminOverviewPrint'])->name('admin.partner-statements.overview');
    Route::get('partner-statements/overview/excel',        [\App\Http\Controllers\PartnerStatementController::class, 'adminOverviewExcel'])->name('admin.partner-statements.overview.excel');
    Route::get('partner-statements/{partner}',            [\App\Http\Controllers\PartnerStatementController::class, 'adminShow'])->name('admin.partner-statements.show');
    Route::get('partner-statements/{partner}/excel',      [\App\Http\Controllers\PartnerStatementController::class, 'adminExcel'])->name('admin.partner-statements.excel');

    // Partner Contracts
    Route::get('partner-contracts',                    [AdminController::class, 'partnerContracts'])->name('admin.partner-contracts');
    Route::post('partner-contracts',                   [AdminController::class, 'storePartnerContract'])->name('admin.partner-contracts.store');
    Route::put('partner-contracts/{contract}',         [AdminController::class, 'updatePartnerContract'])->name('admin.partner-contracts.update');
    Route::delete('partner-contracts/{contract}',      [AdminController::class, 'destroyPartnerContract'])->name('admin.partner-contracts.destroy');

    // Business Accounts
    Route::get('business-accounts', [AdminController::class, 'businessAccounts'])->name('admin.business-accounts');
    Route::get('business-accounts/{account}', [AdminController::class, 'showBusinessAccount'])->name('admin.business-accounts.show');
    Route::put('business-accounts/{account}', [AdminController::class, 'updateBusinessAccount'])->name('admin.business-accounts.update');

    // Subscription Plans
    Route::get('subscription-plans', [AdminController::class, 'subscriptionPlans'])->name('admin.subscription-plans');
    Route::post('subscription-plans', [AdminController::class, 'storeSubscriptionPlan'])->name('admin.subscription-plans.store');
    Route::put('subscription-plans/{plan}', [AdminController::class, 'updateSubscriptionPlan'])->name('admin.subscription-plans.update');
    Route::delete('subscription-plans/{plan}', [AdminController::class, 'destroySubscriptionPlan'])->name('admin.subscription-plans.destroy');
    Route::get('subscription-plans/{plan}/subscribers', [AdminController::class, 'subscriptionSubscribers'])->name('admin.subscription-plans.subscribers');
});

// ── Seller Portal ─────────────────────────────────────────────────────────────

Route::get('seller/login',  [SellerController::class, 'showLogin'])->name('seller.login');
Route::post('seller/login', [SellerController::class, 'login'])->name('seller.login.post');

// ── Partner Panel ─────────────────────────────────────────────────────────────
Route::get('partner/login',  [\App\Http\Controllers\Partner\PartnerController::class, 'loginPage'])->name('partner.login');
Route::post('partner/login', [\App\Http\Controllers\Partner\PartnerController::class, 'login'])->name('partner.login.post');

Route::prefix('partner')->middleware(\App\Http\Middleware\PartnerAuth::class)->group(function () {
    Route::post('logout',                [\App\Http\Controllers\Partner\PartnerController::class, 'logout'])->name('partner.logout');
    Route::get('/',                      [\App\Http\Controllers\Partner\PartnerController::class, 'dashboard'])->name('partner.dashboard');

    // Orders
    Route::get('orders',                 [\App\Http\Controllers\Partner\PartnerController::class, 'orders'])->name('partner.orders');
    Route::get('orders/create',          [\App\Http\Controllers\Partner\PartnerController::class, 'createOrder'])->name('partner.orders.create');
    Route::post('orders',                [\App\Http\Controllers\Partner\PartnerController::class, 'storeOrder'])->name('partner.orders.store');
    Route::get('orders/{delivery}',      [\App\Http\Controllers\Partner\PartnerController::class, 'showOrder'])->name('partner.orders.show');
    Route::post('orders/{delivery}/assign', [\App\Http\Controllers\Partner\PartnerController::class, 'assignDriver'])->name('partner.orders.assign');
    Route::post('orders/{delivery}/cancel', [\App\Http\Controllers\Partner\PartnerController::class, 'cancelOrder'])->name('partner.orders.cancel');

    // Daily statements (reconcile with ROTEH)
    Route::get('statements',             [\App\Http\Controllers\PartnerStatementController::class, 'portalShow'])->name('partner.statements');
    Route::get('statements/excel',       [\App\Http\Controllers\PartnerStatementController::class, 'portalExcel'])->name('partner.statements.excel');

    // Wallet
    Route::get('wallet',                 [\App\Http\Controllers\Partner\PartnerController::class, 'wallet'])->name('partner.wallet');

    // Reports
    Route::get('reports',                [\App\Http\Controllers\Partner\PartnerController::class, 'reports'])->name('partner.reports');

    // Issues
    Route::get('issues',                 [\App\Http\Controllers\Partner\PartnerController::class, 'issues'])->name('partner.issues');
});

Route::prefix('seller')->middleware(\App\Http\Middleware\SellerAuth::class)->group(function () {
    Route::post('logout', [SellerController::class, 'logout'])->name('seller.logout');

    Route::get('/',        [SellerController::class, 'dashboard'])->name('seller.dashboard');

    // Products
    Route::get('products',                                   [SellerController::class, 'products'])->name('seller.products');
    Route::get('products/create',                            [SellerController::class, 'createProduct'])->name('seller.products.create');
    Route::post('products',                                  [SellerController::class, 'storeProduct'])->name('seller.products.store');
    Route::get('products/{product}/edit',                    [SellerController::class, 'editProduct'])->name('seller.products.edit');
    Route::put('products/{product}',                         [SellerController::class, 'updateProduct'])->name('seller.products.update');
    Route::delete('products/{product}',                      [SellerController::class, 'deleteProduct'])->name('seller.products.destroy');
    Route::delete('products/{product}/images/{image}',       [SellerController::class, 'deleteProductImage'])->name('seller.products.images.destroy');

    // Orders
    Route::get('orders',                                     [SellerController::class, 'orders'])->name('seller.orders');
    Route::post('orders/{order}/confirm',                    [SellerController::class, 'confirmOrder'])->name('seller.orders.confirm');
    Route::post('orders/{order}/complete',                   [SellerController::class, 'completeOrder'])->name('seller.orders.complete');
    Route::post('orders/{order}/cancel',                     [SellerController::class, 'cancelOrder'])->name('seller.orders.cancel');
});

// ── Partner statements via temporary signed link (Partner app → browser) ─────
Route::middleware('signed')->group(function () {
    Route::get('statements/partner/{partner}',       [\App\Http\Controllers\PartnerStatementController::class, 'signedShow'])->name('statements.partner.signed');
    Route::get('statements/partner/{partner}/excel', [\App\Http\Controllers\PartnerStatementController::class, 'signedExcel'])->name('statements.partner.signed.excel');
    // 80 mm thermal package label (Partner app → browser → print).
    Route::get('labels/package/{delivery}', function (\App\Models\Delivery $delivery) {
        abort_unless($delivery->partner_id && $delivery->qr_token, 404);
        $delivery->loadMissing('partner.partnerProfile');

        return response()->view('partner.package-label', ['d' => $delivery])
            ->header('Cache-Control', 'private, no-store');
    })->name('packages.label');
});

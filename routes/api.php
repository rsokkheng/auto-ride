<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DriverDocumentController;
use App\Http\Controllers\Api\DriverMissedRequestController;
use App\Http\Controllers\Api\LoyaltyController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\RentalController;
use App\Http\Controllers\Api\SurgeZoneController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Controllers\Api\ChargingStationController;
use App\Http\Controllers\Api\DeliveryController;
use App\Http\Controllers\Api\DeliveryFeaturesController;
use App\Http\Controllers\Api\DriverController;
use App\Http\Controllers\Api\DriverFeaturesController;
use App\Http\Controllers\Api\MarketplaceController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PromoCodeController;
use App\Http\Controllers\Api\RideController;
use App\Http\Controllers\Api\RideFeaturesController;
use App\Http\Controllers\Api\RideTrackingController;
use App\Http\Controllers\Api\SafetyController;
use App\Http\Controllers\Api\SupportController;
use App\Http\Controllers\Api\TripHistoryController;
use App\Http\Controllers\Api\UserProfileController;
use App\Http\Controllers\Api\VehicleController;
use App\Http\Controllers\Api\AccessibilityController;
use App\Http\Controllers\Api\AdminApiController;
use App\Http\Controllers\Api\AdminNotificationController;
use App\Http\Controllers\Api\BannerController;
use App\Http\Controllers\Api\PromoEventController;
use App\Http\Controllers\Api\BiometricController;
use App\Http\Controllers\Api\MembershipController;
use App\Http\Controllers\Api\MultiAccountController;
use App\Http\Controllers\Api\OnboardingController;
use App\Http\Controllers\Api\QrPaymentController;
use App\Http\Controllers\Api\VoucherController;
use App\Http\Controllers\Api\WithdrawalController;
use App\Http\Controllers\Api\PaymentMethodController;
use App\Http\Controllers\Api\AirportTripController;
use App\Http\Controllers\Api\BusinessController;
use App\Http\Controllers\Api\FamilyController;
use App\Http\Controllers\Api\SubscriptionController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::prefix('v1')->group(function () {
    Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:login');
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::delete('auth/account', [AuthController::class, 'deleteAccount']);

    // Report / block another user (App Store Guideline 1.2)
    Route::post('reports', [\App\Http\Controllers\Api\ModerationController::class, 'report'])->middleware('throttle:20,60');
    Route::get('blocks', [\App\Http\Controllers\Api\ModerationController::class, 'blocks']);
    Route::post('blocks', [\App\Http\Controllers\Api\ModerationController::class, 'block'])->middleware('throttle:30,60');
    Route::delete('blocks/{userId}', [\App\Http\Controllers\Api\ModerationController::class, 'unblock'])->whereNumber('userId');
    Route::post('auth/refresh', [AuthController::class, 'refreshToken']);
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::get('auth/avatar', [AuthController::class, 'getAvatar']);
    Route::put('auth/profile', [AuthController::class, 'updateProfile']);
    Route::post('auth/otp/send',    [AuthController::class, 'sendOTP'])->middleware('throttle:otp-send');
    Route::post('auth/otp/verify',  [AuthController::class, 'verifyOTP'])->middleware('throttle:otp-verify');
    Route::post('shop/guest-phone/verify', [AuthController::class, 'verifyGuestPhone'])->middleware('throttle:otp-verify');
    // ABA PayWay notification — public; only triggers a signed Check Transaction.
    Route::post('payments/payway/callback', [\App\Http\Controllers\Api\PayWayController::class, 'callback'])->middleware('throttle:120,1');
    Route::post('auth/phone/verify',[AuthController::class, 'verifyPhone']);
    Route::post('auth/firebase-token', [AuthController::class, 'firebaseToken']);
    Route::get('auth/fcm-token',       [AuthController::class, 'getFcmToken']);
    Route::post('auth/fcm-token',      [AuthController::class, 'saveFcmToken']);
    Route::get('driver/device-token',  [AuthController::class, 'getDeviceTokens']);
    Route::post('driver/device-token', [AuthController::class, 'saveDeviceToken']);

    Route::get('vehicle-types',                    [VehicleController::class, 'types']);
    Route::post('vehicle-types',                   [VehicleController::class, 'storeType']);
    Route::put('vehicle-types/{vehicleType}',      [VehicleController::class, 'updateType']);
    Route::delete('vehicle-types/{vehicleType}',   [VehicleController::class, 'destroyType']);
    Route::get('vehicles', [VehicleController::class, 'index']);
    Route::get('vehicles/{vehicle}', [VehicleController::class, 'show']);
    Route::post('vehicles', [VehicleController::class, 'store']);

    // Marketplace — categories
    Route::get('marketplace/categories', [MarketplaceController::class, 'categories']);
    Route::get('marketplace/vehicle-types',  [MarketplaceController::class, 'vehicleTypes']);
    Route::get('marketplace/vehicle-colors', [MarketplaceController::class, 'vehicleColors']);
    Route::get('marketplace/vehicle-sizes',  [MarketplaceController::class, 'vehicleSizes']);
    Route::get('marketplace/available-options', [MarketplaceController::class, 'availableOptions']);

    // Marketplace — my listings & orders (static, before {product} wildcard)
    Route::get('marketplace/my-products', [MarketplaceController::class, 'myProducts']);
    Route::get('marketplace/my-orders',   [MarketplaceController::class, 'myOrders']);
    Route::post('marketplace/checkout',   [MarketplaceController::class, 'checkout']);
    Route::get('marketplace/guest-orders', [MarketplaceController::class, 'guestOrders'])->middleware('throttle:30,1');

    // Marketplace — products CRUD
    Route::get('marketplace',                            [MarketplaceController::class, 'index']);
    Route::post('marketplace',                           [MarketplaceController::class, 'store']);
    Route::get('marketplace/{product}',                  [MarketplaceController::class, 'show']);
    Route::put('marketplace/{product}',                  [MarketplaceController::class, 'update']);
    Route::patch('marketplace/{product}',                [MarketplaceController::class, 'update']);
    Route::delete('marketplace/{product}',               [MarketplaceController::class, 'destroy']);

    // Marketplace — product images
    Route::post('marketplace/{product}/images',                    [MarketplaceController::class, 'addImage']);
    Route::delete('marketplace/{product}/images/{image}',          [MarketplaceController::class, 'deleteImage']);

    // Marketplace — orders
    Route::post('marketplace/{product}/order',           [MarketplaceController::class, 'placeOrder']);
    Route::post('marketplace/orders/{order}/confirm',    [MarketplaceController::class, 'confirmOrder']);
    Route::post('marketplace/orders/{order}/complete',   [MarketplaceController::class, 'completeOrder']);
    Route::post('marketplace/orders/{order}/cancel',     [MarketplaceController::class, 'cancelOrder']);

    // Legacy marketplace_items (backward compat)
    Route::post('marketplace/items/{item}/purchase', [MarketplaceController::class, 'purchase']);

    // ── Unified trip history ──────────────────────────────────────────────────
    Route::get('trips', [TripHistoryController::class, 'index']);
    Route::get('trips/months', [TripHistoryController::class, 'months']);

    // Driver history
    Route::get('driver/rides', [RideController::class, 'driverHistory']);

    // Static ride routes — must come before {ride} wildcard.
    Route::get('rides', [RideController::class, 'index']);
    Route::get('rides/available', [RideController::class, 'available']);
    Route::get('rides/active', [RideController::class, 'active']);
    Route::get('rides/scheduled',           [RideFeaturesController::class, 'scheduled']);
    Route::patch('rides/{ride}/schedule',   [RideFeaturesController::class, 'modifyScheduled']);
    Route::get('rides/reorder-last', [RideFeaturesController::class, 'reorderLast']);
    Route::get('rides/cancellation-policy', [RideFeaturesController::class, 'cancellationPolicy']);
    Route::post('rides/estimate', [RideController::class, 'estimate'])->middleware('service-area');
    Route::post('rides', [RideController::class, 'store'])->middleware('service-area');

    // Parameterised ride routes.
    Route::get('rides/{ride}', [RideController::class, 'show']);
    Route::post('rides/{ride}/accept', [RideController::class, 'accept']);
    Route::post('rides/{ride}/reject', [RideController::class, 'reject']);
    Route::post('rides/{ride}/arrive', [RideController::class, 'arrive']);
    Route::post('rides/{ride}/start', [RideController::class, 'start']);
    Route::get('rides/{ride}/meter', [RideController::class, 'meter']);
    Route::post('rides/{ride}/complete', [RideController::class, 'complete']);
    Route::post('rides/{ride}/cancel', [RideController::class, 'cancel']);
    Route::post('rides/{ride}/rate', [RideController::class, 'rate']);
    Route::post('rides/{ride}/dispute', [RideController::class, 'dispute']);
    Route::post('rides/{ride}/tip', [RideController::class, 'tip']);

    // ── QR scan (static route before wildcard) ──────────────────────────────
    Route::post('deliveries/scan-qr', [\App\Http\Controllers\Api\DeliveryController::class, 'scanQr']);

    // Static delivery routes must come before {delivery} wildcard routes.
    Route::get('deliveries/available', [DeliveryController::class, 'available']);
    Route::get('deliveries/nearby-drivers', [DeliveryController::class, 'nearbyDrivers']);
    Route::get('deliveries/history', [DeliveryController::class, 'history']);
    Route::post('deliveries/estimate', [DeliveryController::class, 'estimate'])->middleware('service-area');

    Route::get('deliveries', [DeliveryController::class, 'index']);
    Route::post('deliveries', [DeliveryController::class, 'store'])->middleware('service-area');
    Route::get('deliveries/{delivery}', [DeliveryController::class, 'show']);
    Route::put('deliveries/{delivery}', [DeliveryController::class, 'update']);
    Route::patch('deliveries/{delivery}', [DeliveryController::class, 'update']);
    Route::delete('deliveries/{delivery}', [DeliveryController::class, 'destroy']);
    Route::post('deliveries/{delivery}/accept', [DeliveryController::class, 'accept']);
    Route::post('deliveries/{delivery}/start', [DeliveryController::class, 'start']);
    Route::post('deliveries/{delivery}/cancel', [DeliveryController::class, 'cancel']);
    Route::post('deliveries/{delivery}/track', [DeliveryController::class, 'track']);
    Route::post('deliveries/{delivery}/complete', [DeliveryController::class, 'complete']);
    Route::post('deliveries/{delivery}/collect', [\App\Http\Controllers\Api\DeliveryCollectionController::class, 'store']);
    Route::post('deliveries/{delivery}/fail', [\App\Http\Controllers\Api\DeliveryOutcomeController::class, 'fail']);
    Route::post('deliveries/{delivery}/return', [\App\Http\Controllers\Api\DeliveryOutcomeController::class, 'returned']);
    Route::post('deliveries/{delivery}/rate', [DeliveryController::class, 'rate']);
    Route::get('deliveries/{delivery}/share', [DeliveryController::class, 'share']);
    Route::delete('deliveries/{delivery}/share', [DeliveryController::class, 'deactivateShare']);

    // Aliases for Moving service using the same delivery controller logic.
    Route::post('movings/estimate', [DeliveryController::class, 'estimateMoving'])->middleware('service-area');
    Route::get('movings', [DeliveryController::class, 'indexMoving']);
    Route::post('movings', [DeliveryController::class, 'storeMoving'])->middleware('service-area');
    Route::get('movings/{delivery}', [DeliveryController::class, 'show']);
    Route::put('movings/{delivery}', [DeliveryController::class, 'update']);
    Route::patch('movings/{delivery}', [DeliveryController::class, 'update']);
    Route::delete('movings/{delivery}', [DeliveryController::class, 'destroy']);
    Route::post('movings/{delivery}/accept', [DeliveryController::class, 'accept']);
    Route::post('movings/{delivery}/start', [DeliveryController::class, 'start']);
    Route::post('movings/{delivery}/cancel', [DeliveryController::class, 'cancel']);
    Route::post('movings/{delivery}/track', [DeliveryController::class, 'track']);
    Route::post('movings/{delivery}/complete', [DeliveryController::class, 'complete']);
    Route::post('movings/{delivery}/rate', [DeliveryController::class, 'rate']);
    Route::get('movings/{delivery}/share', [DeliveryController::class, 'share']);
    Route::delete('movings/{delivery}/share', [DeliveryController::class, 'deactivateShare']);

    Route::get('charging-stations',                              [ChargingStationController::class, 'index']);
    Route::get('charging-stations/favorites',                    [ChargingStationController::class, 'favorites']);
    Route::post('charging-stations/{station}/favorite',          [ChargingStationController::class, 'addFavorite']);
    Route::delete('charging-stations/{station}/favorite',        [ChargingStationController::class, 'removeFavorite']);

    Route::get('tracking/rides/{ride}', [RideTrackingController::class, 'show']);
    Route::post('tracking/rides/{ride}', [RideTrackingController::class, 'update']);

    Route::get('chats', [ChatController::class, 'index']);
    Route::post('chats', [ChatController::class, 'create']);
    Route::get('chats/{conversation}', [ChatController::class, 'show']);
    Route::post('chats/{conversation}/messages', [ChatController::class, 'store']);

    Route::get('support/tickets', [SupportController::class, 'index']);
    Route::post('support/tickets', [SupportController::class, 'store']);
    Route::post('support/tickets/{ticket}/reply', [SupportController::class, 'reply']);

    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('notifications/send', [NotificationController::class, 'send']);
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead']);

    Route::get('payments',  [PaymentController::class, 'index']);
    Route::post('payments', [PaymentController::class, 'store']);

    Route::get('payment-methods',                             [PaymentMethodController::class, 'index']);
    Route::post('payment-methods',                            [PaymentMethodController::class, 'store']);
    Route::put('payment-methods/{method}',                    [PaymentMethodController::class, 'update']);
    Route::delete('payment-methods/{method}',                 [PaymentMethodController::class, 'destroy']);
    Route::post('payment-methods/{method}/set-default',       [PaymentMethodController::class, 'setDefault']);

    Route::get('safety-incidents',              [SafetyController::class, 'index']);
    Route::post('safety-incidents',             [SafetyController::class, 'store']);
    Route::patch('safety-incidents/{incident}', [SafetyController::class, 'update']);
    Route::post('sos/alert',                    [SafetyController::class, 'sos']);

    // Surge Zones
    Route::get('surge/zones', [SurgeZoneController::class, 'index']);
    Route::get('surge/check', [SurgeZoneController::class, 'check']);

    // Upload — profile avatar & vehicle images
    Route::post('upload/avatar',                              [UploadController::class, 'avatar']);
    Route::delete('upload/avatar',                            [UploadController::class, 'deleteAvatar']);
    Route::post('upload/vehicle/{vehicle}/images',            [UploadController::class, 'addVehicleImage']);
    Route::delete('upload/vehicle/{vehicle}/images',          [UploadController::class, 'deleteVehicleImage']);
    Route::get('upload/vehicle/{vehicle}/images',             [UploadController::class, 'vehicleImages']);

    // Wallet
    Route::get('wallet', [WalletController::class, 'index']);
    Route::get('wallet/balance', [WalletController::class, 'balance']);
    Route::get('wallet/transactions', [WalletController::class, 'transactions']);
    Route::post('wallet/topup', [WalletController::class, 'requestTopUp']);
    Route::get('wallet/topup/{topup}', [WalletController::class, 'topUpStatus']);
    Route::post('wallet/withdraw', [WalletController::class, 'requestWithdrawal']);
    Route::post('wallet/transfer', [WalletController::class, 'transfer']);

    Route::get('drivers/nearby', [DriverController::class, 'nearby']);
    Route::get('drivers/{driver}', [DriverController::class, 'profile']);

    Route::get('driver/status', [DriverController::class, 'status']);
    Route::post('driver/availability', [DriverController::class, 'setAvailability']);
    Route::post('driver/go-online', [DriverController::class, 'goOnline']);
    Route::post('driver/modes', [DriverController::class, 'setServiceModes']);
    Route::get('driver/staff/packages', [\App\Http\Controllers\Api\StaffDriverController::class, 'packages']);
    Route::get('driver/staff/today', [\App\Http\Controllers\Api\StaffDriverController::class, 'today']);
    Route::post('driver/go-offline', [DriverController::class, 'goOffline']);
    Route::post('driver/location', [DriverController::class, 'updateLocation']);
    Route::post('driver/rides/{ride}/decline', [DriverController::class, 'declineRide']);
    Route::get('driver/missed-requests',  [DriverMissedRequestController::class, 'index']);
    Route::post('driver/missed-requests', [DriverMissedRequestController::class, 'store']);
    Route::get('driver/tasks', [DriverController::class, 'tasks']);
    Route::get('driver/stats', [DriverController::class, 'getDriverStats']);
    Route::post('driver/vehicles', [DriverController::class, 'registerVehicle']);
    Route::put('driver/vehicles/{vehicle}', [DriverController::class, 'updateVehicle']);

    // ── Saved places ──────────────────────────────────────────────────────────
    Route::get('saved-places', [UserProfileController::class, 'savedPlaces']);
    Route::post('saved-places', [UserProfileController::class, 'storeSavedPlace']);
    Route::put('saved-places/{place}', [UserProfileController::class, 'updateSavedPlace']);
    Route::patch('saved-places/{place}', [UserProfileController::class, 'updateSavedPlace']);
    Route::delete('saved-places/{place}', [UserProfileController::class, 'destroySavedPlace']);

    // ── Emergency contacts ────────────────────────────────────────────────────
    Route::get('emergency-contacts', [UserProfileController::class, 'emergencyContacts']);
    Route::post('emergency-contacts', [UserProfileController::class, 'storeEmergencyContact']);
    Route::put('emergency-contacts/{contact}', [UserProfileController::class, 'updateEmergencyContact']);
    Route::patch('emergency-contacts/{contact}', [UserProfileController::class, 'updateEmergencyContact']);
    Route::delete('emergency-contacts/{contact}', [UserProfileController::class, 'destroyEmergencyContact']);

    // ── Ride features (stops, share, reorder, promo, safety) ─────────────────
    Route::get('rides/{ride}/eta', [RideFeaturesController::class, 'eta']);
    Route::get('rides/{ride}/stops', [RideFeaturesController::class, 'stops']);
    Route::post('rides/{ride}/stops', [RideFeaturesController::class, 'addStops']);
    Route::post('rides/{ride}/stops/{stop}/arrive', [RideFeaturesController::class, 'markStopArrived']);
    Route::post('rides/{ride}/share', [RideFeaturesController::class, 'shareToken']);
    Route::delete('rides/{ride}/share', [RideFeaturesController::class, 'deactivateShare']);
    Route::post('rides/{ride}/timeout', [RideFeaturesController::class, 'setPickupTimeout']);

    // ── Delivery features (stops, proof, live location) ───────────────────────
    Route::get('deliveries/{delivery}/stops', [DeliveryFeaturesController::class, 'stops']);
    Route::post('deliveries/{delivery}/stops', [DeliveryFeaturesController::class, 'addStops']);
    Route::post('deliveries/{delivery}/proof', [DeliveryFeaturesController::class, 'uploadProof']);
    Route::post('deliveries/{delivery}/stops/{stop}/proof', [DeliveryFeaturesController::class, 'uploadStopProof']);
    Route::get('deliveries/{delivery}/driver-location', [DeliveryFeaturesController::class, 'driverLocation']);

    // ── Promo codes ───────────────────────────────────────────────────────────
    Route::post('promo-codes/validate', [PromoCodeController::class, 'check']);
    Route::get('promos/active', [PromoCodeController::class, 'active']);

    // ── Rewards ───────────────────────────────────────────────────────────────
    Route::get('rewards/balance', [PromoCodeController::class, 'rewardsBalance']);

    // ── Driver features ───────────────────────────────────────────────────────
    Route::get('driver/dashboard', [DriverFeaturesController::class, 'dashboard']);
    Route::get('driver/earnings', [DriverFeaturesController::class, 'earnings']);
    Route::get('driver/earnings/summary', [DriverFeaturesController::class, 'earningsSummary']);
    Route::get('driver/earnings/history', [DriverFeaturesController::class, 'earningsHistory']);
    Route::get('driver/incentives', [DriverFeaturesController::class, 'incentives']);
    Route::get('driver/cancellation-status', [DriverFeaturesController::class, 'cancellationStatus']);
    Route::get('driver/approval-status', [DriverFeaturesController::class, 'approvalStatus']);
    Route::get('driver/heatmap', [DriverFeaturesController::class, 'heatmap']);

    // ── Admin: driver approval & documents ────────────────────────────────────
    Route::get('admin/drivers/pending', [DriverFeaturesController::class, 'pendingDrivers']);
    Route::post('admin/drivers/{driver}/approve', [DriverFeaturesController::class, 'approveDriver']);
    Route::get('admin/drivers/{driver}/documents', [DriverDocumentController::class, 'adminView']);
    Route::post('admin/drivers/{driver}/documents/{document}/review', [DriverDocumentController::class, 'adminReview']);

    // ── Driver documents ──────────────────────────────────────────────────────
    Route::get('driver/documents', [DriverDocumentController::class, 'index']);
    Route::get('driver-documents/{document}/file', [DriverDocumentController::class, 'file'])
        ->name('driver-documents.file')->middleware('signed:relative');
    Route::post('driver/documents', [DriverDocumentController::class, 'upload']);

    // ── Safety features & contact aliases ────────────────────────────────────
    Route::get('safety/contacts', [UserProfileController::class, 'emergencyContacts']);
    Route::post('safety/contacts', [UserProfileController::class, 'storeEmergencyContact']);
    Route::delete('safety/contacts/{contact}', [UserProfileController::class, 'destroyEmergencyContact']);
    Route::get('rides/{ride}/masked-phone', [DriverFeaturesController::class, 'maskedPhone']);


    // ── Surge alias ───────────────────────────────────────────────────────────
    Route::get('surge', [SurgeZoneController::class, 'check']);

    // ── Driver trip history & rate-passenger ─────────────────────────────────
    Route::get('driver/trips', [DriverFeaturesController::class, 'trips']);
    Route::post('rides/{ride}/rate-passenger', [RideController::class, 'ratePassenger']);

    // ── Loyalty / rewards ─────────────────────────────────────────────────────
    Route::get('loyalty', [LoyaltyController::class, 'index']);
    Route::post('loyalty/redeem', [LoyaltyController::class, 'redeem']);

    // ── Referrals ─────────────────────────────────────────────────────────────
    Route::get('referrals', [ReferralController::class, 'index']);

    // ── Car rentals ───────────────────────────────────────────────────────────
    Route::get('rentals/catalog',               [RentalController::class, 'catalog']);   // browse available cars (no auth)
    Route::get('rentals/available',             [RentalController::class, 'catalog']);   // alias for catalog (no auth)
    Route::get('rentals/my-rentals',            [RentalController::class, 'myRentals']); // all my rentals combined (auth)
    Route::get('rentals',                       [RentalController::class, 'index']);    // car rental bookings (auth)
    Route::post('rentals',                      [RentalController::class, 'store']);    // book a car (auth)
    Route::get('rentals/{rental}',              [RentalController::class, 'show']);     // single booking detail (auth)
    Route::post('rentals/{rental}/cancel',      [RentalController::class, 'cancel']);   // cancel booking (auth)
    Route::post('rentals/{rental}/confirm',     [RentalController::class, 'confirm']);  // admin confirm (auth)
    Route::post('rentals/{rental}/accept',      [RentalController::class, 'confirm']);  // alias for confirm (auth)
    Route::delete('rentals/{rental}',           [RentalController::class, 'destroy']);  // delete booking (auth)

    // ── Promo apply (alias to validate — same logic, booking-time friendly) ──
    Route::post('promo/apply', [PromoCodeController::class, 'check']);

    // ── Public trip tracking (no auth required) ───────────────────────────────
    // Delivery/moving first — the literal segment must not be eaten by {token}.
    Route::get('track/delivery_moving/{token}', [DeliveryController::class, 'trackByToken']);
    Route::get('track/{token}', [RideFeaturesController::class, 'trackByToken']);

    // ── Social login ──────────────────────────────────────────────────────────
    Route::post('auth/social', [AuthController::class, 'socialLogin']);

    // ── In-app call token (Agora RTC) ─────────────────────────────────────────
    Route::post('rides/{ride}/call-token', [RideFeaturesController::class, 'callToken']);

    // ── Voucher store ─────────────────────────────────────────────────────────
    Route::get('vouchers', [VoucherController::class, 'index']);
    Route::post('vouchers/apply', [VoucherController::class, 'apply']);
    Route::get('vouchers/mine', [VoucherController::class, 'mine']);
    Route::post('vouchers/{voucher}/claim', [VoucherController::class, 'claim']);

    // ── Promotional banners ───────────────────────────────────────────────────
    Route::get('banners', [BannerController::class, 'index']);

    // ── Promo events (push notification announcements) ───────────────────────
    Route::get('events', [PromoEventController::class, 'index']);

    // ── Driver withdrawals ────────────────────────────────────────────────────
    Route::post('driver/withdraw', [WithdrawalController::class, 'store']);
    Route::get('driver/withdrawals', [WithdrawalController::class, 'index']);

    // ── Partner packages (Passenger app) ──────────────────────────────────────
    Route::get('partner/profile',                       [\App\Http\Controllers\Api\PartnerPackageController::class, 'profile']);
    Route::post('partner/register',                     [\App\Http\Controllers\Api\PartnerPackageController::class, 'register']);
    Route::get('partner/packages/quote',                [\App\Http\Controllers\Api\PartnerPackageController::class, 'quote']);
    Route::get('partner/statements',                    [\App\Http\Controllers\Api\PartnerPackageController::class, 'statement']);
    Route::get('partner/statements/link',               [\App\Http\Controllers\Api\PartnerPackageController::class, 'statementLink']);
    Route::get('partner/packages/report/export',        [\App\Http\Controllers\Api\PartnerPackageController::class, 'exportReport']);
    Route::get('partner/packages/report',               [\App\Http\Controllers\Api\PartnerPackageController::class, 'report']);
    Route::get('partner/packages/summary',              [\App\Http\Controllers\Api\PartnerPackageController::class, 'summary']);
    Route::get('partner/packages',                      [\App\Http\Controllers\Api\PartnerPackageController::class, 'index']);
    Route::post('partner/packages',                     [\App\Http\Controllers\Api\PartnerPackageController::class, 'store']);
    Route::get('partner/packages/{delivery}',          [\App\Http\Controllers\Api\PartnerPackageController::class, 'show']);
    Route::get('partner/packages/{delivery}/label',    [\App\Http\Controllers\Api\PartnerPackageController::class, 'label']);
    Route::post('partner/packages/{delivery}/cancel',  [\App\Http\Controllers\Api\PartnerPackageController::class, 'cancel']);

    // ── Partner Delivery ──────────────────────────────────────────────────────
    Route::get('partner/deliveries',                                       [\App\Http\Controllers\Api\PartnerController::class, 'index']);
    Route::post('partner/deliveries',                                      [\App\Http\Controllers\Api\PartnerController::class, 'store']);
    Route::get('partner/deliveries/{delivery}',                            [\App\Http\Controllers\Api\PartnerController::class, 'show']);
    Route::post('partner/deliveries/{delivery}/assign',                    [\App\Http\Controllers\Api\PartnerController::class, 'assign']);
    Route::post('partner/deliveries/{delivery}/auto-assign',               [\App\Http\Controllers\Api\PartnerController::class, 'autoAssignRoute']);
    Route::post('partner/deliveries/{delivery}/cancel',                    [\App\Http\Controllers\Api\PartnerController::class, 'cancel']);
    Route::get('partner/deliveries/{delivery}/nearby-drivers',             [\App\Http\Controllers\Api\PartnerController::class, 'nearbyDrivers']);

    // ── QR Payment ────────────────────────────────────────────────────────────
    Route::post('payments/qr/generate', [QrPaymentController::class, 'generate']);
    // ABA PayWay KHQR (real payments) — see App\Services\PayWayService.
    Route::post('payments/payway/khqr', [\App\Http\Controllers\Api\PayWayController::class, 'createKhqr']);
    Route::post('payments/payway/order', [\App\Http\Controllers\Api\PayWayController::class, 'createForOrder']);
    Route::get('payments/payway/{tranId}', [\App\Http\Controllers\Api\PayWayController::class, 'status']);
    Route::get('payments/qr', [QrPaymentController::class, 'index']);
    Route::get('payments/qr/{reference}/status', [QrPaymentController::class, 'status']);
    Route::post('payments/qr/webhook', [QrPaymentController::class, 'webhook']);

    // ── Biometric / Face ID ───────────────────────────────────────────────────
    Route::post('auth/biometric/register', [BiometricController::class, 'register']);
    Route::post('auth/biometric/challenge', [BiometricController::class, 'challenge']);
    Route::post('auth/biometric/verify', [BiometricController::class, 'verify']);
    Route::get('auth/biometric/devices', [BiometricController::class, 'devices']);
    Route::delete('auth/biometric/devices/{device}', [BiometricController::class, 'revoke']);

    // ── Multi-account ─────────────────────────────────────────────────────────
    Route::get('accounts', [MultiAccountController::class, 'index']);
    Route::post('accounts/link', [MultiAccountController::class, 'link']);
    Route::post('accounts/switch/{linkId}', [MultiAccountController::class, 'switchAccount']);
    Route::delete('accounts/{linkId}', [MultiAccountController::class, 'unlink']);

    // ── Membership tiers ──────────────────────────────────────────────────────
    Route::get('membership', [MembershipController::class, 'index']);
    Route::get('membership/tiers', [MembershipController::class, 'tiers']);

    // ── Onboarding tour ───────────────────────────────────────────────────────
    Route::get('onboarding', [OnboardingController::class, 'show']);
    Route::post('onboarding/step', [OnboardingController::class, 'completeStep']);
    Route::post('onboarding/skip', [OnboardingController::class, 'skip']);

    // ── Accessibility settings ────────────────────────────────────────────────
    Route::get('accessibility', [AccessibilityController::class, 'show']);
    Route::put('accessibility', [AccessibilityController::class, 'update']);

    // ── Airport Trips ─────────────────────────────────────────────────────────
    Route::get('airport/zones',           [AirportTripController::class, 'zones']);
    Route::post('airport/estimate',       [AirportTripController::class, 'estimateFare']);

    // ── Business Users ────────────────────────────────────────────────────────
    Route::get('business',                  [BusinessController::class, 'myAccount']);
    Route::post('business/register',        [BusinessController::class, 'register']);
    Route::post('business/join',            [BusinessController::class, 'join']);
    Route::post('business/leave',           [BusinessController::class, 'leave']);
    Route::put('business/account',          [BusinessController::class, 'updateAccount']);
    Route::get('business/members',          [BusinessController::class, 'members']);
    Route::put('business/members/{bMember}',    [BusinessController::class, 'updateMember']);
    Route::delete('business/members/{bMember}', [BusinessController::class, 'removeMember']);
    Route::get('business/trips',            [BusinessController::class, 'trips']);

    // ── Family Trips ──────────────────────────────────────────────────────────
    Route::get('family',                    [FamilyController::class, 'index']);
    Route::post('family/setup',             [FamilyController::class, 'setup']);
    Route::post('family/members',           [FamilyController::class, 'addMember']);
    Route::put('family/members/{member}',   [FamilyController::class, 'updateMember']);
    Route::delete('family/members/{member}',[FamilyController::class, 'removeMember']);

    // ── Subscription Plans ────────────────────────────────────────────────────
    Route::get('subscriptions/plans',       [SubscriptionController::class, 'plans']);
    Route::get('subscriptions/my',          [SubscriptionController::class, 'mySubscription']);
    Route::post('subscriptions/subscribe',  [SubscriptionController::class, 'subscribe']);
    Route::post('subscriptions/upgrade',    [SubscriptionController::class, 'upgrade']);
    Route::post('subscriptions/cancel',     [SubscriptionController::class, 'cancel']);
    Route::put('subscriptions/auto-renew',  [SubscriptionController::class, 'toggleAutoRenew']);
    Route::get('subscriptions/history',     [SubscriptionController::class, 'history']);

    // ── Mobile Admin API ──────────────────────────────────────────────────────
    // Auth (no bearer token required)
    Route::post('admin/login', [AdminApiController::class, 'login']);

    // All routes below require Bearer token with role=admin (enforced inside controller)
    Route::post('admin/logout',  [AdminApiController::class, 'logout']);

    // Dashboard
    Route::get('admin/stats',    [AdminApiController::class, 'stats']);

    // Shop-order alerts (same inbox as the web panel's bell)
    Route::get('admin/notifications',                        [AdminNotificationController::class, 'index']);
    Route::get('admin/notifications/unread-count',           [AdminNotificationController::class, 'unreadCount']);
    Route::post('admin/notifications/read-all',              [AdminNotificationController::class, 'markAllRead']);
    Route::post('admin/notifications/{notification}/read',   [AdminNotificationController::class, 'markRead']);

    // Users
    Route::get('admin/users',                       [AdminApiController::class, 'users']);
    Route::get('admin/users/{user}',                [AdminApiController::class, 'showUser']);
    Route::put('admin/users/{user}',                [AdminApiController::class, 'updateUser']);
    Route::delete('admin/users/{user}',             [AdminApiController::class, 'deleteUser']);
    Route::post('admin/users/{user}/credit',        [AdminApiController::class, 'creditUser']);

    // Drivers
    Route::get('admin/drivers',                                              [AdminApiController::class, 'drivers']);
    Route::get('admin/drivers/{driver}',                                     [AdminApiController::class, 'showDriver']);
    Route::post('admin/drivers/{driver}/approve',                            [AdminApiController::class, 'approveDriver']);
    Route::post('admin/drivers/{driver}/documents/{document}/review',        [AdminApiController::class, 'reviewDocument']);

    // Rides
    Route::get('admin/rides',              [AdminApiController::class, 'rides']);
    Route::get('admin/rides/{ride}',       [AdminApiController::class, 'showRide']);
    Route::post('admin/rides/{ride}/cancel', [AdminApiController::class, 'cancelRide']);

    // Deliveries
    Route::get('admin/deliveries',                               [AdminApiController::class, 'deliveries']);
    Route::get('admin/deliveries/{delivery}',                    [AdminApiController::class, 'showDelivery']);
    Route::patch('admin/deliveries/{delivery}/status',           [AdminApiController::class, 'updateDeliveryStatus']);

    // Withdrawals
    Route::get('admin/withdrawals',                              [AdminApiController::class, 'withdrawals']);
    Route::post('admin/withdrawals/{withdrawal}/approve',        [AdminApiController::class, 'approveWithdrawal']);
    Route::post('admin/withdrawals/{withdrawal}/reject',         [AdminApiController::class, 'rejectWithdrawal']);

    // Top-ups
    Route::get('admin/topups',                       [AdminApiController::class, 'topups']);
    Route::post('admin/topups/{topup}/approve',      [AdminApiController::class, 'approveTopUp']);
    Route::post('admin/topups/{topup}/reject',       [AdminApiController::class, 'rejectTopUp']);

    // Support tickets
    Route::get('admin/support',                           [AdminApiController::class, 'support']);
    Route::get('admin/support/{ticket}',                  [AdminApiController::class, 'showTicket']);
    Route::post('admin/support/{ticket}/reply',           [AdminApiController::class, 'replyTicket']);
    Route::put('admin/support/{ticket}/status',           [AdminApiController::class, 'updateTicketStatus']);

    // Transactions
    Route::get('admin/transactions', [AdminApiController::class, 'transactions']);

    // Banners
    Route::get('admin/banners',              [AdminApiController::class, 'banners']);
    Route::post('admin/banners',             [AdminApiController::class, 'storeBanner']);
    Route::put('admin/banners/{banner}',     [AdminApiController::class, 'updateBanner']);
    Route::delete('admin/banners/{banner}',  [AdminApiController::class, 'destroyBanner']);

    // Surge zones
    Route::get('admin/surge-zones',                    [AdminApiController::class, 'surgeZones']);
    Route::post('admin/surge-zones',                   [AdminApiController::class, 'storeSurgeZone']);
    Route::put('admin/surge-zones/{zone}',             [AdminApiController::class, 'updateSurgeZone']);
    Route::delete('admin/surge-zones/{zone}',          [AdminApiController::class, 'destroySurgeZone']);
    Route::post('admin/surge-zones/{zone}/toggle',     [AdminApiController::class, 'toggleSurgeZone']);

    // Promo codes (admin app)
    Route::get('admin/promos',             [AdminApiController::class, 'promos']);
    Route::post('admin/promos',            [AdminApiController::class, 'storePromo']);
    Route::patch('admin/promos/{promo}',   [AdminApiController::class, 'updatePromo']);
    Route::delete('admin/promos/{promo}',  [AdminApiController::class, 'destroyPromo']);

    // Pricing settings, and per-vehicle fares (admin app)
    Route::get('admin/pricing',          [AdminApiController::class, 'pricing']);
    Route::get('admin/fares',            [AdminApiController::class, 'fares']);
    Route::patch('admin/fares/{pricing}', [AdminApiController::class, 'updateFare']);
    Route::put('admin/pricing/settings', [AdminApiController::class, 'updatePricing']);
    Route::put('admin/fares/settings',   [AdminApiController::class, 'updatePricing']);

    // Safety incidents
    Route::get('admin/safety', [AdminApiController::class, 'safety']);
});

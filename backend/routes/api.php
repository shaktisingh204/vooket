<?php

use App\Http\Controllers\API\ActiveOrderController;
use App\Http\Controllers\API\AddressController;
use App\Http\Controllers\API\Admin\AdminController;
use App\Http\Controllers\API\Admin\AreaRequestController;
use App\Http\Controllers\API\Admin\AuditLogController;
use App\Http\Controllers\API\Admin\CanonicalDishController;
use App\Http\Controllers\API\Admin\CatalogController;
use App\Http\Controllers\API\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\API\Admin\CommissionRuleController;
use App\Http\Controllers\API\Admin\CustomerManagementController;
use App\Http\Controllers\API\Admin\CustomerReferralController as AdminCustomerReferralController;
use App\Http\Controllers\API\Admin\CustomerReviewController as AdminCustomerReviewController;
use App\Http\Controllers\API\Admin\DarkStoreController;
use App\Http\Controllers\API\Admin\DarkStoreProductController;
use App\Http\Controllers\API\Admin\DashboardController;
use App\Http\Controllers\API\Admin\DispatchLogController;
use App\Http\Controllers\API\Admin\FareRuleController;
use App\Http\Controllers\API\Admin\FleetReferralController as AdminFleetReferralController;
use App\Http\Controllers\API\Admin\GeographyController as AdminGeographyController;
use App\Http\Controllers\API\Admin\IncentiveRuleController;
use App\Http\Controllers\API\Admin\IntegrationController;
use App\Http\Controllers\API\Admin\LiveMapController;
use App\Http\Controllers\API\Admin\MaskedCallController as AdminMaskedCallController;
use App\Http\Controllers\API\Admin\MembershipPlanController;
use App\Http\Controllers\API\Admin\MerchController;
use App\Http\Controllers\API\Admin\MyStaffWorkController;
use App\Http\Controllers\API\Admin\OrderManagementController;
use App\Http\Controllers\API\Admin\OutletManagementController;
use App\Http\Controllers\API\Admin\PartnerCredentialController;
use App\Http\Controllers\API\Admin\PartnerOnboardingController;
use App\Http\Controllers\API\Admin\PartnerPenaltyController as AdminPartnerPenaltyController;
use App\Http\Controllers\API\Admin\PartnerShiftSlotController;
use App\Http\Controllers\API\Admin\PaymentManagementController;
use App\Http\Controllers\API\Admin\PayoutController;
use App\Http\Controllers\API\Admin\PricingMarkupController;
use App\Http\Controllers\API\Admin\PromotionController;
use App\Http\Controllers\API\Admin\PushTestController;
use App\Http\Controllers\API\Admin\RankController;
use App\Http\Controllers\API\Admin\RefundController;
use App\Http\Controllers\API\Admin\ReportController;
use App\Http\Controllers\API\Admin\RerouteAttemptController;
use App\Http\Controllers\API\Admin\RideManagementController;
use App\Http\Controllers\API\Admin\RoleController;
use App\Http\Controllers\API\Admin\SettingsController;
use App\Http\Controllers\API\Admin\SettlementController as AdminSettlementController;
use App\Http\Controllers\API\Admin\SmtpTestController;
use App\Http\Controllers\API\Admin\SosIncidentController;
use App\Http\Controllers\API\Admin\StaffController;
use App\Http\Controllers\API\Admin\StaffDepartmentController;
use App\Http\Controllers\API\Admin\StaffReportController;
use App\Http\Controllers\API\Admin\StaffTaskController;
use App\Http\Controllers\API\Admin\TaxRuleController;
use App\Http\Controllers\API\Admin\TranslationController;
use App\Http\Controllers\API\Admin\UserManagementController;
use App\Http\Controllers\API\Admin\VendorAdCampaignController;
use App\Http\Controllers\API\Admin\VendorChangeRequestController;
use App\Http\Controllers\API\Admin\VendorImpersonationController;
use App\Http\Controllers\API\Admin\VendorManagementController;
use App\Http\Controllers\API\Admin\VendorPenaltyController;
use App\Http\Controllers\API\Admin\VendorPenaltyRuleStateOverrideController;
use App\Http\Controllers\API\Admin\VendorReferralController as AdminVendorReferralController;
use App\Http\Controllers\API\Admin\VendorSubscriptionController;
use App\Http\Controllers\API\Admin\VoicePromptAudioController;
use App\Http\Controllers\API\Admin\ZoneClosureController;
use App\Http\Controllers\API\Admin\ZoneController;
use App\Http\Controllers\API\Admin\ZoneDeliveryConfigController;
use App\Http\Controllers\API\Admin\ZoneTimeBandController;
use App\Http\Controllers\API\AiController;
use App\Http\Controllers\API\AppConfigController;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\CartController;
use App\Http\Controllers\API\CmsPageController;
use App\Http\Controllers\API\CouponController;
use App\Http\Controllers\API\CustomerLocationController;
use App\Http\Controllers\API\DeliveryPartnerController;
use App\Http\Controllers\API\DiscoveryController;
use App\Http\Controllers\API\DriverController;
use App\Http\Controllers\API\FavouriteRestaurantController;
use App\Http\Controllers\API\FleetReferralController;
use App\Http\Controllers\API\FoodController;
use App\Http\Controllers\API\GeocodeController;
use App\Http\Controllers\API\GeographyController;
use App\Http\Controllers\API\GroceryController;
use App\Http\Controllers\API\ImpersonationExchangeController;
use App\Http\Controllers\API\KycDocumentController;
use App\Http\Controllers\API\LoyaltyController;
use App\Http\Controllers\API\MaskedCallController;
use App\Http\Controllers\API\MembershipController;
use App\Http\Controllers\API\NotificationController;
use App\Http\Controllers\API\OrderController;
use App\Http\Controllers\API\PartnerAuthController;
use App\Http\Controllers\API\PartnerDocumentController;
use App\Http\Controllers\API\PartnerOperationsController;
use App\Http\Controllers\API\PartnerPenaltyController;
use App\Http\Controllers\API\PartnerShiftController;
use App\Http\Controllers\API\PartnerStatusController;
use App\Http\Controllers\API\PaymentController;
use App\Http\Controllers\API\PaymentHistoryController;
use App\Http\Controllers\API\PaymentPermissionController;
use App\Http\Controllers\API\PaymentWebhookController;
use App\Http\Controllers\API\ProfileLocaleController;
use App\Http\Controllers\API\ProfilePhoneController;
use App\Http\Controllers\API\PublicTranslationController;
use App\Http\Controllers\API\PushTokenController;
use App\Http\Controllers\API\ReferralController;
use App\Http\Controllers\API\ReviewController;
use App\Http\Controllers\API\RideController;
use App\Http\Controllers\API\RideReceiptController;
use App\Http\Controllers\API\SavedCardController;
use App\Http\Controllers\API\ServiceabilityController;
use App\Http\Controllers\API\ServiceAreaVoteController;
use App\Http\Controllers\API\SettlementHistoryController;
use App\Http\Controllers\API\SupportTicketController;
use App\Http\Controllers\API\UserController;
use App\Http\Controllers\API\Vendor\AdCampaignController;
use App\Http\Controllers\API\Vendor\CategoryController as VendorCategoryController;
use App\Http\Controllers\API\Vendor\DeliverySlotController;
use App\Http\Controllers\API\Vendor\EarningsController;
use App\Http\Controllers\API\Vendor\ImpersonationController;
use App\Http\Controllers\API\Vendor\OnboardingFeeController;
use App\Http\Controllers\API\Vendor\OrderBillController;
use App\Http\Controllers\API\Vendor\OrderFulfilmentController;
use App\Http\Controllers\API\Vendor\OutletController;
use App\Http\Controllers\API\Vendor\PenaltyController as VendorPenaltyListController;
use App\Http\Controllers\API\Vendor\ProductAvailabilityController;
use App\Http\Controllers\API\Vendor\ProductController;
use App\Http\Controllers\API\Vendor\SubscriptionController;
use App\Http\Controllers\API\Vendor\VendorController;
use App\Http\Controllers\API\Vendor\VendorOperationsController;
use App\Http\Controllers\API\VendorAuthController;
use App\Http\Controllers\API\VendorReferralController;
use App\Http\Controllers\API\WalletController;
use App\Http\Controllers\API\Webhook\ExotelCallWebhookController;
use App\Http\Controllers\API\WebhookSubscriptionController;
use App\Http\Controllers\API\ZoneWeatherController;
use App\Http\Middleware\EnsureAdminAccess;
use App\Http\Middleware\EnsureIdempotency;
use App\Http\Middleware\EnsureVendorApproved;
use App\Http\Middleware\ResolveVendorContext;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Public auth routes
    Route::prefix('auth')->group(function () {
        Route::post('/otp/send', [AuthController::class, 'sendOtp'])->middleware('throttle:otp-send');
        Route::post('/otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:otp-verify');
        // Token rotation; accepts a recently expired bearer token (grace window).
        Route::post('/refresh', [AuthController::class, 'refresh'])->middleware('throttle:token-refresh');
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
        Route::post('/login/email', [AuthController::class, 'loginWithEmail'])->middleware('throttle:login-email');
        Route::post('/google', [AuthController::class, 'google'])->middleware('throttle:google-login');
        Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:forgot-password');
        Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:reset-password');
        Route::post('/partner/register', [PartnerAuthController::class, 'register'])->middleware('throttle:partner-register');
        Route::post('/vendor/register', [VendorAuthController::class, 'register'])->middleware('throttle:vendor-register');

        // Admin -> vendor impersonation handoff. Unauthenticated by design:
        // the short-lived single-use code is the credential. Hard rate limited
        // because there is no session to throttle against.
        Route::post('/vendor/impersonate/exchange', [ImpersonationExchangeController::class, 'exchange'])
            ->middleware('throttle:20,1');
    });

    // KYC document behind a short-lived signed link (minted by the authenticated
    // /kyc-documents/.../link route). No bearer token: the signature is the credential.
    Route::get('/kyc-documents/signed/{owner}/{ownerId}/{document}', [KycDocumentController::class, 'signed'])
        ->name('kyc-documents.signed')
        ->whereIn('owner', ['driver', 'delivery_partner', 'vendor'])
        ->whereNumber('ownerId')
        ->whereNumber('document')
        ->middleware(['signed:relative', 'throttle:60,1']);

    // Public catalog / discovery
    Route::get('/zones', [ZoneController::class, 'publicActive']);

    // Public State -> District -> Zone pickers (vendor registration/profile)
    Route::prefix('geo')->group(function () {
        Route::get('/states', [GeographyController::class, 'states']);
        Route::get('/districts', [GeographyController::class, 'districts']);
        Route::get('/zones', [GeographyController::class, 'zones']);
    });

    // Public banners, targeted by service + placement (e.g. food_home_hero)
    Route::get('/banners', [DiscoveryController::class, 'banners']);

    Route::prefix('discovery')->group(function () {
        Route::get('/home', [DiscoveryController::class, 'home']);
        Route::get('/search', [DiscoveryController::class, 'search'])->middleware('throttle:search');
        Route::get('/categories', [DiscoveryController::class, 'categories']);
        Route::get('/featured', [DiscoveryController::class, 'featured']);
    });

    // Food public
    Route::prefix('food')->group(function () {
        Route::get('/restaurants', [FoodController::class, 'restaurants']);
        Route::get('/restaurants/{id}', [FoodController::class, 'restaurantDetail']);
        Route::get('/restaurants/{id}/menu', [FoodController::class, 'menu']);
        Route::get('/restaurants/{id}/schedule-slots', [FoodController::class, 'scheduleSlots'])->whereNumber('id');
        Route::get('/restaurants/{id}/offers', [FoodController::class, 'restaurantOffers'])->whereNumber('id');
        Route::get('/restaurants/{id}/reviews', [ReviewController::class, 'restaurantReviews'])->whereNumber('id');
        Route::get('/categories', [FoodController::class, 'categories']);
        Route::get('/cuisines', [FoodController::class, 'cuisines']);
        Route::get('/products/{id}', [FoodController::class, 'productDetail'])->whereNumber('id');
    });

    // Public place-search discovery (pre-login address map picker — all-India data)
    Route::prefix('geocode')->middleware('throttle:geocode')->group(function () {
        Route::get('/search', [GeocodeController::class, 'search']);
        Route::get('/details', [GeocodeController::class, 'details']);
        Route::get('/reverse', [GeocodeController::class, 'reverse']);
    });

    // Grocery public
    Route::prefix('grocery')->group(function () {
        Route::get('/stores', [GroceryController::class, 'stores']);
        Route::get('/stores/{id}', [GroceryController::class, 'storeDetail']);
        Route::get('/stores/{id}/products', [GroceryController::class, 'products']);
        Route::get('/stores/{id}/reviews', [ReviewController::class, 'storeReviews'])->whereNumber('id');
        Route::get('/products', [GroceryController::class, 'allProducts']);
        Route::get('/products/{id}', [GroceryController::class, 'productDetail'])->whereNumber('id');
        Route::get('/categories', [GroceryController::class, 'categories']);
        Route::get('/brands', [GroceryController::class, 'brands']);
        Route::get('/delivery-slots', [GroceryController::class, 'deliverySlots']);
        Route::get('/stores/{store}/delivery-slots', [GroceryController::class, 'deliverySlots'])
            ->whereNumber('store');
    });

    // Public outlet reviews across a vendor's restaurants and stores
    Route::get('/vendors/{id}/reviews', [ReviewController::class, 'vendorReviews'])->whereNumber('id');

    // Rides public (fare estimate, promos)
    Route::get('/vehicle-types', [RideController::class, 'vehicleTypes']);
    Route::post('/rides/estimate', [RideController::class, 'estimate'])
        ->middleware('throttle:30,1');
    Route::get('/rides/promos', [DiscoveryController::class, 'ridesPromos']);

    // Public client bootstrap config (safe values only, no secrets)
    Route::get('/app-config', [AppConfigController::class, 'show']);
    Route::get('/config/maps', [AppConfigController::class, 'maps']);
    Route::get('/cms/{slug}', [CmsPageController::class, 'show'])->where('slug', '[a-z0-9-]+');

    // Public zone serviceability (drives the address map picker gating)
    Route::get('/serviceability', [ServiceabilityController::class, 'check']);
    Route::get('/serviceability/services', [ServiceabilityController::class, 'services']);

    // Unserved-area screen: served-zone geometry for the map and the
    // "Vote to bring Vooket to your area" count + vote (one per voter per area).
    Route::get('/service-areas/zones', [ServiceAreaVoteController::class, 'zones'])->middleware('throttle:area-vote-read');
    Route::get('/service-area-votes', [ServiceAreaVoteController::class, 'show'])->middleware('throttle:area-vote-read');
    Route::post('/service-area-votes', [ServiceAreaVoteController::class, 'store'])->middleware('throttle:area-vote');

    // Public weather mode of the zone at a location (home weather banner)
    Route::get('/zone-weather', [ZoneWeatherController::class, 'show']);

    // Public Vooket Gold home strip for a location
    Route::get('/membership/strip', [MembershipController::class, 'strip'])->middleware('throttle:60,1');
    // Refer & Earn: what a referral code is worth (sign-up screen prefill).
    Route::get('/referral/code/{code}', [ReferralController::class, 'lookup'])->where('code', '[A-Za-z0-9]{1,20}')->middleware('throttle:30,1');

    // Inbound payment provider webhooks (signature-verified, not auth'd)
    Route::post('/webhooks/razorpay', [PaymentWebhookController::class, 'razorpay'])
        ->middleware('throttle:60,1');

    // R4-11: Exotel masked-call StatusCallback. Signature-verified, not
    // auth'd; updates the matching MaskedCallSession row.
    Route::post('/webhooks/exotel/calls', [ExotelCallWebhookController::class, 'handle'])
        ->middleware('throttle:120,1');

    // Authenticated routes
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/device', [AuthController::class, 'registerDevice']);

        // R4-10: namespaced translation payload for the signed-in user's locale.
        Route::get('/translations', [PublicTranslationController::class, 'index']);

        // R4-6: lookup voice-prompt clips for a given lifecycle event + audience
        // so the vendor/partner app can show the user the clips they can pick
        // from. Read-only; management lives under admin.
        Route::get('/voice-prompts', [VoicePromptAudioController::class, 'index']);
        Route::post('/auth/partner/reapply', [PartnerAuthController::class, 'reapply']);
        // Same account registering for the other fleet role (driver <-> delivery partner).
        Route::post('/auth/partner/add-role', [PartnerOperationsController::class, 'addRole'])->middleware('throttle:10,1');
        Route::get('/auth/partner/roles', [PartnerOperationsController::class, 'fleetRoles']);
        Route::post('/auth/vendor/reapply', [VendorAuthController::class, 'reapply']);
        Route::delete('/account', [UserController::class, 'destroy']);

        // Outbound webhook subscriptions / delivery history. Admin-only:
        // registering a target makes the server issue outbound requests,
        // so it must never be open to ordinary users (SSRF surface).
        Route::prefix('webhooks')->middleware('role:super_admin')->group(function () {
            Route::get('/health', [WebhookSubscriptionController::class, 'health']);
            Route::get('/subscriptions', [WebhookSubscriptionController::class, 'index']);
            Route::post('/subscribe', [WebhookSubscriptionController::class, 'store']);
            Route::get('/subscriptions/{id}', [WebhookSubscriptionController::class, 'show']);
            Route::put('/subscriptions/{id}', [WebhookSubscriptionController::class, 'update']);
            Route::delete('/subscriptions/{id}', [WebhookSubscriptionController::class, 'destroy']);
            Route::post('/subscriptions/{id}/ping', [WebhookSubscriptionController::class, 'ping']);
            Route::get('/subscriptions/{id}/deliveries', [WebhookSubscriptionController::class, 'deliveries']);
        });

        // User profile
        Route::prefix('profile')->group(function () {
            Route::get('/', [UserController::class, 'show']);
            Route::put('/', [UserController::class, 'update']);
            Route::post('/avatar', [UserController::class, 'uploadAvatar']);
            // C1: account deletion (anonymise PII, revoke tokens, keep financial records).
            Route::delete('/', [UserController::class, 'destroy']);
            // Confirm a pending email change with the emailed code.
            Route::post('/email/verify', [UserController::class, 'verifyEmailChange'])->middleware('throttle:email-change-verify');
            Route::post('/phone/otp', [ProfilePhoneController::class, 'sendOtp'])->middleware('throttle:otp-send');
            Route::post('/phone', [ProfilePhoneController::class, 'update'])->middleware('throttle:otp-verify');
            // R4-10: persist the user's preferred UI locale (consumed by every app).
            Route::patch('/locale', [ProfileLocaleController::class, 'update']);
            // Cash on delivery / online availability for this customer (COD rule).
            Route::get('/payment-permissions', [PaymentPermissionController::class, 'show']);
        });

        // The ordering customer's live location for the admin live map
        // (accepted only with the customer's consent while an order or ride
        // is active).
        Route::post('/customer/location', [CustomerLocationController::class, 'update'])->middleware('throttle:customer-location');
        Route::delete('/customer/location', [CustomerLocationController::class, 'destroy']);
        Route::get('/customer/location/consent', [CustomerLocationController::class, 'consent']);
        Route::put('/customer/location/consent', [CustomerLocationController::class, 'updateConsent']);

        // Addresses
        Route::apiResource('addresses', AddressController::class);
        Route::post('/addresses/{id}/default', [AddressController::class, 'setDefault']);

        // Cart
        Route::prefix('cart')->group(function () {
            Route::get('/', [CartController::class, 'show']);
            Route::post('/items', [CartController::class, 'addItem']);
            Route::put('/items/{id}', [CartController::class, 'updateItem']);
            Route::delete('/items/{id}', [CartController::class, 'removeItem']);
            Route::post('/coupon', [CartController::class, 'applyCoupon']);
            Route::delete('/coupon', [CartController::class, 'removeCoupon']);
            Route::post('/delivery-address', [CartController::class, 'setDeliveryAddress']);
            Route::post('/schedule', [CartController::class, 'setSchedule']);
            Route::delete('/', [CartController::class, 'clear']);
        });

        // Food: one-time "notify me when this restaurant opens" alerts
        Route::post('/food/restaurants/{id}/notify-when-open', [FoodController::class, 'notifyWhenOpen'])->whereNumber('id');
        Route::delete('/food/restaurants/{id}/notify-when-open', [FoodController::class, 'cancelNotifyWhenOpen'])->whereNumber('id');

        // Food: saved (bookmarked) restaurants
        Route::get('/food/favourites', [FavouriteRestaurantController::class, 'index']);
        Route::get('/food/favourites/ids', [FavouriteRestaurantController::class, 'ids']);
        Route::post('/food/restaurants/{id}/favourite', [FavouriteRestaurantController::class, 'store'])->whereNumber('id');
        Route::delete('/food/restaurants/{id}/favourite', [FavouriteRestaurantController::class, 'destroy'])->whereNumber('id');

        // Orders
        Route::prefix('orders')->group(function () {
            Route::get('/', [OrderController::class, 'index']);
            Route::post('/', [OrderController::class, 'store'])->middleware(EnsureIdempotency::class);
            Route::get('/{id}', [OrderController::class, 'show']);
            Route::post('/{id}/cancel', [OrderController::class, 'cancel']);
            Route::post('/{id}/reorder', [OrderController::class, 'reorder']);
            Route::post('/{id}/rate', [OrderController::class, 'rate']);
            Route::post('/{id}/tip', [OrderController::class, 'tip'])->whereNumber('id')->middleware('throttle:20,1');
            Route::get('/{id}/invoice', [OrderController::class, 'invoice']);
            Route::post('/{id}/refund-request', [OrderController::class, 'refundRequest']);
            Route::get('/{id}/tracking', [OrderController::class, 'tracking'])->middleware('throttle:tracking');
            Route::get('/{id}/delivery-otp', [OrderController::class, 'deliveryOtp']);
            Route::get('/{id}/preparation-instructions', [OrderController::class, 'preparationInstructions']);
            Route::patch('/{id}/preparation-instructions', [OrderController::class, 'updatePreparationInstructions']);
            // R4-11: initiate a masked IVR call to the vendor / delivery
            // partner. Returns only the proxy number, session id and TTL.
            Route::post('/{order}/call', [MaskedCallController::class, 'initiate'])
                ->whereNumber('order');
        });

        // Rides
        Route::prefix('rides')->group(function () {
            Route::get('/', [RideController::class, 'index']);
            Route::post('/', [RideController::class, 'store']);
            Route::get('/nearby-drivers', [RideController::class, 'nearbyDrivers']);
            Route::post('/route', [RideController::class, 'route'])
                ->middleware('throttle:30,1');
            Route::get('/{id}', [RideController::class, 'show']);
            Route::post('/{id}/cancel', [RideController::class, 'cancel']);
            // No customer verify-otp: only the assigned driver starts the trip
            // (POST /driver/rides/{rideId}/verify-customer-otp).
            Route::post('/{id}/rate', [RideController::class, 'rate']);
            // Pay the amount still due on a completed ride from the wallet
            // (online: POST /payments/initiate with payable_type=ride).
            Route::post('/{id}/pay', [RideController::class, 'pay'])->middleware('throttle:20,1');
            Route::post('/{id}/sos', [RideController::class, 'sos']);
            Route::get('/{id}/tracking', [RideController::class, 'tracking'])->middleware('throttle:tracking');
            Route::get('/{id}/receipt', [RideReceiptController::class, 'show']);
        });

        // Wallet
        Route::prefix('wallet')->group(function () {
            Route::get('/', [WalletController::class, 'show']);
            Route::get('/transactions', [WalletController::class, 'transactions']);
            Route::post('/topup', [WalletController::class, 'topup']);
            Route::post('/verify-payment', [WalletController::class, 'verifyTopup']);
            Route::post('/topup/verify', [WalletController::class, 'verifyTopup']);
        });

        // Payments
        Route::prefix('payments')->group(function () {
            Route::post('/initiate', [PaymentController::class, 'initiate'])->middleware(EnsureIdempotency::class);
            Route::post('/verify', [PaymentController::class, 'verify']);
            Route::get('/history', [PaymentHistoryController::class, 'index']);
            Route::get('/saved-cards', [SavedCardController::class, 'index']);
            Route::delete('/saved-cards/{token}', [SavedCardController::class, 'destroy'])
                ->where('token', 'token_[A-Za-z0-9]+');
        });

        // Coupons
        Route::get('/coupons', [CouponController::class, 'available']);
        Route::post('/coupons/validate', [CouponController::class, 'validate']);

        // Loyalty
        Route::prefix('loyalty')->group(function () {
            Route::get('/', [LoyaltyController::class, 'show']);
            Route::get('/transactions', [LoyaltyController::class, 'transactions']);
        });

        // Vooket Gold membership: rank, rank chart, plans, wallet purchase
        Route::get('/membership', [MembershipController::class, 'show']);
        Route::post('/membership/purchase', [MembershipController::class, 'purchase'])->middleware('throttle:10,1');

        // Notifications
        Route::prefix('notifications')->group(function () {
            Route::get('/', [NotificationController::class, 'index']);
            Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
            Route::post('/{id}/read', [NotificationController::class, 'markRead']);
            Route::post('/read-all', [NotificationController::class, 'markAllRead']);
        });

        // Push tokens (Expo / FCM) for every role's app.
        Route::post('/push-tokens', [PushTokenController::class, 'store']);
        Route::delete('/push-tokens', [PushTokenController::class, 'destroy']);

        // Support
        Route::get('/support-tickets/issue-categories', [SupportTicketController::class, 'issueCategories']);
        Route::apiResource('support-tickets', SupportTicketController::class);
        Route::post('/support-tickets/{id}/messages', [SupportTicketController::class, 'sendMessage']);
        Route::get('/support-tickets/{ticketId}/attachments/{attachmentId}', [SupportTicketController::class, 'attachmentUrl']);
        Route::get('/support-tickets/{ticketId}/attachments/{attachmentId}/file', [SupportTicketController::class, 'attachmentFile']);

        // Referral
        Route::get('/referral', [ReferralController::class, 'show']);
        Route::post('/referral/apply', [ReferralController::class, 'apply'])->middleware('throttle:10,1');
        // Restaurant referrals: the signed-in vendor / delivery partner / rider's code, referrals and earnings
        Route::get('/restaurant-referrals', [VendorReferralController::class, 'show']);
        // Partner / rider referrals: an approved partner or rider refers new partners and riders
        Route::get('/partner-referrals', [FleetReferralController::class, 'show']);

        // AI
        Route::prefix('ai')->group(function () {
            Route::get('/recommendations', [AiController::class, 'recommend']);
            Route::get('/recommendations/{service}', [AiController::class, 'recommendations']);
            Route::get('/suggestions', [AiController::class, 'suggestions']);
            Route::get('/grocery/predictions', [AiController::class, 'groceryPredictions']);
            Route::get('/grocery/monthly', [AiController::class, 'monthlySuggestions']);
            Route::get('/cart-suggestions', [AiController::class, 'cartSuggestions'])->middleware('throttle:60,1');
            Route::get('/offers', [AiController::class, 'offers'])->middleware('throttle:60,1');
            Route::get('/ride-suggestions', [AiController::class, 'rideSuggestions'])->middleware('throttle:60,1');
            Route::get('/delivery-timing', [AiController::class, 'deliveryTiming'])->middleware('throttle:60,1');
            Route::post('/assistant', [AiController::class, 'assistant'])->middleware('throttle:20,1');
            Route::post('/events', [AiController::class, 'events'])->middleware('throttle:120,1');
        });

        // Orders history / activity
        Route::get('/activity', [UserController::class, 'activity']);
        Route::get('/active-orders', [ActiveOrderController::class, 'index']);
        Route::get('/saved-places', [UserController::class, 'savedPlaces']);
        Route::post('/saved-places', [UserController::class, 'storeSavedPlace']);
        Route::delete('/saved-places/{savedPlace}', [UserController::class, 'destroySavedPlace']);

        // Private KYC document download (admin or the owning driver/partner/vendor only).
        Route::get('/kyc-documents/{owner}/{ownerId}/{document}', [KycDocumentController::class, 'show'])
            ->whereIn('owner', ['driver', 'delivery_partner', 'vendor'])
            ->whereNumber('ownerId')
            ->whereNumber('document')
            ->middleware('throttle:60,1');
        // Ten-minute signed link to the same document, for viewers that cannot send the token.
        Route::get('/kyc-documents/{owner}/{ownerId}/{document}/link', [KycDocumentController::class, 'link'])
            ->whereIn('owner', ['driver', 'delivery_partner', 'vendor'])
            ->whereNumber('ownerId')
            ->whereNumber('document')
            ->middleware('throttle:60,1');

        // Driver-specific routes (driver role only)
        Route::prefix('driver')->middleware('role:driver')->group(function () {
            Route::get('/profile', [DriverController::class, 'profile']);
            Route::put('/profile', [DriverController::class, 'updateProfile']);
            Route::get('/documents', [PartnerDocumentController::class, 'driver']);
            Route::post('/documents', [DriverController::class, 'uploadDocuments']);
            Route::post('/bank-details', [DriverController::class, 'updateBank']);
            Route::post('/availability', [DriverController::class, 'toggleAvailability']);
            Route::post('/location', [DriverController::class, 'updateLocation'])->middleware('throttle:driver-location');
            Route::get('/incoming-requests', [DriverController::class, 'incomingRequests']);
            Route::post('/requests/{rideRequestId}/accept', [DriverController::class, 'acceptRequest']);
            Route::post('/requests/{rideRequestId}/reject', [DriverController::class, 'rejectRequest']);
            Route::get('/trips/active', [DriverController::class, 'activeTrip']);
            Route::post('/trips/{rideId}/status', [DriverController::class, 'updateTripStatus']);
            Route::post('/rides/{rideId}/verify-customer-otp', [DriverController::class, 'verifyCustomerOtp'])
                ->middleware('throttle:ride-otp-verify');
            Route::post('/rides/{rideId}/cash-collect', [DriverController::class, 'confirmCashCollection']);
            Route::post('/rides/{rideId}/cash-settle', [DriverController::class, 'settleCash']);
            Route::get('/earnings', [DriverController::class, 'earnings']);
            Route::get('/penalties', [PartnerPenaltyController::class, 'driver']);
            Route::get('/zone-closure', [PartnerStatusController::class, 'driverZoneClosure']);
            Route::get('/rank', [PartnerStatusController::class, 'driverRank']);
            Route::get('/earnings/rides', [PartnerOperationsController::class, 'driverRideEarnings']);
            Route::get('/support-tickets', [PartnerOperationsController::class, 'supportIndex']);
            Route::post('/support-tickets', [PartnerOperationsController::class, 'supportStore'])->middleware('throttle:20,1');
            Route::get('/support-tickets/{id}', [PartnerOperationsController::class, 'supportShow'])->whereNumber('id');
            Route::post('/support-tickets/{id}/messages', [PartnerOperationsController::class, 'supportMessage'])->whereNumber('id')->middleware('throttle:30,1');
            Route::get('/withdrawals', [DriverController::class, 'withdrawals']);
            Route::get('/settlements', [SettlementHistoryController::class, 'driverIndex']);
            Route::get('/settlements/{id}', [SettlementHistoryController::class, 'driverShow'])->whereNumber('id');
            Route::post('/withdrawals', [DriverController::class, 'requestWithdrawal']);
            Route::get('/wallet', [DriverController::class, 'wallet']);
            Route::get('/wallet/transactions', [DriverController::class, 'walletTransactions']);
            Route::post('/wallet/topup', [DriverController::class, 'walletTopup']);
            Route::post('/wallet/verify-topup', [DriverController::class, 'verifyWalletTopup']);

            // R4-9a/b: shift self-service for drivers.
            Route::get('/shifts/available', [PartnerShiftController::class, 'listAvailableSlots']);
            Route::get('/shifts/mine', [PartnerShiftController::class, 'myBookings']);
            Route::post('/shifts/{slotId}/book', [PartnerShiftController::class, 'book'])->whereNumber('slotId');
            Route::post('/shifts/request-offline', [PartnerShiftController::class, 'requestOffline']);
        });

        // Delivery partner-specific routes (delivery_partner role only)
        Route::prefix('delivery-partner')->middleware('role:delivery_partner')->group(function () {
            Route::get('/profile', [DeliveryPartnerController::class, 'profile']);
            Route::put('/profile', [DeliveryPartnerController::class, 'updateProfile']);
            Route::get('/documents', [PartnerDocumentController::class, 'deliveryPartner']);
            Route::post('/documents', [DeliveryPartnerController::class, 'uploadDocuments']);
            Route::post('/bank-details', [DeliveryPartnerController::class, 'updateBank']);
            Route::post('/availability', [DeliveryPartnerController::class, 'toggleAvailability']);
            Route::post('/location', [DeliveryPartnerController::class, 'updateLocation'])->middleware('throttle:partner-location');
            Route::get('/incoming-orders', [DeliveryPartnerController::class, 'incomingOrders']);
            Route::get('/active-job', [DeliveryPartnerController::class, 'activeJob']);
            Route::post('/orders/{dispatchLogId}/accept', [DeliveryPartnerController::class, 'acceptOrder']);
            Route::post('/orders/{dispatchLogId}/reject', [DeliveryPartnerController::class, 'rejectOrder']);
            Route::post('/orders/{orderId}/status', [DeliveryPartnerController::class, 'updateOrderStatus']);
            Route::post('/orders/{orderId}/proof', [DeliveryPartnerController::class, 'uploadProof']);
            Route::post('/orders/{orderId}/confirm-payment', [DeliveryPartnerController::class, 'confirmPaymentCollection']);
            Route::post('/orders/{orderId}/settle-cash', [DeliveryPartnerController::class, 'settleCash']);
            Route::post('/orders/{orderId}/delivery-otp', [DeliveryPartnerController::class, 'requestDeliveryOtp'])->middleware('throttle:partner-delivery-otp');
            Route::post('/orders/{orderId}/verify-delivery-otp', [DeliveryPartnerController::class, 'verifyDeliveryOtp'])->middleware('throttle:partner-delivery-otp-verify');
            // R4-11: initiate a masked IVR call to the customer / vendor
            // from the delivery partner app.
            Route::post('/orders/{order}/call', [MaskedCallController::class, 'initiate'])
                ->whereNumber('order');
            Route::get('/earnings', [DeliveryPartnerController::class, 'earnings']);
            Route::get('/penalties', [PartnerPenaltyController::class, 'partner']);
            Route::get('/rank', [PartnerStatusController::class, 'partnerRank']);
            Route::get('/zone-closure', [PartnerStatusController::class, 'partnerZoneClosure']);
            Route::put('/service-types', [PartnerOperationsController::class, 'updateServiceTypes']);
            Route::get('/withdrawals', [DeliveryPartnerController::class, 'withdrawals']);
            Route::get('/settlements', [SettlementHistoryController::class, 'partnerIndex']);
            Route::get('/settlements/{id}', [SettlementHistoryController::class, 'partnerShow'])->whereNumber('id');
            Route::post('/withdrawals', [DeliveryPartnerController::class, 'requestWithdrawal']);
            Route::get('/wallet', [DeliveryPartnerController::class, 'wallet']);
            Route::get('/wallet/transactions', [DeliveryPartnerController::class, 'walletTransactions']);
            Route::post('/wallet/topup', [DeliveryPartnerController::class, 'walletTopup']);
            Route::post('/wallet/verify-topup', [DeliveryPartnerController::class, 'verifyWalletTopup']);

            // R4-9a/b: shift self-service for delivery partners.
            Route::get('/shifts/available', [PartnerShiftController::class, 'listAvailableSlots']);
            Route::get('/shifts/mine', [PartnerShiftController::class, 'myBookings']);
            Route::post('/shifts/{slotId}/book', [PartnerShiftController::class, 'book'])->whereNumber('slotId');
            Route::post('/shifts/request-offline', [PartnerShiftController::class, 'requestOffline']);
        });
    });

    // ================= Admin panel (super_admin role) =================
    // super_admin has full access; granular admin roles are checked per route by
    // EnsureAdminAccess against their Permission slugs.
    Route::prefix('admin')->middleware(['auth:sanctum', EnsureAdminAccess::class])->group(function () {
        Route::get('/me', [AdminController::class, 'me']);
        // Staff work of the signed-in admin (any admin role): own tasks only, presence heartbeat
        Route::get('/me/tasks', [MyStaffWorkController::class, 'tasks']);
        Route::get('/me/tasks/{id}', [MyStaffWorkController::class, 'show'])->whereNumber('id');
        Route::post('/me/tasks/{id}/status', [MyStaffWorkController::class, 'status'])->whereNumber('id')->middleware('throttle:60,1');
        Route::post('/me/tasks/{id}/comments', [MyStaffWorkController::class, 'comment'])->whereNumber('id')->middleware('throttle:30,1');
        Route::get('/me/activity', [MyStaffWorkController::class, 'activity']);
        Route::post('/me/heartbeat', [MyStaffWorkController::class, 'heartbeat'])->middleware('throttle:30,1');

        // Staff activity tracking (module staff): overview, departments, tasks, reports
        Route::get('/staff', [StaffController::class, 'index']);
        Route::get('/staff/options', [StaffController::class, 'options']);
        Route::post('/staff/accounts', [StaffController::class, 'store']);
        Route::put('/staff/{id}/account', [StaffController::class, 'updateAccount'])->whereNumber('id');
        Route::get('/staff/{id}', [StaffController::class, 'show'])->whereNumber('id');
        Route::put('/staff/{id}/profile', [StaffController::class, 'updateProfile'])->whereNumber('id');
        Route::get('/staff/{id}/activity', [StaffController::class, 'activity'])->whereNumber('id');
        Route::get('/staff-departments', [StaffDepartmentController::class, 'index']);
        Route::post('/staff-departments', [StaffDepartmentController::class, 'store']);
        Route::put('/staff-departments/{id}', [StaffDepartmentController::class, 'update'])->whereNumber('id');
        Route::delete('/staff-departments/{id}', [StaffDepartmentController::class, 'destroy'])->whereNumber('id');
        Route::get('/staff-tasks', [StaffTaskController::class, 'index']);
        Route::post('/staff-tasks', [StaffTaskController::class, 'store']);
        Route::get('/staff-tasks/{id}', [StaffTaskController::class, 'show'])->whereNumber('id');
        Route::put('/staff-tasks/{id}', [StaffTaskController::class, 'update'])->whereNumber('id');
        Route::post('/staff-tasks/{id}/status', [StaffTaskController::class, 'status'])->whereNumber('id');
        Route::post('/staff-tasks/{id}/comments', [StaffTaskController::class, 'comment'])->whereNumber('id');
        Route::delete('/staff-tasks/{id}', [StaffTaskController::class, 'destroy'])->whereNumber('id');
        Route::get('/staff-reports/daily', [StaffReportController::class, 'daily']);
        Route::get('/staff-reports/performance', [StaffReportController::class, 'performance']);
        Route::get('/staff-reports/export', [StaffReportController::class, 'export'])->middleware('throttle:20,1');
        Route::get('/dashboard', [DashboardController::class, 'index']);

        // Dark stores (admin-operated grocery outlets) + their staff
        Route::get('/dark-stores', [DarkStoreController::class, 'index']);
        Route::post('/dark-stores', [DarkStoreController::class, 'store']);
        Route::get('/dark-stores/{id}', [DarkStoreController::class, 'show'])->whereNumber('id');
        Route::put('/dark-stores/{id}', [DarkStoreController::class, 'update'])->whereNumber('id');
        Route::delete('/dark-stores/{id}', [DarkStoreController::class, 'destroy'])->whereNumber('id');
        Route::get('/dark-stores/{id}/staff', [DarkStoreController::class, 'staff'])->whereNumber('id');
        Route::post('/dark-stores/{id}/staff', [DarkStoreController::class, 'addStaff'])->whereNumber('id');
        Route::delete('/dark-stores/{id}/staff/{userId}', [DarkStoreController::class, 'removeStaff'])->whereNumber(['id', 'userId']);
        // Dark store catalogue, prices and stock (admin-owned)
        Route::get('/dark-stores/{id}/products', [DarkStoreProductController::class, 'index'])->whereNumber('id');
        Route::get('/dark-stores/{id}/products/categories', [DarkStoreProductController::class, 'categories'])->whereNumber('id');
        Route::post('/dark-stores/{id}/products/upload-image', [DarkStoreProductController::class, 'uploadImage'])->whereNumber('id');
        Route::post('/dark-stores/{id}/products', [DarkStoreProductController::class, 'store'])->whereNumber('id');
        Route::put('/dark-stores/{id}/products/{productId}', [DarkStoreProductController::class, 'update'])->whereNumber(['id', 'productId']);
        Route::delete('/dark-stores/{id}/products/{productId}', [DarkStoreProductController::class, 'destroy'])->whereNumber(['id', 'productId']);
        Route::put('/dark-stores/{id}/products/{productId}/stock', [DarkStoreProductController::class, 'stock'])->whereNumber(['id', 'productId']);
        Route::get('/dashboard/live', [DashboardController::class, 'live']);

        // Reports (§8.1): reports.view to read, reports.export for the CSV
        Route::get('/reports', [ReportController::class, 'index']);
        Route::get('/reports/options', [ReportController::class, 'options']);
        Route::get('/reports/export', [ReportController::class, 'export'])->middleware('throttle:20,1');

        // Admin ops (C11): rides, payments ledger, audit trail
        Route::get('/rides', [RideManagementController::class, 'index']);
        Route::get('/rides/{id}', [RideManagementController::class, 'show'])->whereNumber('id');
        Route::post('/rides/{id}/cancel', [RideManagementController::class, 'cancel'])->whereNumber('id');
        Route::post('/rides/{id}/refund', [RideManagementController::class, 'refund'])->whereNumber('id')->middleware('throttle:20,1');
        Route::get('/payments', [PaymentManagementController::class, 'index']);
        Route::get('/audit-logs', [AuditLogController::class, 'index']);

        // Live operations map (module live_map): partners, drivers, active orders and rides
        Route::get('/live-map', [LiveMapController::class, 'index']);

        // Users
        Route::get('/users', [UserManagementController::class, 'index']);
        Route::get('/users/{id}', [UserManagementController::class, 'show']);
        Route::put('/users/{id}/status', [UserManagementController::class, 'updateStatus']);
        Route::post('/users/{id}/roles', [UserManagementController::class, 'assignRole']);
        Route::delete('/users/{id}/roles/{roleId}', [UserManagementController::class, 'removeRole']);
        Route::post('/users/{id}/wallet', [UserManagementController::class, 'wallet']);
        // Customer account controls (users.view / users.update); every change
        // needs a reason and lands in the customer account history.
        Route::get('/users/{id}/history', [CustomerManagementController::class, 'history'])->whereNumber('id');
        Route::put('/users/{id}/payment-permissions', [CustomerManagementController::class, 'updatePaymentPermissions'])->whereNumber('id');
        Route::put('/users/{id}/level', [CustomerManagementController::class, 'updateLevel'])->whereNumber('id');
        Route::put('/users/{id}/profile', [CustomerManagementController::class, 'updateProfile'])->whereNumber('id');
        Route::post('/users/{id}/password-reset', [CustomerManagementController::class, 'sendPasswordReset'])->whereNumber('id')->middleware('throttle:10,1');
        Route::post('/users/{id}/temporary-password', [CustomerManagementController::class, 'setTemporaryPassword'])->whereNumber('id')->middleware('throttle:10,1');
        // Customer rank thresholds (settings.view / settings.update)
        Route::get('/settings/customer-levels', [CustomerManagementController::class, 'levelTiers']);
        Route::put('/settings/customer-levels', [CustomerManagementController::class, 'updateLevelTiers']);
        // Ranks section (loyalty.*): customer and delivery partner ranks
        Route::get('/ranks', [RankController::class, 'index']);
        Route::put('/ranks/customer', [RankController::class, 'updateCustomer']);
        Route::put('/ranks/delivery-partner', [RankController::class, 'updateDeliveryPartner']);
        Route::put('/ranks/driver', [RankController::class, 'updateDriver']);
        // Vooket Gold plans and customer memberships (loyalty.*)
        Route::get('/membership-plans', [MembershipPlanController::class, 'index']);
        Route::post('/membership-plans', [MembershipPlanController::class, 'store']);
        Route::put('/membership-plans/{id}', [MembershipPlanController::class, 'update'])->whereNumber('id');
        Route::delete('/membership-plans/{id}', [MembershipPlanController::class, 'destroy'])->whereNumber('id');
        Route::get('/memberships', [MembershipPlanController::class, 'memberships']);
        Route::post('/memberships', [MembershipPlanController::class, 'grant']);
        Route::post('/memberships/{id}/cancel', [MembershipPlanController::class, 'cancel'])->whereNumber('id');

        // Refunds
        Route::get('/refunds', [RefundController::class, 'index']);
        Route::get('/refunds/{refund}', [RefundController::class, 'show']);
        Route::post('/refunds', [RefundController::class, 'store']);
        Route::post('/refunds/{refund}/approve', [RefundController::class, 'approve']);
        Route::post('/refunds/{refund}/process', [RefundController::class, 'process']);
        Route::post('/refunds/{refund}/reject', [RefundController::class, 'reject']);

        // Grocery item-level adjustments (admin)
        Route::post('/orders/{id}/adjust-items', [RefundController::class, 'adjustItems']);

        // One-click refund + revenue reversal for a cancelled order (admin only;
        // customers use POST /orders/{id}/refund-request instead).
        Route::post('/orders/{id}/refund', [RefundController::class, 'refundCancelledOrder']);

        // Payouts (vendor/driver/delivery-partner settlement payouts)
        Route::get('/payouts', [PayoutController::class, 'index']);
        Route::get('/payouts/{payout}', [PayoutController::class, 'show']);
        Route::post('/payouts/{payout}/processing', [PayoutController::class, 'processing']);
        Route::post('/payouts/{payout}/paid', [PayoutController::class, 'paid']);
        Route::post('/payouts/{payout}/failed', [PayoutController::class, 'failed']);

        // Settlement register (settlements.view) and settlement cycle (settlements.update)
        Route::get('/settlements', [AdminSettlementController::class, 'index']);
        Route::get('/settlements/cycle', [AdminSettlementController::class, 'cycle']);
        Route::put('/settlements/cycle', [AdminSettlementController::class, 'updateCycle']);
        Route::get('/settlements/{id}', [AdminSettlementController::class, 'show'])->whereNumber('id');

        // Vendors (approval workflow)
        Route::get('/vendors', [VendorManagementController::class, 'index']);
        Route::get('/vendors/{id}', [VendorManagementController::class, 'show']);
        Route::post('/vendors/{id}/review', [VendorManagementController::class, 'review']);
        Route::put('/vendors/{id}/commission', [VendorManagementController::class, 'updateCommission']);
        // Vendor penalties (module vendor_penalties): rules, manual charge, list, waive
        Route::post('/vendors/{id}/penalties', [VendorPenaltyController::class, 'store'])->whereNumber('id');
        Route::get('/vendor-penalty-rules', [VendorPenaltyController::class, 'rules']);
        Route::post('/vendor-penalty-rules', [VendorPenaltyController::class, 'storeRule']);
        Route::put('/vendor-penalty-rules', [VendorPenaltyController::class, 'updateRules']);
        Route::delete('/vendor-penalty-rules/{rule}', [VendorPenaltyController::class, 'destroyRule'])->whereNumber('rule');

        // Customer reviews (admin moderation + aggregate stats for the dashboard)
        Route::get('/customer-reviews', [AdminCustomerReviewController::class, 'index']);
        Route::get('/customer-reviews/summary', [AdminCustomerReviewController::class, 'summary']);
        Route::put('/customer-reviews/{id}/moderate', [AdminCustomerReviewController::class, 'moderate'])->whereNumber('id');
        Route::delete('/customer-reviews/{id}', [AdminCustomerReviewController::class, 'destroy'])->whereNumber('id');
        // Area requests: unserved areas ranked by customer votes (area_requests.*)
        Route::get('/area-requests', [AreaRequestController::class, 'index']);
        Route::get('/area-requests/filters', [AreaRequestController::class, 'filterOptions']);
        Route::get('/area-requests/export', [AreaRequestController::class, 'export'])->middleware('throttle:20,1');

        Route::get('/vendor-penalties', [VendorPenaltyController::class, 'index']);
        Route::get('/vendor-penalties/{id}', [VendorPenaltyController::class, 'show'])->whereNumber('id');
        Route::post('/vendor-penalties/{id}/waive', [VendorPenaltyController::class, 'waive'])->whereNumber('id');
        // Delivery partner / rider penalties (module partner_penalties): reasons, auto switch, charge, list, waive
        Route::get('/partner-penalty-reasons', [AdminPartnerPenaltyController::class, 'reasons']);
        Route::post('/partner-penalty-reasons', [AdminPartnerPenaltyController::class, 'storeReason']);
        Route::put('/partner-penalty-reasons/{id}', [AdminPartnerPenaltyController::class, 'updateReason'])->whereNumber('id');
        Route::put('/partner-penalty-settings', [AdminPartnerPenaltyController::class, 'updateSettings']);
        Route::get('/partner-penalties', [AdminPartnerPenaltyController::class, 'index']);
        Route::get('/partner-penalties/parties', [AdminPartnerPenaltyController::class, 'parties']);
        Route::get('/partner-penalties/{id}', [AdminPartnerPenaltyController::class, 'show'])->whereNumber('id');
        Route::post('/partner-penalties/{id}/waive', [AdminPartnerPenaltyController::class, 'waive'])->whereNumber('id');
        Route::post('/delivery-partners/{id}/penalties', [AdminPartnerPenaltyController::class, 'storeForPartner'])->whereNumber('id');
        Route::post('/drivers/{id}/penalties', [AdminPartnerPenaltyController::class, 'storeForDriver'])->whereNumber('id');
        // Vendor change approvals (module vendors): opening hours, payout bank account
        Route::get('/vendor-change-requests', [VendorChangeRequestController::class, 'index']);
        Route::get('/vendor-change-requests/{id}', [VendorChangeRequestController::class, 'show'])->whereNumber('id');
        Route::post('/vendor-change-requests/{id}/approve', [VendorChangeRequestController::class, 'approve'])->whereNumber('id');
        Route::post('/vendor-change-requests/{id}/reject', [VendorChangeRequestController::class, 'reject'])->whereNumber('id');
        // Restaurant referrals (module referrals): register, per-referrer summary, rules, manual review
        Route::get('/referrals', [AdminVendorReferralController::class, 'index']);
        Route::post('/referrals', [AdminVendorReferralController::class, 'store']);
        Route::get('/referrals/referrers', [AdminVendorReferralController::class, 'referrers']);
        Route::get('/referrals/rules', [AdminVendorReferralController::class, 'rules']);
        Route::put('/referrals/rules', [AdminVendorReferralController::class, 'updateRules']);
        Route::post('/referrals/{id}/review', [AdminVendorReferralController::class, 'review'])->whereNumber('id');
        // Partner / rider referrals (module referrals): register, per-referrer commission, rules, manual review
        Route::get('/referrals/fleet', [AdminFleetReferralController::class, 'index']);
        Route::post('/referrals/fleet', [AdminFleetReferralController::class, 'store']);
        Route::get('/referrals/fleet/referrers', [AdminFleetReferralController::class, 'referrers']);
        Route::get('/referrals/fleet/rules', [AdminFleetReferralController::class, 'rules']);
        Route::put('/referrals/fleet/rules', [AdminFleetReferralController::class, 'updateRules']);
        Route::post('/referrals/fleet/{id}/review', [AdminFleetReferralController::class, 'review'])->whereNumber('id');
        // Customer Refer & Earn: register, rules (rewards, caps, window), manual review
        Route::get('/referrals/customers', [AdminCustomerReferralController::class, 'index']);
        Route::get('/referrals/customers/rules', [AdminCustomerReferralController::class, 'rules']);
        Route::put('/referrals/customers/rules', [AdminCustomerReferralController::class, 'updateRules']);
        Route::post('/referrals/customers/{id}/review', [AdminCustomerReferralController::class, 'review'])->whereNumber('id');
        // Trailing `review` maps to vendors.approve, the same right that approves the vendor itself.
        Route::put('/vendors/{id}/documents/{document}/review', [PartnerOnboardingController::class, 'reviewVendorDocument'])->whereNumber(['id', 'document']);

        // Super Admin vendor impersonation. Already behind auth:sanctum +
        // role:super_admin; the controller additionally requires the
        // vendors.view permission.
        Route::post('/vendors/{id}/impersonate', [VendorImpersonationController::class, 'start']);

        // Restaurants / Stores / Products
        Route::get('/restaurants', [CatalogController::class, 'restaurants']);
        Route::post('/restaurants', [OutletManagementController::class, 'storeRestaurant']);
        Route::put('/restaurants/{id}', [OutletManagementController::class, 'updateRestaurant'])->whereNumber('id');
        Route::post('/stores', [OutletManagementController::class, 'storeStore']);
        Route::put('/stores/{id}', [OutletManagementController::class, 'updateStore'])->whereNumber('id');
        Route::get('/restaurants/{id}', [CatalogController::class, 'restaurantShow']);
        Route::post('/restaurants/{id}/toggle', [CatalogController::class, 'toggleRestaurant']);
        Route::get('/stores', [CatalogController::class, 'stores']);
        Route::get('/stores/{id}', [CatalogController::class, 'storeShow']);
        Route::post('/stores/{id}/toggle', [CatalogController::class, 'toggleStore']);

        // State -> District -> Zone lists for the Stores section filters/pickers
        Route::prefix('geo')->group(function () {
            Route::get('/states', [AdminGeographyController::class, 'states']);
            Route::get('/districts', [AdminGeographyController::class, 'districts']);
            Route::post('/districts', [AdminGeographyController::class, 'storeDistrict']);
            Route::put('/districts/{id}', [AdminGeographyController::class, 'updateDistrict']);
            Route::get('/zones', [AdminGeographyController::class, 'zones']);
        });
        Route::get('/products', [CatalogController::class, 'products']);
        Route::post('/products/{id}/toggle', [CatalogController::class, 'toggleProduct']);
        Route::put('/products/{id}/meal-times', [CatalogController::class, 'updateProductMealTimes'])->whereNumber('id');
        Route::put('/products/{productId}/stock', [DarkStoreProductController::class, 'productStock'])->whereNumber('productId');

        // Categories (hierarchical global taxonomy)
        Route::prefix('categories')->group(function () {
            Route::get('/', [AdminCategoryController::class, 'index'])->middleware('permission:categories.view');
            Route::get('/tree', [AdminCategoryController::class, 'tree'])->middleware('permission:categories.view');
            Route::post('/', [AdminCategoryController::class, 'store'])->middleware('permission:categories.create');
            Route::post('/reorder', [AdminCategoryController::class, 'reorder'])->middleware('permission:categories.reorder');
            Route::post('/bulk', [AdminCategoryController::class, 'bulk'])->middleware('permission:categories.update');
            Route::post('/upload-image', [AdminCategoryController::class, 'uploadImage'])->middleware('permission:categories.update');
            Route::post('/upload-navigation-icon', [AdminCategoryController::class, 'uploadNavigationIcon'])->middleware('permission:categories.update');
            Route::get('/{category}', [AdminCategoryController::class, 'show'])->middleware('permission:categories.view');
            Route::put('/{category}', [AdminCategoryController::class, 'update'])->middleware('permission:categories.update');
            Route::delete('/{category}', [AdminCategoryController::class, 'destroy'])->middleware('permission:categories.delete');
            Route::delete('/{category}/image', [AdminCategoryController::class, 'deleteImage'])->middleware('permission:categories.update');
            Route::delete('/{category}/navigation-icon', [AdminCategoryController::class, 'deleteNavigationIcon'])->middleware('permission:categories.update');
            Route::post('/{id}/restore', [AdminCategoryController::class, 'restore'])->middleware('permission:categories.restore');
            Route::post('/{category}/toggle', [AdminCategoryController::class, 'toggle'])->middleware('permission:categories.update');
            Route::post('/{category}/toggle-featured', [AdminCategoryController::class, 'toggleFeatured'])->middleware('permission:categories.feature');
        });

        // Orders
        Route::get('/orders', [OrderManagementController::class, 'index']);
        Route::get('/orders/{id}', [OrderManagementController::class, 'show']);
        Route::put('/orders/{id}/status', [OrderManagementController::class, 'updateStatus']);
        Route::put('/orders/{id}/assign-partner', [OrderManagementController::class, 'assignPartner']);
        Route::get('/orders/{id}/eligible-delivery-partners', [OrderManagementController::class, 'eligibleDeliveryPartners']);
        Route::post('/orders/{id}/assign-delivery-partner', [OrderManagementController::class, 'assignDeliveryPartner']);
        Route::post('/orders/{id}/unassign-partner', [OrderManagementController::class, 'unassignPartner']);
        Route::post('/orders/{id}/reassign-partner', [OrderManagementController::class, 'reassignPartner']);
        Route::get('/dispatch-logs', [DispatchLogController::class, 'index']);

        // Coupons & Banners
        Route::get('/coupons', [PromotionController::class, 'coupons']);
        Route::post('/coupons', [PromotionController::class, 'storeCoupon']);
        Route::put('/coupons/{id}', [PromotionController::class, 'updateCoupon']);
        Route::delete('/coupons/{id}', [PromotionController::class, 'destroyCoupon']);
        Route::get('/banners', [PromotionController::class, 'banners']);
        Route::post('/banners/upload', [PromotionController::class, 'uploadImage']);
        Route::post('/banners/upload-video', [PromotionController::class, 'uploadVideo']);
        Route::post('/banners', [PromotionController::class, 'storeBanner']);
        Route::put('/banners/{id}', [PromotionController::class, 'updateBanner']);
        Route::post('/banners/{id}/toggle', [PromotionController::class, 'toggleBanner']);
        Route::delete('/banners/{id}', [PromotionController::class, 'destroyBanner']);
        Route::get('/banners/{id}', [PromotionController::class, 'showBanner']);

        // Settings / operations
        Route::get('/app-settings', [SettingsController::class, 'appSettings']);
        Route::get('/app-setting-groups', [SettingsController::class, 'appSettingGroups']);
        Route::put('/app-settings/{id}', [SettingsController::class, 'updateAppSetting']);
        Route::post('/settings/logo', [SettingsController::class, 'uploadLogo']);
        Route::delete('/settings/logo', [SettingsController::class, 'removeLogo']);
        Route::get('/feature-flags', [SettingsController::class, 'featureFlags']);
        Route::post('/feature-flags/{id}/toggle', [SettingsController::class, 'toggleFeatureFlag']);

        // Service zones (verified geofences + service toggles)
        Route::prefix('zones')->group(function () {
            Route::get('/', [ZoneController::class, 'index']);
            Route::post('/', [ZoneController::class, 'store']);
            Route::post('/validate', [ZoneController::class, 'validate']);
            Route::get('/delivery-config-global', [ZoneDeliveryConfigController::class, 'globalValues']);
            Route::get('/delivery-config-status', [ZoneDeliveryConfigController::class, 'status']);
            Route::post('/delivery-config-backfill', [ZoneDeliveryConfigController::class, 'backfill']);
            // Temporary service pauses (riot, festival, weather...) + preset reasons
            Route::get('/closure-reasons', [ZoneClosureController::class, 'reasons']);
            Route::put('/closure-reasons', [ZoneClosureController::class, 'updateReasons']);
            Route::get('/{zone}/closures', [ZoneClosureController::class, 'index'])->whereNumber('zone');
            Route::post('/{zone}/closures', [ZoneClosureController::class, 'store'])->whereNumber('zone');
            Route::post('/{zone}/closures/{closure}/reopen', [ZoneClosureController::class, 'reopen'])->whereNumber(['zone', 'closure']);
            Route::get('/{id}', [ZoneController::class, 'show']);
            Route::put('/{id}', [ZoneController::class, 'update']);
            Route::post('/{id}/toggle', [ZoneController::class, 'toggleStatus']);
            Route::delete('/{id}', [ZoneController::class, 'destroy']);
            Route::get('/{zone}/delivery-configs', [ZoneDeliveryConfigController::class, 'show']);
            Route::get('/{zone}/weather', [App\Http\Controllers\API\Admin\ZoneWeatherController::class, 'show']);
            Route::put('/{zone}/weather', [App\Http\Controllers\API\Admin\ZoneWeatherController::class, 'update']);
            Route::put('/{zone}/delivery-configs', [ZoneDeliveryConfigController::class, 'upsert']);
            Route::delete('/{zone}/delivery-configs', [ZoneDeliveryConfigController::class, 'destroy']);
            // Time-of-day bands that shrink the delivery radius and restrict
            // payment methods for a service in this zone (R4-1).
            Route::get('/{zone}/time-bands', [ZoneTimeBandController::class, 'index'])->whereNumber('zone');
            Route::post('/{zone}/time-bands', [ZoneTimeBandController::class, 'store'])->whereNumber('zone');
            Route::put('/{zone}/time-bands/{band}', [ZoneTimeBandController::class, 'update'])->whereNumber(['zone', 'band']);
            Route::delete('/{zone}/time-bands/{band}', [ZoneTimeBandController::class, 'destroy'])->whereNumber(['zone', 'band']);
        });

        Route::get('/vehicle-types', [SettingsController::class, 'vehicleTypes']);

        // CMS / legal pages
        Route::get('/cms-pages', [CmsPageController::class, 'index']);
        Route::put('/cms-pages/{slug}', [CmsPageController::class, 'upsert'])->where('slug', '[a-z0-9-]+');

        // Tax rules
        Route::get('/tax-rules', [TaxRuleController::class, 'index']);
        Route::post('/tax-rules', [TaxRuleController::class, 'store']);
        Route::put('/tax-rules/{id}', [TaxRuleController::class, 'update'])->whereNumber('id');
        Route::delete('/tax-rules/{id}', [TaxRuleController::class, 'destroy'])->whereNumber('id');

        // Advanced vendor commission rules (resolved before vendor rate / platform default)
        Route::get('/commission-rules', [CommissionRuleController::class, 'index']);
        Route::post('/commission-rules', [CommissionRuleController::class, 'store']);
        Route::put('/commission-rules/{id}', [CommissionRuleController::class, 'update'])->whereNumber('id');
        Route::delete('/commission-rules/{id}', [CommissionRuleController::class, 'destroy'])->whereNumber('id');

        // Vendor pricing with automatic platform markup (module `pricing`)
        Route::get('/pricing-markup', [PricingMarkupController::class, 'show']);
        Route::put('/pricing-markup', [PricingMarkupController::class, 'update']);
        Route::get('/pricing-markup/preview', [PricingMarkupController::class, 'preview']);
        Route::get('/pricing-markup/vendors', [PricingMarkupController::class, 'vendors']);
        Route::put('/pricing-markup/vendors/{id}', [PricingMarkupController::class, 'updateVendor'])->whereNumber('id');
        Route::post('/pricing-markup/apply', [PricingMarkupController::class, 'apply']);
        Route::get('/delivery-fee-rules', [SettingsController::class, 'deliveryFeeRules']);

        // Fare rules (ride pricing — managed by super admin)
        Route::post('/fare-rules/preview', [FareRuleController::class, 'preview']);
        Route::post('/fare-rules/copy-to-zone', [FareRuleController::class, 'copyToZone']);
        Route::get('/fare-rules', [FareRuleController::class, 'index']);
        Route::get('/fare-rules/{id}', [FareRuleController::class, 'show']);
        Route::post('/fare-rules', [FareRuleController::class, 'store']);
        Route::put('/fare-rules/{id}', [FareRuleController::class, 'update']);
        Route::post('/fare-rules/{id}/toggle', [FareRuleController::class, 'toggle']);
        Route::delete('/fare-rules/{id}', [FareRuleController::class, 'destroy']);

        // Integrations hub (provider credentials lives in integration_settings)
        Route::prefix('integrations')->group(function () {
            Route::get('/', [IntegrationController::class, 'index'])->middleware('permission:integrations.view');
            Route::get('/go-live', [IntegrationController::class, 'goLive'])->middleware('permission:integrations.view');
            Route::get('/{service}', [IntegrationController::class, 'show'])->middleware('permission:integrations.view');
            Route::put('/{service}', [IntegrationController::class, 'update'])->middleware('permission:integrations.update');
            // Declared before '/{service}/test' so the literal "smtp" segment is
            // never captured by the generic parameterised route.
            Route::post('/smtp/test', SmtpTestController::class)->middleware(['permission:integrations.update', 'throttle:10,1']);
            Route::post('/{service}/test', [IntegrationController::class, 'test'])->middleware('permission:integrations.update');
            Route::delete('/{service}', [IntegrationController::class, 'reset'])->middleware('permission:integrations.update');
        });
        Route::post('/delivery-fee-rules/{id}/toggle', [SettingsController::class, 'toggleDeliveryFeeRule']);
        Route::get('/drivers', [SettingsController::class, 'drivers']);
        Route::get('/drivers/{id}', [SettingsController::class, 'driverDetail']);
        Route::put('/drivers/{id}', [SettingsController::class, 'updateDriver']);
        Route::put('/drivers/{id}/vehicle', [SettingsController::class, 'updateDriverVehicle'])->whereNumber('id');
        Route::post('/drivers', [PartnerOnboardingController::class, 'storeDriver']);
        Route::post('/drivers/{id}/documents', [PartnerOnboardingController::class, 'uploadDriverDocuments'])->whereNumber('id');
        Route::put('/drivers/{id}/documents/{document}', [PartnerOnboardingController::class, 'reviewDriverDocument'])->whereNumber(['id', 'document']);
        // Password actions (the password itself is never readable): reset link / one-time temporary password.
        Route::post('/drivers/{id}/password-reset', [PartnerCredentialController::class, 'driverResetLink'])->whereNumber('id')->middleware('throttle:10,1');
        Route::post('/drivers/{id}/temporary-password', [PartnerCredentialController::class, 'driverTemporaryPassword'])->whereNumber('id')->middleware('throttle:10,1');
        Route::get('/delivery-partners', [SettingsController::class, 'deliveryPartners']);
        Route::get('/delivery-partners/{id}', [SettingsController::class, 'deliveryPartnerDetail']);
        Route::put('/delivery-partners/{id}', [SettingsController::class, 'updateDeliveryPartner']);
        Route::put('/delivery-partners/{id}/rank', [RankController::class, 'overrideDeliveryPartner'])->whereNumber('id');
        Route::put('/drivers/{id}/rank', [RankController::class, 'overrideDriver'])->whereNumber('id');
        Route::post('/delivery-partners', [PartnerOnboardingController::class, 'storeDeliveryPartner']);
        Route::post('/delivery-partners/{id}/documents', [PartnerOnboardingController::class, 'uploadDeliveryPartnerDocuments'])->whereNumber('id');
        Route::put('/delivery-partners/{id}/documents/{document}', [PartnerOnboardingController::class, 'reviewDeliveryPartnerDocument'])->whereNumber(['id', 'document']);
        Route::post('/delivery-partners/{id}/password-reset', [PartnerCredentialController::class, 'deliveryPartnerResetLink'])->whereNumber('id')->middleware('throttle:10,1');
        Route::post('/delivery-partners/{id}/temporary-password', [PartnerCredentialController::class, 'deliveryPartnerTemporaryPassword'])->whereNumber('id')->middleware('throttle:10,1');

        // Ride SOS incidents raised by customers (admin queue)
        Route::get('/sos-incidents', [SosIncidentController::class, 'index']);
        Route::get('/sos-incidents/{sosIncident}', [SosIncidentController::class, 'show']);
        Route::put('/sos-incidents/{sosIncident}', [SosIncidentController::class, 'update']);

        // Support tickets (admin)
        Route::get('/support-tickets', [App\Http\Controllers\API\Admin\SupportTicketController::class, 'index']);
        Route::get('/support-tickets/{supportTicket}', [App\Http\Controllers\API\Admin\SupportTicketController::class, 'show']);
        Route::put('/support-tickets/{supportTicket}', [App\Http\Controllers\API\Admin\SupportTicketController::class, 'update']);
        Route::post('/support-tickets/{supportTicket}/refund', [App\Http\Controllers\API\Admin\SupportTicketController::class, 'approveRefund']);
        Route::post('/support-tickets/{supportTicket}/reconcile', [App\Http\Controllers\API\Admin\SupportTicketController::class, 'reconciliation']);
        Route::get('/support-tickets/{supportTicket}/attachments/{attachmentId}/file', [App\Http\Controllers\API\Admin\SupportTicketController::class, 'attachmentFile']);

        // Roles & permissions
        Route::get('/roles', [RoleController::class, 'index']);
        Route::get('/roles/modules', [RoleController::class, 'modules']);
        Route::get('/roles/{id}', [RoleController::class, 'show']);
        Route::post('/roles', [RoleController::class, 'store']);
        Route::put('/roles/{id}/permissions', [RoleController::class, 'updatePermissions']);
        Route::put('/roles/{id}', [RoleController::class, 'update'])->whereNumber('id');

        // R4-3: Vooket merch marketplace.
        Route::get('/merch/products', [MerchController::class, 'products']);
        Route::post('/merch/products', [MerchController::class, 'storeProduct']);
        Route::put('/merch/products/{product}', [MerchController::class, 'updateProduct'])->whereNumber('product');
        Route::delete('/merch/products/{product}', [MerchController::class, 'destroyProduct'])->whereNumber('product');
        Route::get('/merch/orders', [MerchController::class, 'orders']);
        Route::put('/merch/orders/{order}', [MerchController::class, 'updateOrder'])->whereNumber('order');

        // R4-4: vendor subscription plans + ad campaign review.
        Route::get('/vendor-subscription-plans', [VendorSubscriptionController::class, 'plans']);
        Route::post('/vendor-subscription-plans', [VendorSubscriptionController::class, 'storePlan']);
        Route::put('/vendor-subscription-plans/{plan}', [VendorSubscriptionController::class, 'updatePlan'])->whereNumber('plan');
        Route::delete('/vendor-subscription-plans/{plan}', [VendorSubscriptionController::class, 'destroyPlan'])->whereNumber('plan');
        Route::get('/vendor-subscriptions', [VendorSubscriptionController::class, 'subscriptions']);
        Route::get('/vendor-ad-campaigns', [VendorAdCampaignController::class, 'index']);
        Route::post('/vendor-ad-campaigns/{campaign}/review', [VendorAdCampaignController::class, 'review'])->whereNumber('campaign');

        // R4-9c: partner incentive rules.
        Route::get('/incentive-rules', [IncentiveRuleController::class, 'index']);
        Route::post('/incentive-rules', [IncentiveRuleController::class, 'store']);
        Route::put('/incentive-rules/{rule}', [IncentiveRuleController::class, 'update'])->whereNumber('rule');
        Route::delete('/incentive-rules/{rule}', [IncentiveRuleController::class, 'destroy'])->whereNumber('rule');

        // R4-9a: partner shift slots.
        Route::get('/partner-shift-slots', [PartnerShiftSlotController::class, 'index']);
        Route::post('/partner-shift-slots', [PartnerShiftSlotController::class, 'store']);
        Route::put('/partner-shift-slots/{slot}', [PartnerShiftSlotController::class, 'update'])->whereNumber('slot');
        Route::delete('/partner-shift-slots/{slot}', [PartnerShiftSlotController::class, 'destroy'])->whereNumber('slot');

        // R4-7: canonical dish dictionary for reroute matching.
        Route::get('/canonical-dishes', [CanonicalDishController::class, 'index']);
        Route::post('/canonical-dishes', [CanonicalDishController::class, 'store']);
        Route::put('/canonical-dishes/{dish}', [CanonicalDishController::class, 'update'])->whereNumber('dish');
        Route::delete('/canonical-dishes/{dish}', [CanonicalDishController::class, 'destroy'])->whereNumber('dish');

        // R4-7: auto-reroute audit console.
        Route::get('/reroute-attempts', [RerouteAttemptController::class, 'index']);
        Route::post('/reroute-attempts/{attempt}/confirm', [RerouteAttemptController::class, 'confirm'])->whereNumber('attempt');

        // R4-10: translation catalog.
        Route::get('/translations', [TranslationController::class, 'index']);
        Route::post('/translations', [TranslationController::class, 'upsert']);
        Route::delete('/translations/{translation}', [TranslationController::class, 'destroy'])->whereNumber('translation');

        // R4-11: masked IVR session log (read-only).
        Route::get('/masked-calls', [AdminMaskedCallController::class, 'index']);

        // R4-6: send a test push so admin can verify a user's devices are
        // registered and the configured push provider is reachable.
        Route::post('/push-test', [PushTestController::class, 'send'])->middleware('throttle:10,1');

        // R4-6: voice-prompt audio library (upload multiple clips per event so
        // vendor/partner apps can let the user pick which one plays).
        Route::get('/voice-prompts', [VoicePromptAudioController::class, 'index']);
        Route::post('/voice-prompts', [VoicePromptAudioController::class, 'store']);
        Route::put('/voice-prompts/{audio}', [VoicePromptAudioController::class, 'update'])->whereNumber('audio');
        Route::delete('/voice-prompts/{audio}', [VoicePromptAudioController::class, 'destroy'])->whereNumber('audio');

        // R4-2b: per-state overrides for a vendor penalty rule's amount.
        Route::get('/vendor-penalty-rules/{rule}/state-overrides', [VendorPenaltyRuleStateOverrideController::class, 'index'])->whereNumber('rule');
        Route::post('/vendor-penalty-rules/{rule}/state-overrides', [VendorPenaltyRuleStateOverrideController::class, 'upsert'])->whereNumber('rule');
        Route::delete('/vendor-penalty-rules/{rule}/state-overrides/{override}', [VendorPenaltyRuleStateOverrideController::class, 'destroy'])->whereNumber(['rule', 'override']);
    });

    // ================= Vendor panel (vendor role) =================
    // Dark store staff share the vendor panel, scoped to their assigned store
    // by ResolveVendorContext (owner-only areas stay blocked for them).
    // Delivery partner support tickets (contract C9 path: /partner/support-tickets).
    Route::prefix('partner')->middleware(['auth:sanctum', 'role:delivery_partner'])->group(function () {
        Route::get('/support-tickets', [PartnerOperationsController::class, 'supportIndex']);
        Route::post('/support-tickets', [PartnerOperationsController::class, 'supportStore'])->middleware('throttle:20,1');
        Route::get('/support-tickets/{id}', [PartnerOperationsController::class, 'supportShow'])->whereNumber('id');
        Route::post('/support-tickets/{id}/messages', [PartnerOperationsController::class, 'supportMessage'])->whereNumber('id')->middleware('throttle:30,1');
    });

    Route::prefix('vendor')->middleware(['auth:sanctum', 'role:vendor,dark_store_staff', ResolveVendorContext::class, EnsureVendorApproved::class])->group(function () {
        Route::get('/me', [VendorController::class, 'me']);
        // "Temporarily closed by Vooket" banner (zone service pause)
        Route::get('/zone-closure', [VendorController::class, 'zoneClosure']);

        // One-time listing fee lifecycle (prepay or EMI). Allowed from the
        // moment the vendor signs up because the choice is part of onboarding,
        // and after approval because EMI installments keep running against
        // every payout until the schedule clears.
        Route::get('/onboarding-fee', [OnboardingFeeController::class, 'show']);
        Route::post('/onboarding-fee/choose', [OnboardingFeeController::class, 'choose']);
        Route::post('/onboarding-fee/mark-paid', [OnboardingFeeController::class, 'markPaid']);
        Route::put('/profile', [VendorController::class, 'updateProfile']);
        Route::post('/profile/upload-image', [VendorController::class, 'uploadImage']);
        Route::put('/profile/bank', [VendorController::class, 'updateBankDetails'])->middleware('throttle:20,1');
        Route::get('/dashboard', [App\Http\Controllers\API\Vendor\DashboardController::class, 'index']);

        Route::get('/outlets', [OutletController::class, 'index']);

        Route::get('/categories/platform', [VendorCategoryController::class, 'platform'])->middleware('permission:categories.view');
        Route::post('/categories/platform', [VendorCategoryController::class, 'syncPlatform'])->middleware('permission:categories.update');
        Route::get('/categories/options', [VendorCategoryController::class, 'options'])->middleware('permission:vendor_categories.view');
        Route::get('/categories', [VendorCategoryController::class, 'index'])->middleware('permission:vendor_categories.view');
        Route::post('/categories', [VendorCategoryController::class, 'store'])->middleware('permission:vendor_categories.create');
        Route::post('/categories/reorder', [VendorCategoryController::class, 'reorder'])->middleware('permission:vendor_categories.reorder');
        Route::post('/categories/upload-image', [VendorCategoryController::class, 'uploadImage'])->middleware('permission:vendor_categories.update');
        Route::get('/categories/{id}', [VendorCategoryController::class, 'show'])->middleware('permission:vendor_categories.view');
        Route::put('/categories/{id}', [VendorCategoryController::class, 'update'])->middleware('permission:vendor_categories.update');
        Route::delete('/categories/{id}', [VendorCategoryController::class, 'destroy'])->middleware('permission:vendor_categories.delete');
        Route::delete('/categories/{id}/image', [VendorCategoryController::class, 'deleteImage'])->middleware('permission:vendor_categories.update');
        Route::post('/categories/{id}/restore', [VendorCategoryController::class, 'restore'])->middleware('permission:vendor_categories.restore');
        Route::post('/categories/{id}/toggle', [VendorCategoryController::class, 'toggle'])->middleware('permission:vendor_categories.update');

        Route::get('/products/categories', [ProductController::class, 'categories']);
        Route::get('/products/pricing', [ProductController::class, 'pricing']);
        Route::get('/products', [ProductController::class, 'index']);
        Route::post('/products', [ProductController::class, 'store']);
        Route::post('/products/upload-image', [ProductController::class, 'uploadImage']);
        Route::get('/products/{id}', [ProductController::class, 'show']);
        Route::put('/products/{id}', [ProductController::class, 'update']);
        Route::delete('/products/{id}', [ProductController::class, 'destroy']);
        Route::post('/products/{id}/toggle-availability', [ProductController::class, 'toggleAvailability']);
        Route::put('/products/{id}/inventory', [ProductController::class, 'updateInventory']);
        Route::delete('/products/{id}/image', [ProductController::class, 'deleteImage']);
        // Scheduled availability windows (R4-5): "only Sundays", "back on 15 Dec",
        // weekend breakfast etc.
        Route::get('/products/{productId}/availability-windows', [ProductAvailabilityController::class, 'index'])->whereNumber('productId');
        Route::post('/products/{productId}/availability-windows', [ProductAvailabilityController::class, 'store'])->whereNumber('productId');
        Route::put('/products/{productId}/availability-windows/{windowId}', [ProductAvailabilityController::class, 'update'])->whereNumber(['productId', 'windowId']);
        Route::delete('/products/{productId}/availability-windows/{windowId}', [ProductAvailabilityController::class, 'destroy'])->whereNumber(['productId', 'windowId']);

        Route::get('/orders', [App\Http\Controllers\API\Vendor\OrderController::class, 'index']);
        Route::get('/orders/{id}', [App\Http\Controllers\API\Vendor\OrderController::class, 'show']);
        // Grocery fulfilment steps (picking -> packing -> packed), recorded with timestamps + history.
        Route::post('/orders/{id}/picking', [OrderFulfilmentController::class, 'picking'])->whereNumber('id');
        Route::post('/orders/{id}/packing', [OrderFulfilmentController::class, 'packing'])->whereNumber('id');
        Route::post('/orders/{id}/packed', [OrderFulfilmentController::class, 'packed'])->whereNumber('id');
        Route::put('/orders/{id}/status', [App\Http\Controllers\API\Vendor\OrderController::class, 'updateStatus']);
        Route::get('/orders/{id}/eligible-delivery-partners', [App\Http\Controllers\API\Vendor\OrderController::class, 'eligibleDeliveryPartners']);
        Route::post('/orders/{id}/assign-delivery-partner', [App\Http\Controllers\API\Vendor\OrderController::class, 'assignDeliveryPartner']);
        // Printable bills (A4 / 58mm / 80mm thermal, HTML or PDF) and a signed link for the vendor app.
        Route::get('/orders/{id}/bill', [OrderBillController::class, 'show'])->whereNumber('id')->middleware('throttle:60,1');
        Route::post('/orders/{id}/bill/link', [OrderBillController::class, 'link'])->whereNumber('id')->middleware('throttle:30,1');
        // How long a new order rings in the vendor panel and app.
        Route::get('/order-alerts/settings', [OrderBillController::class, 'alertSettings']);

        // Grocery delivery slots (grocery vendors only)
        Route::get('/delivery-slots', [DeliverySlotController::class, 'index']);
        Route::post('/delivery-slots', [DeliverySlotController::class, 'store']);
        Route::get('/delivery-slots/shifts', [DeliverySlotController::class, 'shifts']);
        Route::post('/delivery-slots/bulk', [DeliverySlotController::class, 'bulkStore']);
        Route::put('/delivery-slots/{id}', [DeliverySlotController::class, 'update'])->whereNumber('id');
        Route::delete('/delivery-slots/{id}', [DeliverySlotController::class, 'destroy'])->whereNumber('id');

        Route::get('/coupons', [App\Http\Controllers\API\Vendor\CouponController::class, 'index']);
        Route::post('/coupons', [App\Http\Controllers\API\Vendor\CouponController::class, 'store']);
        Route::put('/coupons/{id}', [App\Http\Controllers\API\Vendor\CouponController::class, 'update']);
        Route::delete('/coupons/{id}', [App\Http\Controllers\API\Vendor\CouponController::class, 'destroy']);

        Route::get('/earnings', [EarningsController::class, 'overview']);
        Route::get('/earnings/orders', [VendorOperationsController::class, 'orderEarnings']);
        // Owner only (ResolveVendorContext): penalties, monthly summary, policy
        Route::get('/penalties', [VendorPenaltyListController::class, 'index']);

        // Open/close toggle, weekly hours (restaurant + grocery/dark store), KYC documents.
        Route::get('/status', [VendorOperationsController::class, 'status']);
        Route::patch('/status', [VendorOperationsController::class, 'updateStatus']);
        Route::get('/hours', [VendorOperationsController::class, 'hours']);
        Route::put('/hours', [VendorOperationsController::class, 'updateHours']);
        Route::get('/documents', [VendorOperationsController::class, 'documents']);
        Route::post('/documents', [VendorOperationsController::class, 'uploadDocuments'])->middleware('throttle:20,1');
        Route::get('/settlements', [EarningsController::class, 'settlements']);
        Route::get('/settlements/{id}', [EarningsController::class, 'showSettlement'])->whereNumber('id');
        Route::get('/payouts', [EarningsController::class, 'payouts']);
        Route::post('/payouts', [EarningsController::class, 'requestPayout']);

        // Impersonation context + exit. Subject to the same vendor role and
        // permission checks as every other vendor route - no bypass.
        Route::get('/impersonation', [ImpersonationController::class, 'context']);
        Route::post('/impersonation/end', [ImpersonationController::class, 'end']);

        // R4-4: Grow — the subscription catalog is always readable, but a
        // vendor must subscribe to a plan with the `ads` feature before
        // filing an ad campaign (402 without a sub, 403 without the feature).
        Route::get('/subscription-plans', [SubscriptionController::class, 'plans']);
        Route::post('/subscriptions', [SubscriptionController::class, 'subscribe']);
        Route::get('/ad-campaigns', [AdCampaignController::class, 'index']);
        Route::post('/ad-campaigns', [AdCampaignController::class, 'store'])
            ->defaults('plan_feature', 'ads')
            ->middleware('vendor.plan');
    });

    // Signed, short-lived vendor order bill (opened by the vendor app in the system browser).
    Route::get('/vendor-bills/{id}', [OrderBillController::class, 'signed'])
        ->whereNumber('id')
        ->name('vendor.order-bill.signed')
        ->middleware(['signed', 'throttle:60,1']);

    // Signed, short-lived attachment downloads (no auth header required; signature authorizes).
    Route::get('/support-attachments/{attachmentId}/file', [SupportTicketController::class, 'signedAttachmentFile'])
        ->name('support.attachment.file')
        ->middleware('signed');
});

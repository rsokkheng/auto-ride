<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'username', 'email', 'password', 'phone', 'phone_verified_at', 'avatar', 'role', 'driver_type', 'company_name', 'company_id', 'salary', 'commission_rate', 'api_token', 'refresh_token', 'token_expires_at', 'refresh_token_expires_at', 'available', 'accepts_rides', 'accepts_deliveries', 'accepts_rentals', 'status_note', 'wallet_balance', 'current_latitude', 'current_longitude', 'rating', 'total_ratings', 'approval_status', 'approved_at', 'cancellation_count', 'cancellation_penalty_until', 'penalty_until', 'penalty_reason', 'proxy_phone', 'fcm_token', 'referral_code', 'referred_by', 'city', 'service_zone', 'social_provider', 'social_id', 'current_streak', 'longest_streak', 'last_trip_date', 'current_5star_streak', 'loyalty_points', 'membership_tier_id', 'onboarding_completed_at', 'onboarding_steps', 'accessibility_settings', 'suspended_at', 'suspension_reason'])]
#[Hidden(['password', 'remember_token', 'api_token', 'refresh_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasRoles;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at'           => 'datetime',
            'accepts_rides'               => 'boolean',
            'accepts_deliveries'          => 'boolean',
            'accepts_rentals'             => 'boolean',
            'password'                    => 'hashed',
            'wallet_balance'              => 'integer',
            'salary'                      => 'integer',
            'commission_rate'             => 'float',
            'token_expires_at'            => 'datetime',
            'refresh_token_expires_at'    => 'datetime',
            'phone_verified_at'           => 'datetime',
            'approved_at'                 => 'datetime',
            'cancellation_penalty_until'  => 'datetime',
            'penalty_until'               => 'datetime',
            'cancellation_count'          => 'integer',
            'current_streak'              => 'integer',
            'longest_streak'              => 'integer',
            'last_trip_date'              => 'date',
            'current_5star_streak'        => 'integer',
            'loyalty_points'              => 'integer',
            'membership_tier_id'          => 'integer',
            'onboarding_completed_at'     => 'datetime',
            'onboarding_steps'            => 'array',
            'accessibility_settings'      => 'array',
            'suspended_at'                => 'datetime',
        ];
    }

    protected $appends = ['avatar_url', 'photo_url'];

    /**
     * Keep the Redis GEO driver index (used by DriverMatchingService for nearby
     * search) in sync with every write path — controllers, admin actions, and
     * factories/seeders alike — rather than hooking each call site individually.
     */
    protected static function booted(): void
    {
        // Wallet dropped under the minimum while online (commission, admin
        // adjustment, withdrawal…) → offline + alert, wherever it happened.
        static::updated(function (User $user) {
            if ($user->role === 'driver' && $user->available
                && $user->wasChanged('wallet_balance')
                && (int) $user->getOriginal('wallet_balance') > (int) $user->wallet_balance
                && ! $user->hasMinBalance()) {
                app(\App\Services\DriverAvailabilityService::class)->forceOffline($user, 'low_balance');
            }
        });

        static::saved(function (User $user) {
            if ($user->role !== 'driver') {
                return;
            }

            // wasChanged() is always false right after an INSERT, so a driver
            // created already available + located must be indexed explicitly.
            if (! $user->wasRecentlyCreated
                && ! $user->wasChanged(['role', 'available', 'current_latitude', 'current_longitude', 'penalty_until'])) {
                return;
            }

            $geo = app(\App\Services\DriverGeoService::class);

            $isReachable = $user->available
                && ! $user->isPenalized()
                && $user->current_latitude !== null
                && $user->current_longitude !== null;

            if ($isReachable) {
                $geo->add($user->id, (float) $user->current_latitude, (float) $user->current_longitude);
            } else {
                $geo->remove($user->id);
            }
        });

        static::deleted(function (User $user) {
            if ($user->role === 'driver') {
                app(\App\Services\DriverGeoService::class)->remove($user->id);
            }
        });
    }

    /** Full public URL for the profile avatar, or null if not set. */
    public function getAvatarUrlAttribute(): ?string
    {
        return $this->avatar ? asset('storage/' . $this->avatar) : null;
    }

    /** Alias for avatar_url — used by driver profile responses. */
    public function getPhotoUrlAttribute(): ?string
    {
        return $this->avatar_url;
    }

    // ── Active trip (busy driver) ───────────────────────────────────────────
    // A driver on an accepted/arrived/in-progress ride or an accepted/in-transit
    // delivery must not be offered — or allowed to accept — another job.
    // Rides already flip `available` off on accept; deliveries don't, so this
    // checks the trips themselves.

    public const ACTIVE_RIDE_STATUSES     = [Ride::STATUS_ACCEPTED, Ride::STATUS_DRIVER_ARRIVED, Ride::STATUS_IN_PROGRESS];
    public const ACTIVE_DELIVERY_STATUSES = ['accepted', 'in_progress', 'picked_up', 'in_transit', 'delivery_failed'];

    /** Drivers with no active ride or delivery. */
    public function scopeWithoutActiveTrip($query)
    {
        return $query
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('rides')
                ->whereColumn('rides.driver_id', 'users.id')
                ->whereIn('rides.status', self::ACTIVE_RIDE_STATUSES))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('deliveries')
                ->whereColumn('deliveries.driver_id', 'users.id')
                ->whereIn('deliveries.status', self::ACTIVE_DELIVERY_STATUSES));
    }

    // ── Minimum wallet balance to work (admin: driver_min_balance_khr) ──────

    public static function minDriverBalance(): int
    {
        return (int) PricingSetting::get('driver_min_balance_khr', 50000);
    }

    /** Drivers whose wallet covers the minimum — the only ones offered jobs. */
    /**
     * Drivers whose wallet covers the minimum — the only ones offered jobs.
     * ROTEH staff (salaried, driver_type = employee) pay no per-trip
     * commission, so the wallet minimum doesn't apply to them.
     */
    public function scopeWithMinBalance($query)
    {
        return $query->where(fn ($q) => $q
            ->where('wallet_balance', '>=', self::minDriverBalance())
            ->orWhere('driver_type', self::STAFF_TYPE));
    }

    public function hasMinBalance(): bool
    {
        return $this->isSalariedStaff() || (int) $this->wallet_balance >= self::minDriverBalance();
    }

    /**
     * ROTEH staff driver (driver_type = staff): on a salary, delivers Partner
     * packages ONLY — never rides, normal deliveries, moving or rentals — and
     * earns nothing per trip. Separate from 'employee' (company drivers who do
     * rides), so existing ride drivers are untouched.
     */
    public const STAFF_TYPE = 'staff';

    /** Suspended by an admin (e.g. after a report): can't sign in or use the API. */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    public function isSalariedStaff(): bool
    {
        return $this->role === 'driver' && $this->driver_type === self::STAFF_TYPE;
    }

    public function scopeSalariedStaff($query)
    {
        return $query->where('role', 'driver')->where('driver_type', self::STAFF_TYPE);
    }

    // ── Service modes (driver app's Ride / Delivery / Rental toggles) ───────

    public const SERVICE_MODE_COLUMNS = [
        'ride'     => 'accepts_rides',
        'delivery' => 'accepts_deliveries',
        'moving'   => 'accepts_deliveries',
        'rental'   => 'accepts_rentals',
    ];

    /**
     * Drivers who can take the given job type (null = any public job).
     * 'partner' (Partner packages) = ROTEH staff only; every other job type
     * excludes staff, so ride/delivery drivers and staff never overlap.
     */
    public function scopeAcceptingService($query, ?string $service)
    {
        if ($service === 'partner') {
            return $query->where('driver_type', self::STAFF_TYPE);
        }
        $query->where(fn ($q) => $q->whereNull('driver_type')->orWhere('driver_type', '<>', self::STAFF_TYPE));
        $column = self::SERVICE_MODE_COLUMNS[$service] ?? null;
        return $column ? $query->where($column, true) : $query;
    }

    public function acceptsService(string $service): bool
    {
        // Staff take Partner packages only; nobody else takes them.
        if ($this->isSalariedStaff()) return $service === 'partner';
        if ($service === 'partner') return false;
        $column = self::SERVICE_MODE_COLUMNS[$service] ?? null;
        return $column === null || (bool) ($this->{$column} ?? true);
    }

    public function hasActiveTrip(): bool
    {
        return Ride::where('driver_id', $this->id)->whereIn('status', self::ACTIVE_RIDE_STATUSES)->exists()
            || Delivery::where('driver_id', $this->id)->whereIn('status', self::ACTIVE_DELIVERY_STATUSES)->exists();
    }

    public function partnerProfile(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(PartnerProfile::class);
    }

    /** Approved Partner — may create packages from the Passenger app. */
    public function isApprovedPartner(): bool
    {
        return ($this->role === 'partner' && $this->partnerProfile?->status !== 'suspended')
            || $this->partnerProfile?->status === 'approved';
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }

    public function passengerRides(): HasMany
    {
        return $this->hasMany(Ride::class, 'passenger_id');
    }

    public function driverRides(): HasMany
    {
        return $this->hasMany(Ride::class, 'driver_id');
    }

    public function senderDeliveries(): HasMany
    {
        return $this->hasMany(Delivery::class, 'sender_id');
    }

    public function driverDeliveries(): HasMany
    {
        return $this->hasMany(Delivery::class, 'driver_id');
    }

    public function chatConversations(): HasMany
    {
        return $this->hasMany(ChatConversation::class, 'passenger_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function safetyIncidents(): HasMany
    {
        return $this->hasMany(SafetyIncident::class);
    }

    public function marketplaceItems(): HasMany
    {
        return $this->hasMany(MarketplaceItem::class, 'seller_id');
    }

    public function pushNotifications(): HasMany
    {
        return $this->hasMany(PushNotification::class);
    }

    public function supportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class);
    }

    public function assignedSupportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class, 'assigned_to');
    }

    /** Whether an admin-imposed penalty (e.g. from a customer complaint) is currently active. */
    public function isPenalized(): bool
    {
        return $this->penalty_until !== null && now()->lt($this->penalty_until);
    }

    public function sosAlerts(): HasMany
    {
        return $this->hasMany(SOSAlert::class);
    }

    public function company(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class)->orderByDesc('created_at');
    }

    public function topUpRequests(): HasMany
    {
        return $this->hasMany(TopUpRequest::class)->orderByDesc('created_at');
    }

    public function savedPlaces(): HasMany
    {
        return $this->hasMany(UserSavedPlace::class);
    }

    public function emergencyContacts(): HasMany
    {
        return $this->hasMany(UserEmergencyContact::class);
    }

    public function incentives(): HasMany
    {
        return $this->hasMany(DriverIncentive::class, 'driver_id');
    }

    public function driverDocuments(): HasMany
    {
        return $this->hasMany(\App\Models\DriverDocument::class, 'driver_id');
    }

    public function userVouchers(): HasMany
    {
        return $this->hasMany(UserVoucher::class);
    }

    public function membershipTier(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(MembershipTier::class);
    }

    public function biometricDevices(): HasMany
    {
        return $this->hasMany(BiometricDevice::class);
    }

    public function linkedAccounts(): HasMany
    {
        return $this->hasMany(LinkedAccount::class, 'primary_user_id');
    }

    /**
     * Language the user reads the app in (en / kh / zh), or null if unknown.
     * Kept up to date from the app's ?lang= / X-Locale by SetApiLocale.
     */
    public function preferredLocale(): ?string
    {
        $lang = $this->accessibility_settings['language'] ?? null;

        return $lang ? \App\Support\Localized::suffix($lang) : null;
    }
}

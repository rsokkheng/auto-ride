<?php

namespace App\Http\Controllers\Api;

use Illuminate\Support\Facades\Cache;
use App\Models\Ride;
use App\Models\RideStop;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\PromoCode;
use App\Models\PromoCodeUsage;
use App\Models\PricingSetting;
use App\Services\FareService;
use App\Services\TripMeterService;
use App\Services\FcmService;
use App\Services\FirestoreService;
use App\Services\PaymentService;
use App\Services\RideDispatchService;
use App\Models\DriverMissedRequest;
use App\Models\RideDecline;
use App\Services\WalletService;
use App\Kafka\Producers\RideCreatedProducer;
use App\Kafka\Producers\RideAcceptedProducer;
use App\Mail\TripReceipt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class RideController extends ApiController
{
    public function __construct(
        private FareService $fare,
        private FirestoreService $firestore,
        private FcmService $fcm,
        private WalletService $wallet,
        private RideDispatchService $dispatcher,
        private \App\Services\ReferralService $referrals,
        private RideCreatedProducer $rideCreatedProducer,
        private RideAcceptedProducer $rideAcceptedProducer,
    ) {}

    // ── List / History ────────────────────────────────────────────────────────

    /**
     * GET /v1/driver/rides
     * Full ride history for the authenticated driver with earnings summary.
     *
     * Query params:
     *   status    — completed|cancelled|accepted|... (default: all)
     *   from      — date Y-m-d
     *   to        — date Y-m-d
     *   per_page  — 1–100 (default 15)
     */
    public function driverHistory(Request $request)
    {
        $user = $this->authUser($request);
        if (! $user || $user->role !== 'driver') return $this->unauthorized();

        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $query = Ride::with(['passenger:id,name,phone,avatar', 'vehicle:id,license_plate,make,model,type'])
            ->where('driver_id', $user->id)
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', $request->query('from'));
        }

        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', $request->query('to'));
        }

        $rides = $query->paginate($perPage)->appends($request->query());

        // Earnings summary scoped to same filters
        $summaryQuery = Ride::where('driver_id', $user->id)
            ->where('status', Ride::STATUS_COMPLETED);

        if ($request->filled('from')) {
            $summaryQuery->whereDate('created_at', '>=', $request->query('from'));
        }
        if ($request->filled('to')) {
            $summaryQuery->whereDate('created_at', '<=', $request->query('to'));
        }

        $summary = $summaryQuery->selectRaw('
            COUNT(*)            as total_completed,
            COALESCE(SUM(fare), 0)          as total_earned,
            COALESCE(SUM(distance_km), 0)   as total_km,
            COALESCE(SUM(duration_min), 0)  as total_minutes,
            COALESCE(AVG(fare), 0)          as avg_fare
        ')->first();

        return $this->success([
            'summary' => [
                'total_completed' => (int) $summary->total_completed,
                'total_earned'    => (int) $summary->total_earned,
                'total_km'        => round((float) $summary->total_km, 2),
                'total_minutes'   => (int) $summary->total_minutes,
                'avg_fare'        => (int) $summary->avg_fare,
            ],
            'rides' => collect($rides->items())->map(fn ($ride) => [
                'id'             => $ride->id,
                'status'         => $ride->status,
                'pickup_address' => $ride->pickup_address,
                'dropoff_address'=> $ride->dropoff_address,
                'service_type'   => $ride->service_type,
                'fare'           => $ride->fare,
                'distance_km'    => $ride->distance_km,
                'duration_min'   => $ride->duration_min,
                'payment_method' => $ride->payment_method,
                'payment_status' => $ride->payment_status,
                'accepted_at'    => $ride->accepted_at,
                'completed_at'   => $ride->completed_at,
                'created_at'     => $ride->created_at,
                'passenger'      => $ride->passenger ? [
                    'id'         => $ride->passenger->id,
                    'name'       => $ride->passenger->name,
                    'phone'      => $ride->passenger->phone,
                    'avatar_url' => $ride->passenger->avatar_url,
                ] : null,
                'vehicle'        => $ride->vehicle ? [
                    'plate' => $ride->vehicle->license_plate,
                    'make'  => $ride->vehicle->make,
                    'model' => $ride->vehicle->model,
                    'type'  => $ride->vehicle->type,
                ] : null,
            ]),
            'pagination' => [
                'total'        => $rides->total(),
                'per_page'     => $rides->perPage(),
                'current_page' => $rides->currentPage(),
                'last_page'    => $rides->lastPage(),
            ],
        ]);
    }

    public function index(Request $request)
    {
        $user = $this->authUser($request);
        if (! $user) return $this->unauthorized();

        $status  = $request->query('status');
        $perPage = (int) ($request->query('per_page', 10));
        $perPage = min(max($perPage, 1), 100);

        $query = $user->role === 'driver'
            ? Ride::with(['passenger', 'vehicle'])->where('driver_id', $user->id)
            : Ride::with(['driver', 'vehicle'])->where('passenger_id', $user->id);

        if ($status) {
            $query->where('status', $status);
        }

        $rides = $query->orderByDesc('id')->paginate($perPage)->appends($request->query());

        return $this->success([
            'total' => $rides->total(),
            'rides' => $rides->items(),
            'pagination' => [
                'total'        => $rides->total(),
                'per_page'     => $rides->perPage(),
                'current_page' => $rides->currentPage(),
                'last_page'    => $rides->lastPage(),
            ],
        ]);
    }

    // ── Single ride ───────────────────────────────────────────────────────────

    /**
     * GET /v1/rides/{ride}
     * Returns full ride with all coordinates so the app can restore the map
     * if killed and relaunched mid-trip.
     */
    public function show(Request $request, Ride $ride)
    {
        $user = $this->authUser($request);
        if (! $user) return $this->unauthorized();

        if (! in_array($user->id, [$ride->passenger_id, $ride->driver_id], true)) {
            return $this->unauthorized();
        }

        $ride->load('passenger', 'driver', 'vehicle', 'stops');

        return $this->success([
            'ride'        => $ride,
            'driver_info' => $this->buildDriverInfo($ride->driver),
        ]);
    }

    // ── Active ride ───────────────────────────────────────────────────────────

    /**
     * GET /v1/rides/active
     * Returns the single in-progress ride for the authenticated user.
     * Call this on app relaunch to resume tracking — never poll, use Firestore.
     */
    public function active(Request $request)
    {
        $user = $this->authUser($request);
        if (! $user) return $this->unauthorized();

        $activeStatuses = [
            Ride::STATUS_ACCEPTED,
            Ride::STATUS_DRIVER_ARRIVED,
            Ride::STATUS_IN_PROGRESS,
        ];

        $ride = $user->role === 'driver'
            ? Ride::with(['passenger', 'vehicle', 'stops'])
                ->where('driver_id', $user->id)
                ->whereIn('status', $activeStatuses)
                ->latest('updated_at')
                ->first()
            : Ride::with(['driver', 'vehicle', 'stops'])
                ->where('passenger_id', $user->id)
                ->whereIn('status', $activeStatuses)
                ->latest('updated_at')
                ->first();

        if (! $ride) {
            return response()->json(['data' => null, 'message' => 'No active ride.'], 404);
        }

        return $this->success(['ride' => $ride]);
    }

    // ── Available (driver) ────────────────────────────────────────────────────

    public function available(Request $request)
    {
        $user = $this->authUser($request);
        if (! $user || $user->role !== 'driver') return $this->unauthorized();

        // Only self-serve-eligible rides: the ranked dispatch queue has been exhausted
        // (self_serve_expires_at set) and the grace window hasn't expired yet. While a
        // ride is still being offered sequentially to its ranked queue (expires_at NULL),
        // it must not be snipeable here by a driver outside that queue.
        // A driver already on a trip — or with Ride switched off — isn't shown new jobs.
        $busy = $user->hasActiveTrip() || ! $user->acceptsService('ride');

        // Rides this driver already declined or let time out don't come back.
        $dismissed = RideDecline::where('driver_id', $user->id)->pluck('ride_id')
            ->merge(DriverMissedRequest::where('driver_id', $user->id)
                ->where('request_type', 'ride')->pluck('request_id'))
            ->unique()->values();
        $blocked = \App\Models\UserBlock::idsBlockedWith($user->id);

        $rides = Ride::with(['passenger', 'vehicle'])
            ->when($blocked !== [], fn ($q) => $q->whereNotIn('passenger_id', $blocked))
            ->where('status', Ride::STATUS_REQUESTED)
            ->whereNull('driver_id')
            ->when($busy, fn ($q) => $q->whereRaw('1 = 0'))
            ->when($dismissed->isNotEmpty(), fn ($q) => $q->whereNotIn('id', $dismissed))
            ->whereNotNull('self_serve_expires_at')
            ->where('self_serve_expires_at', '>', now())
            ->orderBy('created_at')
            ->paginate(10);

        // Plus the ride currently being offered to *this* driver by ranked
        // dispatch — otherwise the offer only ever reached them as a push
        // notification and never showed up on their dashboard to accept.
        if (! $busy && $rides->currentPage() === 1) {
            $offered = Ride::with(['passenger', 'vehicle'])
                ->where('status', Ride::STATUS_REQUESTED)
                ->whereNull('driver_id')
                ->whereNull('self_serve_expires_at')
                ->whereJsonContains('dispatch_queue', $user->id)
                ->when($dismissed->isNotEmpty(), fn ($q) => $q->whereNotIn('id', $dismissed))
                ->get()
                ->filter(fn (Ride $r) => (int) (($r->dispatch_queue ?? [])[$r->dispatch_position] ?? 0) === $user->id)
                ->values();

            if ($offered->isNotEmpty()) {
                $rides->setCollection($offered->concat($rides->getCollection()));
            }
        }

        return $this->success(['rides' => $rides]);
    }

    // ── Estimate ──────────────────────────────────────────────────────────────

    /**
     * POST /v1/rides/estimate
     * Returns fares for all service types. Include surge_active in response
     * so Flutter can show surge confirmation before booking.
     */
    public function estimate(Request $request)
    {
        $data = $request->validate([
            'pickup_lat'   => 'required|numeric|between:-90,90',
            'pickup_lng'   => 'required|numeric|between:-180,180',
            'dropoff_lat'  => 'required|numeric|between:-90,90',
            'dropoff_lng'  => 'required|numeric|between:-180,180',
            'service_type' => 'nullable|in:motorcycle,tuk_tuk,standard,premium,shared,van',
            // Multi-stop support so estimate matches the actual booking fare
            'stops'           => 'nullable|array|max:5',
            'stops.*.lat'     => 'required|numeric|between:-90,90',
            'stops.*.lng'     => 'required|numeric|between:-180,180',
        ]);

        $stops = $data['stops'] ?? [];

        // Build waypoint chain: pickup → [intermediate stops] → dropoff
        $allPoints = array_merge(
            [['lat' => (float) $data['pickup_lat'], 'lng' => (float) $data['pickup_lng']]],
            array_map(fn($s) => ['lat' => (float) $s['lat'], 'lng' => (float) $s['lng']], $stops),
            [['lat' => (float) $data['dropoff_lat'], 'lng' => (float) $data['dropoff_lng']]],
        );

        // Sum route across all consecutive segments
        $totalDistanceKm  = 0.0;
        $totalDurationMin = 0;
        for ($i = 0; $i < count($allPoints) - 1; $i++) {
            $seg = $this->fare->getRoute(
                $allPoints[$i]['lat'],     $allPoints[$i]['lng'],
                $allPoints[$i + 1]['lat'], $allPoints[$i + 1]['lng'],
            );
            $totalDistanceKm  += $seg['distance_km'];
            $totalDurationMin += $seg['duration_min'];
        }

        $route = [
            'distance_km'   => round($totalDistanceKm, 2),
            'duration_min'  => $totalDurationMin,
            'distance_text' => round($totalDistanceKm, 1) . ' km',
            'duration_text' => $totalDurationMin . ' mins',
            'source'        => count($stops) > 0 ? 'multi_stop' : ($seg['source'] ?? 'haversine'),
            'stop_count'    => count($allPoints) - 1,
        ];

        $fares = ! empty($data['service_type'])
            ? $this->fare->calculateRideFare(
                $data['service_type'], $route,
                (float) $data['pickup_lat'], (float) $data['pickup_lng'],
            )
            : $this->fare->allRideFares(
                $route,
                (float) $data['pickup_lat'],
                (float) $data['pickup_lng'],
            );

        return $this->success([
            'route'    => $route,
            'fares'    => $fares,
            'currency' => 'KHR',
        ]);
    }

    // ── Create booking ────────────────────────────────────────────────────────

    /**
     * POST /v1/rides
     *
     * Requires surge_accepted: true when surge is active (multiplier > 1.0).
     * Returns 422 with surge details if passenger hasn't confirmed the surge price.
     */
    public function store(Request $request)
    {
        $user = $this->authUser($request);
        if (! $user) return $this->unauthorized();

        $data = $request->validate([
            'pickup_address'  => 'required|string|max:255',
            'dropoff_address' => 'nullable|string|max:255',
            'pickup_lat'      => 'required|numeric|between:-90,90',
            'pickup_lng'      => 'required|numeric|between:-180,180',
            'dropoff_lat'     => 'nullable|numeric|between:-90,90',
            'dropoff_lng'     => 'nullable|numeric|between:-180,180',
            'service_type'    => 'required|in:motorcycle,tuk_tuk,standard,premium,shared,van',
            'payment_method'  => 'nullable|in:cash,wallet,aba,acleda,wing',
            'surge_accepted'  => 'nullable|boolean',
            'scheduled_at'    => 'nullable|date',
            'notes'           => 'nullable|string|max:500',
            'vehicle_id'      => 'nullable|exists:vehicles,id',
            // Ride for someone else
            'passenger_name'  => 'nullable|string|max:100',
            'passenger_phone' => ['nullable', 'string', 'max:24', new \App\Rules\CambodianPhone],
            // Promo code
            'promo_code'      => 'nullable|string|max:32',
            // Multi-stop
            'stops'           => 'nullable|array|max:5',
            'stops.*.address' => 'required|string|max:255',
            'stops.*.lat'     => 'required|numeric|between:-90,90',
            'stops.*.lng'     => 'required|numeric|between:-180,180',
        ]);

        if (! empty($data['vehicle_id'])) {
            $vehicle = Vehicle::find($data['vehicle_id']);
            $data['driver_id'] = $vehicle?->user_id;
        }

        $stops = $data['stops'] ?? [];

        // If stops provided but no explicit dropoff, treat last stop as the final destination
        if (! empty($stops) && empty($data['dropoff_address'])) {
            $last = end($stops);
            $data['dropoff_address'] = $last['address'];
            $data['dropoff_lat']     = $last['lat'];
            $data['dropoff_lng']     = $last['lng'];
        }

        $hasDropoff = ! empty($data['dropoff_lat']) && ! empty($data['dropoff_lng']);

        // When no destination: fare is metered (calculated at completion by driver)
        if ($hasDropoff) {
            // Build waypoint chain: pickup → [intermediate stops] → dropoff
            $allPoints = array_merge(
                [['lat' => (float) $data['pickup_lat'], 'lng' => (float) $data['pickup_lng']]],
                array_map(fn($s) => ['lat' => (float) $s['lat'], 'lng' => (float) $s['lng']], $stops),
                [['lat' => (float) $data['dropoff_lat'], 'lng' => (float) $data['dropoff_lng']]],
            );

            // Remove duplicate final stop if last stop == dropoff
            if (count($stops) > 0) {
                $lastStop = end($stops);
                if ((float) $lastStop['lat'] === (float) $data['dropoff_lat']
                    && (float) $lastStop['lng'] === (float) $data['dropoff_lng']) {
                    // Last stop is already the dropoff — don't double-count it
                    array_pop($allPoints);
                }
            }

            // Sum route across all consecutive segments
            $totalDistanceKm  = 0.0;
            $totalDurationMin = 0;
            for ($i = 0; $i < count($allPoints) - 1; $i++) {
                $seg = $this->fare->getRoute(
                    $allPoints[$i]['lat'],     $allPoints[$i]['lng'],
                    $allPoints[$i + 1]['lat'], $allPoints[$i + 1]['lng'],
                );
                $totalDistanceKm  += $seg['distance_km'];
                $totalDurationMin += $seg['duration_min'];
            }

            $route = [
                'distance_km'   => round($totalDistanceKm, 2),
                'duration_min'  => $totalDurationMin,
                'distance_text' => round($totalDistanceKm, 1) . ' km',
                'duration_text' => $totalDurationMin . ' mins',
                'source'        => 'multi_stop',
                'stop_count'    => count($allPoints) - 1,
            ];

            $fareResult = $this->fare->calculateRideFare(
                $data['service_type'], $route,
                (float) $data['pickup_lat'], (float) $data['pickup_lng'],
            );

            // Require explicit surge confirmation when multiplier > 1.0.
            if ($fareResult['surge_multiplier'] > 1.0 && empty($data['surge_accepted'])) {
                return response()->json([
                    'data' => null,
                    'message'          => 'Surge pricing is active. Set surge_accepted: true to confirm.',
                    'surge_active'     => true,
                    'surge_multiplier' => $fareResult['surge_multiplier'],
                    'surge_zone'       => $fareResult['surge_zone'],
                    'total_fare'       => $fareResult['total'],
                    'currency'         => 'KHR',
                ], 422);
            }
        } else {
            $fareResult = [
                'total'            => 0,
                'surge_multiplier' => 1.0,
                'surge_zone'       => null,
            ];
        }

        // Apply promo code if provided (only when fare is known upfront)
        $promoCodeId    = null;
        $discountAmount = 0;
        $finalFare      = $fareResult['total'];

        if ($hasDropoff && ! empty($data['promo_code'])) {
            $promo = PromoCode::where('code', strtoupper(trim($data['promo_code'])))->first();
            if ($promo && $promo->isValid('rides', $fareResult['total'], $user->id)) {
                $discountAmount = $promo->calculateDiscount($fareResult['total']);
                $finalFare      = max(0, $fareResult['total'] - $discountAmount);
                $promoCodeId    = $promo->id;
            }
        }

        $ride = Ride::create([
            'passenger_id'    => $user->id,
            'driver_id'       => $data['driver_id'] ?? null,
            'vehicle_id'      => $data['vehicle_id'] ?? null,
            'pickup_address'  => $data['pickup_address'],
            'dropoff_address' => $data['dropoff_address'] ?? null,
            'pickup_lat'      => (float) $data['pickup_lat'],
            'pickup_lng'      => (float) $data['pickup_lng'],
            'dropoff_lat'     => $hasDropoff ? (float) $data['dropoff_lat'] : null,
            'dropoff_lng'     => $hasDropoff ? (float) $data['dropoff_lng'] : null,
            'service_type'    => $data['service_type'],
            'payment_method'  => $data['payment_method'] ?? 'cash',
            'payment_status'  => 'unpaid',
            'scheduled_at'    => $data['scheduled_at'] ?? null,
            'notes'           => $data['notes'] ?? null,
            'status'          => Ride::STATUS_REQUESTED,
            'fare'            => $finalFare,
            'distance_km'     => $hasDropoff ? ($route['distance_km'] ?? null) : null,
            'duration_min'    => $hasDropoff ? ($route['duration_min'] ?? null) : null,
            'surge_multiplier'=> $fareResult['surge_multiplier'],
            'surge_zone_id'   => $fareResult['surge_zone']['id'] ?? null,
            'surge_accepted'  => ! empty($data['surge_accepted']),
            'passenger_name'  => $data['passenger_name'] ?? null,
            'passenger_phone' => $data['passenger_phone'] ?? null,
            'promo_code_id'   => $promoCodeId,
            'discount_amount' => $discountAmount,
        ]);

        // Save intermediate stops (excluding the last stop when it equals the dropoff)
        if (! empty($stops)) {
            $stopsToSave = $stops;
            // If last stop duplicates the dropoff, it's already on the ride — skip it
            $lastStop = end($stops);
            if (count($stops) > 0
                && (float) $lastStop['lat'] === (float) ($data['dropoff_lat'] ?? 0)
                && (float) $lastStop['lng'] === (float) ($data['dropoff_lng'] ?? 0)) {
                array_pop($stopsToSave);
            }
            foreach ($stopsToSave as $i => $stop) {
                RideStop::create([
                    'ride_id'    => $ride->id,
                    'address'    => $stop['address'],
                    'lat'        => (float) $stop['lat'],
                    'lng'        => (float) $stop['lng'],
                    'sort_order' => $i,
                ]);
            }
        }

        if ($promoCodeId) {
            PromoCodeUsage::create([
                'promo_code_id'   => $promoCodeId,
                'user_id'         => $user->id,
                'bookable_type'   => Ride::class,
                'bookable_id'     => $ride->id,
                'discount_amount' => $discountAmount,
            ]);
            PromoCode::where('id', $promoCodeId)->increment('used_count');
        }

        $ride->load('driver', 'vehicle', 'stops');
        $this->firestore->syncRide($ride);

        // Dispatch (finding nearby drivers and offering the ride) happens asynchronously:
        // this publish is picked up by the ride-created Kafka consumer, which queues
        // ProcessRideCreated to run RideDispatchService::start().
        try {
            $this->rideCreatedProducer->publish([
                'ride_id'     => $ride->id,
                'customer_id' => $ride->passenger_id,
                'driver_id'   => $ride->driver_id,
                'pickup'      => $ride->pickup_address,
                'destination' => $ride->dropoff_address,
                'status'      => $ride->status,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return $this->success([
            'ride'         => $ride,
            'fare'         => $fareResult,
            'metered_ride' => ! $hasDropoff,
        ], 201);
    }

    // ── Status transitions ────────────────────────────────────────────────────

    /**
     * POST /v1/rides/{ride}/accept
     * Driver claims the ride and heads to pickup.
     */
    public function accept(Request $request, Ride $ride)
    {
        $user = $this->authUser($request);
        if (! $user || $user->role !== 'driver') return $this->unauthorized();

        // This driver already accepted — idempotent retry
        if ($ride->driver_id === $user->id && $ride->status === Ride::STATUS_ACCEPTED) {
            $loaded = $ride->load('passenger', 'driver', 'vehicle');
            return $this->success([
                'ride'        => $loaded,
                'driver_info' => $this->buildDriverInfo($loaded->driver),
                'message'     => 'Ride already accepted.',
            ]);
        }

        if (! in_array($ride->status, Ride::OPEN_STATUSES, true)) {
            return response()->json([
                'data'    => null,
                'message' => "Cannot accept — ride is \"{$ride->status}\".",
            ], 422);
        }

        if ($ride->driver_id && $ride->driver_id !== $user->id) {
            return response()->json(['data' => null, 'message' => 'Ride already claimed by another driver.'], 422);
        }

        if (\App\Models\UserBlock::between($user->id, (int) $ride->passenger_id)) {
            return response()->json(['data' => null, 'code' => 'blocked', 'message' => 'You can\'t take this ride.'], 403);
        }

        if ($user->isSalariedStaff()) {
            return response()->json([
                'data' => null, 'code' => 'partner_only',
                'message' => 'ROTEH staff drivers deliver Partner packages only.',
            ], 403);
        }

        if (! $user->hasMinBalance()) {
            return response()->json([
                'data'            => null,
                'message'         => 'Your wallet balance is below ' . number_format(User::minDriverBalance()) . ' ៛. Top up to accept rides.',
                'code'            => 'low_balance',
                'min_balance_khr' => User::minDriverBalance(),
            ], 403);
        }

        // `available` (claimed below) only tracks rides — also refuse while
        // the driver is on a delivery.
        if ($user->hasActiveTrip()) {
            return response()->json(['data' => null, 'message' => 'You already have an active trip. Finish it first.'], 422);
        }

        $vehicle = $user->vehicles()->where('status', 'active')->latest()->first();

        // Atomic: claim the DRIVER first. This is the guard the ride-only
        // atomic UPDATE below doesn't provide — without it, the same driver
        // can be the top candidate on two different concurrent ride requests
        // and accept() both, ending up with two simultaneous active rides,
        // since the ride-side guard only checks that ride's own row.
        // User::booted() removes them from the Redis GEO index in response.
        $driverClaimed = User::where('id', $user->id)
            ->where('available', true)
            ->update(['available' => false]);

        if ($driverClaimed === 0) {
            // `available` can be left false without any real trip (e.g. a
            // cancel path that never restored it). hasActiveTrip() was just
            // checked above, so the flag is stale — reset it and claim again
            // through the same atomic guard.
            User::where('id', $user->id)->update(['available' => true]);
            $driverClaimed = User::where('id', $user->id)
                ->where('available', true)
                ->update(['available' => false]);
        }

        if ($driverClaimed === 0) {
            return response()->json(['data' => null, 'message' => 'You already have an active ride.'], 422);
        }

        // Atomic: the open-status + unclaimed guard is enforced in the same UPDATE
        // statement (not a separate read-then-write) so this can never race against
        // CancelUnclaimedRide cancelling the ride in the same instant — only one wins.
        $affected = Ride::where('id', $ride->id)
            ->whereIn('status', Ride::OPEN_STATUSES)
            ->whereNull('driver_id')
            ->update([
                'driver_id'   => $user->id,
                'vehicle_id'  => $vehicle?->id,
                'status'      => Ride::STATUS_ACCEPTED,
                'accepted_at' => now(),
            ]);

        if ($affected === 0) {
            // Lost the race for the RIDE (someone else claimed it, or it was
            // cancelled) — release the driver claim above so they aren't left
            // stranded "busy" with no ride to show for it.
            $user->update(['available' => true]);

            return response()->json(['data' => null, 'message' => 'Ride already claimed or no longer available.'], 422);
        }

        // Make drivers_live authoritative server-side too — the Flutter app
        // sets this optimistically on its own accept-button tap, but a
        // killed app or dropped connection right after this call would
        // otherwise leave the document stuck on "online" indefinitely.
        $this->firestore->updateDriverLiveStatus($user->id, 'busy');

        $isSelfServe = ! in_array($user->id, $ride->dispatch_queue ?? [], true) || $ride->self_serve_expires_at;
        if ($isSelfServe) {
            Log::info('self_serve_accepted', ['ride_id' => $ride->id, 'driver_id' => $user->id]);
        }

        $fresh = $ride->fresh()->load('passenger', 'driver', 'vehicle', 'stops');
        $this->firestore->syncRide($fresh);

        // Notify passenger: driver is on the way
        if ($fresh->passenger) {
            $this->fcm->rideAccepted($fresh->passenger, $fresh->id, $fresh->driver?->name);
        }

        try {
            $this->rideAcceptedProducer->publish([
                'ride_id'     => $fresh->id,
                'customer_id' => $fresh->passenger_id,
                'driver_id'   => $fresh->driver_id,
                'pickup'      => $fresh->pickup_address,
                'destination' => $fresh->dropoff_address,
                'status'      => $fresh->status,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return $this->success([
            'ride'        => $fresh,
            'driver_info' => $this->buildDriverInfo($fresh->driver),
            'message'     => 'Ride accepted. Head to pickup location.',
        ]);
    }

    /**
     * POST /v1/rides/{ride}/reject
     * Driver explicitly rejects a ride request (ride stays pending for other drivers).
     */
    public function reject(Request $request, Ride $ride)
    {
        $user = $this->authUser($request);
        if (! $user || $user->role !== 'driver') return $this->unauthorized();

        if (! in_array($ride->status, Ride::OPEN_STATUSES, true)) {
            return response()->json([
                'data'    => null,
                'message' => "Cannot reject — ride is \"{$ride->status}\".",
            ], 422);
        }

        // Only the driver currently offered the ride advances the dispatch queue —
        // a stale/duplicate reject from another driver is a no-op.
        $queue    = $ride->dispatch_queue ?? [];
        $position = $ride->dispatch_position ?? 0;

        if (isset($queue[$position]) && (int) $queue[$position] === $user->id) {
            try {
                $this->dispatcher->advance($ride, $position);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $this->success(['message' => 'Ride rejected.']);
    }

    /**
     * POST /v1/rides/{ride}/arrive
     * Driver signals they have arrived at the pickup location.
     */
    public function arrive(Request $request, Ride $ride)
    {
        $user = $this->authUser($request);
        if (! $user || $user->role !== 'driver' || $ride->driver_id !== $user->id) {
            return $this->unauthorized();
        }

        // Already past this step — return current state (idempotent retry)
        if (in_array($ride->status, [Ride::STATUS_DRIVER_ARRIVED, Ride::STATUS_IN_PROGRESS, Ride::STATUS_COMPLETED], true)) {
            return $this->success([
                'ride'    => $ride->load('passenger', 'driver', 'vehicle'),
                'message' => 'Already arrived.',
            ]);
        }

        if ($ride->status !== Ride::STATUS_ACCEPTED) {
            return response()->json([
                'data'    => null,
                'message' => "Cannot mark arrived — ride is \"{$ride->status}\".",
            ], 422);
        }

        // Starts the no-show clock automatically — previously pickup_timeout_at
        // was only ever set by the opt-in setPickupTimeout() endpoint, so
        // AutoCancelTimedOutRides had nothing to find unless the app called
        // that separately. This is what lets a driver-arrived, busy driver
        // (available=false since accept()) actually get freed on no-show.
        $timeoutMinutes = (int) config('ride.pickup_timeout_minutes', 5);

        $ride->update([
            'status'            => Ride::STATUS_DRIVER_ARRIVED,
            'driver_arrived_at' => now(),
            'pickup_timeout_at' => now()->addMinutes($timeoutMinutes),
        ]);

        $fresh = $ride->fresh()->load('passenger', 'driver', 'vehicle');
        $this->firestore->syncRide($fresh);

        if ($fresh->passenger) {
            $this->fcm->driverArrived($fresh->passenger, $fresh->id, $fresh->driver?->name);
        }

        return $this->success([
            'ride'    => $fresh,
            'message' => 'Arrival confirmed. Waiting for passenger.',
        ]);
    }

    /**
     * POST /v1/rides/{ride}/start
     * Driver starts the trip after passenger boards.
     */
    public function start(Request $request, Ride $ride)
    {
        $user = $this->authUser($request);
        if (! $user || $user->role !== 'driver' || $ride->driver_id !== $user->id) {
            return $this->unauthorized();
        }

        // Already past this step — return current state (idempotent retry)
        if (in_array($ride->status, [Ride::STATUS_IN_PROGRESS, Ride::STATUS_COMPLETED], true)) {
            return $this->success([
                'ride'    => $ride->load('passenger', 'driver', 'vehicle'),
                'message' => 'Trip already started.',
            ]);
        }

        if ($ride->status !== Ride::STATUS_DRIVER_ARRIVED) {
            return response()->json([
                'data'    => null,
                'message' => "Cannot start — ride is \"{$ride->status}\". Must arrive first.",
            ], 422);
        }

        // Waiting time surcharge: free minutes then charge per minute
        $waitingFee      = 0;
        $waitingMinutes  = 0;
        $freeWaitMinutes = (int) \App\Models\PricingSetting::get('waiting_free_minutes', 3);
        $waitingRateKhr  = (int) \App\Models\PricingSetting::get('waiting_rate_per_min', 500);

        if ($ride->driver_arrived_at) {
            $waitingMinutes = (int) now()->diffInMinutes($ride->driver_arrived_at);
            $chargeMinutes  = max(0, $waitingMinutes - $freeWaitMinutes);
            $waitingFee     = $chargeMinutes * $waitingRateKhr;
        }

        $ride->update([
            'status'      => Ride::STATUS_IN_PROGRESS,
            'started_at'  => now(),
            'fare'        => $ride->fare + $waitingFee,
            'waiting_fee' => $waitingFee,
        ]);

        $fresh = $ride->fresh()->load('passenger', 'driver', 'vehicle');
        $this->firestore->syncRide($fresh);

        if ($fresh->passenger) {
            $this->fcm->rideStarted($fresh->passenger, $fresh->id);
        }

        return $this->success([
            'waiting_minutes' => $waitingMinutes,
            'waiting_fee'     => $waitingFee,
            'ride'    => $fresh,
            'message' => 'Trip started.',
        ]);
    }

    /**
     * POST /v1/rides/{ride}/complete
     * Driver completes the trip. Triggers payment processing.
     */
    /**
     * GET /v1/rides/{ride}/meter?lat=&lng=
     * Live meter for a metered ("book without destination") trip in progress:
     * distance/duration from the GPS track so far + the fare they price to.
     * The driver app shows this for confirmation before completing.
     */
    public function meter(Request $request, Ride $ride)
    {
        $user = $this->authUser($request);
        // The passenger watches the same live meter (km + fare so far) when
        // they booked without a destination and tell the driver on the way.
        $isDriver    = $user && $user->role === 'driver' && $ride->driver_id === $user->id;
        $isPassenger = $user && $ride->passenger_id === $user->id;
        if (! $isDriver && ! $isPassenger) {
            return $this->unauthorized();
        }

        if ($ride->status !== Ride::STATUS_IN_PROGRESS || ! is_null($ride->dropoff_address)) {
            return response()->json(['data' => null, 'message' => 'Meter is only available for a metered trip in progress.'], 422);
        }

        $data = $request->validate([
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
        ]);

        // Only the driver's phone may add its current fix to the track.
        $meter = app(TripMeterService::class)->measure(
            $ride,
            $isDriver && isset($data['lat']) ? (float) $data['lat'] : null,
            $isDriver && isset($data['lng']) ? (float) $data['lng'] : null,
        );

        $fare = $this->fare->calculateRideFare(
            $ride->service_type, $meter,
            (float) $ride->pickup_lat, (float) $ride->pickup_lng,
        );

        return $this->success([
            'distance_km'  => $meter['distance_km'],
            'duration_min' => $meter['duration_min'],
            'fare'         => $fare['total'],
            'breakdown'    => $fare['breakdown'],
            'currency'     => $fare['currency'],
            'source'       => $meter['source'],
        ]);
    }

    public function complete(Request $request, Ride $ride)
    {
        $user = $this->authUser($request);
        if (! $user || $user->role !== 'driver' || $ride->driver_id !== $user->id) {
            return $this->unauthorized();
        }

        if ($ride->status !== Ride::STATUS_IN_PROGRESS) {
            return response()->json([
                'data'    => null,
                'message' => "Cannot complete — ride is \"{$ride->status}\". Trip must be in progress.",
            ], 422);
        }

        $completionData = $request->validate([
            'dropoff_address' => 'nullable|string|max:255',
            'dropoff_lat'     => 'nullable|numeric|between:-90,90',
            'dropoff_lng'     => 'nullable|numeric|between:-180,180',
            'final_fare'      => 'nullable|integer|min:0',
        ]);

        $updates = [
            'status'       => Ride::STATUS_COMPLETED,
            'completed_at' => now(),
            'share_active' => false,
        ];

        // Always persist the driver's confirmed fare — applies to ALL ride types
        if (isset($completionData['final_fare'])) {
            $updates['fare'] = (int) $completionData['final_fare'];
        }

        // Metered rides: resolve final dropoff from request or driver's current GPS
        if (is_null($ride->dropoff_address)) {
            // Prefer explicit coords from request; fall back to driver's live location
            $dropoffLat = ! empty($completionData['dropoff_lat'])
                ? (float) $completionData['dropoff_lat']
                : ((float) $user->current_latitude ?: null);
            $dropoffLng = ! empty($completionData['dropoff_lng'])
                ? (float) $completionData['dropoff_lng']
                : ((float) $user->current_longitude ?: null);

            // A position outside the service area is bad GPS (e.g. an iOS
            // simulator reporting Cupertino) — storing/pricing it produced a
            // 17,145 km "trip". Drop it; the ride keeps the driver's fare.
            if ($dropoffLat && $dropoffLng && ! FareService::inServiceArea($dropoffLat, $dropoffLng)) {
                Log::warning('ride_complete_dropoff_outside_service_area', [
                    'ride_id' => $ride->id, 'lat' => $dropoffLat, 'lng' => $dropoffLng,
                ]);
                $dropoffLat = $dropoffLng = null;
            }

            if (! empty($completionData['dropoff_address'])) {
                $updates['dropoff_address'] = $completionData['dropoff_address'];
            } elseif ($dropoffLat && $dropoffLng) {
                // The driver's app didn't resolve a place name — auto-fill one so the
                // dropoff is never left blank on the receipt / admin views.
                $updates['dropoff_address'] = $this->fare->reverseGeocode($dropoffLat, $dropoffLng);
            }

            if ($dropoffLat && $dropoffLng) {
                $updates['dropoff_lat'] = $dropoffLat;
                $updates['dropoff_lng'] = $dropoffLng;
            }

            // Distance/duration from the GPS track actually driven — recorded
            // even when the driver confirmed an explicit fare, so receipts and
            // reports show the real trip.
            $meter = app(TripMeterService::class)->measure($ride, $dropoffLat, $dropoffLng);
            $updates['distance_km']  = $meter['distance_km'];
            $updates['duration_min'] = $meter['duration_min'];

            $priced = $this->fare->calculateRideFare(
                $ride->service_type, $meter,
                (float) $ride->pickup_lat, (float) $ride->pickup_lng,
            );
            if (! isset($completionData['final_fare'])) {
                $updates['fare'] = $priced['total'];
            }
            $updates['fare_breakdown'] = $this->breakdownFor($priced, (int) ($updates['fare'] ?? $ride->fare));
        } elseif (empty($ride->fare_breakdown)) {
            // Destination ride: re-price its booked route for the receipt.
            $priced = $this->fare->calculateRideFare($ride->service_type, [
                'distance_km'   => (float) ($ride->distance_km ?: 1),
                'duration_min'  => (int) ($ride->duration_min ?: 1),
                'distance_text' => '',
                'duration_text' => '',
                'source'        => 'stored',
            ], (float) $ride->pickup_lat, (float) $ride->pickup_lng);
            $updates['fare_breakdown'] = $this->breakdownFor($priced, (int) ($updates['fare'] ?? $ride->fare));
        }

        $ride->update($updates);

        // Trip is over — make this driver matchable for new rides again.
        // User::booted() re-adds them to the Redis GEO index in response.
        $user->update(['available' => true]);
        $this->firestore->updateDriverLiveStatus($user->id, 'online');

        $fresh = $ride->fresh()->load('passenger', 'driver', 'vehicle');

        $transaction = null;
        if ($fresh->fare > 0) {
            $transaction = app(PaymentService::class)->processRide($fresh);
        }

        $this->referrals->creditFirstRideReward($fresh);

        $this->firestore->syncRide($fresh);

        // Notify passenger: trip completed with fare
        if ($fresh->passenger) {
            $this->fcm->rideCompleted($fresh->passenger, $fresh->id, (int) $fresh->fare);
        }

        // Email receipt to passenger
        if ($fresh->passenger?->email) {
            try {
                Mail::to($fresh->passenger->email)->queue(TripReceipt::fromRide($fresh));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $this->success([
            'ride'        => $fresh,
            'transaction' => $transaction,
        ]);
    }

    /**
     * POST /v1/rides/{ride}/cancel
     * Passenger or driver cancels the ride.
     */
    public function cancel(Request $request, Ride $ride)
    {
        $user = $this->authUser($request);
        if (! $user || ! in_array($user->id, [$ride->passenger_id, $ride->driver_id], true)) {
            return $this->unauthorized();
        }

        if (! in_array($ride->status, Ride::CANCELLABLE_STATUSES, true)) {
            return response()->json([
                'data'    => null,
                'message' => "Cannot cancel — ride is \"{$ride->status}\".",
            ], 422);
        }

        // Cancellation fee: charged to passenger based on how late they cancel
        $cancellationFee = 0;
        $isByPassenger   = $user->id === $ride->passenger_id;
        // Read before the update — RealtimeHooks consumes this list on it.
        $offeredBeforeCancel = Cache::get(\App\Services\RideDispatchService::offeredCacheKey($ride->id), []);

        if ($isByPassenger) {
            $cancellationFee = \App\Models\CancellationPolicyTier::feeFor($ride);

            if ($cancellationFee > 0 && $user->wallet_balance >= $cancellationFee) {
                $this->wallet->debit($user, $cancellationFee, 'cancellation_fee', "Cancellation fee for ride #{$ride->id}");
            } elseif ($cancellationFee > 0) {
                $cancellationFee = 0; // Don't charge if insufficient balance
            }
        }

        // Free up the assigned driver — cancelling out of ACCEPTED/DRIVER_ARRIVED/
        // IN_PROGRESS must make them matchable again (User::booted() re-adds them
        // to the Redis GEO index), whichever side cancelled.
        if ($ride->driver_id) {
            $driver = User::find($ride->driver_id);

            if ($driver) {
                $driverUpdates = ['available' => true];

                if (! $isByPassenger) {
                    $newCount = $driver->cancellation_count + 1;
                    $driverUpdates['cancellation_count'] = $newCount;
                    if ($newCount >= (int) PricingSetting::get('driver_cancellation_limit', 5)) {
                        $driverUpdates['cancellation_penalty_until'] = now()->addHours(24);
                    }
                }

                $driver->update($driverUpdates);
                $this->firestore->updateDriverLiveStatus($driver->id, 'online');
            }
        }

        $ride->update([
            'status'             => Ride::STATUS_CANCELLED,
            'cancelled_at'       => now(),
            'cancellation_reason'=> $request->input('reason'),
            'cancellation_fee'   => $cancellationFee,
            'share_active'       => false,
        ]);

        $fresh = $ride->fresh()->load('passenger', 'driver', 'vehicle');
        $this->firestore->syncRide($fresh);

        // Passenger cancelled a request still being offered: push every driver
        // who saw it, so a backgrounded app knows too (the in-app offer card is
        // withdrawn over realtime by RealtimeHooks).
        if ($isByPassenger && ! $fresh->driver_id) {
            foreach (User::whereIn('id', $offeredBeforeCancel)->get() as $offered) {
                try {
                    $this->fcm->rideCancelledByPassenger($offered, $fresh->id);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        // Notify the other party about cancellation
        if ($isByPassenger && $fresh->driver) {
            $this->fcm->rideCancelledByPassenger($fresh->driver, $fresh->id);
        } elseif (! $isByPassenger && $fresh->passenger) {
            $this->fcm->rideCancelledByDriver($fresh->passenger, $fresh->id);
        }

        return $this->success([
            'ride'             => $fresh,
            'cancellation_fee' => $cancellationFee,
        ]);
    }

    // ── Rate ──────────────────────────────────────────────────────────────────

    public function rate(Request $request, Ride $ride)
    {
        $user = $this->authUser($request);
        if (! $user || ! in_array($user->id, [$ride->passenger_id, $ride->driver_id], true)) {
            return $this->unauthorized();
        }

        if ($ride->status !== Ride::STATUS_COMPLETED) {
            return response()->json(['data' => null, 'message' => 'Ride must be completed before rating.'], 422);
        }

        if ($ride->rating !== null) {
            return response()->json(['data' => null, 'message' => 'Driver already rated for this ride.'], 422);
        }

        $data = $request->validate([
            'rating'  => 'required|numeric|min:1|max:5',
            'comment' => 'nullable|string|max:500',
        ]);

        $ride->update([
            'rating'         => $data['rating'],
            'rating_comment' => \App\Support\ContentFilter::clean($data['comment'] ?? null),
        ]);

        // Update driver's overall rating (rolling average) and 5-star streak.
        $driver = $ride->driver;
        if ($driver && $user->id === $ride->passenger_id) {
            $total  = ($driver->total_ratings ?? 0) + 1;
            $newAvg = (($driver->rating ?? 0) * ($total - 1) + $data['rating']) / $total;

            $driver->update([
                'rating'                => round($newAvg, 2),
                'total_ratings'         => $total,
                'current_5star_streak'  => (int) $data['rating'] === 5 ? $driver->current_5star_streak + 1 : 0,
            ]);
        }

        return $this->success(['rated' => true, 'ride' => $ride->fresh()]);
    }

    // ── Dispute ───────────────────────────────────────────────────────────────

    /**
     * POST /v1/rides/{ride}/dispute
     * Passenger or driver files a dispute after a completed ride.
     */
    public function dispute(Request $request, Ride $ride)
    {
        $user = $this->authUser($request);
        if (! $user || ! in_array($user->id, [$ride->passenger_id, $ride->driver_id], true)) {
            return $this->unauthorized();
        }

        if ($ride->status !== Ride::STATUS_COMPLETED) {
            return response()->json(['data' => null, 'message' => 'Disputes can only be filed after a completed ride.'], 422);
        }

        $data = $request->validate([
            'reason'      => 'required|in:wrong_route,overcharged,driver_behaviour,safety_concern,other',
            'description' => 'required|string|max:1000',
        ]);

        // Store as a support ticket so admin can manage it.
        \App\Models\SupportTicket::create([
            'user_id'  => $user->id,
            'subject'  => "Ride #{$ride->id} dispute: {$data['reason']}",
            'message'  => $data['description'] . "\n\nRide ID: {$ride->id}",
            'status'   => 'open',
            'priority' => 'high',
        ]);

        return $this->success([
            'message' => 'Dispute filed. Our support team will review it within 24 hours.',
        ]);
    }

    // ── Tip driver ───────────────────────────────────────────────────────────

    /**
     * POST /v1/rides/{ride}/tip
     * Passenger adds a tip after a completed ride. Deducted from wallet.
     * Body: amount (KHR, min 500)
     */
    public function tip(Request $request, Ride $ride)
    {
        $user = $this->authUser($request);
        if (! $user || $user->id !== $ride->passenger_id) {
            return $this->unauthorized();
        }

        if ($ride->status !== Ride::STATUS_COMPLETED) {
            return response()->json(['data' => null, 'message' => 'Tips can only be added to completed rides.'], 422);
        }

        if ($ride->tip_amount > 0) {
            return response()->json(['data' => null, 'message' => 'A tip has already been added for this ride.'], 422);
        }

        $data = $request->validate([
            'amount' => 'required|integer|min:500',
        ]);

        if ($user->wallet_balance < $data['amount']) {
            return response()->json(['data' => null, 'message' => 'Insufficient wallet balance.'], 422);
        }

        // Deduct from passenger wallet
        $this->wallet->debit($user, $data['amount'], 'tip_out', "Tip for ride #{$ride->id}");

        // Credit driver wallet
        if ($ride->driver_id) {
            $driver = \App\Models\User::find($ride->driver_id);
            if ($driver) {
                $this->wallet->credit($driver, $data['amount'], 'tip_in', "Tip from passenger for ride #{$ride->id}");
            }
        }

        $ride->update(['tip_amount' => $data['amount']]);

        if ($ride->driver_id && $driver = User::find($ride->driver_id)) {
            $this->fcm->sendToUser(
                $driver,
                ...FcmService::message('tip_received', ['amount' => number_format($data['amount'])]),
                data: ['type' => 'tip_received', 'ride_id' => (string) $ride->id, 'amount' => (string) $data['amount']],
            );
        }

        return $this->success([
            'message'    => 'Tip sent successfully.',
            'tip_amount' => $ride->tip_amount,
        ]);
    }

    // ── Nearby drivers (legacy, prefer GET /v1/drivers/nearby) ───────────────

    public function nearbyDrivers(Request $request)
    {
        $this->authUserOrFail($request);

        $drivers = User::where('role', 'driver')
            ->where('available', true)
            ->take(20)
            ->get(['id', 'name', 'phone', 'status_note', 'rating', 'avatar']);

        return $this->success(['drivers' => $drivers]);
    }

    // ── Rate passenger ────────────────────────────────────────────────────────

    /**
     * POST /v1/rides/{ride}/rate-passenger
     * Driver rates the passenger after a completed ride.
     * Body: rating (1–5), comment (optional)
     */
    public function ratePassenger(Request $request, Ride $ride)
    {
        $user = $this->authUser($request);
        if (! $user || $user->role !== 'driver' || $ride->driver_id !== $user->id) {
            return $this->unauthorized();
        }

        if ($ride->status !== Ride::STATUS_COMPLETED) {
            return response()->json(['data' => null, 'message' => 'Ride must be completed before rating.'], 422);
        }

        if ($ride->passenger_rating !== null) {
            return response()->json(['data' => null, 'message' => 'Passenger already rated for this ride.'], 422);
        }

        $data = $request->validate([
            'rating'  => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:500',
        ]);

        $ride->update([
            'passenger_rating'         => $data['rating'],
            'passenger_rating_comment' => \App\Support\ContentFilter::clean($data['comment'] ?? null),
            'passenger_rated_at'       => now(),
        ]);

        // Update passenger's overall rating (rolling average).
        $passenger = $ride->passenger;
        if ($passenger) {
            $total  = ($passenger->total_ratings ?? 0) + 1;
            $newAvg = (($passenger->rating ?? 0) * ($total - 1) + $data['rating']) / $total;
            $passenger->update([
                'rating'       => round($newAvg, 2),
                'total_ratings'=> $total,
            ]);
        }

        return $this->success(['rated' => true, 'passenger_rating' => $data['rating']]);
    }

    private function authUserOrFail(Request $request)
    {
        $user = $this->authUser($request);
        if (! $user) abort(401, 'Unauthorized');
        return $user;
    }

    /**
     * Receipt lines for a ride: the calculator's components (which already
     * sum to its total — surge_amount absorbs rounding and the minimum-fare
     * top-up) plus an `adjustment` when the charged fare differs from it
     * (e.g. a fare the driver had to enter manually). Zero lines are dropped.
     */
    private function breakdownFor(array $priced, int $chargedFare): array
    {
        $lines = array_filter(
            array_map('intval', $priced['breakdown'] ?? []),
            fn (int $v) => $v !== 0,
        );
        $lines['distance_km'] = round((float) ($priced['distance_km'] ?? 0), 2);
        $diff = $chargedFare - (int) ($priced['total'] ?? 0);
        if ($chargedFare > 0 && $diff !== 0) {
            $lines['adjustment'] = $diff;
        }
        return $lines;
    }

    private function buildDriverInfo(?User $driver): ?array
    {
        if (! $driver) return null;

        $vehicle = $driver->vehicles()->where('status', 'active')->latest()->first();

        return [
            'name'       => $driver->name,
            'phone'      => $driver->phone,
            'avatar_url' => $driver->avatar_url,
            'rating'     => (float) ($driver->rating ?? 0),
            'vehicle'    => $vehicle ? [
                'plate'       => $vehicle->license_plate,
                'make'        => $vehicle->make,
                'model'       => $vehicle->model,
                'type'        => $vehicle->type,
                'year'        => $vehicle->year,
                'color'       => $vehicle->details,
                'vehicle_url' => $vehicle->primary_image_url,
            ] : null,
        ];
    }
}

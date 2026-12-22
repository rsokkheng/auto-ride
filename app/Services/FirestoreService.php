<?php

namespace App\Services;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\Delivery;
use App\Models\Ride;
use App\Models\User;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Firestore integration via REST API (no gRPC / ext-grpc required).
 *
 * Collections:
 *   bookings/      rides + deliveries  (type: 'ride' | 'delivery')
 *   chats/         conversation metadata + last_message preview
 *   drivers/       driver profile + availability
 *   drivers_live/  real-time GPS — updated on every location tick
 *   messages/      flat message collection  (filter by conversation_id)
 *   users/         user profile snapshot
 */
class FirestoreService
{
    private const SCOPES = ['https://www.googleapis.com/auth/datastore'];

    private ?string $projectId   = null;
    private ?string $accessToken = null;
    private int     $tokenExpiry = 0;

    // ── Collections ───────────────────────────────────────────────────────────

    private const C_BOOKINGS      = 'bookings';
    private const C_CHATS         = 'chats';
    private const C_DRIVERS       = 'drivers';
    private const C_DRIVERS_LIVE  = 'drivers_live';
    private const C_MESSAGES      = 'messages';
    private const C_USERS         = 'users';

    // ── Users ─────────────────────────────────────────────────────────────────

    /**
     * users/{userId}
     * Sync on register, login, and profile update.
     */
    public function syncUser(User $user): void
    {
        $this->set(self::C_USERS, (string) $user->id, [
            'id'         => $user->id,
            'name'       => $user->name,
            'email'      => $user->email,
            'phone'      => $user->phone,
            'role'       => $user->role,
            'avatar_url' => $user->avatar_url,
            'available'  => (bool) $user->available,
            'rating'     => (float) ($user->rating ?? 0),
            'updated_at' => now()->toIso8601String(),
        ]);
    }

    // ── Drivers ───────────────────────────────────────────────────────────────

    /**
     * drivers/{driverId}
     * Profile + availability — updated when driver goes online/offline.
     */
    public function syncDriver(User $driver, ?float $lat = null, ?float $lng = null): void
    {
        $this->set(self::C_DRIVERS, (string) $driver->id, [
            'id'        => $driver->id,
            'name'      => $driver->name,
            'phone'     => $driver->phone,
            'avatar_url'=> $driver->avatar_url,
            'available' => (bool) $driver->available,
            'rating'    => (float) ($driver->rating ?? 0),
            'lat'       => $lat ?? ($driver->current_latitude  ? (float) $driver->current_latitude  : null),
            'lng'       => $lng ?? ($driver->current_longitude ? (float) $driver->current_longitude : null),
            'updated_at'=> now()->toIso8601String(),
        ]);
    }

    /**
     * drivers_live/{driverId}
     * Raw GPS tick — Flutter uses this for smooth map marker animation.
     * Only write fields that change on every tick.
     *
     * Uses patch() (updateMask), not set() — the Flutter app writes its own
     * fields to this same document directly from the device (status, online,
     * vehicle_type, mode_ride/delivery/rental — see LocationService). A plain
     * set() has no updateMask, so Firestore replaces the whole document and
     * silently deletes anything this call doesn't list. Every GPS tick was
     * wiping those client-written fields moments after the client set them.
     */
    public function syncDriverLive(User $driver, float $lat, float $lng, ?float $speed = null, ?float $heading = null): void
    {
        $this->patch(self::C_DRIVERS_LIVE, (string) $driver->id, [
            'driver_id'  => $driver->id,
            'name'       => $driver->name,
            'available'  => (bool) $driver->available,
            'lat'        => $lat,
            'lng'        => $lng,
            'speed'      => $speed,
            'heading'    => $heading,
            'updated_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * drivers_live/{driverId} — status/online transition, server-authoritative.
     *
     * Mirrors LocationService.updateDriverStatus() on the Flutter client,
     * using the same field names/values ('online'|'busy'|'offline', and a
     * boolean `online`) so either side can write this document without the
     * two disagreeing. The client sets this optimistically when the driver
     * accepts/finishes a trip; this call makes it authoritative from the
     * backend too, so a killed app or dropped connection right after
     * accept()/complete()/cancel() doesn't leave the document stuck on the
     * wrong status.
     */
    public function updateDriverLiveStatus(int $driverId, string $status): void
    {
        $this->patch(self::C_DRIVERS_LIVE, (string) $driverId, [
            'status'     => $status,
            'online'     => $status !== 'offline',
            'updated_at' => now()->toIso8601String(),
        ]);
    }

    // ── Bookings (Rides + Deliveries) ─────────────────────────────────────────

    /**
     * bookings/{rideId}
     * type = 'ride'
     */
    public function syncRide(Ride $ride): void
    {
        $driver = $ride->driver;

        // event_type lets Flutter switch screens without polling.
        $eventType = match ($ride->status) {
            'accepted'       => 'ride.accepted',
            'driver_arrived' => 'ride.driver_arrived',
            'in_progress'    => 'ride.started',
            'completed'      => 'ride.completed',
            'cancelled'      => 'ride.cancelled',
            default          => 'ride.updated',
        };

        // Note: address strings excluded — may contain Khmer/Unicode that trips
        // google/protobuf interceptors. Flutter uses GET /v1/rides/{id} for those.
        $this->set(self::C_BOOKINGS, 'ride_' . $ride->id, [
            'type'              => 'ride',
            'event_type'        => $eventType,
            'id'                => $ride->id,
            'status'            => $ride->status,
            'passenger_id'      => $ride->passenger_id,
            'driver_id'         => $ride->driver_id,
            'pickup_lat'        => $ride->pickup_lat  ? (float) $ride->pickup_lat  : null,
            'pickup_lng'        => $ride->pickup_lng  ? (float) $ride->pickup_lng  : null,
            'dropoff_lat'       => $ride->dropoff_lat ? (float) $ride->dropoff_lat : null,
            'dropoff_lng'       => $ride->dropoff_lng ? (float) $ride->dropoff_lng : null,
            'fare'              => $ride->fare,
            'service_type'      => $ride->service_type,
            'surge_multiplier'  => (float) ($ride->surge_multiplier ?? 1.0),
            // Status timestamps — Flutter uses these for UI timeline display.
            'accepted_at'       => $ride->accepted_at?->toIso8601String(),
            'driver_arrived_at' => $ride->driver_arrived_at?->toIso8601String(),
            'started_at'        => $ride->started_at?->toIso8601String(),
            'completed_at'      => $ride->completed_at?->toIso8601String(),
            'cancelled_at'      => $ride->cancelled_at?->toIso8601String(),
            'driver'            => $driver ? [
                'id'      => $driver->id,
                'lat'     => $driver->current_latitude  ? (float) $driver->current_latitude  : null,
                'lng'     => $driver->current_longitude ? (float) $driver->current_longitude : null,
                'heading' => null,
            ] : null,
            'updated_at'        => now()->toIso8601String(),
        ]);
    }

    /**
     * Patch only the driver's embedded location inside a ride booking.
     * Called on every GPS tick — avoids rewriting the whole document.
     */
    public function updateRideDriverLocation(int $rideId, float $lat, float $lng, ?float $heading = null): void
    {
        $this->patch(self::C_BOOKINGS, 'ride_' . $rideId, [
            'driver.lat'     => $lat,
            'driver.lng'     => $lng,
            'driver.heading' => $heading,
            'updated_at'     => now()->toIso8601String(),
        ]);
    }

    /**
     * bookings/{deliveryId}
     * type = 'delivery'
     */
    public function syncDelivery(Delivery $delivery): void
    {
        $driver = $delivery->driver;

        $this->set(self::C_BOOKINGS, 'delivery_' . $delivery->id, [
            'type'             => 'delivery',
            'id'               => $delivery->id,
            'status'           => $delivery->status,
            'sender_id'        => $delivery->sender_id,
            'driver_id'        => $delivery->driver_id,
            'service_type'     => $delivery->service_type ?? 'delivery',
            'service_option'   => $delivery->service_option ?? 'normal',
            'pickup_address'   => $delivery->pickup_address,
            'dropoff_address'  => $delivery->dropoff_address,
            'pickup_lat'       => $delivery->pickup_lat  ? (float) $delivery->pickup_lat  : null,
            'pickup_lng'       => $delivery->pickup_lng  ? (float) $delivery->pickup_lng  : null,
            'dropoff_lat'      => $delivery->dropoff_lat ? (float) $delivery->dropoff_lat : null,
            'dropoff_lng'      => $delivery->dropoff_lng ? (float) $delivery->dropoff_lng : null,
            'fee'              => $delivery->fee,
            'package_amount'   => (int) ($delivery->package_amount ?? 0),
            'package_size'     => $delivery->package_size,
            'surge_multiplier' => (float) ($delivery->surge_multiplier ?? 1.0),
            'assigned_at'      => $delivery->assigned_at?->toIso8601String(),
            'driver'           => $driver ? [
                'id'      => $driver->id,
                'lat'     => $driver->current_latitude  ? (float) $driver->current_latitude  : null,
                'lng'     => $driver->current_longitude ? (float) $driver->current_longitude : null,
                'heading' => null,
            ] : null,
            'updated_at'       => now()->toIso8601String(),
        ]);
    }

    /**
     * Patch only the driver's embedded location inside a delivery booking.
     */
    public function updateDeliveryDriverLocation(int $deliveryId, float $lat, float $lng, ?float $heading = null): void
    {
        $this->patch(self::C_BOOKINGS, 'delivery_' . $deliveryId, [
            'driver.lat'     => $lat,
            'driver.lng'     => $lng,
            'driver.heading' => $heading,
            'updated_at'     => now()->toIso8601String(),
        ]);
    }

    // ── Chats ─────────────────────────────────────────────────────────────────

    /**
     * chats/{conversationId}
     * Conversation metadata + last_message preview for chat list.
     */
    public function syncConversation(ChatConversation $conversation, ?ChatMessage $lastMessage = null): void
    {
        $passenger = $conversation->passenger;
        $driver    = $conversation->driver;

        $lastPreview = null;
        if ($lastMessage) {
            $lastPreview = [
                'text'            => $lastMessage->message,
                'type'            => $lastMessage->type ?? 'text',
                'attachment_url'  => $lastMessage->attachment_url,
                'attachment_name' => $lastMessage->attachment_name,
                'sender_id'       => $lastMessage->sender_id,
                'time'            => $lastMessage->created_at->toIso8601String(),
            ];
        }

        $this->set(self::C_CHATS, (string) $conversation->id, [
            'id'           => $conversation->id,
            'passenger_id' => $conversation->passenger_id,
            'driver_id'    => $conversation->driver_id,
            'topic'        => $conversation->topic,
            'status'       => $conversation->status,
            'passenger'    => $passenger ? ['id' => $passenger->id, 'name' => $passenger->name, 'avatar_url' => $passenger->avatar_url] : null,
            'driver'       => $driver    ? ['id' => $driver->id,    'name' => $driver->name,    'avatar_url' => $driver->avatar_url]    : null,
            'last_message' => $lastPreview,
            'updated_at'   => now()->toIso8601String(),
        ]);
    }

    /**
     * messages/{messageId}
     * Flat collection — Flutter queries by conversation_id + orderBy created_at.
     *
     * Flutter:
     *   FirebaseFirestore.instance
     *     .collection('messages')
     *     .where('conversation_id', isEqualTo: convId)
     *     .orderBy('created_at')
     *     .snapshots();
     */
    public function syncMessage(ChatMessage $message): void
    {
        $sender = $message->sender;

        $this->set(self::C_MESSAGES, (string) $message->id, [
            'id'              => $message->id,
            'conversation_id' => $message->conversation_id,
            'sender_id'       => $message->sender_id,
            'sender_name'     => $sender?->name,
            'sender_avatar'   => $sender?->avatar_url,
            'message'         => $message->message,
            'type'            => $message->type ?? 'text',
            'attachment_url'  => $message->attachment_url,
            'attachment_name' => $message->attachment_name,
            'read_at'         => $message->read_at?->toIso8601String(),
            'created_at'      => $message->created_at->toIso8601String(),
        ]);
    }

    // ── Auth ──────────────────────────────────────────────────────────────────

    private static bool $loggedMissingCredentials = false;

    private function credentialsPath(): ?string
    {
       $path = config('firebase.projects.app.credentials');
        if ($path && file_exists($path)) {
            return $path;
        }
        // Every Firestore write (driver live location, ride status sync,
        // chat, etc.) depends on this — previously it failed completely
        // silently, which looked identical to "everything's fine, Firestore
        // just isn't getting updated" with zero trace in the logs. Logged
        // once per request lifecycle (not once per write) to avoid flooding
        // the log during a burst of GPS ticks.
        if (! self::$loggedMissingCredentials) {
            self::$loggedMissingCredentials = true;
            Log::error('FirestoreService: FIREBASE_CREDENTIALS not set or file missing', [
                'env_value' => $path ?: '(empty)',
            ]);
        }
        return null;
    }

    private function projectId(): ?string
    {
        if ($this->projectId) return $this->projectId;
        $path = $this->credentialsPath();
        if (! $path) return null;
        $json = json_decode(file_get_contents($path), true);
        return $this->projectId = $json['project_id'] ?? null;
    }

    private function token(): ?string
    {
        if ($this->accessToken && time() < $this->tokenExpiry - 60) {
            return $this->accessToken;
        }
        try {
            $path = $this->credentialsPath();
            if (! $path) return null;
            $keyFile     = json_decode(file_get_contents($path), true);
            $credentials = new ServiceAccountCredentials(self::SCOPES, $keyFile);
            $result      = $credentials->fetchAuthToken();
            $this->accessToken = $result['access_token'] ?? null;
            $this->tokenExpiry = time() + ($result['expires_in'] ?? 3600);
        } catch (Throwable $e) {
            report($e);
            return null;
        }
        return $this->accessToken;
    }

    // ── REST helpers ──────────────────────────────────────────────────────────

    private function set(string $collection, string $docId, array $data): void
    {
        $projectId = $this->projectId();
        $token     = $this->token();
        if (! $projectId || ! $token) return;

        $url  = "https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents/{$collection}/{$docId}";
        // Encode JSON ourselves — prevents google/gax protobuf interceptors from
        // touching the body and rejecting Unicode characters like Khmer script.
        $body = json_encode(['fields' => $this->toFirestoreFields($data)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        try {
            $response = Http::withToken($token)
                ->withBody($body, 'application/json')
                ->patch($url);
            // Http::patch() doesn't throw on a non-2xx response by default —
            // a 403 (bad service-account permissions) or 404 (wrong
            // project_id/database) would otherwise look identical to a
            // successful write from every caller's perspective.
            if ($response->failed()) {
                Log::error('FirestoreService: write failed', [
                    'collection' => $collection,
                    'doc_id'     => $docId,
                    'status'     => $response->status(),
                    'body'       => $response->body(),
                ]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Partial field update using Firestore updateMask.
     * Each field path must be a separate query param — NOT comma-joined.
     */
    /** Removes chat documents (conversation and its messages), e.g. on account deletion. */
    public function deleteChat(int $conversationId, array $messageIds): void
    {
        foreach ($messageIds as $id) $this->delete(self::C_MESSAGES, (string) $id);
        $this->delete(self::C_CHATS, (string) $conversationId);
    }

    private function delete(string $collection, string $docId): void
    {
        $projectId = $this->projectId();
        $token     = $this->token();
        if (! $projectId || ! $token) return;

        try {
            $response = Http::withToken($token)->delete(
                "https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents/{$collection}/{$docId}");
            if ($response->failed() && $response->status() !== 404) {
                Log::error('FirestoreService: delete failed', [
                    'collection' => $collection, 'doc_id' => $docId, 'status' => $response->status(),
                ]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function patch(string $collection, string $docId, array $data): void
    {
        $projectId = $this->projectId();
        $token     = $this->token();
        if (! $projectId || ! $token) return;

        $query = collect(array_keys($data))
            ->map(fn($k) => 'updateMask.fieldPaths=' . rawurlencode($k))
            ->implode('&');

        $url  = "https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents"
              . "/{$collection}/{$docId}?{$query}";
        $body = json_encode(['fields' => $this->toFirestoreFields($data)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        try {
            Http::withToken($token)
                ->withBody($body, 'application/json')
                ->patch($url);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function toFirestoreFields(array $data): array
    {
        $fields = [];
        foreach ($data as $key => $value) {
            $fields[$key] = $this->toFirestoreValue($value);
        }
        return $fields;
    }

    private function toFirestoreValue(mixed $value): array
    {
        return match (true) {
            is_null($value)   => ['nullValue'    => null],
            is_bool($value)   => ['booleanValue' => $value],
            is_int($value)    => ['integerValue'  => (string) $value],
            is_float($value)  => ['doubleValue'   => $value],
            is_string($value) => ['stringValue'   => $this->sanitizeString($value)],
            is_array($value)  => ['mapValue'      => ['fields' => $this->toFirestoreFields($value)]],
            default           => ['stringValue'   => $this->sanitizeString((string) $value)],
        };
    }

    /**
     * Strip control characters and ensure valid UTF-8.
     * Firestore REST API rejects strings with ASCII control chars (0x00–0x1F)
     * except tab (0x09), newline (0x0A), and carriage return (0x0D).
     */
    private function sanitizeString(string $value): string
    {
        // Remove disallowed control characters.
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);

        // Ensure the string is valid UTF-8 (replace invalid sequences with ?).
        return mb_convert_encoding($value, 'UTF-8', 'UTF-8') ?: '';
    }
}

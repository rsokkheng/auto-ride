<?php

namespace App\Services;

use App\Models\Ride;
use App\Models\SafetyIncident;
use App\Models\User;
use App\Models\UserEmergencyContact;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Texts a user's emergency contacts when they press SOS or share a trip,
 * honouring each contact's notify_on_sos / notify_on_trip_share switch.
 *
 * Each SMS costs money and lands on someone else's phone, so sends are
 * rate-limited per user (SOS) and per ride (trip share).
 */
class EmergencyContactNotifier
{
    public const SOS_COOLDOWN_MINUTES   = 5;
    public const SHARE_COOLDOWN_MINUTES = 30;

    public function __construct(private SmsService $sms) {}

    /** Returns how many contacts were texted. */
    public function sos(SafetyIncident $incident): int
    {
        $user = $incident->user;
        if (! $user) return 0;

        if (! Cache::add('sos-sms:user:' . $user->id, 1, now()->addMinutes(self::SOS_COOLDOWN_MINUTES))) {
            return 0;
        }

        $contacts = $this->contacts($user, 'notify_on_sos');
        if ($contacts->isEmpty()) return 0;

        // Only the user's own rides: the incident's ride_id is client-supplied.
        $ride = $incident->ride_id ? Ride::find($incident->ride_id) : null;
        if ($ride && ! in_array($user->id, [$ride->passenger_id, $ride->driver_id], true)) $ride = null;
        // The live link follows the passenger, so only a passenger's SOS opens it.
        $link = $ride && $ride->passenger_id === $user->id && $this->isActive($ride)
            ? $this->shareLink($ride) : null;

        $message = "ROTEH SOS: {$this->name($user)} pressed the emergency button"
            . ($ride ? ' during a ride' : '') . '.'
            . ($link ? " Live location: {$link}" : '')
            . ' Please contact them now.';

        return $this->send($contacts, $message);
    }

    /** Returns how many contacts were texted. */
    public function tripShared(Ride $ride, User $user): int
    {
        if (! Cache::add('share-sms:ride:' . $ride->id, 1, now()->addMinutes(self::SHARE_COOLDOWN_MINUTES))) {
            return 0;
        }

        $contacts = $this->contacts($user, 'notify_on_trip_share');
        if ($contacts->isEmpty()) return 0;

        $message = "ROTEH: {$this->name($user)} shared their ride with you. "
            . 'Follow it live: ' . $this->shareLink($ride);

        return $this->send($contacts, $message);
    }

    private function contacts(User $user, string $flag)
    {
        return UserEmergencyContact::where('user_id', $user->id)->where($flag, true)->get();
    }

    private function isActive(Ride $ride): bool
    {
        return in_array($ride->status, [Ride::STATUS_ACCEPTED, Ride::STATUS_DRIVER_ARRIVED, Ride::STATUS_IN_PROGRESS], true);
    }

    private function shareLink(Ride $ride): string
    {
        if (! $ride->share_token || ! $ride->share_active) {
            $ride->update([
                'share_token'  => $ride->share_token ?: Str::random(32),
                'share_active' => true,
            ]);
        }

        return route('track.show', $ride->share_token);
    }

    private function name(User $user): string
    {
        return Str::limit(trim((string) $user->name) ?: 'A ROTEH user', 40, '');
    }

    private function send($contacts, string $message): int
    {
        $sent = 0;
        foreach ($contacts->unique(fn ($c) => self::phone($c->phone)) as $contact) {
            try {
                if ($this->sms->send(self::phone($contact->phone), $message)) $sent++;
            } catch (Throwable $e) {
                Log::error('[EmergencyContactNotifier] SMS failed', ['contact_id' => $contact->id, 'error' => $e->getMessage()]);
            }
        }
        return $sent;
    }

    /** Same local format the OTP SMS uses (0XXXXXXXX). */
    public static function phone(string $phone): string
    {
        $phone = preg_replace('/[^0-9]/', '', $phone);
        if (str_starts_with($phone, '855')) $phone = substr($phone, 3);
        return str_starts_with($phone, '0') ? $phone : '0' . $phone;
    }
}

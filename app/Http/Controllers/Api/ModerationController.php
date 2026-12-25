<?php

namespace App\Http\Controllers\Api;

use App\Models\ChatConversation;
use App\Models\Delivery;
use App\Models\Ride;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserReport;
use App\Support\AdminNotifications;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Report and block other users (App Store Guideline 1.2). A user can only
 * report or block someone they shared a ride, delivery or chat with.
 * A block works both ways: the two are never matched again and can't chat.
 */
class ModerationController extends ApiController
{
    /** POST /v1/reports */
    public function report(Request $request)
    {
        $user = $this->authUser($request);
        if (! $user) return $this->unauthorized();

        $data = $request->validate([
            // Without user_id, the other person of the ride / delivery in context_id.
            'user_id'      => 'nullable|required_unless:context,ride,rating,delivery|integer|exists:users,id',
            'context'      => ['required', Rule::in(UserReport::CONTEXTS)],
            'context_id'   => 'nullable|string|max:64',
            'reason'       => ['required', Rule::in(UserReport::REASONS)],
            'details'      => 'nullable|string|max:2000',
            'message_text' => 'nullable|string|max:2000',
            'block'        => 'nullable|boolean',
        ]);

        $otherId = (int) ($data['user_id'] ?? $this->otherPartyOf($user->id, $data['context'], $data['context_id'] ?? null));
        if ($otherId === 0 || $otherId === $user->id || ! $this->sharedHistory($user->id, $otherId)) {
            return response()->json(['message' => 'You can only report someone you had a trip or chat with.'], 403);
        }

        // One open report per person and trip is enough; repeats just update it.
        $report = UserReport::updateOrCreate(
            [
                'reporter_id'      => $user->id,
                'reported_user_id' => $otherId,
                'context'          => $data['context'],
                'context_id'       => $data['context_id'] ?? null,
                'status'           => 'open',
            ],
            [
                'reason'       => $data['reason'],
                'details'      => $data['details'] ?? null,
                'message_text' => $data['message_text'] ?? null,
            ],
        );

        if ($report->wasRecentlyCreated) {
            AdminNotifications::userReported($report);
        }

        if ($request->boolean('block')) {
            UserBlock::firstOrCreate(['blocker_id' => $user->id, 'blocked_id' => $otherId]);
        }

        return $this->success([
            'report_id' => $report->id,
            'blocked'   => UserBlock::where('blocker_id', $user->id)->where('blocked_id', $otherId)->exists(),
        ], 'Thank you. Our team will review your report within 24 hours.');
    }

    /** GET /v1/blocks */
    public function blocks(Request $request)
    {
        $user = $this->authUser($request);
        if (! $user) return $this->unauthorized();

        $blocks = UserBlock::with('blocked:id,name,avatar,role')
            ->where('blocker_id', $user->id)->latest()->get()
            ->map(fn (UserBlock $b) => [
                'user_id'    => $b->blocked_id,
                'name'       => $b->blocked?->name ?? 'User',
                'role'       => $b->blocked?->role,
                'avatar_url' => $b->blocked?->avatar_url,
                'blocked_at' => $b->created_at?->toIso8601String(),
            ]);

        return $this->success(['blocks' => $blocks]);
    }

    /** POST /v1/blocks {user_id} */
    public function block(Request $request)
    {
        $user = $this->authUser($request);
        if (! $user) return $this->unauthorized();

        $data    = $request->validate(['user_id' => 'required|integer|exists:users,id']);
        $otherId = (int) $data['user_id'];

        if ($otherId === $user->id || ! $this->sharedHistory($user->id, $otherId)) {
            return response()->json(['message' => 'You can only block someone you had a trip or chat with.'], 403);
        }

        UserBlock::firstOrCreate(['blocker_id' => $user->id, 'blocked_id' => $otherId]);

        return $this->success(['blocked' => true], 'Blocked. You won\'t be matched or chat with this person again.');
    }

    /** DELETE /v1/blocks/{userId} */
    public function unblock(Request $request, int $userId)
    {
        $user = $this->authUser($request);
        if (! $user) return $this->unauthorized();

        UserBlock::where('blocker_id', $user->id)->where('blocked_id', $userId)->delete();

        return $this->success(['blocked' => false], 'Unblocked.');
    }

    /** The driver / passenger (or sender) on the other side of this user's ride or delivery. */
    private function otherPartyOf(int $userId, string $context, ?string $contextId): int
    {
        if (! $contextId || ! ctype_digit($contextId)) return 0;

        [$a, $b] = $context === 'delivery'
            ? [Delivery::find((int) $contextId), ['sender_id', 'driver_id']]
            : [Ride::find((int) $contextId), ['passenger_id', 'driver_id']];
        if (! $a) return 0;

        return match ($userId) {
            (int) $a->{$b[0]} => (int) $a->{$b[1]},
            (int) $a->{$b[1]} => (int) $a->{$b[0]},
            default           => 0,
        };
    }

    private function sharedHistory(int $a, int $b): bool
    {
        $pair = fn ($q, string $x, string $y) => $q
            ->where(fn ($w) => $w->where($x, $a)->where($y, $b))
            ->orWhere(fn ($w) => $w->where($x, $b)->where($y, $a));

        return Ride::where(fn ($q) => $pair($q, 'passenger_id', 'driver_id'))->exists()
            || Delivery::where(fn ($q) => $pair($q, 'sender_id', 'driver_id'))->exists()
            || ChatConversation::where(fn ($q) => $pair($q, 'passenger_id', 'driver_id'))->exists();
    }
}

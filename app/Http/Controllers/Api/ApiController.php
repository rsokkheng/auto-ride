<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\GuestPhoneToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApiController extends Controller
{
    protected function authUser(Request $request): ?User
    {
        $token = $request->bearerToken() ?? $request->input('api_token');

        if (empty($token)) {
            return null;
        }

        $user = User::where('api_token', $token)->first();

        if (! $user) {
            return null;
        }

        // Reject expired access tokens
        if ($user->token_expires_at && now()->isAfter($user->token_expires_at)) {
            return null;
        }

        if ($user->isSuspended()) {
            return null;
        }

        return $user;
    }

    /**
     * Who is placing a shop order: a logged-in user, or a guest identified by
     * the random guest_token their device keeps. A bearer token that no longer
     * works is still a 401 (so the app refreshes it) — never a silent guest.
     *
     * @return array{user: ?User, guest: ?array}|JsonResponse
     */
    protected function resolveShopper(Request $request): array|JsonResponse
    {
        if ($request->bearerToken()) {
            $user = $this->authUser($request);
            return $user ? ['user' => $user, 'guest' => null] : $this->unauthorized();
        }

        $guest = $request->validate([
            'guest_name'  => 'required|string|max:100',
            'guest_phone' => ['required', 'string', 'max:20', new \App\Rules\CambodianPhone],
            'guest_token' => 'required|string|min:20|max:64',
            'fcm_token'   => 'nullable|string|max:255',
            'guest_phone_token' => 'nullable|string|max:2048',
        ]);

        // The phone must have been confirmed by SMS OTP
        // (POST /shop/guest-phone/verify) — otherwise anyone could order
        // under someone else's number.
        if (! GuestPhoneToken::matches($guest['guest_phone_token'] ?? null, $guest['guest_phone'])) {
            return response()->json([
                'message' => 'Please verify your phone number with the SMS code.',
                'code'    => 'guest_phone_unverified',
                'errors'  => ['guest_phone_token' => ['Please verify your phone number with the SMS code.']],
            ], 422);
        }
        unset($guest['guest_phone_token']);

        return ['user' => null, 'guest' => $guest];
    }

    protected function guestColumns(?array $guest): array
    {
        if (! $guest) return ['entry_type' => 'user'];

        return [
            'entry_type'      => 'guest',
            'guest_name'      => trim($guest['guest_name']),
            'guest_phone'     => trim($guest['guest_phone']),
            'guest_token'     => $guest['guest_token'],
            'guest_fcm_token' => $guest['fcm_token'] ?? null,
        ];
    }

    protected function unauthorized(string $message = 'Unauthorized'): JsonResponse
    {
        return response()->json(['message' => $message], 401);
    }

    /**
     * Accepts collections / models too — several controllers return a query
     * result directly (`->get()`), which crashed with a TypeError (HTTP 500)
     * when this only took an array.
     */
    protected function success(
        array|\Illuminate\Contracts\Support\Arrayable|\JsonSerializable|null $data,
        int|string $statusOrMessage = 200,
    ): JsonResponse {
        // Several controllers pass a message as the 2nd argument
        // (`success($x, 'Saved.')`); that used to be a TypeError → HTTP 500.
        if (is_string($statusOrMessage)) {
            return response()->json(['data' => $data, 'message' => $statusOrMessage], 200);
        }
        return response()->json(['data' => $data], $statusOrMessage);
    }
}

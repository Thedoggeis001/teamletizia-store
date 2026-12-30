<?php

namespace App\Http\Controllers;

use App\Services\EmailVerification;
use Illuminate\Http\Request;

/**
 * Verifica dell'email: conferma dal link e nuovo invio dell'email.
 */
class EmailVerificationController extends Controller
{
    /** Dal link dell'email (non serve essere connessi): { id, hash, expires, signature } */
    public function verify(Request $request, EmailVerification $verification)
    {
        $validated = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'hash' => ['required', 'string', 'size:40'],
            'expires' => ['required', 'integer'],
            'signature' => ['required', 'string', 'size:64'],
        ]);

        $result = $verification->check(
            (int) $validated['id'],
            $validated['hash'],
            (int) $validated['expires'],
            $validated['signature']
        );

        return match ($result) {
            'verified' => response()->json([
                'success' => true,
                'message' => 'Your email address is confirmed. Thank you!',
                'errors' => null,
            ]),
            'expired' => response()->json([
                'success' => false,
                'message' => 'This link has expired. Log in and send a new one from your account.',
                'errors' => null,
            ], 422),
            default => response()->json([
                'success' => false,
                'message' => 'This confirmation link is not valid.',
                'errors' => null,
            ], 422),
        };
    }

    /** Nuovo invio dell'email di verifica (cliente connesso) */
    public function resend(Request $request, EmailVerification $verification)
    {
        $user = $request->user();

        if ($user->email_verified_at !== null) {
            return response()->json([
                'success' => true,
                'message' => 'Your email address is already confirmed.',
                'errors' => null,
                'data' => ['already_verified' => true],
            ]);
        }

        $verification->send($user);

        return response()->json([
            'success' => true,
            'message' => 'We sent you a new confirmation link. Check your inbox.',
            'errors' => null,
            'data' => ['already_verified' => false],
        ]);
    }
}
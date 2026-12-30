<?php

namespace App\Http\Controllers;

use App\Mail\PasswordResetMail;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Throwable;

/**
 * Password dimenticata: richiesta del link e scelta della nuova password.
 */
class PasswordResetController extends Controller
{
    private const GENERIC_MESSAGE = 'If an account exists for this email, we have sent a link to reset your password.';

    /** { "email": "..." } — risponde sempre allo stesso modo */
    public function forgot(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        Password::sendResetLink(['email' => $validated['email']], function (User $user, string $token) {
            // Token ed email dopo il "#": non arrivano mai ai server, quindi non finiscono nei log
            $url = rtrim((string) config('store.site_url'), '/') . '/reset-password#' . http_build_query([
                'token' => $token,
                'email' => $user->email,
            ]);

            try {
                Mail::to($user->email)->send(new PasswordResetMail($user, $url));
            } catch (Throwable $e) {
                Log::error('PASSWORD RESET EMAIL FAILED', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return Password::RESET_LINK_SENT;
        });

        // Stessa risposta se l'email esiste, se non esiste o se è stata chiesta da poco:
        // così nessuno può scoprire quali email sono registrate
        return response()->json([
            'success' => true,
            'message' => self::GENERIC_MESSAGE,
            'errors' => null,
        ]);
    }

    /** { "token", "email", "password", "password_confirmation" } */
    public function reset(Request $request)
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:200'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $status = Password::reset($validated, function (User $user, string $password) {
            $user->forceFill([
                'password' => Hash::make($password),
                'remember_token' => Str::random(60),
                // Chi ha ricevuto il link ha dimostrato che l'email è sua
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();

            // Esce da tutti i dispositivi
            $user->tokens()->delete();
        });

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'success' => false,
                'message' => 'This reset link is invalid or has expired. Please request a new one.',
                'errors' => null,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Your password has been reset. You can now log in with your new password.',
            'errors' => null,
        ]);
    }
}
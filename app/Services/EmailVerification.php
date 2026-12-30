<?php

namespace App\Services;

use App\Mail\VerifyEmailMail;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Verifica dell'email del cliente con un link firmato che apre il sito.
 * Il link vale 24 ore; i dati stanno dopo il "#" e quindi non finiscono nei log dei server.
 */
class EmailVerification
{
    public const LINK_HOURS = 24;

    /** Link da mettere nell'email */
    public function link(User $user): string
    {
        $expires = now()->addHours(self::LINK_HOURS)->timestamp;
        $hash = $this->emailHash((string) $user->email);

        $params = http_build_query([
            'id' => $user->id,
            'hash' => $hash,
            'expires' => $expires,
            'signature' => $this->signature((int) $user->id, $hash, $expires),
        ]);

        return rtrim((string) config('store.site_url'), '/') . '/verify-email#' . $params;
    }

    /** Invia l'email di verifica; un errore di invio viene solo registrato nei log */
    public function send(User $user): bool
    {
        try {
            Mail::to($user->email)->send(new VerifyEmailMail($user, $this->link($user)));

            return true;
        } catch (Throwable $e) {
            Log::error('VERIFY EMAIL FAILED', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Controlla il link e, se è valido, segna l'email come verificata.
     *
     * @return string verified | expired | invalid
     */
    public function check(int $id, string $hash, int $expires, string $signature): string
    {
        if (! hash_equals($this->signature($id, $hash, $expires), $signature)) {
            return 'invalid';
        }

        if ($expires < now()->timestamp) {
            return 'expired';
        }

        $user = User::find($id);

        // Se l'email dell'account è cambiata, il vecchio link non vale più
        if (! $user || ! hash_equals($this->emailHash((string) $user->email), $hash)) {
            return 'invalid';
        }

        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return 'verified';
    }

    private function emailHash(string $email): string
    {
        return sha1(strtolower(trim($email)));
    }

    private function signature(int $id, string $hash, int $expires): string
    {
        return hash_hmac('sha256', "verify-email|{$id}|{$hash}|{$expires}", (string) config('app.key'));
    }
}
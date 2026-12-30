<?php

namespace App\Http\Controllers;

use App\Mail\AccountDeletedMail;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Diritti GDPR del cliente: scaricare i propri dati e cancellare l'account.
 */
class AccountController extends Controller
{
    /** Spedizioni non ancora partite: finché ci sono, l'account non si può cancellare */
    private const OPEN_SHIPPING = ['to_ship', 'label_created'];

    /** GET /api/account/export — file JSON con tutti i dati dell'account */
    public function export(Request $request)
    {
        $user = $request->user();

        $orders = Order::where('user_id', $user->id)
            ->with(['items.product:id,name', 'items.variant:id,name', 'productKeys.product:id,name'])
            ->orderBy('id')
            ->get();

        $data = [
            'exported_at' => now()->toIso8601String(),
            'note' => 'Personal data that Team Letizia Store keeps about your account. Demo shop: no real payments.',
            'account' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String(),
            ],
            'orders' => $orders->map(fn (Order $order) => [
                'id' => $order->id,
                'status' => $order->status,
                'created_at' => $order->created_at?->toIso8601String(),
                'paid_at' => $order->paid_at?->toIso8601String(),
                'total_amount' => (float) $order->total_amount,
                'coupon_code' => $order->coupon_code,
                'discount_amount' => (float) ($order->discount_amount ?? 0),
                'shipping_amount' => (float) ($order->shipping_amount ?? 0),
                'shipping_address' => $order->hasShippingAddress() ? $order->shippingAddress() : null,
                'shipping_status' => $order->shipping_status,
                'shipping_carrier' => $order->shipping_carrier,
                'tracking_number' => $order->tracking_number,
                'items' => $order->items->map(fn ($item) => [
                    'product_name' => $item->product_name ?? $item->product?->name,
                    'variant_name' => $item->variant_name ?? $item->variant?->name,
                    'quantity' => (int) $item->quantity,
                    'unit_price' => $item->unit_price !== null ? (float) $item->unit_price : null,
                ])->values()->all(),
                'keys' => $order->productKeys->map(fn ($key) => [
                    'product_name' => $key->product?->name,
                    'key_value' => $key->key_value,
                ])->values()->all(),
            ])->values()->all(),
        ];

        $filename = 'team-letizia-my-data-' . now()->format('Y-m-d') . '.json';

        return response()->json($data, 200, [
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * DELETE /api/account — { "password": "..." }
     * Gli ordini pagati restano (statistiche, magazzino) ma senza dati personali.
     */
    public function destroy(Request $request)
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (! Hash::check($validated['password'], $user->password)) {
            return $this->refuse('The password is not correct.', ['password' => ['The password is not correct.']]);
        }

        if (Order::where('user_id', $user->id)->where('status', Order::STATUS_AWAITING_PAYMENT)->exists()) {
            return $this->refuse('A payment is in progress. Complete or cancel it before deleting your account.');
        }

        $unshipped = Order::where('user_id', $user->id)
            ->where('status', Order::STATUS_PAID)
            ->whereIn('shipping_status', self::OPEN_SHIPPING)
            ->exists();

        if ($unshipped) {
            return $this->refuse("You have an order that hasn't been shipped yet. You can delete your account once it has been shipped.");
        }

        $userId = $user->id;
        $email = $user->email;
        $name = $user->name;

        DB::transaction(function () use ($user) {
            // Carrelli non pagati: vengono cancellati
            $cartIds = Order::where('user_id', $user->id)
                ->where('status', Order::STATUS_PENDING)
                ->pluck('id');

            if ($cartIds->isNotEmpty()) {
                OrderItem::whereIn('order_id', $cartIds)->delete();
                Order::whereIn('id', $cartIds)->delete();
            }

            // Ordini rimasti: senza proprietario e senza dati personali (resta solo il paese)
            Order::where('user_id', $user->id)->update([
                'user_id' => null,
                'shipping_name' => null,
                'shipping_line1' => null,
                'shipping_line2' => null,
                'shipping_postal_code' => null,
                'shipping_city' => null,
                'shipping_phone' => null,
                'tracking_number' => null,
                'tracking_url' => null,
                'admin_note' => null,
            ]);

            DB::table('password_reset_tokens')->where('email', $user->email)->delete();

            // Chiude tutte le sessioni
            $user->tokens()->delete();

            $user->delete();
        });

        try {
            Mail::to($email)->send(new AccountDeletedMail($name));
        } catch (Throwable $e) {
            Log::error('ACCOUNT DELETED EMAIL FAILED', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }

        // Nei log solo l'ID, mai email o nome
        Log::info('ACCOUNT DELETED', ['user_id' => $userId]);

        return response()->json([
            'success' => true,
            'message' => 'Your account has been deleted. We are sorry to see you go.',
            'errors' => null,
        ]);
    }

    private function refuse(string $message, ?array $errors = null)
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => $errors,
        ], 422);
    }
}
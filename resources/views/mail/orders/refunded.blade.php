<x-mail::message>
# Your refund

Hi {{ $customerName ?: 'there' }},

we have refunded **€{{ $amount }}** for your order **#{{ $order->id }}**.

@if ($isFull)
This is a full refund of your order.
@if ($keysRevoked)
The digital keys of this order are no longer available in your account.
@endif
@else
This is a partial refund: in total we have refunded €{{ $totalRefunded }} of €{{ $orderTotal }}.
@endif

The money goes back to the card you used. Depending on your bank, it can take 5–10 business days to appear.

<x-mail::button :url="$orderUrl">
View your order
</x-mail::button>

This is a demo shop: no real money was charged.

Thanks,<br>
Team Letizia
</x-mail::message>
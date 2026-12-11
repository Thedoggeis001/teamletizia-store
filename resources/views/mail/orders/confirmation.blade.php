<x-mail::message>
# Thank you for your order!

Hi {{ $customerName ?: 'there' }},

your payment has been received and your order **#{{ $order->id }}** is confirmed.

<x-mail::table>
| Product | Qty | Price |
| :------ | :-: | ----: |
@foreach ($lines as $line)
| {{ $line['label'] }} | {{ $line['quantity'] }} | €{{ number_format($line['total'], 2) }} |
@endforeach
@if ($discount > 0)
| Discount | | -€{{ number_format($discount, 2) }} |
@endif
| **Total** | | **€{{ number_format($total, 2) }}** |
</x-mail::table>

@if ($paidAt)
Paid on {{ $paidAt }}.
@endif

@if ($hasDigital)
## Your digital keys

@foreach ($lines as $line)
@if ($line['digital'])
**{{ $line['label'] }}**

@foreach ($line['keys'] as $key)
<x-mail::panel>
`{{ $key }}`
</x-mail::panel>

@endforeach
@if ($line['missingKeys'] > 0)
{{ $line['missingKeys'] === 1 ? 'One key' : $line['missingKeys'] . ' keys' }} for this product will arrive shortly. We'll email you as soon as {{ $line['missingKeys'] === 1 ? 'it is' : 'they are' }} ready.

@endif
@endif
@endforeach
@endif

@if ($hasPhysical)
## Shipping

We're preparing your physical items. We'll email you when your order ships.

@endif
<x-mail::button :url="$orderUrl">
View your order
</x-mail::button>

Thanks for supporting us,<br>
Team Letizia
</x-mail::message>
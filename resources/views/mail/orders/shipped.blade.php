<x-mail::message>
# Your order is on its way!

Hi {{ $customerName ?: 'there' }},

good news: your order **#{{ $order->id }}** has shipped.

@if (count($lines))
<x-mail::table>
| Item | Qty |
| :--- | :-: |
@foreach ($lines as $line)
| {{ $line['label'] }} | {{ $line['quantity'] }} |
@endforeach
</x-mail::table>
@endif

**Carrier:** {{ $carrier }}

@if ($trackingNumber)
**Tracking number:** {{ $trackingNumber }}

@endif
@if ($trackingUrl)
<x-mail::button :url="$trackingUrl">
Track your parcel
</x-mail::button>

@endif
@if (count($addressLines))
Shipping to:

<x-mail::panel>
@foreach ($addressLines as $addressLine)
{{ $addressLine }}<br>
@endforeach
</x-mail::panel>

@endif
<x-mail::button :url="$orderUrl">
View your order
</x-mail::button>

Thanks for supporting us,<br>
Team Letizia
</x-mail::message>
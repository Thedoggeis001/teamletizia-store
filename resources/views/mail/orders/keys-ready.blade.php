<x-mail::message>
# Your keys are ready!

Hi {{ $customerName ?: 'there' }},

the digital keys that were missing from your order **#{{ $order->id }}** are now ready.

@foreach ($groups as $productName => $keys)
**{{ $productName }}**

@foreach ($keys as $key)
<x-mail::panel>
`{{ $key }}`
</x-mail::panel>

@endforeach
@endforeach
You can also find all your keys in your account at any time.

<x-mail::button :url="$orderUrl">
View your order
</x-mail::button>

Thanks for your patience,<br>
Team Letizia
</x-mail::message>
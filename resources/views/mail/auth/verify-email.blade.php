<x-mail::message>
# Confirm your email address

Hi {{ $customerName ?: 'there' }},

thanks for creating your Team Letizia account! Please confirm that this is your email address.

<x-mail::button :url="$url">
Confirm my email
</x-mail::button>

This link is valid for {{ $hours }} hours. You need a confirmed email address to place an order.

If you didn't create an account, you can ignore this email.

Thanks,<br>
Team Letizia
</x-mail::message>
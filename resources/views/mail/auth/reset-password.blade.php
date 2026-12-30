<x-mail::message>
# Reset your password

Hi {{ $customerName ?: 'there' }},

we received a request to reset the password of your Team Letizia account.

<x-mail::button :url="$url">
Choose a new password
</x-mail::button>

This link is valid for {{ $minutes }} minutes and can be used only once. After the reset you will be logged out of all your devices.

If you didn't ask for a new password, you can ignore this email: your password will not change.

Thanks,<br>
Team Letizia
</x-mail::message>
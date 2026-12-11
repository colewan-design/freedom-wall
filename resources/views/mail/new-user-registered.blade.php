<x-mail::message>
# New sign-up on BSU Freedom Wall

<x-mail::table>
| | |
|:--|:--|
| **Name** | {{ $user->name }} |
| **Username** | {{ '@'.$user->username }} |
| **Email** | {{ $user->email }} |
| **Signed up with** | {{ $method }} |
| **Joined** | {{ $joinedAt }} |
</x-mail::table>

That makes {{ number_format($totalUsers) }} {{ $totalUsers === 1 ? 'account' : 'accounts' }} in all.

<x-mail::button :url="$profileUrl">
View profile
</x-mail::button>

You get this because MAIL_ADMIN_ADDRESS is set in the site's .env.
</x-mail::message>

<x-mail::message>
# {{ __('You are invited to :business', ['business' => $businessName]) }}

@if ($roleName)
{{ __(':inviter has invited you to join :business as :role.', ['inviter' => $inviterName, 'business' => $businessName, 'role' => $roleName]) }}
@else
{{ __(':inviter has invited you to set up :business and be its owner.', ['inviter' => $inviterName, 'business' => $businessName]) }}
@endif

<x-mail::button :url="$url">
{{ __('Accept the invitation') }}
</x-mail::button>

{{ __('The link works once and expires in :hours hours. If you weren\'t expecting this, ignore this email.', ['hours' => $validHours]) }}
</x-mail::message>

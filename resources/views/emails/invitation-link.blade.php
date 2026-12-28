<x-emails.layout>
@if (filled($project ?? null))
You have been invited to the "{{ $project }}" project on "{{ \App\Notifications\ImageScan\NotificationText::mailMarkdown($team) }}" on "{{ config('app.name') }}".
@else
You have been invited to "{{ \App\Notifications\ImageScan\NotificationText::mailMarkdown($team) }}" on "{{ config('app.name') }}".
@endif

Please [click here]({{ $invitation_link }}) to accept the invitation.

If you have any questions, please contact the team owner.<br><br>

If it was not you who requested this invitation, please ignore this email.
</x-emails.layout>
<ul class="space-y-2">
    @foreach ($events as $event)
        <li>{{ $event->created_at }} · {{ __("fiscalization.$event->state", [], 'ru') }}@if ($event->reason) · {{ __("fiscalization.$event->reason", [], 'ru') }}@endif</li>
    @endforeach
</ul>

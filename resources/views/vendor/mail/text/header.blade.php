@props(['url' => null])
{{ $slot }}@if (! empty($url)): {{ $url }}@endif

{{-- L'email al manutentore: in testa e in fondo c'è lo studio che scrive, non il programma, e niente porta al gestionale. --}}
<x-mail::layout :titolo="$intestazione">
<x-slot:header>
<x-mail::header>
{{ $intestazione }}
</x-mail::header>
</x-slot:header>

# {{ $greeting }}

@foreach ($introLines as $line)
{{ $line }}

@endforeach

{{ $salutation }}

<x-slot:footer>
<x-mail::footer>
{{ $piede }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>

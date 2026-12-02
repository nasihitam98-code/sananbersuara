@php($photo = $candidate->photoUrl($size ?? 'thumb'))
@php($responsive = $responsive ?? false)
@if ($candidate->hasRunningMate())<span class="pair">@endif
<span class="photo {{ $candidate->photoFocusClass() }}">
    @if ($photo && $responsive)
        <img
            src="{{ $candidate->photoUrl('card') }}"
            srcset="{{ $candidate->photoUrl('thumb') }} 160w, {{ $candidate->photoUrl('card') }} 480w"
            sizes="(max-width: 640px) 46vw, 300px"
            alt="Foto {{ $candidate->ticketName() }}"
            width="480"
            height="480"
            loading="lazy"
            decoding="async"
        >
    @elseif ($photo)
        <img src="{{ $photo }}" alt="Foto {{ $candidate->ticketName() }}" width="160" height="160" decoding="async">
    @else
        <span class="photo__initials" aria-hidden="true">{{ $candidate->initials() }}</span>
    @endif
    <span class="badge" aria-hidden="true">{{ $candidate->displayNumber() }}</span>
</span>
@if ($candidate->hasRunningMate())
    {{-- Wakil (calon berpasangan): foto kedua tanpa nomor. --}}
    <span class="photo photo--mate">
        @if ($candidate->runningMatePhotoUrl('thumb'))
            <img src="{{ $candidate->runningMatePhotoUrl($responsive ? 'card' : 'thumb') }}" alt="Foto {{ $candidate->running_mate_name }}" width="160" height="160" loading="lazy" decoding="async">
        @else
            <span class="photo__initials" aria-hidden="true">{{ mb_strtoupper(mb_substr($candidate->running_mate_name, 0, 1)) }}</span>
        @endif
    </span>
</span>
@endif

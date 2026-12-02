{{-- Nama calon; calon berpasangan tampil dua baris rapi: Ketua dan Wakil dengan label kecil. Dipakai portal dan bilik. --}}
@if ($candidate->hasRunningMate())
    <span class="ticket">
        <span class="ticket__row"><span class="ticket__role">Ketua</span>{{ $candidate->name }}</span>
        <span class="ticket__row"><span class="ticket__role">Wakil</span>{{ $candidate->running_mate_name }}</span>
    </span>
@else
    {{ $candidate->name }}
@endif

{{-- Balance is in cents; omit it to load the current ledger balance. --}}
@props(['balance' => null])
@php($amount = $balance ?? app(\App\Services\TithingService::class)->summary()['balance'])
@once
<style>
.tithe-tally { display:inline-flex; align-items:center; gap:9px; padding:4px 8px; background:linear-gradient(135deg,#0d382b,#092e23); border:1px solid #d5b36a; border-radius:60px; box-shadow:0 0 0 1px #927039,inset 0 0 0 1px #927039,0 2px 4px rgba(0,0,0,.12); color:#f8f6ed; font-family:Arial,sans-serif; font-size:15px; line-height:1.2; white-space:nowrap; }
.tithe-tally__amount { font-size:18px; font-weight:600; }
.tithe-tally__flourish { width:12px; height:30px; flex-shrink:0; color:#dfbf7b; }
.tithe-tally__flourish--right { transform:scaleX(-1); }
</style>
@endonce
<span {{ $attributes->class(['tithe-tally']) }} title="Outstanding tithe balance">
    @foreach(['left', 'right'] as $side)
        @if($side === 'right')
            <span>Tithe: <strong class="tithe-tally__amount">${{ number_format($amount / 100, 0) }}</strong></span>
        @endif
        <svg class="tithe-tally__flourish{{ $side === 'right' ? ' tithe-tally__flourish--right' : '' }}" viewBox="0 0 30 76" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
            <g fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                <path d="M27 3 C8 0 4 21 15 29 C25 36 24 16 15 20 C10 23 16 28 19 24"/>
                <path d="M27 73 C8 76 4 55 15 47 C25 40 24 60 15 56 C10 53 16 48 19 52"/>
                <path d="M1 38 Q10 28 18 38 Q10 48 1 38Z"/>
                <path d="M18 38 Q24 31 29 38 Q24 45 18 38Z"/>
            </g>
            <g fill="currentColor"><circle cx="22" cy="12" r="1.5"/><circle cx="22" cy="64" r="1.5"/></g>
        </svg>
    @endforeach
</span>

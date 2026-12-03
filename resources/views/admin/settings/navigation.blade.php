<div class="d-flex flex-column flex-md-row align-items-start align-items-md-center gap-3 mt-3">
    <nav class="d-flex flex-wrap gap-2" aria-label="Settings sections">
        <a class="btn {{ $activeSettings === 'main' ? 'btn-brand' : 'btn-outline-brand' }}" href="{{ route('admin.settings.index') }}" @if($activeSettings === 'main') aria-current="page" @endif>Main Settings</a>
        <a class="btn {{ $activeSettings === 'payments' ? 'btn-brand' : 'btn-outline-brand' }}" href="{{ route('admin.payment-methods.index') }}" @if($activeSettings === 'payments') aria-current="page" @endif>Payment Settings</a>
    </nav>
    <a class="btn btn-outline-brand ms-md-auto" href="{{ route('admin.dashboard') }}">Back to dashboard</a>
</div>

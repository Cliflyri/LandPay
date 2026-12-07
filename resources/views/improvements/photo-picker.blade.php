<div data-improvement-photo-picker class="mt-2">
    <label class="visually-hidden" for="{{$pickerId}}">Choose photos</label>
    <input class="form-control form-control-sm" id="{{$pickerId}}" data-photo-files type="file" name="{{$photoField}}[]" accept="image/jpeg,image/png" multiple aria-describedby="{{$pickerId}}-help">
    <div data-photo-controls class="d-none flex-wrap gap-2">
        <button type="button" class="btn btn-sm btn-outline-brand" data-photo-choose>
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8" cy="8" r="1.5"/><path d="m3 17 5-5 4 4 4-6 5 7"/></svg>
            Choose photos
        </button>
        <button type="button" class="btn btn-sm btn-outline-brand" data-photo-take>
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M8 5 9.5 3h5L16 5h4a1 1 0 0 1 1 1v13H3V6a1 1 0 0 1 1-1Z"/><circle cx="12" cy="12" r="4"/></svg>
            Take photo
        </button>
        <textarea rows="2" class="form-control form-control-sm photo-paste-zone" data-photo-paste aria-label="Drop or paste photos" aria-describedby="{{$pickerId}}-help {{$pickerId}}-paste-help" placeholder="Drop photos here, or click here and press Ctrl+V / Command+V to paste."></textarea>
    </div>
    <small class="text-muted d-none mt-1" data-photo-paste-help id="{{$pickerId}}-paste-help" role="status"></small>
    <input data-photo-camera type="file" accept="image/*" capture="environment" hidden aria-label="Take photo">
    <small class="text-muted d-block mt-1" id="{{$pickerId}}-help">Up to 5 JPG or PNG photos, 10 MB each.</small>
    <p class="small text-danger mb-0 mt-1" data-photo-error role="alert"></p>
    <div class="d-flex flex-wrap gap-2 mt-2" data-photo-previews aria-live="polite"></div>
</div>
@once
@push('styles')
<style>
.form-control.photo-paste-zone {
    min-height: 100px;
    padding: 1rem;
    border: 2px dashed #92afa0;
    border-radius: .75rem;
    background-color: #f5f9f6;
    color: #173f40;
    resize: none;
    transition: border-color .15s ease, background-color .15s ease, box-shadow .15s ease;
}
.form-control.photo-paste-zone::placeholder { color: #49675a; opacity: 1; }
.form-control.photo-paste-zone:focus,
.form-control.photo-paste-zone.is-dragging {
    border-color: #356b4b;
    background-color: #eaf4e9;
    box-shadow: 0 0 0 3px rgba(72, 133, 83, .22);
    outline: none;
}
</style>
@endpush
@push('scripts')
<script src="{{asset('assets/js/improvement-photo-picker.js')}}?v={{filemtime(public_path('assets/js/improvement-photo-picker.js'))}}" defer></script>
@endpush
@endonce

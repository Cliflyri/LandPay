@extends('layouts.admin')
@section('title', 'Take General Payment | LandPay')
@section('body_class', 'admin-page')
@php $publicNonce = $cspNonce ?? ''; @endphp
@push('styles')
@include('public-payments.partials.styles')
@endpush
@section('content')
<section class="admin-section"><div class="container-fluid dashboard-container">
@include('public-payments.partials.content')
</div></section>
@endsection
@push('scripts')
@include('public-payments.partials.scripts')
@endpush

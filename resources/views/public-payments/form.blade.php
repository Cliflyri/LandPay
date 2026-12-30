@php $publicNonce = $publicNonce ?? ''; @endphp
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Make a payment | MohaveDeals</title>
<style nonce="{{ $publicNonce }}">body{margin:0}</style>
@include('public-payments.partials.styles')
</head><body><main>
@include('public-payments.partials.content')
</main>
@include('public-payments.partials.scripts')
</body></html>

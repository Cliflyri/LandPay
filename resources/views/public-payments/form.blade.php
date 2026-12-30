@php $publicNonce = $publicNonce ?? ''; @endphp
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Make a payment | MohaveDeals</title>
<script nonce="{{ $publicNonce }}">if(window.self===window.top){document.documentElement.classList.add('checkout-standalone');}</script>
<style nonce="{{ $publicNonce }}">
body{margin:0}
.checkout-brand{display:none}
.checkout-standalone .checkout-brand{display:block;box-sizing:border-box;max-width:780px;margin:auto;padding:20px;font:15px/1.5 system-ui,-apple-system,sans-serif;color:#17512e}
.checkout-standalone .checkout-header{border-bottom:1px solid #d9e2dd}
.checkout-standalone .checkout-footer{border-top:1px solid #d9e2dd;font-size:14px}
.checkout-brand a{color:#17512e;text-underline-offset:3px}
.checkout-brand a:hover{color:#246b40}
.checkout-brand a:focus-visible{outline:3px solid #c49c42;outline-offset:3px}
.checkout-brand .checkout-wordmark{display:inline-block;font-size:23px;font-weight:800;letter-spacing:.08em;text-decoration:none}
.checkout-brand p{margin:6px 0}
@media(max-width:480px){.checkout-standalone .checkout-brand{padding:16px 12px}}
</style>
@include('public-payments.partials.styles')
</head><body>
<header class="checkout-brand checkout-header">
<a class="checkout-wordmark" href="/" aria-label="Mohave Deals home">MOHAVE DEALS</a>
<p>Your Own land. Real possibilities.</p>
@if(!empty($reservation))<a href="/property/{{ (int)$reservation['property_id'] }}">&larr; Back to property</a>@endif
</header>
<main>
@include('public-payments.partials.content')
</main>
<footer class="checkout-brand checkout-footer">
<p><strong>Mohave Deals LLC</strong></p>
<p>Questions? <a href="/contact-us">Contact us</a> &middot; Call or text <a href="tel:+19282880556">928-288-0556</a></p>
<p><a href="/page/5">Privacy Policy</a></p>
</footer>
@include('public-payments.partials.scripts')
</body></html>

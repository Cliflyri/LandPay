@php $publicNonce = $publicNonce ?? $cspNonce ?? ''; @endphp
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Make a payment | MohaveDeals</title>
<style nonce="{{ $publicNonce }}">
:root{font-family:system-ui,-apple-system,sans-serif;color:#173f40;background:#fff;line-height:1.5}*{box-sizing:border-box}body{margin:0;padding:20px}main{max-width:780px;margin:auto}h1{font-size:1.8rem;margin:0 0 8px}h2{font-size:1.2rem;margin:0 0 14px}section{border:1px solid #d9e2dd;border-radius:14px;padding:22px;margin:20px 0}label{display:block;font-weight:600;margin:14px 0 5px}input,textarea{font:inherit;padding:12px;border:1px solid #96aaa3;border-radius:7px;width:100%;color:#173f40}button,a.button{font:inherit;cursor:pointer;border:1px solid #173f40;border-radius:8px;background:#173f40;color:white;padding:11px 18px;text-decoration:none;display:inline-block}button:disabled{opacity:.6;cursor:wait}button.secondary{background:white;color:#173f40}button:focus-visible,a:focus-visible,input:focus-visible,textarea:focus-visible{outline:3px solid #c49c42;outline-offset:3px}.tabs{display:flex;gap:4px;flex-wrap:wrap;margin-bottom:20px;border-bottom:2px solid #173f40}.tabs button{background:#f4f7f3;color:#173f40;border-radius:8px 8px 0 0;border-bottom:0;padding:10px 14px}.copy-button{padding:3px 8px;font-size:.85rem;border-radius:5px;margin-left:6px}.copy-feedback{display:inline-block;margin-left:6px;font-size:.85rem}.tabs button[aria-selected=true]{background:#173f40;color:white}.preferred{font-size:.8em;color:inherit}.muted{color:#506663;font-size:.95rem}.message{padding:14px;background:#fff5d8;border-radius:8px;margin:16px 0;white-space:pre-line}.success{background:#edf6e9}.summary{background:#f4f7f3;padding:16px;border-radius:8px;margin:16px 0}.summary div{display:flex;justify-content:space-between;gap:12px}.actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:18px}.logo{max-width:180px;max-height:100px}.honeypot{position:absolute;left:-10000px} [hidden]{display:none!important}@media(max-width:480px){body{padding:12px}section{padding:16px}.tabs button{flex:1 1 auto}}
</style></head><body><main>
<h1>Make a payment</h1><p class="muted">Choose the amount and payment option that works for you.</p>
@if(!$settings['enabled'] || !$methods)
<section><h2>Payments are currently unavailable</h2><p>Please contact MohaveDeals for help making your payment.</p></section>
@else
@if($adminPayment ?? false)<p><a href="{{ route('admin.take-payment.create') }}">Back to take payment</a></p>@endif
<form id="public-payment-form">
@if($adminPayment ?? false)
<section><h2>Admin payment options</h2>
<label><input id="waive-processing-fee" type="checkbox" style="width:auto"> Waive processing fee</label>
<p class="muted">Applies to this card payment only. Review the total before charging.</p></section>
@endif
<section><h2>Step 1: Enter payment amount</h2><label for="amount">Amount (USD)</label>
<input id="amount" name="amount" inputmode="decimal" placeholder="0.00" required autocomplete="off">
@if(filled($settings['minimum']) || filled($settings['maximum']))<p class="muted">
@if(filled($settings['minimum']))Minimum: {{ \App\Support\Money::format((int)$settings['minimum']) }}. @endif
@if(filled($settings['maximum']))Maximum: {{ \App\Support\Money::format((int)$settings['maximum']) }}. @endif
Limits apply before any processing fee.</p>@endif
</section>
<section><h2>Step 2: Choose a payment option below</h2>
<div class="tabs" role="tablist" aria-label="Payment options">
@foreach($methods as $method)<button type="button" role="tab" id="tab-{{$method['key']}}" aria-controls="panel-{{$method['key']}}" aria-selected="false" data-method="{{$method['key']}}">{{$method['name']}}@if($method['recommended']) <span class="preferred">Preferred</span>@endif</button>@endforeach
</div>
@foreach($methods as $method)
<div id="panel-{{$method['key']}}" role="tabpanel" aria-labelledby="tab-{{$method['key']}}" data-panel="{{$method['key']}}" hidden>
<h2>{{$method['name']}}</h2><p>Payment amount: <strong>$<span data-amount>0.00</span></strong></p>
@if($method['key']==='card')
@if($settings['waive_fees'])<p class="muted">No processing fee will be added to this payment.</p>
@else<p class="message">Credit card payments may include a processing fee. You'll see the fee and total before you pay.</p>@endif
<label for="payer-name">Your Full Name</label><input id="payer-name" name="payer_name" autocomplete="name" maxlength="120">
<label for="payer-email">Email for your confirmation</label><input id="payer-email" name="payer_email" type="email" autocomplete="email" maxlength="254">
<label for="purpose">What is this payment for?</label><textarea id="purpose" name="purpose" rows="2" maxlength="1000"></textarea>
<div class="honeypot" aria-hidden="true"><label for="website">Leave blank</label><input id="website" name="website" tabindex="-1" autocomplete="off"></div>
<div id="card-container"></div><div id="review" class="summary" hidden></div>
<div class="actions"><button id="pay-button" type="button">Review payment</button><button id="change-payment" type="button" class="secondary" hidden>Change payment</button></div>
<p class="muted">Cards are processed securely by Square.</p>
@else
@if($method['image_url'])@if($method['link'])<a href="{{$method['link']}}" target="_blank" rel="noopener noreferrer">@endif<img class="logo" src="{{$method['image_url']}}" alt="{{$method['name']}}">@if($method['link'])</a>@endif @endif
@if($method['recipient'])<p>Send your payment to <strong>{{$method['recipient']}}</strong>. @if(!$method['link'])<button type="button" class="secondary copy-button" data-copy="{{$method['recipient']}}" aria-label="Copy {{$method['name']}} recipient">Copy</button><span class="copy-feedback" role="status" aria-live="polite"></span>@endif</p>@endif
@if($method['instructions'])<p>{!!nl2br(e($method['instructions']))!!}</p>@endif
@if($method['link'])<a class="button" href="{{$method['link']}}" target="_blank" rel="noopener noreferrer">Open {{$method['name']}}</a>@endif
@endif
</div>
@endforeach
</section></form>
@endif
<section id="payment-result" hidden><h2 id="result-heading">Payment status</h2><div id="result-summary" class="summary"></div><p id="reference" class="muted"></p><div class="actions"><button id="check-status" type="button">Check payment status</button><button id="new-payment" type="button" class="secondary" hidden>Make another payment</button></div><p id="result-message" class="message" role="status" aria-live="polite"></p></section>
<div id="message" class="message" role="status" aria-live="polite" hidden></div>
</main>
<script nonce="{{$publicNonce}}">window.publicPaymentConfig = {{ \Illuminate\Support\Js::from(['token'=>$token,'square'=>$square,'origin'=>config('public_payments.origin'),'admin'=>($adminPayment ?? false),'basePath'=>($adminPayment ?? false) ? '/admin/take-payment/general/' : '/pay/','csrf'=>($adminPayment ?? false) ? csrf_token() : null]) }};</script>
@if(collect($methods)->contains('key','card') && $settings['enabled'])<script nonce="{{$publicNonce}}" src="{{$square['environment']==='live'?'https://web.squarecdn.com/v1/square.js':'https://sandbox.web.squarecdn.com/v1/square.js'}}"></script>@endif
<script src="{{ ($adminPayment ?? false) ? route('admin.take-payment.general.script') : '/pay/form.js' }}" defer></script></body></html>

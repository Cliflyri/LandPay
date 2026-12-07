<div class="public-payment">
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
</div>

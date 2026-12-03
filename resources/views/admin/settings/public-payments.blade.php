<div class="tab-pane fade {{ $publicTab ? 'show active' : '' }}" id="pay-public"><div class="admin-next-card mt-4">
@if($publicPayments['waive_fees'])<div class="alert alert-warning" role="status">Processing fees are currently waived for public payments.</div>@endif
<h2>Public payments</h2><p>Standalone MohaveDeals payments. These do not change client plans or invoice balances.</p>
<p><a href="{{route('admin.public-payments.index')}}">View public payments</a></p>
<form method="post" action="{{route('admin.public-payments.settings')}}" class="row g-3">@csrf @method('put')
<div class="col-12 form-check form-switch"><input type="checkbox" class="form-check-input" name="enabled" value="1" id="public-payments-enabled" @checked($publicPayments['enabled'])><label for="public-payments-enabled" class="form-check-label">Enable public payment page</label></div>
<div class="col-12"><h3 class="h5">Payment methods offered publicly</h3>
@foreach($methods as $method)<div class="form-check"><input class="form-check-input" type="checkbox" name="methods[]" value="{{$method['key']}}" id="public-method-{{$method['key']}}" @checked(in_array($method['key'],$publicPayments['methods'],true))><label class="form-check-label" for="public-method-{{$method['key']}}">{{$method['name']}} @unless($method['enabled'])<span class="text-muted">(currently disabled globally)</span>@endunless</label></div>@endforeach
<p class="form-text">Methods must also be enabled in their own tabs. Cards use the same Square account and fee settings. Square's LandPay checkout, Application ID, location, API secret, and webhook secret must be configured.</p></div>
<div class="col-12">
<p class="mb-2">Shared Square processing fee setting: <strong>{{$square['processing_fee_enabled'] ? 'Enabled for eligible credit cards' : 'Disabled'}}</strong>.</p>
<div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="waive_fees" value="1" id="public-waive-fees" @checked($publicPayments['waive_fees'])><label class="form-check-label" for="public-waive-fees">Waive processing fees</label></div>
<p class="form-text">Applies only to public payments. Client-plan processing fees are unchanged. Save to apply changes.</p>
@if($publicPayments['waive_fees'])<div class="alert alert-warning" role="status">Processing fees are currently waived for public payments.</div>
@else<p class="form-text">Public payments use the shared Square fee rules for eligible cards.</p>@endif
</div>
<div class="col-12 form-check"><input class="form-check-input" type="checkbox" name="admin_email" value="1" id="public-admin-email" @checked($publicPayments['admin_email'])><label for="public-admin-email" class="form-check-label">Email the administrator after successful public card payments</label><p class="form-text">Uses the existing admin notification address. Payer confirmations and admin notices are always created.</p></div>
@foreach(['minimum'=>'Minimum','maximum'=>'Maximum'] as $key=>$label)<div class="col-md-6"><label class="form-label" for="public-{{$key}}">{{$label}} amount (optional)</label><input class="form-control" id="public-{{$key}}" name="{{$key}}" inputmode="decimal" value="{{filled($publicPayments[$key]) ? number_format((int)$publicPayments[$key]/100,2,'.','') : ''}}"><div class="form-text">Before processing fees. Leave blank for no additional limit.</div></div>@endforeach
<div class="col-12"><label class="form-label" for="public-confirmation">Confirmation message</label><textarea class="form-control" id="public-confirmation" name="confirmation" maxlength="1000" rows="3" required>{{$publicPayments['confirmation']}}</textarea></div>
<div class="col-12"><button class="btn btn-brand">Save public payment settings</button></div>
</form></div></div>

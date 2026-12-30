# Property reservations

## Listing placeholders (MohaveDeals)
Use these in the listing Payment Options content:

- `::include::payment_link_cash::include::`
- `::include::payment_link_payments::include::`

These are named actions, not files. Existing PayPal `.php` includes retain their original behavior. No listing content or slider is changed automatically. Replace the desired placeholders in the listing editor to opt in.

The buttons submit to `/page/32?property_id=ID&purchase_option=cash` (or `payments`) on MohaveDeals. This existing theme page embeds `/pay/` with the same reservation parameters, providing the real site header/footer. Without reservation parameters, its existing content remains unchanged. The existing public payment application remains customer-facing; no Landpay admin interface is involved.

## Authoritative details
MohaveDeals `site/reservationDetails` returns only public property data, current availability, price, down payment and document fee in cents. Landpay retrieves these at form load, card quote, and before the first charge. If details change, the customer must reopen the property reservation. Unsupported, unpublished, sold, pending, under-contract, coming-soon, and price-on-request listings cannot be reserved online. Cash-only listings reject the payment-plan option. Cash deposits are capped at the purchase price.

Set `MOHAVE_RESERVATION_DETAILS_URL` in Landpay's private environment when needed. Production defaults to `https://mohavedeals.com/site/reservationDetails`. NAS uses `http://127.0.0.1:8087/site/reservationDetails`. Never copy the NAS environment to production.

## Records and emails
Confirmed card payments remain public payments; no client or plan is automatically created. Their `reservation` JSON snapshot stores listing ID, parcel/APN, description, purchase option, price, down payment, document fee, and initial amount. The canonical purpose includes listing, parcel and purchase option, visible in the public-payment list. Full details appear on the admin payment page and admin notification email.

Customer confirmation template: **`resources/views/emails/public-payment-receipt.blade.php`** (Landpay).
Admin notification template: `resources/views/emails/public-payment.blade.php`.
Admin reservation detail partial: `resources/views/admin/public-payments/reservation-details.blade.php`.

Edit customer wording directly in the receipt template; it is deliberately separate from internal/admin details. Keep the basic payment/property summary and follow-up confirmation wording. Normal non-reservation receipts use the same customer template without reservation text. Refund emails keep the existing refund flow. Emails are queued only after payment is verified as received, using the existing delivery process and notification settings.

External methods remain instructions, not verified transactions. Each tab shows the amount and property reference to include; customers are asked to contact MohaveDeals after sending. Such transfers are not automatically recorded or receipted by this card flow. No inventory hold or automatic sold/pending update is introduced; final reservation confirmation remains manual.

## Release and verification
Deploy the reviewed changes to both applications together. Run the additive Landpay migration `2026_12_30_120000_add_reservation_to_public_payments.php` before enabling the new placeholders. Preserve private configuration and refresh deployment caches as usual. Existing `/pay/` proxy routing is unchanged. The NAS property-only listener does not proxy `/pay/`; full checkout previews require the existing payment application's host routing. Do not change production routing or deploy without separate authorization.

Tests: `php8.4 artisan test --compact --filter=PublicPayment` (mocked payment providers, isolated testing database).
MohaveDeals checks: `php8.1 tests/property-reservation.php`.

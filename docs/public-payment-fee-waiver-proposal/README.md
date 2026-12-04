# Proposal: Public payment fee-waiver links and SMS delivery

**Status:** Discussion proposal only. Implementation has not been approved.
**Date:** December 3, 2026.

## Purpose

Allow an administrator to waive the processing fee for an individual public payment without changing the global fee setting. Optionally send the payment link through LandPay's existing SMS system.

The payment uses the normal MohaveDeals public form and does not require an existing client or plan.

## Proposed admin workflow

1. Open **Create fee-waiver link** from Public Payments or Admin Actions (placement to be decided).
2. Search/select an existing client, or enter a recipient manually.
3. Review contact information and optionally specify a fixed payment amount. Otherwise, the payer enters the amount.
4. Generate the link.
5. Copy it, or preview and send it by SMS.
6. Review the payment and waiver details in the existing public-payment admin area.

Selecting a saved client supplies contact information; it should not automatically apply the payment to a plan. The existing **Apply to client plan** action remains available afterward.

## Recipient experience

- The link stays on **mohavedeals.com/pay/** and does not expose the LandPay subdomain.
- The normal payment form shows **Processing fee waived**.
- Card review displays the payment amount, a zero processing fee, and the total.
- A fixed amount supplied by the administrator cannot be changed by the payer.
- Ordinary public payments continue using the configured fee settings.
- Existing receipts, refund handling, and payment-status recovery remain in use.

## Recommended link rules

These are proposed defaults, pending approval:

- Expire 24 hours after generation.
- Allow one successful payment per link.
- Use a signed, expiring token and a server-side record to track use.
- Enforce the waiver and any fixed amount on the server.
- Allow another attempt after a definite decline.
- Reconcile an uncertain payment result before allowing another charge.
- Do not reactivate a consumed link after a refund; generate another link if needed.
- Record the issuing administrator, creation/expiry times, intended recipient, optional amount, and resulting payment.
- Identify the waiver in the public-payment admin record.
- Keep individual waiver links separate from the existing global waiver toggle.

The existing browser-tab payment reference also lasts 24 hours, but only remembers a payment for status recovery. It does not authorize a waiver.

## SMS delivery

Support both:

- **Saved client:** search/select the client and review their saved phone number.
- **Manual recipient:** enter a name and phone number without creating a client.

Show the destination number and message preview before sending. Keep **Copy link** available so SMS is optional.

Example message:

> Hi Chris, you can make your payment here with the processing fee waived: [link]. This link expires in 24 hours. - MohaveDeals

Reuse the existing SMS provider, delivery logging, phone-number validation, and applicable consent/opt-out checks where supported. Failed SMS delivery must not consume the link; allow copying it or retrying delivery.

Inspect the current SMS implementation before confirming reuse, especially for recipients who are not saved clients.

## Recipient identity and forwarding

The earlier suggestion required the payer's email. With SMS delivery added, the email requirement remains to be decided.

Signing prevents modification or forgery, but does not prevent forwarding. Decide whether anyone holding the link may use it, or whether payment must match an intended email address. Matching a typed email alone does not verify identity.

## Existing foundations and likely additions

Reuse the public payment form, server-side fee calculation, global fee-waiver support, duplicate-submission protection, payment reconciliation, receipts, refund handling, client search, and SMS infrastructure where suitable.

Likely additions: a small admin generation form, persisted waiver-link records, server-side validation/redemption, and optional SMS delivery. Keep ordinary client payment processing unchanged.

## Decisions before implementation

- Generator placement.
- Whether email is required, optional, or locked to the intended payer.
- Whether optional fixed amounts belong in the first version.
- Approval of the 24-hour expiry and one-successful-payment limit.
- Whether administrators need a revoke-link action.
- SMS eligibility and consent handling for manually entered numbers.
- Clear handling of expired or revoked links; never silently switch to charging a fee.

## Recommended testing

- Valid links waive fees; ordinary payments retain configured fees.
- Altered, expired, revoked, and consumed links cannot authorize waivers.
- Fixed amounts cannot be changed through browser requests.
- Duplicate/concurrent submissions cannot produce multiple successful payments.
- Declines permit retry; uncertain results require reconciliation.
- Refunds do not make consumed links reusable.
- Saved-client and manual SMS delivery use the intended recipient and link.
- SMS failures preserve the link and are logged for retry.
- Public pages and messages do not expose the private subdomain.
- Existing payment, receipt, allocation, and refund tests continue passing.

## Alternative considered

A name suffix such as ** WF** (space followed by WF) could trigger a waiver, but anyone discovering it could use it. It also mixes a payment instruction into the payer's name. The signed-link proposal provides an explicit, auditable admin-authorized exception instead.

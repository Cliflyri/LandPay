# Autopay Proposal

Status: Proposed; not implemented.

## Purpose

Allow clients to save a card with Square and optionally authorize automatic payment of monthly LandPay invoices on their due dates. LandPay continues generating invoices and posting and allocating payments.

## Enrollment

- Autopay is optional and enabled per payment plan.
- Saving a card and authorizing autopay are separate choices.
- Clients enter card details through Square's secure payment form.
- Square stores the card. LandPay keeps Square customer/card references and display details such as brand and last four digits, never full card numbers or CVV.
- Record explicit client authorization, accepted terms, and acceptance time.
- Show the saved card, autopay status, and next scheduled charge.
- Clients can replace their card or disable autopay.
- Existing overdue invoices are excluded from initial enrollment.

## Monthly invoice flow

1. Generate the invoice using the existing billing process.
2. Notify the client of the invoice and scheduled autopay date.
3. On the due date, recheck enrollment, plan billing status, invoice status, remaining balance, pending payments, and payment-notice holds.
4. Charge the invoice's remaining balance, with any applicable processing fee disclosed under the authorization.
5. Post and allocate successful payments using the existing payment flow.
6. Send the client a receipt and create the existing admin payment notice with the linked plan number.

Respect closed or paused plans and their billing rules before charging.

## Manual payment before the due date

Immediately before charging:

- Paid in full manually: skip autopay.
- Partially paid manually: charge only the remaining balance.
- Manual payment still processing: defer autopay until its outcome is confirmed.

Manual payment and autopay must coordinate to prevent simultaneous duplicate charges. Paying early affects that invoice only; autopay stays enabled for future monthly invoices.

## Zelle payment notices

A notice of intent to pay by Zelle does not confirm receipt. It places an autopay hold on the associated invoice.

- A notice submitted before the scheduled charge holds that invoice's autopay.
- Show the client: "Autopay is on hold while your Zelle payment awaits confirmation."
- Notify the admin through the existing payment-notice process.
- The admin confirms actual receipt and posts the payment through the existing flow.
- If the confirmed payment covers the invoice, skip autopay.
- If payment is partial or never arrives, leave the remaining balance outstanding and notify the admin for follow-up.
- Do not automatically charge the card when the hold expires or the notice is rejected.
- Notify the client first and require an explicit decision to reschedule the card payment.

The hold affects only the associated invoice. Future monthly autopay remains enabled. A notice or hold does not mark an invoice paid.

## Failed card payments

- Leave the invoice unpaid.
- Notify the client and admin.
- Provide a link to pay manually or update the card.
- No automatic failed-payment retries in the initial version.

## Duplicate-charge prevention

- Coordinate manual payments and autopay against the same outstanding balance.
- Recheck balances and holds immediately before a charge.
- Use stable Square idempotency keys for retries of the same attempt.
- Track pending, successful, failed, and uncertain attempts.
- Reconcile uncertain Square responses before attempting another charge.
- Prevent repeated scheduled jobs or duplicate webhooks from duplicating charges or payment records.
- If a Zelle notice arrives after a charge has started, show the actual payment state rather than promising that the charge was stopped.

## Initial scope

Square saved cards, per-plan enrollment, due-date charging, manual-payment coordination, invoice-specific Zelle holds, client controls, receipts, and admin notices.

Exclude automatic failed-payment retries and automatic catch-up charges for overdue invoices.

## Details to finalize before implementation

- Authorization wording and processing-fee presentation.
- Zelle follow-up timing and who explicitly authorizes rescheduling a held charge.
- Scheduling after a pending manual payment resolves.
- Behavior when a shared saved card is removed or becomes unusable.
- Whether other offline payment notices should use the same hold behavior.

## Verification scenarios

- A normal monthly invoice is charged once on its due date.
- Full manual payment prevents autopay.
- Partial manual payment reduces the charge to the remaining balance.
- Pending manual payment defers autopay.
- A Zelle notice holds only the associated invoice.
- Confirmed full Zelle payment prevents autopay.
- Partial, missing, or rejected Zelle payment does not trigger an unexpected card charge.
- Future invoices remain enrolled after early payment or an invoice-specific hold.
- Disabled autopay and ineligible plan billing states prevent charging.
- Failed charges notify both parties without automatic retries.
- Concurrent payments, repeated jobs, timeouts, and duplicate webhooks do not duplicate charges or postings.

## Square references

- Cards on file: https://developer.squareup.com/docs/cards-api/walkthrough-seller-card
- Secure card storage: https://developer.squareup.com/docs/web-payments/charge-and-store-cards

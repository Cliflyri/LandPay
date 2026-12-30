# Tithing: manual recognition of unallocated general payments

Status: Proposed; not implemented. This README documents the requested addition only.

## Purpose

Allow an administrator to include some or all of an unallocated, confirmed general/public payment in the Tithing Ledger when those funds will not subsequently be allocated to a client plan in LandPay.

Today, general/public receipts do not accrue tithe until qualifying amounts enter plan accounting. Processing fees and property taxes are excluded, and future-invoice credit accrues only when used for eligible invoice items. This proposal retains that existing behavior and adds a manual option for funds that will remain outside plan allocation.

## Pending classification

Add a separate Pending classification section to the Tithing Ledger. Show the payment date, payer, purpose, original base amount, remaining unallocated funds, manually recognized amount, and remaining pending-classification amount. Link each row to its public-payment details.

Processing fees are never included in these amounts. Pending amounts do not increase tithe due.

In the ordinary allocation workflow, partial allocation reduces the pending amount; full allocation removes the row. Canceling an allocation restores its funds to pending classification. For display purposes, subtract active manual recognition from the unallocated base amount, with a minimum of zero. This display calculation is not protection against later double counting.

Show confirmed received payments only as actionable. Payments under refund review or already refunded must not offer new manual recognition. Keep their existing manual-entry history available.

## Administrator action

Offer Include unallocated funds in tithing beside a pending receipt, also accessible from its public-payment details.

1. Show the payment reference, payer, purpose, and remaining pending-classification amount.
2. Let the administrator enter a qualifying income amount, defaulting to that remaining amount. Clearly label this as income, not the tithe amount.
3. Show the resulting 10% tithe accrual, rounded using the existing integer-cent convention.
4. Allow an optional explanatory note.
5. Require the warning acknowledgment below, then save a manual source entry linked to the public payment.

Example: manually including $400 of qualifying income creates $40 of tithe accrued. It does not charge $40 or record $40 as already given.

This action recognizes income for tithing only. It does not allocate funds to a plan, change the public payment's available plan-allocation balance, contact Square, refund money, or send a payment receipt. Actual giving continues through the existing Record Tithe action and Tithe recordings history.

## Required warning and confirmation

Display this prominently before confirmation:

> Do not manually enter this amount if you will allocate these funds to a client plan in LandPay in the future. Plan allocation, or later use of future-invoice credit, may include the same income in tithing again. LandPay will not automatically detect, deduct, or prevent that duplicate accrual. You are responsible for avoiding double counting. Exclude processing fees, property-tax funds, and other nonqualifying amounts.

Require a checkbox:

> I confirm that the amount entered will not be allocated to a plan in LandPay. I understand that I am responsible for correcting the tithing ledger if these funds are later allocated.

Button label: Include income in tithing.

For a partially allocated receipt, this acknowledgment concerns only the manually entered portion, not amounts already allocated.

## Administrator responsibility; no cross-workflow duplicate safeguards

As requested, do not add automatic duplicate-recognition tracking through plan allocations or future-credit use. Do not change the existing plan-based accrual calculations, offset later accruals, or block future allocation because an amount was manually included.

The administrator assumes responsibility for not subsequently allocating manually recognized funds. If that happens, the administrator must review and reconcile any duplicated accrual; the application must not imply it has prevented it.

Show a persistent informational warning on the public-payment details and allocation preview when manual entries exist:

> $X from this payment was manually included in tithing. Allocating those same funds may count the income again. Review the linked manual entries before proceeding.

This warning does not block allocation.

Basic form integrity remains separate from cross-workflow duplicate accounting: require administrator authentication, a positive amount within the current pending balance, explicit confirmation, and a unique submission reference so a double-click or replay does not create the same manual entry twice. Recheck the pending amount when saving. These controls do not protect against a later plan allocation counting the same income again.

## Ledger and audit history

Keep manual recognition separate from plan financial transactions; do not fabricate a plan payment to make the receipt appear in tithing.

Record the public-payment reference, recognized income amount, calculated tithe, administrator, entry timestamp, original receipt date, optional note, and warning acknowledgment. Clearly label the ledger source General payment - manually included and link to the original receipt.

Reduce pending classification by the recognized income amount without reducing funds available to allocate to a plan. Include the manual accrual in the existing outstanding tithe calculation and normal oldest-first recording process. Preserve the current tracking-start rules: do not silently import all historical public receipts as new tithe due.

## Corrections and refunds

Provide an administrator-only review/correction path with a required reason. Preserve original manual entries and recorded giving; do not silently delete or rewrite history. Use the existing reversal-review principle of removing unpaid accrual while preserving prior tithe recordings. If a tithe was already recorded against an amount later allocated or refunded, flag that for administrator reconciliation rather than automatically reallocating or undoing the giving.

Actual refunds of manually recognized receipts should flag the affected manual entries for review through the existing LandPay refund flow. External refund/dispute detection remains a separate deferred feature; those events require manual administrator reconciliation unless that feature is added later.

## Lean implementation boundary

Reuse the existing public-payment details, remaining-balance calculation, admin authorization, and tithing recording/review flow. Add only the pending section, manual recognition action and source records, warning displays, and integration into tithing totals/history.

Do not add receipt-based automatic recognition, batch allocation, future-credit provenance tracking, automatic offsets for subsequent plan allocation, or automatic matching of payer identity.

## Acceptance checks

- A confirmed unallocated receipt appears as pending without increasing tithe due.
- Partial and full plan allocations reduce/remove pending amounts as appropriate.
- Manual recognition creates the expected accrual and audit link without a processor request or plan-balance change.
- Processing fees are excluded; the administrator explicitly confirms the qualifying amount.
- Repeated submission of one confirmed action creates one manual entry.
- Manual recognition reduces pending classification but does not reduce plan-allocation availability.
- The public-payment and allocation pages display the manual-recognition warning.
- Later allocation remains possible and retains existing accrual behavior; no automatic duplicate offset is promised.
- Corrections/refund reviews preserve recorded giving and historical audit records.

No application changes are authorized by creating this document. Implementation requires a separate instruction.

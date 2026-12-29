# Public payment allocation

An administrator can apply a positive portion of a received public payment to one active or paused client plan at a time. The details page shows application history and remaining base funds; processing fees are never available to allocate. Change the amount and update the preview, confirm, then repeat for another plan.

Applications use the normal plan allocation order and optional principal/future-credit treatment. They preserve the original recorded payment date, do not charge the card, and send no new notification. Each submission has a unique key. The public-payment row is locked before checking available funds and posting.

## Cancel allocation

An authenticated administrator can cancel one application with a reason and confirmation. The ledger reversal and restored available funds are atomic. No Square request is made, and other allocations are unchanged. Repeated cancellation is harmless; replaying the original application request does not reinstate it. A fresh preview is required to reapply funds.

If the application created credit that is no longer available, cancellation is blocked with an explanation. Reconcile used or transferred credit first; the application is not partially canceled.

The processing fee is posted with the first application. If that application is canceled, its fee is retained in a linked fee-only accounting entry on the original plan, with no principal, invoice, or credit effects. Subsequent applications do not collect or record it again. Reporting excludes reversed entries, retaining one active fee. The original public charge is unchanged.

## Refunds and compatibility

Full refunds initiated through LandPay reverse every active application and retained fee entry once when Square accepts the refund. The existing reconciliation worker retries accounting failures without sending another refund. Failed/uncertain refunds retain their existing review behavior. External refunds/disputes, partial refunds, and automatic correction of consumed credit are outside this change.

Migration `2026_12_29_120000_create_public_payment_applications.php` adds application history and backfills existing linked payments and reversal status without changing ledger balances. The original parent payment link remains for historical integrations. Run the migration as part of deployment before serving the updated application. Do not roll back the application-history table after recording split payments.

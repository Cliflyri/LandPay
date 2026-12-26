# Admin tithing ledger

Open **Admin Actions > Tithing > Start tracking** to activate tracking. Activation saves the current timestamp and a one-time historical estimate, with zero outstanding. It is deliberately not activated during deployment.

## Rules
- Accrue 10% of collected payment allocations, including principal, monthly service fees and other collected fees.
- Exclude processing fees (including Square invoice fees), property taxes (including legacy tax descriptions), and unapplied client credit.
- Credit accrues only when applied to qualifying invoice items; purchase-balance effects are not counted a second time.
- Snapshot each source transaction once. New backdated receipts are included in the tracking period; existing historical snapshots remain fixed.
- Round half up to cents per source transaction.
- Recordings consume the oldest outstanding entries first. Excess is saved as additional giving, clears the balance, and never offsets future income.
- A positive outstanding balance triggers a dashboard notice after seven days. A partial recording restarts that interval. After clearing the balance, the next receipt starts a new interval.
- Reversed sources require admin review before another recording. Review removes only their unrecorded accrual, preserving previous giving. Original accrued totals and the historical estimate remain fixed; reviewed reversals are labeled in the ledger.
- Recording amounts and allocations are saved separately, including administrator, timestamp, note and balance before/after. Duplicate submission keys are ignored. Database transactions and the singleton tracking lock serialize recording and reconciliation.

## Deployment
Run the normal migration step to create the four tithe tables. The feature does not alter payment records. After migration, start tracking from the admin page when ready.

## Focused verification
    php artisan test --compact tests/Feature/Admin/TithingTest.php

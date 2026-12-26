# Completed Sales by Year

Reports > Completed Sales by Year defaults to the current year. A new Admin Reminder destination links to this report without fixing a year.

## Eligibility
- A non-reversed payment or credit application must take a previously positive purchase balance to zero or below.
- Final payoff date comes from the payment's received date, or the posting date for applied credit. Later tax/fee payments do not move a sale.
- Closing paperwork need not be complete. Closed historical plans are evaluated too.
- Adjustments, opening credits, and write-offs that alone clear the balance require review. Draft and terminated plans are not automatically completed sales.
- Existing plan/client report exclusions still apply.

## Reporting decisions
Adjust completion date is available in the report and on the plan page:
- Automatic restores payment-based reporting.
- Manual assigns an Effective Sale Completion Date.
- Deferred keeps the plan in the all-years deferred list, outside the completed count.
- Not a completed sale excludes it from completed counts and exports; it remains accessible in the report for restoring automatic reporting.

Every change requires a reason and is retained in audit_logs with administrator and timestamp. Payment history and closing workflow are unchanged. A later financial change that reopens a manually dated plan's balance sends it to review; admin can explicitly reaffirm a date with a reason.

The selected year filters completed sales only. Deferred and review sections cover all years. CSV and print include the full completed, deferred, and review lists; exclusions are not exported or printed.

## Deployment
Run the normal database migration step. No activation or historical data import is necessary.

## Verification
    php artisan test --compact tests/Feature/Admin/CompletedSalesTest.php

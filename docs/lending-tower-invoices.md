# Lending Tower process-month invoices

Lending Tower issues one invoice to Liberty Debt Relief with separate LDR and Progress Law lines. Each line is 7% of the program's total enrolled debt (`TblEnrollment.Debt_Amount`). Include enrollments with `First_Payment_Date` in the selected Pacific calendar month and a non-null `First_Payment_Cleared_Date` when the invoice runs. Both line fees are rounded to cents before they are summed.

The payment sync can keep an earlier returned attempt in `First_Payment_Date`. The clearance is the eligibility check, including clearance in a later calendar month. There is no carryover or lookback deduction. The invoice date is the first day after the billing month in Pacific time.

`--month` selects the process month. For example, `--month=2026-10` produces the November 1 invoice. In cmd-runner, set the existing automation to **Specific dates**, day **6**, with its Pacific run time after the first-payment sync finishes. Keep the scheduled command as `reports:generate-lending-tower-invoices` so it picks the previous month. The Excel backup shows both dates and the program for each enrollment.

Send one private review email per month to `oduai@libertydebtrelief.com` using the configured invoice sender.

```sh
php artisan reports:generate-lending-tower-invoices --month=2026-10 --reissue --dry-run --send-to-me
php artisan reports:generate-lending-tower-invoices --month=2026-11 --reissue --dry-run --send-to-me
```

Use `--dry-run` by itself to check totals, or `--save=storage/app/lt-review` without `--dry-run` to save the files locally.

Run the October replacement with `LENDING_TOWER_INVOICES_LIVE=true` and the sender mailbox configured. It goes to the Lending Tower Invoice - LDR recipients in `TblReports`. The recurring automation handles November on December 6.

```sh
php artisan reports:generate-lending-tower-invoices --month=2026-10 --reissue
```

The review and live emails for `--reissue` use the standard invoice wording and attach the invoice PDF and its Excel backup. A completed reissue is skipped on retry. If delivery is uncertain, verify with the mailbox before recovering the recorded attempt.

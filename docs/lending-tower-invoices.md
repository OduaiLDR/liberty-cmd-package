# Lending Tower cleared-month invoices

Lending Tower issues one invoice to Liberty Debt Relief with separate LDR and Progress Law lines. Each line is 7% of the program's total enrolled debt (`TblEnrollment.Debt_Amount`) for enrollments whose first payment cleared during the selected calendar month. Both line fees are rounded to cents before they are summed.

The first-payment due date and cancellation date do not change the billing month or eligibility. Clearances are included from the first day of the selected month up to, but excluding, the first day of the next month. There is no carryover or lookback deduction. The invoice is dated the first day after the billing month in Pacific time.

`--month` selects the clearing month. For example, `--month=2026-10` produces the November 1 invoice and `--month=2026-11` produces the December 1 invoice. `--company=all` and `--company=LDR` both generate the combined invoice and a backup with a Program column.

Send one private review email per month to `oduai@libertydebtrelief.com` using the configured invoice sender.

```sh
php artisan reports:generate-lending-tower-invoices --month=2026-10 --reissue --dry-run --send-to-me
php artisan reports:generate-lending-tower-invoices --month=2026-11 --reissue --dry-run --send-to-me
```

Use `--dry-run` by itself to check totals, or `--save=storage/app/lt-review` without `--dry-run` to save the files locally.

After reviewing the previews, run one live command per month with `LENDING_TOWER_INVOICES_LIVE=true` and the sender mailbox configured. Each command sends a separate email to the Lending Tower Invoice - LDR recipients in `TblReports`.

```sh
php artisan reports:generate-lending-tower-invoices --month=2026-10 --reissue
php artisan reports:generate-lending-tower-invoices --month=2026-11 --reissue
```

The review and live emails for `--reissue` use the standard invoice wording and attach the invoice PDF only. The backup workbook is available through `--save` and in the live archive. A completed reissue is skipped on retry. If delivery is uncertain, verify with the mailbox before recovering the recorded attempt.

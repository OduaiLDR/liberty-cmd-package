# Lending Tower cleared-month invoices

Lending Tower issues one invoice to Liberty Debt Relief with separate LDR and Progress Law lines. Each line is 7% of the program's total debt basis for enrollments whose first payment cleared during the selected calendar month. The basis uses sold debt when available, with enrolled debt as the fallback. Both line fees are rounded to cents before they are summed.

The first-payment due date and cancellation date do not change the billing month or eligibility. Clearances are included from the first day of the selected month up to, but excluding, the first day of the next month. There is no carryover or lookback deduction. The invoice is dated the first day after the billing month in Pacific time.

`--month` selects the clearing month. For example, `--month=2026-10` produces the November 1 invoice and `--month=2026-11` produces the December 1 invoice. `--company=all` and `--company=LDR` both generate the combined invoice and a backup with a Program column.

```sh
php artisan reports:generate-lending-tower-invoices --month=2026-10 --reissue --save=storage/app/lt-review
php artisan reports:generate-lending-tower-invoices --month=2026-10 --reissue
php artisan reports:generate-lending-tower-invoices --month=2026-11 --reissue
```

The first command saves files. The other two issue replacements to the configured Lending Tower Invoice - LDR recipients in `TblReports` when `LENDING_TOWER_INVOICES_LIVE=true` and the sender mailbox is available. Use `--dry-run` to check totals without creating files. Reissues are archived separately from earlier invoice versions. A completed reissue is skipped on retry. If delivery is uncertain, verify with the mailbox before recovering the recorded attempt.

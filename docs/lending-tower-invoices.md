# Lending Tower cleared-month invoices

Lending Tower issues one invoice to Liberty Debt Relief and one to Progress Law. Each company pays 7% of the total debt basis for its enrollments whose first payment cleared during the selected calendar month. The basis uses sold debt when available, with enrolled debt as the fallback. The fee is rounded once per company.

The first-payment due date and cancellation date do not change the billing month or eligibility. Clearances are included from the first day of the selected month up to, but excluding, the first day of the next month. There is no carryover or lookback deduction. The invoice is dated the first day after the billing month in Pacific time.

`--month` selects the clearing month. For example, `--month=2026-10` produces November 1 invoices, and `--month=2026-11` produces December 1 invoices. `--company=all` is the default. Use `--company=LDR` or `--company=PLAW` to generate just that company's invoice and backup.

```sh
php artisan reports:generate-lending-tower-invoices --month=2026-10 --reissue --save=storage/app/lt-review
php artisan reports:generate-lending-tower-invoices --month=2026-10 --reissue
php artisan reports:generate-lending-tower-invoices --month=2026-11 --reissue
```

The first command saves files. The other two issue replacements to the company's configured recipients in `TblReports` when `LENDING_TOWER_INVOICES_LIVE=true` and the sender mailbox is available. Use `--dry-run` to check totals without creating files. Reissues are archived separately from earlier invoice versions. A completed reissue is skipped on retry. If delivery is uncertain, verify with the mailbox before recovering the recorded attempt.

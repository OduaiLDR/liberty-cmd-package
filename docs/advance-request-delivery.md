# Advance Request delivery

LDR uses MS_TENANT_ID, MS_CLIENT_ID, and MS_CLIENT_SECRET, sending from `ADVANCE_REQUEST_LDR_FROM` (default NGF@libertydebtrelief.com).
Progress Law uses PLAW_MS_TENANT_ID, PLAW_MS_CLIENT_ID, and PLAW_MS_CLIENT_SECRET, sending from `ADVANCE_REQUEST_PLAW_FROM` (default NGF@progresslaw.com).
Private tests use the same company-specific credentials and sender as production, with only oduai@libertydebtrelief.com and no CC/BCC.

`--company=PLAW` or `--company=LDR` limits delivery and PDF generation to that company. For split advances, both companies participate in the allocation calculation and omitting the option sends both. Production recipients remain AdvanceRequest rows in TblReports with the matching company.

For the December 2026 advance, selected by `--advance-month=2026-12` or `--month=2026-12`, the full $1,000,000 is invoiced by LDR. In that period, `--company=all` sends only to the LDR report recipients and an explicit `--company=PLAW` is rejected.

```sh
php artisan Generate:advance-request --month=2026-09 --company=PLAW --send-to-me
php artisan Generate:advance-request --month=2026-09 --company=PLAW
```

The second command sends live. Do not rerun both companies after a partial success: this command does not suppress duplicate sends. A retry recalculates data and the next tranche; compare the private test amount and tranche with the failed run before sending.

Sender overrides select the mailbox within the already configured tenant; they do not change the credential prefix. LT invoices continue to use LENDING_TOWER_INVOICE_FROM.

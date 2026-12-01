# Advance Request delivery

Advance requests generate one $1,000,000 invoice from LDR for the selected month. The command looks up the next tranche in `TblDebtTrancheSales`. `--company=LDR` and `--company=all` both select LDR.

The command uses `MS_TENANT_ID`, `MS_CLIENT_ID`, and `MS_CLIENT_SECRET` and sends from `ADVANCE_REQUEST_LDR_FROM` (default `NGF@libertydebtrelief.com`). Live sends use the `AdvanceRequest` row for LDR in `TblReports`. `--send-to-me` uses the same sender and sends only to `oduai@libertydebtrelief.com`.

```sh
php artisan Generate:advance-request --advance-month=2026-12 --dry-run
php artisan Generate:advance-request --advance-month=2026-12
```

The second command sends live. Check delivery before retrying a failed run because the command can send a duplicate and looks up the tranche again.

Sender overrides select the mailbox within the already configured tenant; they do not change the credential prefix. LT invoices continue to use LENDING_TOWER_INVOICE_FROM.

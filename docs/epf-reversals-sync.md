# Daily LDR EPF reversal sync

Run the command on a runner configured for LDR Snowflake and Azure CommissionDatabase.

```sh
php artisan sync:epf-reversals --dry-run
php artisan sync:epf-reversals
```

The command reads cleared Snowflake transactions with `TRANS_TYPE = 'T'` and a memo containing `Earned Fee`. It syncs those rows to `dbo.TblEPFReversals` with source `DP_LDR`. The table must already exist. The first live run adds the Snowflake transaction ID and links existing rows by their exact values. Later runs update by source and transaction ID, preserving the Azure primary key. A row missing from the source is retained and counted in the output.

To run daily, set `EPF_REVERSALS_DAILY_ENABLED=true` on the designated Laravel scheduler host and refresh its configuration cache. The package schedules the command at 4:00 a.m. Pacific. Use this schedule or a daily cmd-runner automation for the same command.

# AUTO_COURSE progress

| Milestone | Status | Date |
|---|---|---|
| 0 Technical audit + architecture | Approved by owner | 2026-11-26 |
| Prerequisites | Done: Git (module + both build copies + live snapshots), verified DB dumps, isolated staging DBs + local staging sites, test DB + PHPUnit harness. Drive upload route: owner will move folders to a Workspace Shared Drive (robot uploads directly); OAuth tool kept as fallback; run bin/drive-check.php after the move | 2026-11-26 |
| 1 Foundation | Ready to start on branch `milestone-1-foundation` | |
| 2–6 | Not started | |

No live code, live database data, live crontab or Apache config was changed. Additive only: new MySQL databases/users
(auto_stg_sfa, auto_stg_da, auto_test), Composer at /usr/local/bin/composer, two local PHP dev servers on 127.0.0.1.

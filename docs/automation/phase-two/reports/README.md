# Staff decision lists (28 Nov 2026) — read-only exports; nothing has been changed

Open the `.tsv` files in Excel or Google Sheets (tab-separated).

| File | What it is | Decision for staff (L3) |
|---|---|---|
| `SFA-duplicate-slugs.tsv` (1,127 rows, 525 groups), `DA-duplicate-slugs.tsv` (618 rows, 303 groups) | Published courses that share one web address. Only the **oldest** course of each group is reachable at `/course/{slug}` (checked on 6 groups); the others can never be opened. Columns show area, dates created/modified, future dates and applications. | Per group: keep one (usually the reachable one); unpublish or merge the others, or give them a different title/slug. Unreachable courses with applications need a look first. |
| `SFA-near-duplicates.tsv` (579 pairs), `DA-near-duplicates.tsv` (1,022 pairs) | Pairs of courses in the **same area** whose titles mean almost the same (AI title similarity ≥ 0.95), e.g. "IFRS Training" / "IFRS Masterclass Training Course". `same_title_words = yes` means the titles differ only by "Training Course" / "Masterclass". | Merge (keep the stronger page, 301 the other) or make them clearly different (level, audience, sector). Best decided with Search Console data, once access is granted. |

These lists are evidence for decisions, not automatic actions: Phase Two's policy makes course merges, redirects and unpublishing **administrator-approved only**.

# Duplicate check by meaning (title embeddings) — 2026-11-28

The owner asked: "Switch on embeddings for duplicate matching". Release `release-2026-11-28` (branch `embeddings`) is live on both sites.

## What it does
- **Layer 5 of the duplicate check:** besides the word layers (exact title, slug, same words, fuzzy words), each new title is compared *by meaning* with:
  - every course of the same area;
  - the word-match candidates in other areas;
  - the brand's own recommendations.
- **Only titles go to the AI** (OpenAI `text-embedding-3-small`, 512 dimensions), with generic words such as "Training Course" removed. No course text, customer or registration data is sent.
- **Every call is budgeted and logged** like other AI calls (task `auto_course.embed`) and appears on the AI costs page.
- **Meaning alone never blocks a title.** It can raise it to **possible duplicate**, for a person to judge; its score is capped just below "duplicate". A rejected recommendation that matches only by meaning does not count as "previously rejected".
- **If the AI is unavailable** (budget, network), the word layers still decide and the result says `meaning: unavailable`.
- **Nightly:** `automation:index` (00:15 / 00:20 UTC) sends only new or renamed titles. Vectors of removed courses are dropped; courses themselves are only read.

## Calibration (DA staging, real AI, 49,694 titles for $0.0047)
| Case | Cosine | Words-only verdict |
|---|---|---|
| Reworded "Enterprise Architecture to Support Digital Transformation" | 0.979 | possible |
| "Climate Risk Stress Testing for Banks" vs "Climate Stress Testing for Banks" | 0.943 | — |
| "Nature-Based Solutions for Urban Flood Resilience" vs "… for Urban Resilience" | 0.908 | — |
| Other rewordings of real courses | 0.78–0.85 | mostly related |
| Rewordings sharing almost no words ("Getting Ready for an FATF Peer Review") | 0.72–0.74 | none |
| Genuinely new ideas (beekeeping, aquaponics, quantum readiness, crypto supervision) | 0.60–0.67 | none / related |
| An existing course vs its nearest other course in the same area | median 0.88 (p10 0.80, p90 0.93) | — |

**Levels chosen** (setting `auto_course.embeddings.thresholds`):
- **related = 0.80**: shown to staff as a close course.
- **possible = 0.88**: possible duplicate.

**Honest limit:** rewordings that share almost no words score 0.72–0.74. That is the same range as some genuinely new ideas, so a lower level would flood staff with warnings. The layer therefore adds most for close rewordings (0.85+), not for completely different wording. Many existing DA courses are themselves near-duplicates of each other (median 0.88), which is why the levels sit high.

## Switching off / undo
- **Instant:** Settings → Recommendations → "Duplicate check by meaning" off, or `automation:setting set auto_course.embeddings false`. Checks return to words only, and no AI calls are made.
- **Code:** point `/opt/datacrest-automation/current` back to `releases/2026-11-27d`. The extra table is simply ignored.
- **Table:** `automation:uninstall --steps 1 --yes` drops `course_title_embeddings` only (never `migrate:rollback`).

## Checks
- `automation:index --check "<title>" --area <id>` shows the verdict, `meaning on/off/unavailable` and every match with its layer.
- Tests: `EmbeddingsTest` (5), plus provider parsing and migration/uninstall. Full suite: 154 tests passing.

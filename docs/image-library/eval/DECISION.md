# Decision: can any method list Commons pictures without a teacher looking first?

**No.** The current rule should not put pictures in front of students unreviewed, and no method tested clears the bar for auto-listing.
One method, the vision judge, is clearly worth using as a pre-filter in front of the teachers.

## The numbers (held-out half: 25 topics, 147 topic-picture pairs)

| | Current rule | Vision judge + OCR | Textbook-caption match |
|---|---|---|---|
| Listed | 72 | 39 | 61 |
| Usable among listed (precision) | **26%** (CI 18-38%) | **77%** (CI 62-87%) | 39% (CI 28-52%) |
| Usable pictures found (recall) | 59% | 94% | 75% |
| On pictures without labels only | 26% (11/42) | 71% (15/21, CI 50-86%) | 28% (10/36) |
| Same on the dev half (checks for over-tuning) | 27% | 80% | 35% |

- **Usable** = both graders gave 2 or 3. The finding does not depend on strictness: the rule scores 26% under that, 29% if either grader's 2 or 3 counts.
- **The rule, per topic:** precision@3 is 28%. 16 of 25 topics (64%) had at least one usable pick (46% on the dev half). Only 8% had a teach-ready (3) pick.
- **Why topics missed** (held-out, 9 of 25): the rule picked wrong pictures (7), or a usable picture existed and the rule rejected it (2). The graders' reasons for unusable picks: adjacent-only 66, not a teaching picture 42, wrong concept 29, wrong region 25, label missing 18, too advanced 17, cluttered 17, label in another language 11. A genuinely wrong label was flagged on only 2.
- **By subject** (small samples): Geography 58%, Health & PE 39%, Science 27%, Hindi 22-33%, Maths 15%, Economics 8%, Social Science 0 of 6. **By kind:** diagrams 38%, photographs 24%, charts 14%, **maps 0 of 7**.

## What each method earned

- **Current rule:** fails. About three in four of its picks are unusable, and it also threw away good ones (a clear SOHCAHTOA triangle for *Trigonometric Ratios*).
- **Vision judge:** beats the rule by the pre-agreed test (precision +51 points, recall +35). It would halve what teachers review (39 listed instead of 72) while keeping 94% of the usable pictures. **It may not auto-list:** its false-accept rate on label-free pictures is about 29%, with an upper bound of 50%. The bar was 10%.
- **Textbook-caption matching:** meets the letter of the test overall (39% vs 26%) but not on the pictures that could ever auto-list (28% vs 26%). Its evidence was thin: only **12 of 310 pairs (4%)** had an NCERT figure caption. Only Science has any, in 2 of 13 chapters. What it scored was mostly concept-definition word overlap.
- **The OCR label check, as built, does not work:** it flags 53 of 58 unusable labelled pictures but also rejects 10 of 11 usable ones.
- **Commons `depicts` tags (exploratory):** 34% of pictures carry one. Where present, a tag naming something in the topic is right 48% of the time (15/31). Too weak to use alone.

## Licence audit (50 of the 71 pictures harvested so far, against each file's own page and history)

29 pass, 21 watch, **0 fail**. But **none of the 50 has had its licence reviewed by a Commons reviewer.** 23 rest on the uploader's own-work claim, 20 name an external source that nobody has confirmed, 7 on a public-domain rationale. One has a genuine history flag (*Ironbridge - Looking up*, a 2018 deletion-nomination edit). So no wrong licence was found, and no licence was independently confirmed.

## What it would take to auto-list anything

1. **Two real teachers grade the same 310 pairs.** The sheet is ready (`image-library-eval-for-teachers/`, about an hour each). Everything here rests on AI graders.
2. A judge running through a real provider, then **re-measured on a fresh, unseen set**, not this one.
3. A false-accept upper bound of 10% or less, which needs at least about 35 consecutive error-free listings. At the observed 29% error that is out of reach, so the judge must improve first or be limited to a narrower class of picture.

Labelled diagrams, charts, maps and circuits stay human-reviewed whatever any score says.

## Recommendation

Keep the bulk harvest **paused** (24 of 332 topics done). Resuming under the current rule would add about three wrong pictures for every good one. Use the vision judge as a pre-filter once a provider key exists. Fix the rule's main failures (adjacent topics, non-teaching pictures, wrong region), and get the two teacher gradings before trusting any of this.

## Addendum, 2026-12-02: the production check, and what stopped its measurement

The owner dropped the real-teacher grading and accepted the AI-graded evaluation above. The vision judge was then built as the
production picture check (`app/Services/ImageLibrary/Review/`, AI module `image_library_review`, prompt `pj-1`: the rubric above,
the same inputs the evaluated judge had, no title). It was meant to be re-measured on all 310 pairs through the real provider, which
is a different model family from the graders and so also tests the "same family" limit below.

That re-measurement **did not happen**. The platform's shared Gemini key is on Google's free tier with a per-day, per-model quota
(`GenerateRequestsPerDayPerProjectPerModel-FreeTier`) and live traffic had already used most of it. Nine of the 310 pairs were answered
before every worker was refused; that is far too few to say anything about accuracy, and **no number from it is reported here**.
The runner and the scorer are ready (`tools/judge_provider.php`, `tools/compare_judge.php`); the scorer also reports the deployed shape
(the word rule proposes, the check filters) which the first evaluation did not. They need a billing-enabled key saved for the module,
then about 310 calls.

Two side findings, for whoever owns the AI settings: the catalogue's first Gemini entry, `gemini-flash-latest` (ceiling 1466), is
what any pool-resolved module declaring a smaller `min_output_tokens` is given, and Google answers 404 for it on at least one key
("models/gemini-2.5-flash is no longer available to new users"); it is not in `config('ai.retired_gemini_models')`. The new module
declares 2048 so it resolves like `document_intelligence` does, to `gemini-3-flash-preview`.

## Limits of this evidence

- **Graders:** both graders and the judge are the same family of model. Their agreement (weighted kappa 0.87 between the graders, 0.85 judge-to-grader) overstates what independent humans would show, and the judge will look better here than it would against real teachers.
- **Rubric:** built from the Science syllabus, textbook and board questions. It may be harsh on literature topics: my earlier impression that Hindi pictures were "excellent" was from titles, and the graded pictures do not support it (22-33% usable, 18 picks).
- **Sample:** 53 Std 10 priority-1 topics, one half-split, 32 usable pairs in the held-out half. The intervals are wide. A rare grade 3 (3% of grades) means "teach-ready" is barely measurable.
- **Pool:** pairs were the rule's picks, its narrow rejects and one control per topic, not everything Commons returned. "Nothing usable exists" and "we missed it" cannot be told apart.
- **One grader** zoomed into a picture to read axis labels. It is looking harder, not breaking the rule.

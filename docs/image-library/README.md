# Image Library

An in-house library of real, licensed K-12 pictures, stored with descriptions that agents and teachers can search,
so PPT and video generation stop using random web images. It is separate from the Document Library (its own tables,
API, search and storage); the Document Library only hosts an `Images` tab as navigation.

Status (end of 2026-12-02): **the library, its review queue, the Commons harvest, the NCERT figure import, AI review, and bilingual search are built.
109 Std 10 pictures are live (24 Commons + 85 NCERT), all marked `ai_checked`: approved by two AI reviewers who looked at each picture, NOT by a
teacher (the owner has none). 106 were rejected by those reviewers, and 100 newer, unreviewed Commons/NCERT candidates are waiting. Harvesting is
paused by the owner until the next session.** The AI picture check that must sit in front of the
queue is built but cannot run until it has its own paid AI key (see "The picture check").

| Part | Where | State |
|---|---|---|
| Tables (7) | `database/migrations/2026_12_01_10000*` | Applied. Pictures, files, curriculum links, licence ledger, history, usage, topic briefs. |
| Topic keyword list | `image_library_topic_briefs` | 665 Std 10 topics loaded as **drafts**, waiting for teacher review. |
| API | `routes/api.php` (`v1/image-library`), `ImageLibraryController` | Search, upload, edit, review, topics, curriculum pickers. Staff only. |
| Licence gate, ingest, review, search | `app/Services/ImageLibrary/` | Every picture enters through `ImageIngestService`. |
| Frontend | `lms_k12`: `app/documents/_components/image-*.tsx` | An `Images` tab on the Document Library screen (`?tab=images`). |
| Wikimedia Commons harvest | `php artisan image-library:harvest-commons` | Built and running for Std 10 (see "Harvesting" below). |
| Agent tools (MCP) | built | `image_library.search` / `image_library.get` for the deck and video agents. See "The agent tools" below. |
| Deck source | `Integration/LibraryImageSearch.php`, wired in `StudyDeckService::make` | Built, **off by default** (`IMAGE_LIBRARY_USE_IN_DECKS=true` turns it on). Offers approved, deck-allowed, platform pictures to `ImagePlanner` ahead of web results; they still pass the planner's own licence, title and match checks. |
| NCERT figures | `image-library:import-ncert`, `tools/ncert_manifest.py` | **150 figures imported** from the 12 Std 10 chapters whose raw extraction survives (Science ch 12-13, Maths ch 5-12, 14). The other 103 chapters have no surviving raw output; see "NCERT figures". |
| Other sources | not built | NASA, NIAID BioArt, Smithsonian, ESA, StoryWeaver. |
| Picture check | `app/Services/ImageLibrary/Review/` | Built and tested; **blocked on a paid AI key** for the module "Image Library Picture Check". Grades each picture against its topic (0-3) before it is stored. Never approves. |

## The agent tools (MCP)

Two read-only tools on the existing MCP endpoint (`POST /api/mcp`), for the agents that build decks and videos. They are registered in
`App\Providers\McpServiceProvider::TOOLS`, declare `required_permission: image_library.read`, are open to staff and administrators
(never students) and are bound to no module's AI Stack: they are for the deck and video agents, not a school's chat.

| Tool | Arguments | Returns |
|---|---|---|
| `image_library.search` | `query`, `standard_id`, `subject_id`, `chapter_id`, `topic_id`, `concept_id`, `image_type`, `style`, `min_width`, `use` (`deck` default, `video`), `limit` (default 8, max 20) | `results[]`, `count`, `total_matches`, `filters`, `hint`, `how_to_use` |
| `image_library.get` | `image_id` | `picture` (long description, every rendition, source, creator, every topic) and `how_to_use` |

Each hit carries `image_id`, `title`, `alt_text`, `teaches`, `image_type`, `style`, `width`, `height`, `thumbnail_url`, `url` (the 1920px
copy where one exists, else the original), `original_url`, `licence`, `credit`, `credit_required`, `unmodified_only`, `allow_deck`,
`allow_video`, `accuracy_status`, `ai_checked`, `teacher_verified`, `problems` and `matched_topics`.

Rules (each has a test in `tests/Unit/ImageLibraryMcpToolsTest.php`):

- **The school is the token's.** It comes from the verified MCP context. An argument that names a school is listed back under
  `ignored_arguments`, never obeyed.
- **Only listed pictures.** `status = active`, and the platform's pictures plus the caller's own. Checked again in
  `ImageLibraryService::visible()` on every card, so a picture that is not listed or belongs to another school is never shown even if a
  layer below returned it. `get` answers "missing", "not listed" and "another school's" identically.
- **`use=video` leaves out what is deck-only** (CC BY-SA, publisher-textbook). `use=deck` leaves out anything not cleared for decks.
- **Credits are the stored attribution line, never invented.** A picture that needs a credit and has none stored carries
  `credit_text_missing` in `problems`; a picture with no fetchable URL carries `no_fetchable_url`. The agent is told to put `credit` on
  the Credits slide or end-card and not to alter CC BY-SA pictures.
- **URLs are the presenter's** (CDN for public pictures, short-lived signed links for the rest), never built here.
- **An empty result is a normal answer:** `results: []` and a `hint` that says which filter to drop first. A failure is a structured
  `success: false` with an `error.code` (`INVALID_ARGUMENT`, `IMAGE_NOT_FOUND`, `NO_INSTITUTE`, `IMAGE_LIBRARY_UNAVAILABLE`), never a
  stack trace, SQL or host. `limit` is clamped to 1-20.

## Harvesting from Wikimedia Commons

```
php artisan image-library:harvest-commons --standard=43 --dry-run --limit-topics=5   # look first; writes nothing
php artisan image-library:harvest-commons --standard=43 --priority=1                 # the real run
```

One topic at a time, from its topic keyword list. It is safe to stop and run again: a topic that already has enough pictures
costs no request. It waits between requests, sends a contact User-Agent (`IMAGE_FETCH_USER_AGENT`, else the repository URL),
and stops by itself if Wikimedia answers 429/403 five times in a row.

Every picture goes through the same licence gate as an upload and lands as a **candidate** in the platform review queue. Nothing
is shown to schools until a teacher approves it. A teacher's rejection is permanent: a re-run never brings that file back.

What it takes and what it turns away (each rule has a test in `ImageLibraryCommonsMapperTest`):

- **Takes:** JPEG, PNG, WebP, and SVG diagrams. An SVG is never stored; Commons renders it to a PNG and the PNG is kept.
- **Licence:** only CC0, public domain, CC BY, CC BY-SA. A CC BY file must name its creator. Anything Commons marks with a restriction
  (trademark, personality rights, insignia, currency) is skipped.
- **Size:** bitmaps at least 800 px on the long edge and 400 on the short. Many good diagrams are below HD; they are stored tagged
  `below_floor` or `standard`, and a search can ask for `min_width`.
- **Language:** a diagram whose file name ends in a language code is labelled in that language. English and the Indian languages are
  kept (a Gujarati-labelled heart is wanted); Persian, Croatian and the rest are not.
- **Relevance:** a file must carry most of the topic phrase's words, mostly in its title or categories, and at least one distinctive one.
  Several photographs of one series count once per topic.

**Quality, measured.** Matching is by words, not by looking at the picture, and it was tested: see `eval/DECISION.md`. On a held-out
sample **only 26% of the rule's picks were usable**, and no method tested may auto-list. The bulk harvest is **paused** (24 of 332
topics) until the picture check below has its key. (An earlier note here called Hindi literature "excellent"; that came from reading
titles and the graded pictures do not support it.) The evaluation was graded by AI, not teachers; the owner accepted that on
2026-12-02, so real-teacher grading is no longer a gate, but it remains the honest limit of every number in `eval/`.

### NCERT figures

```
python -I docs/image-library/tools/ncert_manifest.py D:/pdf-extraction-keep/backend/output manifest.json   # reads the PDFs; prints the reconciliation
php artisan image-library:import-ncert manifest.json                                                       # dry run
php artisan image-library:import-ncert manifest.json --apply
```

The rights position is the owner's decision, recorded: NCERT's terms prohibit republication, and the owner chose to include the figures
anyway. They enter as the PUBLISHER tier: **deck only, never video**, credit required, private files, `candidate` until a person approves,
and `IMAGE_LIBRARY_INCLUDE_PUBLISHER_TEXTBOOK=false` hides every one without deleting a row.

**Where the data came from.** The raw extractor output (`D:\pdf-extraction-keep\backend\output\<job>\pass_auto\input\auto\`: the figures
with their real captions, and `input_origin.pdf`, the NCERT chapter itself), not `document_extractions.json_content`, which is damaged
(every caption empty, every box a placeholder, every image URL dead). Only jobs the database itself records for a chapter are used
(`tools/ncert_jobs.json`); other folders on D: are other books, and a figure from the wrong class is worse than a missing one.

**Checked against the book.** The PDF's own text layer gives the printed figure numbers, independent of the extractor. 151 of the 161
figures printed in those 12 chapters were recovered, and every recovered number is printed in the book. 149 of 151 are credited to the page
their caption is printed on (the PDF's page is used). Not recovered (not imported): Science 13.4; Maths 6.9, 7.2, 7.4, 7.11, 8.5, 8.10,
12.4, 12.10, 14.3. Statistics has no figures, only table crops, so none were taken. Fig. 14.1 (477x54) was skipped as a strip.

**Limits found by looking at the pictures (a visual sample of 36, not a measurement of all 150):**
- **About 4 in 10 carry the publisher's diagonal "NCERT not to be republished" watermark** across part of the picture. It is NOT removed:
  it is the publisher's rights notice, and stripping it would go beyond what the owner accepted. A reviewer will see it and may reject those.
- **All 150 are below the 1280 px floor** (median long edge about 459 px), tagged `below_floor`; ask for `min_width` to leave them out.
- A few crops include a fragment of neighbouring body text (for example Figs 6.11, 9.7, 12.7).
- **127 of 150 have no alt text**, because a Maths caption is only "Fig. 6.1". They are left empty on purpose so a reviewer must write one
  before approving. 8 are flagged near-duplicates of one another and are hidden from default searches.
- Science figures are linked to standard and subject only (the Science chapter ids are shifted against their topics, so a chapter id
  would link magnetism to "Our Environment"); the chapter title is in their keywords. Maths figures are linked to their chapter.

**Not done: 103 of 115 chapters.** Science ch 1-11, Maths ch 1-4 and every other subject have no surviving raw extraction. Getting them
needs the PDFs (public at ncert.nic.in; the code pattern is in `document_extractions.pdf_url`) re-processed, by re-setting up MinerU
(models were deleted; see `D:\pdf-extraction-keep\RESTORE.txt`) or by clip-rendering with PyMuPDF. That step does not exist yet.

### AI review and approval (no teachers, no paid key)

The owner has no teachers and no paid AI key, and chose to have the pictures reviewed, described and approved by AI. It is done by AI reviewers
who LOOK at each picture (no provider key needed), under rules written down in `tools/AI_REVIEW_INSTRUCTIONS.md` and `AiReviewPolicy`:

```
php docs/image-library/tools/export_review_batches.php <dir>      # copies queued pictures + context into batches
# reviewer A describes and grades each picture; php docs/image-library/tools/make_b_batches.php <dir> builds B's batches
# reviewer B grades the pictures A passed, without seeing A's grade, and checks A's alt text
php artisan image-library:apply-ai-review <dir> [--reconsider] --apply
```

- **A picture is approved only when TWO reviewers both grade it 2 or 3** and neither reports a visible watermark, text bleeding in from the page,
  a possible minor in a photograph, or a brand logo. A rejection by the first reviewer stands. **A map is never approved by AI** (India's boundary vs
  Survey of India cannot be certified from a picture): it is held for a person.
- **Honest labels.** Approved pictures are `ai_checked`, never `teacher_verified`; the history entry has no user and says so; the licence stays
  `unverified`; the screens show an "AI-checked" chip. Every decision is in `<dir>/applied.json`. Undo: the `approved` log entries with no user are exactly these.
- **First run (217 pictures):** 106 approved, 111 rejected (first reviewer grade 1: 77; visible watermark: 48; not a teaching picture: 20; second reviewer
  disagreed: 24 of 130). A random check of 16 approvals found all 16 sound; a check of 12 rejections found 2 wrongly rejected (a drawn silhouette
  flagged as a "minor"), so the rule now applies to photographs only and `--reconsider` re-opened those AI rejections (never a person's).
- **Limits.** The reviewers are the same AI family as each other, so they share blind spots; the earlier evaluation measured a single AI judge letting a wrong
  picture through up to about 1 time in 3. The two-reviewer rule is meant to lower that, and it has not been measured. A teacher can overrule anything.

### Search: English, Hindi and Gujarati

Search is still MariaDB full-text (no Elasticsearch/Meilisearch exists here, MariaDB 10.11 has no vector type, and there is no embedding key), but widened:
- The tokenizer used to split Devanagari and Gujarati words into fragments (vowel signs and the virama are "marks", not letters), so a Hindi query never matched.
  `QueryExpander` keeps words whole, and Hindi/Gujarati words and phrases are matched by substring.
- A query naming a curriculum topic in ANY language is widened with the topic's other names from the briefs, and pictures linked to the topic are boosted
  ("चुंबकीय क्षेत्र" and "ચુંબકીય ક્ષેત્ર" find the same pictures as "magnetic field"). Generic descriptors are deliberately NOT used to widen a query.
- Every approved picture carries its own English, Hindi and Gujarati keywords written during review, and its description in the search text.
- Real semantic search (embeddings) or Elasticsearch needs a server or an AI key: not built. The search sits behind one method, so it can be swapped.

### Hindi and Gujarati keywords

The 665 topic briefs' Hindi and Gujarati terms were checked by an independent AI reviewer (a Hindi/Gujarati textbook teacher role), NOT a native speaker: 353 topics
changed, 312 already right; 91 topics have no Hindi and 92 no Gujarati terms left, because the reviewer would not vouch for any. Each term also passes an objective
script check (`BriefTermCheck`: Devanagari for Hindi, Gujarati script for Gujarati, no English mixed in). The CSV files in `briefs/std-10/` were rewritten too, so
a re-import does not undo it. `review_status` is unchanged: the English search phrases have not been checked by anyone.

### The picture check

```
php artisan image-library:harvest-commons --standard=43 --priority=1 --max-checks=100   # grades each picture before storing it
php artisan image-library:check-pictures --limit=20                                       # grades the ones already in the queue
php artisan image-library:check-pictures --limit=50 --reject-failed                       # ...and rejects those graded 0-1
```

A vision model looks at each picture beside its topic (never its title) and grades it 0-3 by the evaluation's rubric
(`eval/RUBRIC.md`, compressed in `PictureJudgePrompt`). A grade of 0-1 is **dropped before storage**; 2-3 is stored as a candidate and
marked `ai_checked`. In the evaluation this kind of check halved what teachers open while keeping about 94% of the usable pictures.

- **It never approves.** A pass means "worth a teacher's time". Labelled diagrams, charts, maps and circuits are read by a person
  whatever they score. A person's decision is never overwritten by the model.
- **Every verdict is kept**, including for pictures that were dropped, in `image_library_picture_checks` (one row per file, topic and
  prompt version). A re-run never pays twice, and the drops can be sampled to see whether good pictures are being lost.
- **A check that cannot answer ends the run.** The harvester never stores pictures unchecked on the quiet; without a configured
  provider it refuses to start unless `--no-check` is given. `--max-checks` caps a run's paid calls. A dry run makes none.
- **The provider and key are not in code.** The check is the AI module `image_library_review` ("Image Library Picture Check") in the
  central AI settings (AI & Intelligence → AI Providers). With no key of its own it falls to the shared pool.
- **It needs its own paid key. The shared pool will not do.** On 2026-12-02 the shared Gemini pool was found to be on Google's free tier
  with a per-day, per-model quota (`GenerateRequestsPerDayPerProjectPerModel-FreeTier`), already used up by live traffic: that day
  `conversational_ai` had 62 calls fail with 429 against 70 that succeeded. A bulk check on that pool fails by itself, and takes
  quota from live features (content generation, homework evaluation) while it does. Save a billing-enabled key for the module
  `image_library_review` instead.
- **Not yet measured on the production provider.** The evaluation's judge was the same model family as its graders. The production
  prompt (`pj-1`) and provider (Gemini `gemini-3-flash-preview`) have answered only a handful of pictures. Once the key exists, run
  `eval/tools/judge_provider.php` and then `eval/tools/compare_judge.php` (about 310 calls, one pass, nothing tuned) and read the
  held-out numbers before trusting the check's ordering. If it is much worse than the evaluation's 77% precision, change the prompt,
  bump `PictureJudge::PROMPT_VERSION` and measure again.

Search is MariaDB FULLTEXT plus filters (this database has no vector type). Embedding re-ranking and VLM descriptions
arrive with the enrichment step. SVG is not accepted yet: it needs a sanitiser first.

## Two facets, not one

"Realistic, cartoon, art, diagram, chart" mixes two questions, so a picture is described on two axes
(`config/image_library.php`, the source of truth):

| Axis | Question | Values |
|---|---|---|
| `image_type` | What kind of thing is it? | photograph, scientific_image, labelled_diagram, unlabelled_diagram, flowchart_process, chart_graph, infographic, map, geometric_figure, circuit_apparatus, illustration, artwork, icon_symbol, equation_formula |
| `style` | How is it drawn? | realistic, cartoon, flat_vector, line_art, hand_drawn, painting_art, render_3d, schematic |

`image_type` decides review: types that state facts (every diagram, chart, map, figure, equation, scientific image)
are `review_required`, so a teacher verifies them before agents can use them. A photograph or illustration can be
listed after two models agree.

## The topic keyword list (what to review now)

`docs/image-library/briefs/std-10/*.csv` has one row per Std 10 topic (CBSE, tenant 1, `standard.id = 43`):
**665 topics** in 12 subject files. The harvester will use `visual_terms` as its search queries, so a wrong term
means wrong pictures.

| Column | Meaning |
|---|---|
| `topic_id`, `chapter_id`, `subject_id` | ids from `topic_master`, `chapter_master`, `subject` |
| `topic_name`, `concept_names` | copied from the database |
| `visual_terms` | 2-6 English search phrases for a good teaching picture, `\|` separated |
| `image_types`, `styles` | preferred values from the vocabulary above, most preferred first |
| `avoid` | what a reviewer should reject for this topic |
| `hi_terms`, `gu_terms` | Hindi / Gujarati search keywords. **Drafts**: a native speaker must check them |
| `priority` | 1 = core visual topic (332), 2 = useful (232), 3 = abstract, no picture needed (101) |

To change something, edit the CSV and keep the header and the `topic_id` column. The drafts were written by AI from
the topic and concept names and checked only for structure (every topic present once, only valid vocabulary keys).
**Their subject accuracy has not been teacher-reviewed.**

## Data problems found while building this list

These are in the existing data, not in the new files.

- **Std 10 Science chapter names are shifted against their topics from chapter 1016 onward.** Keywords therefore key
  off topic and concept names, never chapter names.

  | chapter_id | Name in `chapter_master` | What its topics are about |
  |---|---|---|
  | 1016 | Life Processes | Periodic Classification of Elements |
  | 1017 | Control and Coordination | Life Processes |
  | 1018 | How do Organisms Reproduce? | Control and Coordination |
  | 1019 | Heredity | How do Organisms Reproduce? |
  | 1020 | Light - Reflection and Refraction | Heredity and Evolution |
  | 1021 | The Human Eye and the Colourful World | Light: reflection and spherical mirrors |
  | 1022 | Electricity | The Human Eye and the Colourful World |
  | 1023 | Magnetic Effects of Electric Current | Electricity |
  | 1024 | Our Environment | Magnetic Effects of Electric Current |

  The refraction and lens topics (ids 2112-2116) are missing from the data.
- **Three Social Science chapters have no topics at all** (38397 Democracy and Diversity, 38398 Popular Struggles and
  Movements, 38399 Challenges to Democracy), so nothing could be briefed for them.
- Standard 10 has 118 chapters, 665 topics and 1,962 concepts across 12 subject rows.

## Licence policy

Encoded in `app/Services/ImageLibrary/LicenseGate.php` and tested in `tests/Unit/ImageLibraryLicenseGateTest.php`
(pure PHP, no database). In short: CC0 / public domain / US-government / our own work and CC BY are allowed; **CC BY-SA
is deck-only, never video**; NonCommercial, NoDerivatives, all-rights-reserved, GFDL-only, stock-site licences
(Pexels, Unsplash, Pixabay), identifiable minors and third-party logos are refused; anything unreadable is
quarantined for a human. Maps wait for a Survey of India boundary check.

Publisher-textbook (NCERT) pictures are included by product decision, deck-only, behind one switch,
`IMAGE_LIBRARY_INCLUDE_PUBLISHER_TEXTBOOK`. NCERT's published terms prohibit republication and use in digital content
packages, so this is a legal exposure the owner has accepted; turning the switch off hides every such picture without
deleting anything. This is a working policy, not legal advice.

## What comes next

Done: schema, storage, licence gate, review queue, search API (English/Hindi/Gujarati), the `Images` tab, the Commons harvest, the evaluation, the NCERT import,
descriptions and Hindi/Gujarati keywords, AI review and approval of the first 217 pictures, the picture-check code.

**Next session (the owner paused picture work on 2026-12-02):**
1. Review the 100 unreviewed candidates (94 Commons from the paused harvest wave + 6 reopened NCERT figures that still need their second review):
   `export_review_batches.php <dir> 20 233`, reviewers A and B, then `apply-ai-review --apply`.
2. Resume the harvest: `php artisan image-library:harvest-commons --standard=43 --priority=1 --no-check` (it resumes; about 55 of 332 core Std 10 topics are done),
   then priority 2 and 3, then Std 9, 8... Each wave needs the AI review pass above, because there is no key for the automatic picture check.
3. **If a paid AI key for the module "Image Library Picture Check" appears**, the automatic check can replace most of the manual review pass (measure it first).
4. Other sources through the same licence gate and ingest door: NASA, NIAID BioArt, Smithsonian, ESA, StoryWeaver.
5. Switch the deck source on (`IMAGE_LIBRARY_USE_IN_DECKS`) when ready, then a Credits slide listing each library picture's credit, and the video contract.
6. Still open: a person (or a licence reviewer) confirming licences, since AI-approved pictures are `unverified`; Elasticsearch / semantic search if a server or key is provided.
(Dropped by the owner: NCERT figures for the other 103 chapters.)

### Using the library from deck generation

`LibraryImageSearch` translates the library's licence labels into the planner's own spelling ("CC BY 4.0" becomes "BY 4.0", "Public
domain" becomes "PDM"). This is not cosmetic: passed through unchanged, every library picture would be refused as "licence not
accepted". A label it cannot translate cleanly (`CC BY-NC`, `CC BY-ND`, GFDL, anything unfamiliar) is never offered. A picture also has
to mention at least 60% of the words asked for, as whole words (full-text search alone offers any picture that shares a single word).
The deck keeps its own copy of the picture bytes, as it does for every source, and the candidate carries `library_asset_id` so a
takedown can find the decks that used it. Only the platform's pictures are offered (a school's private pictures are not, yet).

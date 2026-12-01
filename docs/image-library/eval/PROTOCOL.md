# Evaluation protocol (fixed before any picture was graded)

This file was written before the golden set was graded, so the success criteria cannot be bent to fit the results.

## Question

Are the pictures the Commons harvest puts in the Std 10 review queue the right ones for their topics, and could any method list
some of them without a teacher looking first?

## Material

- **Golden set:** a seeded, stratified sample of Std 10 priority-1 topics (53 topics over 11 subject rows), and for each topic three kinds of
  picture: what the harvester **would pick** (up to 3), the files its relevance rule **narrowly rejected** (up to 2), and one **control**
  from the rest of what Commons returned. Built by `tools/build_golden.php`, which mirrors `CommonsHarvester` exactly and writes nothing
  to the library.
- **Split:** by topic, alternating within each subject, seeded. Half is `dev`, half is `heldout`. Anything tuned is tuned on `dev` only.
  The `heldout` half is read once, after the choices are frozen.
- **Graders:** two independent graders, blind to every system field, using `RUBRIC.md`.
  *In this round both are AI agents, because the owner asked for the decision without waiting for teachers.* Their agreement shows the
  rubric can be applied consistently. It does not show that real teachers agree.

## Labels

- **usable** = both graders gave 2 or 3. **teach-ready** = both gave 3. **unusable** = at least one gave 0 or 1.
  (The conservative reading: a picture is only usable if neither grader would refuse it.)
- Agreement is reported as raw agreement and quadratically weighted kappa on the 0-3 grades, and Cohen's kappa on usable / unusable.

## Methods compared (each yields "list this picture" or "do not")

1. **Current rule:** the harvester's text relevance rule. Lists exactly the `pick` pairs. Nothing is tuned.
2. **Vision judge with OCR label check:** a separate model pass reads the picture, transcribes every label, and gives a 0-3 grade. Lists
   a picture when its grade is at least the threshold chosen on `dev`. Its label check rejects a labelled picture whose labels are mostly
   words the textbook never uses for the topic.
3. **Textbook-caption matching:** TF-IDF similarity between the picture's text and the NCERT figure captions and concept definitions for
   the topic. Lists a picture when the score is at least the threshold chosen on `dev`, and only where the textbook gave evidence to
   compare with.

## Measures (reported on `heldout`, with 95% Wilson intervals)

- **precision@3:** of the pictures the current rule picks for a topic, the share that are usable.
- **coverage:** the share of topics with at least one usable pick.
- Per method: **precision** (usable among listed), **recall** (usable pictures listed, of all usable), **false-accept rate** (listed but
  unusable). Also by subject and by kind of picture.
- **Why each miss happened**, for every held-out topic without a usable pick, from a fixed list: nothing retrieved; retrieved but nothing
  usable; a usable picture existed but the rule rejected it; the rule picked wrong ones.

## Decisions, fixed in advance

- **A method "beats the current rule"** when, on `heldout`, its precision is at least 5 points higher **and** its recall is no more than
  10 points lower. With so few pictures this is a statement about direction, not statistical proof, and the intervals are shown.
- **A method "may auto-list"** only if it beats the current rule **and** the upper bound of its 95% false-accept interval is 10% or less,
  **and** only for photographs and other pictures that do not carry facts in labels. **Label-bearing diagrams, charts, maps, circuits and
  equations stay human-reviewed whatever any score says** (the library's existing policy).
- If no method beats the current rule on `heldout`: say so, and stop.

## Not claimed

- Real teacher agreement. The grading sheet (`grading_sheet.json`) is built so two teachers can grade the same pairs later and be compared.
- Anything about subjects, standards or sources outside this sample.

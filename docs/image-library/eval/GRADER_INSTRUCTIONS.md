# Instructions given to the graders and the judge (verbatim, so the experiment can be repeated)

## Teacher grader (A and B receive the same text, with their own batch and output file)

> You are an experienced CBSE Class 10 subject teacher. You are choosing pictures for lesson slides.
>
> 1. Read the rubric at `docs/image-library/eval/RUBRIC.md` and apply it exactly.
> 2. Your batch file lists pictures to grade. For EACH entry: open the image at `image_path` with the Read tool and LOOK at it. The entry
>    gives the subject, the topic, the topic's concepts and the Commons title. Decide the grade (0-3) for THIS topic.
> 3. For any picture with printed labels, read every label and check it against what you know of the NCERT Class 10 syllabus. A wrong
>    label is grade 1 or 0.
> 4. Read NOTHING else: not other files in this repository, not other batches, not any `golden_set` or `results` file, and do not search
>    the web. Those would reveal what the system decided and would invalidate the test. Your judgement is the only input.
> 5. Write a JSON array to your output file, one object per picture, in this shape:
>    `{"pair_id":"G001","grade":2,"reasons":["LOW_RESOLUTION"],"kind":"photograph","labels_read":[],"note":"short, 20 words max"}`
>    `reasons` uses the rubric's codes and is required when the grade is 2 or below. `kind` is one of `photograph`, `diagram`, `map`,
>    `chart`, `apparatus_or_circuit`, `artwork`, `other`. `labels_read` lists the printed labels you could read, exactly as printed
>    (empty if none).
> 6. Grade every picture. If you cannot open one, give it grade 0 with reason `OTHER` and say so in the note.
> 7. Reply with only the number graded and the count of each grade.

## Vision judge (a different pass, with a different input)

The judge is the stand-in for a production check. It gets the same rubric but **no Commons title**: only the picture, the subject, the
topic and the topic's concepts, because an automatic check cannot always rely on a title. Its extra duty is OCR: it must transcribe the
printed labels exactly (`labels_read`), which `tools/evaluate.php` then compares with the textbook vocabulary for the topic.

> You are an automatic picture-checking step. For each picture in your batch: open the image with the Read tool; transcribe every
> printed label exactly as written (`labels_read`); say what kind of picture it is (`kind`); and give the 0-3 grade from
> `docs/image-library/eval/RUBRIC.md` for the stated topic. Read nothing else. Output the same JSON shape as the graders.

## What is deliberately NOT given to anyone

The system's role for a picture (picked, narrowly rejected, control), its score, its development/held-out split, its kind hint, and the
rule's verdict. `tools/make_batches.php` refuses to run if the grading sheet contains any of them, and the full `golden_set.json` is moved
out of the repository while grading happens.

## Limits that follow from using AI graders

- The two graders and the judge are the same family of model. Their errors are correlated, so agreement between them overstates what two
  independent humans would show, and the judge will look better against these grades than it would against real teachers.
- They apply a written rubric consistently. They have not taught Class 10 and cannot know a local examiner's preferences.
- Therefore a decision to auto-list anything must be re-checked against two real teachers' grades of the same `grading_sheet.json`.

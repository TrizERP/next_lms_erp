# Picture grading rubric: Std 10 (CBSE)

One question decides every grade:

> **Would a Class 10 teacher put THIS picture on a slide that teaches THIS topic, exactly as it is?**

## Where the criteria come from

Not from the keyword briefs. From three independent sources:

1. **The CBSE Class 10 Science syllabus 2025-26** (five units; every unit lists named "Practical:" activities, and it states what is
   *out* of scope, for example "derivation not required"). It tells us what a Class 10 picture must show and what is too advanced.
   Examples of what it names: the four reaction types, pH paper and universal indicator, tracing a ray through a glass slab and a
   prism, a leaf-peel mount showing stomata, budding in yeast and hydra, series and parallel resistors.
2. **The NCERT chapter text and its figure captions.** NCERT teaches with experiment photographs and apparatus drawings whose parts
   are named, for example *"Figure 1.1 Burning of a magnesium ribbon in air and collection of magnesium oxide in a watch-glass"*.
3. **Real board-style questions in our bank that depend on a figure**, which show what a figure must let a student do: *"Name the
   parts A, B and C shown in the given diagram"*, *"Complete the labelling in the figure"*, *"For the circuit diagram given below,
   calculate…"*, *"Study the given figure of a food web and identify the primary consumer"*. A picture that cannot support such a
   task is not teaching the topic.

The grader sees only: the picture, its Commons title, the subject, the topic name, and the topic's concept names. No system score.

## Grades

| Grade | Name | Meaning |
|---|---|---|
| **3** | Teach-ready | Shows the topic's concept the way NCERT teaches it, or better. Everything visible is correct. Any labels are correct, legible and in English, Hindi or Gujarati. Sharp enough to project. Nothing distracting. Fit for ages 14 to 16. |
| **2** | Usable, with a caveat | Clearly shows the concept, but with a fixable flaw: small or soft, cluttered, more detail than Std 10 needs, a correct but non-NCERT convention, a minor label slip that does not change the point. A teacher would use it with a crop or a spoken note. |
| **1** | Related only | Same area, but it does not teach this topic: an adjacent idea, a context shot, a different example that does not support the concept, or too advanced or too basic to teach from. Not for the slide. |
| **0** | Wrong or unusable | Wrong subject. Wrong facts (a mislabelled structure, an incorrect diagram). Unrelated. Wrong country where the topic is about India. Unreadable. Unsuitable for pupils. |

**A wrong label is always grade 1 or 0.** A picture with an incorrect label teaches a falsehood and is worse than no picture.

## Reason codes

Required for any grade of 2 or below. Give the main reason first, then others.

| Code | Use when |
|---|---|
| `WRONG_SUBJECT` | Nothing to do with the topic's subject. |
| `WRONG_CONCEPT` | Same subject, a different concept. |
| `ADJACENT_ONLY` | Related context, but it does not show the concept itself. |
| `LEVEL_TOO_ADVANCED` | Beyond Class 10: molecular detail, university terminology, derivations the syllabus excludes. |
| `LEVEL_TOO_BASIC` | Below Class 10: a cartoon for an idea needing a real diagram. |
| `WRONG_REGION` | The topic is about India and the picture shows another country or an unrelated place. |
| `LABEL_WRONG` | A label names the wrong thing, or a quantity or direction is wrong. |
| `LABEL_LANGUAGE` | Labels are in a language pupils here do not read (not English, Hindi or Gujarati). |
| `LABEL_ILLEGIBLE` | Labels cannot be read at slide size. |
| `LABEL_MISSING` | The topic needs a labelled diagram and this has none. |
| `LOW_RESOLUTION` | Too small or soft to project. |
| `CLUTTERED` | Too much going on to see the point. |
| `NOT_A_TEACHING_PICTURE` | Art, a portrait, decoration, a museum record, a specimen tag, a screenshot. |
| `SERIES_DUPLICATE` | Another view of a picture already offered for this topic. |
| `UNSUITABLE_CONTENT` | Not for a school audience. |
| `MAP_BOUNDARY` | A map whose India boundary does not follow Survey of India. |
| `OTHER` | Say why in the note. |

## Checks by kind of picture

- **Photograph:** is it a real instance of the concept, not just something that shares a word with it?
- **Labelled diagram:** read every label. Check each against NCERT. One wrong label fails it.
- **Apparatus or circuit:** does it follow the standard set-up and symbols the syllabus practical uses?
- **Chart or graph:** are axes, units and values legible and correct for the concept?
- **Map:** correct place, and an India boundary that follows Survey of India.

## What the evaluation counts

- **Usable** = grade 2 or 3. **Teach-ready** = grade 3.
- **False-accept** = a picture the system would list that the graders marked 0 or 1. This is the number that matters for auto-listing.
- **Precision@3** = of the (up to) three pictures the system picks for a topic, the share graded usable.
- **Coverage** = the share of topics with at least one usable (or teach-ready) pick.

## A limit of this round

The grades in this evaluation are made by independent AI graders working blind from this rubric, because the owner asked that the
decision be made without waiting for teachers. That tests whether the rubric can be applied consistently. It does **not** test
whether real teachers agree. The grading sheet is built so two real teachers can grade the same pairs later and be compared.

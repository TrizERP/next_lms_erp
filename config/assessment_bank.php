<?php

/*
|--------------------------------------------------------------------------
| Assessment Agent: how many questions a chapter should have in the Question Master
|--------------------------------------------------------------------------
|
| The Assessment Agent tops a chapter up in `lms_question_master` (the Question Bank) with the same generator and the same question
| formats the Add Question form uses (QuestionGenerationService, formats from question_type_catalog). Every value can be set in .env.
|
| target_per_chapter     Valid questions a chapter should hold. Counted from what is already stored: a chapter at or above it
|                        gets nothing new (apart from the coverage floor below), one below it gets only the difference.
| min_per_concept        Coverage floor. A concept with fewer valid questions than this gets some even when the chapter total is
|                        met, so no concept of the chapter is left without a question. 0 turns the floor off.
| max_formats_per_call   How many different question formats one generation call (one concept) mixes. The formats used least in
|                        the chapter so far are picked first, so the chapter ends up with a spread of types.
| max_passes             Planning passes. Duplicates and rejected rows leave a shortfall; a further pass generates only what is
|                        still missing. A pass that adds nothing ends the run.
| max_failed_calls       Consecutive generation calls that produced nothing before the run stops and reports why (a provider that
|                        is down would otherwise be asked for hours).
| max_seconds            The longest one run may spend generating. What is not finished is finished by the next run, which counts
|                        again and generates only the remainder.
| thinking_budget        Tokens a thinking model (Gemini) may spend reasoning before it writes each batch of questions. Small, so the
| answer is not cut off mid-JSON; not zero, which some models refuse.
| paper_questions        Questions drawn from the Question Master into the printable Assessment paper, by Bloom level.
*/
return [
    'target_per_chapter' => max(1, (int) env('ASSESSMENT_QUESTIONS_PER_CHAPTER', 100)),
    'min_per_concept' => max(0, (int) env('ASSESSMENT_MIN_QUESTIONS_PER_CONCEPT', 1)),
    'max_formats_per_call' => max(1, (int) env('ASSESSMENT_MAX_FORMATS_PER_CALL', 3)),
    'max_passes' => max(1, (int) env('ASSESSMENT_MAX_PASSES', 3)),
    'max_failed_calls' => max(1, (int) env('ASSESSMENT_MAX_FAILED_CALLS', 5)),
    'max_seconds' => max(60, (int) env('ASSESSMENT_MAX_SECONDS', 3000)),
    'thinking_budget' => max(0, (int) env('ASSESSMENT_THINKING_BUDGET', 1024)),
    // Minutes of writing time offered per mark of a Question Paper the Exam & Assessment agent makes, when the teacher gives no time.
    'paper_minutes_per_mark' => max(0.1, (float) env('ASSESSMENT_PAPER_MINUTES_PER_MARK', 1.5)),
    'paper_questions' => ['remember' => 2, 'understand' => 2, 'apply' => 2, 'analyze' => 1, 'evaluate' => 1],
];

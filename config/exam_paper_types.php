<?php

/**
 * The Paper Types of a question paper (question_paper.exam_type): the one list the Exam & Assessment agents, the paper builder and the
 * paper-saving routine all use. The manual Add Question Paper form only offers online/offline; the others are the types papers are already
 * saved with in the Exam module (see questionpaperController::ajax_questionpaperDependencies, which treats every type except "online" as an
 * offline-style paper). "PAL" papers belong to the platform itself and are deliberately not listed.
 *
 * Add a type here and every agent step, the paper validation and the screens pick it up.
 */
return [
    'types' => ['online', 'offline', 'practice', 'term', 'quiz', 'homework', 'assignment', 'project', 'worksheet'],
];

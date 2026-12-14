<?php

/**
 * The visual vocabulary of a chapter video: every scene picks ONE template from this list, with the parameters the template needs.
 * The plan generator can only choose from here, and the plan validator checks every scene against it, so a plan never asks the
 * renderer for something it cannot draw. Nothing here names a chapter, subject or standard: a template is a way of explaining.
 *
 * engine_ready: true when the Remotion engine (lms_k12/video-engine/src/templates/registry.ts) has a renderer for the template. A plan that uses a template
 * with engine_ready false is NOT drawn as a simpler slide: the validator reports it and the render is blocked until it is resolved.
 * A test keeps this list and the engine's registry identical.
 *
 * params: name => type. Types: string, list (of short strings), pairs (list of {label,note}), side ({heading,items[]}), int, bool.
 * A trailing ? makes a param optional.
 */
return [
    'templates' => [
        'concept_intro' => [
            'use' => 'Opening hook or chapter/topic introduction: one question or situation that makes the learner curious.',
            'params' => ['question' => 'string', 'hook' => 'string?'],
            'engine_ready' => true,
        ],
        'process_flow' => [
            'use' => 'A sequence of 3-6 steps where each leads to the next (how something is done or happens).',
            'params' => ['steps' => 'list'],
            'engine_ready' => true,
        ],
        'cycle' => [
            'use' => 'A repeating loop of 3-6 stages that returns to its start (for example question, model, predict, test, revise).',
            'params' => ['steps' => 'list'],
            'engine_ready' => true,
        ],
        'comparison' => [
            'use' => 'Two things set side by side: differences, similarities, before/after, correct/incorrect.',
            'params' => ['left' => 'side', 'right' => 'side'],
            'engine_ready' => true,
        ],
        'labeled_diagram' => [
            'use' => 'An illustration of one object or system with its named parts (a model, an instrument, a structure).',
            'params' => ['subject' => 'string', 'parts' => 'pairs'],
            'engine_ready' => true,
        ],
        'whiteboard_sort' => [
            'use' => 'Deciding what matters: items sorted into keep / ignore for one question (relevant vs irrelevant details).',
            'params' => ['question' => 'string', 'keep' => 'list', 'ignore' => 'list'],
            'engine_ready' => true,
        ],
        'model_simplification' => [
            'use' => 'A detailed real thing reduced to a simple model by removing details; shows why models simplify.',
            'params' => ['real_thing' => 'string', 'details_removed' => 'list', 'details_kept' => 'list'],
            'engine_ready' => true,
        ],
        'cause_effect' => [
            'use' => 'One cause or condition and the effects that follow from it.',
            'params' => ['cause' => 'string', 'effects' => 'list'],
            'engine_ready' => true,
        ],
        'experiment_demo' => [
            'use' => 'A simple demonstration or experiment: setup, what to observe, what it shows.',
            'params' => ['setup' => 'list', 'observe' => 'string', 'conclusion' => 'string'],
            'engine_ready' => true,
        ],
        'real_life_example' => [
            'use' => 'An everyday situation that shows the idea at work, tied back to the concept.',
            'params' => ['scenario' => 'string', 'connects_to' => 'string'],
            'engine_ready' => true,
        ],
        'timeline' => [
            'use' => 'Events or stages in time order (history, development, stages of growth).',
            'params' => ['events' => 'pairs'],
            'engine_ready' => true,
        ],
        'equation_walkthrough' => [
            'use' => 'A formula or equation built up term by term, with the meaning (and unit) of each symbol.',
            'params' => ['expression' => 'string', 'terms' => 'pairs'],
            'engine_ready' => true,
        ],
        'graph_trend' => [
            'use' => 'How one quantity changes with another, shown as a simple labelled curve.',
            'params' => ['x_label' => 'string', 'y_label' => 'string', 'shape' => 'string'],
            'engine_ready' => true,
        ],
        'misconception_fix' => [
            'use' => 'A common wrong idea, why it is tempting, and the correct idea.',
            'params' => ['wrong' => 'string', 'why_tempting' => 'string', 'right' => 'string'],
            'engine_ready' => true,
        ],
        'knowledge_check' => [
            'use' => 'A short question with options for the learner to think about before the answer is given.',
            'params' => ['question' => 'string', 'options' => 'list', 'answer_index' => 'int', 'explanation' => 'string?'],
            'engine_ready' => true,
        ],
        'animated_illustration' => [
            'use' => 'An idea told as a short picture story: 2-5 named things (a sun, a cloud, a leaf, a machine, a person) shown as icons that connect step by step.',
            'params' => ['subject' => 'string', 'items' => 'pairs'],
            'engine_ready' => true,
        ],
        'math_model' => [
            'use' => 'Numbers placed where they live: a NUMBER LINE (kind "number_line": each item is a number such as -3/4, 0.5 or 2 that drops onto the line while it is spoken; use for order, position, betweenness, negatives, opposites) or FRACTION BARS (kind "fraction_bar": each item is a proper or simple fraction such as 3/4 shown as a shaded bar; use to compare, add or show equivalent fractions). Item label = the number only, note = a few words.',
            'params' => ['kind' => 'string', 'items' => 'pairs'],
            'engine_ready' => true,
        ],
        'recap' => [
            'use' => 'Closing summary of the chapter or a topic: the key ideas, once each.',
            'params' => ['points' => 'list'],
            'engine_ready' => true,
        ],
    ],

    // The list a beat's optional "items" numbers (1-based) for each template, so a sentence can reveal exactly the objects, steps or labels it talks about.
    // Must match ITEM_SLOT_OFFSET in video-engine/src/lib/beat-items.ts. cause_effect: item 0 is the cause, items 1.. are its effects.
    'item_lists' => [
        'process_flow' => 'steps', 'cycle' => 'steps', 'timeline' => 'events', 'labeled_diagram' => 'parts', 'recap' => 'points',
        'equation_walkthrough' => 'terms', 'animated_illustration' => 'items', 'math_model' => 'items', 'knowledge_check' => 'options', 'cause_effect' => 'effects',
    ],

    // Templates that may repeat concepts already taught (they revisit, they do not teach).
    'revisiting' => ['recap', 'knowledge_check'],

    // Share of scenes that may be plain key-point lists before the plan is called static.
    'max_plain_share' => 0.2,

    // Reading level by standard (grade). max_sentence_words is a ceiling for the average AND a limit for any single sentence + 10.
    'levels' => [
        ['grades' => [1, 2], 'avg_sentence_words' => 9, 'style' => 'Very short sentences, everyday words, one idea at a time, lots of concrete things the child can see or touch. Introduce a scientific word only with a simple picture-like explanation.'],
        ['grades' => [3, 5], 'avg_sentence_words' => 12, 'style' => 'Short clear sentences, familiar examples from home, school and play. Explain every new scientific word the first time it is used.'],
        ['grades' => [6, 8], 'avg_sentence_words' => 15, 'style' => 'Clear sentences with simple cause and reason. Everyday examples and small experiments. Keep scientific terms and define them briefly.'],
        ['grades' => [9, 10], 'avg_sentence_words' => 18, 'style' => 'Natural teacher-style sentences. Use the correct scientific terminology, explaining it once in plain words. Reasoned examples, simple models and the thinking behind each idea.'],
        ['grades' => [11, 12], 'avg_sentence_words' => 21, 'style' => 'Precise, structured explanation. Full scientific terminology, quantitative reasoning where the chapter has it, links between concepts.'],
    ],
];

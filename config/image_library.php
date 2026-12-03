<?php

/*
|--------------------------------------------------------------------------
| Image Library - controlled vocabulary and policy knobs
|--------------------------------------------------------------------------
|
| WHY THIS FILE EXISTS
|
| Decks and videos need real, correct, licensed K-12 pictures, and until now
| they got them from live web searches re-run on every build, from textbook
| figures, or from AI generation. Nothing was stored with a licence, a
| description, or the concept it teaches, so nothing could be searched or
| reused. The Image Library fixes that, and a library is only searchable if
| every picture is described in the SAME words. This file is that list.
|
| TWO FACETS, NOT ONE
|
| "Realistic, cartoon, art, diagram, chart" mixes two different questions:
|
|   image_type - WHAT KIND OF THING it is (a labelled diagram, a chart, a map,
|                a photograph). This decides whether the picture carries
|                facts, and therefore whether a teacher must check it.
|   style      - HOW IT IS DRAWN (realistic, cartoon, line art, painting).
|                This decides whether it suits a Class 3 slide or a Class 10
|                one.
|
| A search for "heart" can then ask for image_type=labelled_diagram AND
| style=schematic, or image_type=illustration AND style=cartoon, instead of
| guessing from a title.
|
| REVIEW RULE
|
| image_type decides review, because the risk is not the licence, it is a
| wrong label. A photograph of a leaf cannot have a wrong label; a labelled
| diagram of a leaf can. `review_required` types are never auto-listed, however
| confident the model is: a teacher verifies them.
|
| TOPIC KEYS
|
| Keyword briefs are keyed by topic_master.id (and inherit to its concepts),
| NEVER by chapter name: in standard 10 Science the chapter names are shifted
| against their topics from chapter 1016 onward ("Life Processes" holds the
| Periodic Table topics), so the topic and concept names are the only reliable
| statement of what a picture should show.
|
| Everything below is data, not logic, so a teacher-facing review can change a
| label without a deploy. Keys are stable identifiers: rename the label, never
| the key.
*/

return [

    /*
    | The platform tenant owns the shared library. A school may add private
    | images of its own; those never leave that school. NOT gated on
    | school_setup.is_Lms (off for 55 of 56 schools), which would hide the
    | library from almost everyone.
    */
    'platform_tenant' => 1,

    /*
    | Pictures extracted from publisher textbooks (NCERT). Included by an
    | explicit product decision. NCERT's published terms prohibit republication
    | and use in digital content packages, so this is one switch: false hides
    | every such picture from search, the agent tool and the UI without
    | deleting a row.
    */
    'include_publisher_textbook' => (bool) env('IMAGE_LIBRARY_INCLUDE_PUBLISHER_TEXTBOOK', true),

    /*
    | Offer the library's approved pictures to deck generation (StudyDeck ImagePlanner), ahead of web search results. Off by default:
    | nothing is approved yet, and turning the library on for decks should be a decision. Only active, deck-allowed, platform
    | pictures are offered; see App\Services\ImageLibrary\Integration\LibraryImageSearch.
    */
    'use_in_decks' => (bool) env('IMAGE_LIBRARY_USE_IN_DECKS', false),

    /*
    | Longest edge, in pixels. Below the floor a picture cannot fill half a
    | 1080p slide without visible blur. Vectors (svg) are exempt: they are
    | rasterised on demand at whatever size the slide or frame needs.
    */
    'resolution' => [
        'floor_px' => 1280,
        'hd_px' => 1920,
        'uhd_px' => 3840,
    ],

    /*
    | WHAT KIND OF THING the image is.
    |
    |   review_required - true when the picture states facts (labels, values,
    |                     borders, shapes) that can be wrong. A teacher must
    |                     verify it before it is listed to agents.
    |   key             - stable identifier, stored in the database.
    */
    'image_types' => [
        'photograph' => [
            'label' => 'Photograph',
            'definition' => 'A real photograph of an object, place, event, organism or phenomenon.',
            'review_required' => false,
        ],
        'scientific_image' => [
            'label' => 'Scientific image',
            'definition' => 'Microscope, telescope, satellite, X-ray or other instrument imagery.',
            'review_required' => true, // a mislabelled specimen or cell looks identical to a right one
        ],
        'labelled_diagram' => [
            'label' => 'Labelled diagram',
            'definition' => 'A drawn diagram of a structure or system with text labels (heart, leaf, cell, eye).',
            'review_required' => true,
        ],
        'unlabelled_diagram' => [
            'label' => 'Unlabelled diagram',
            'definition' => 'The same kind of diagram without text, so labels can be added on the slide in any language.',
            'review_required' => true,
        ],
        'flowchart_process' => [
            'label' => 'Flowchart / cycle / process',
            'definition' => 'Flowcharts, cycles (water, carbon, nitrogen), food chains and webs, process maps.',
            'review_required' => true,
        ],
        'chart_graph' => [
            'label' => 'Chart / graph',
            'definition' => 'Bar, line, pie, histogram, ogive, frequency polygon, scatter and similar data charts.',
            'review_required' => true,
        ],
        'infographic' => [
            'label' => 'Infographic',
            'definition' => 'A designed visual combining data, icons and short text (timelines, comparisons).',
            'review_required' => true,
        ],
        'map' => [
            'label' => 'Map',
            'definition' => 'Physical, political, thematic or historical maps. Any map showing India\'s external boundary must follow Survey of India.',
            'review_required' => true,
        ],
        'geometric_figure' => [
            'label' => 'Geometric figure / graph of a function',
            'definition' => 'Mathematical constructions, shapes, solids, coordinate-plane graphs, number lines.',
            'review_required' => true,
        ],
        'circuit_apparatus' => [
            'label' => 'Circuit / lab apparatus',
            'definition' => 'Circuit diagrams, ray diagrams and laboratory apparatus set-ups.',
            'review_required' => true,
        ],
        'illustration' => [
            'label' => 'Illustration',
            'definition' => 'A drawn scene or object that is not a technical diagram (everyday scenes, characters, story art).',
            'review_required' => false,
        ],
        'artwork' => [
            'label' => 'Artwork / artefact',
            'definition' => 'Paintings, sculpture, architecture, manuscripts, coins, posters and other historical or cultural artefacts.',
            'review_required' => false,
        ],
        'icon_symbol' => [
            'label' => 'Icon / symbol',
            'definition' => 'Icons, signs and symbols. Flags and emblems also carry the `flags_emblems` sensitivity tag.',
            'review_required' => false,
        ],
        'equation_formula' => [
            'label' => 'Equation / formula',
            'definition' => 'A rendered equation, formula or notation card.',
            'review_required' => true,
        ],
    ],

    /*
    | HOW IT IS DRAWN. Independent of image_type: a labelled diagram can be a
    | clean schematic or a cartoon. `grade_bands` is the guidance used when a
    | search asks for a standard: the bands are primary 1-5, middle 6-8,
    | secondary 9-10, senior 11-12.
    */
    'styles' => [
        'realistic' => ['label' => 'Realistic / photo-like', 'grade_bands' => ['primary', 'middle', 'secondary', 'senior']],
        'cartoon' => ['label' => 'Cartoon', 'grade_bands' => ['primary', 'middle']],
        'flat_vector' => ['label' => 'Flat vector', 'grade_bands' => ['primary', 'middle', 'secondary']],
        'line_art' => ['label' => 'Line art', 'grade_bands' => ['middle', 'secondary', 'senior']],
        'hand_drawn' => ['label' => 'Hand-drawn sketch', 'grade_bands' => ['primary', 'middle', 'secondary']],
        'painting_art' => ['label' => 'Painting / fine art', 'grade_bands' => ['primary', 'middle', 'secondary', 'senior']],
        'render_3d' => ['label' => '3D render', 'grade_bands' => ['middle', 'secondary', 'senior']],
        'schematic' => ['label' => 'Textbook schematic', 'grade_bands' => ['middle', 'secondary', 'senior']],
    ],

    'backgrounds' => [
        'transparent' => 'Transparent (PNG/SVG), drops onto any slide colour',
        'white' => 'White or near-white',
        'solid' => 'Solid colour',
        'scene' => 'Full scene, not separable',
    ],

    /*
    | Why a picture may need a human look or a restriction, independent of its
    | licence. A tag never deletes anything; it routes the picture to review or
    | filters it out of a search that asks to exclude it.
    */
    'sensitivity_tags' => [
        'human_anatomy', 'reproduction', 'violence_history', 'religion',
        'map_borders', 'flags_emblems', 'identifiable_person', 'minor_person',
        'brand_logo', 'alcohol_tobacco', 'medical_procedure',
    ],

    /*
    | Where a picture is in verification. Agents filter on this: the default is
    | `ai_checked` or better, a teacher may ask for `teacher_verified` only.
    */
    'accuracy_statuses' => ['unreviewed', 'ai_checked', 'teacher_verified', 'needs_fix', 'rejected'],

    'grade_bands' => [
        'primary' => [1, 5],
        'middle' => [6, 8],
        'secondary' => [9, 10],
        'senior' => [11, 12],
    ],

    /*
    | Where the files live. Public objects (CC0 / public-domain / CC BY pictures in the platform library) sit under
    | `public_prefix` and are fetched straight from the CDN by deck and video renderers. Everything else - CC BY-SA,
    | publisher-textbook pictures, a school's private uploads - sits under `private_prefix` and is served by short-lived
    | signed URLs. SVG is not accepted yet: it needs a sanitiser (an SVG can carry script), which is a dependency
    | decision still to be made.
    */
    'storage' => [
        'disk' => env('IMAGE_LIBRARY_DISK', 'digitalocean'),
        'public_prefix' => 'public/image_library',
        'private_prefix' => 'image_library',
        // The CDN that fronts the Spaces bucket, the same one content_library uploads are served from.
        'public_base_url' => env('IMAGE_LIBRARY_PUBLIC_BASE_URL', 'https://s3-triz.fra1.cdn.digitaloceanspaces.com'),
        'signed_url_minutes' => 20,
    ],

    'upload' => [
        'max_kb' => (int) env('IMAGE_LIBRARY_MAX_KB', 20480),
        'max_megapixels' => 50,
        'mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
    ],

    /*
    | Derived copies, by longest edge in pixels. The original is always kept untouched. A rendition is only made when the
    | original is larger than it; otherwise the original already is that size.
    */
    'renditions' => [
        'thumb' => 320,
        'preview' => 1280,
        'hd' => 1920,
    ],

    /* Two pictures whose 64-bit difference hashes differ by this many bits or fewer are near-duplicates. */
    'near_duplicate_hamming' => 8,

    'search' => [
        'default_limit' => 24,
        'max_limit' => 100,
    ],

    /*
    | Harvesting from Wikimedia Commons (php artisan image-library:harvest-commons).
    |
    | Wikimedia's rules, which the harvester is built around: send a User-Agent with contact information (without one it answers
    | uncached files with HTTP 429 - the same setting the picture search already uses, pal_content.image.user_agent), ask serially,
    | pass maxlag, honour Retry-After, and use dumps for bulk work. A harvest of a few thousand files is not bulk.
    | Gaps are in seconds and are deliberately slow: it is a courtesy to a public service, and the run is not in a hurry.
    */
    'harvest' => [
        'commons' => [
            'endpoint' => env('COMMONS_API_ENDPOINT', 'https://commons.wikimedia.org/w/api.php'),
            'api_gap_seconds' => 1.2,
            'download_gap_seconds' => 2.5,
            'timeout_seconds' => 60,
            // Longest edge a stored picture is fetched at. 1920 is full HD; a bitmap smaller than this is fetched as the original.
            'max_width' => 1920,
            // Bitmaps below these are not worth a reviewer's time. Many good Commons diagrams are 800-1200 px, so this is below
            // the library's HD tier on purpose: they are stored, tagged `below_floor`/`standard`, and a search can ask for min_width.
            'min_long_edge' => 800,
            'min_short_edge' => 400,
            'results_per_query' => 30,
            'per_topic' => 3,
            'terms_per_topic' => 4,
            // Stop the whole run after this many 429/403 answers in a row: carrying on would only get the address blocked.
            'abort_after_blocks' => 5,
        ],
    ],
];

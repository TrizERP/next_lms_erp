<?php

namespace App\Mcp\Tools;

use App\Mcp\AbstractMcpTool;
use App\Services\Mcp\ImageLibraryService;
use App\Services\Mcp\McpRequestContext;

/**
 * Real, licensed K-12 pictures for the slides and videos an agent builds.
 *
 * Read-only by construction, and no argument can widen it: the institute comes from the caller's token, and only listed
 * (active) pictures that institute may see are searched. `use=video` leaves out what is deck-only (CC BY-SA, publisher
 * textbooks). The search itself is the Image Library's own; see ImageLibraryService for what is added on top.
 */
class ImageLibrarySearchTool extends AbstractMcpTool
{
    public function __construct(private readonly ImageLibraryService $service)
    {
    }

    public function name(): string
    {
        return ImageLibraryService::SEARCH_TOOL;
    }

    public function description(): string
    {
        return 'Search the Image Library for a real, licensed K-12 picture to put on a slide or in a video. Filter by the '
            .'curriculum ids you are building for (standard, subject, chapter, topic, concept) and/or by words. Each hit '
            .'carries what it teaches, its size, the licence, a ready-to-paste `credit` line, whether a teacher or only a model '
            .'checked it, the topics it matched and URLs. Ask `use=video` to get only pictures cleared for video: CC BY-SA and '
            .'publisher-textbook pictures are deck-only. Only listed pictures this institute may see are returned. An empty '
            .'result means the library has nothing suitable yet, with a hint on how to widen; it is never a prompt to invent a '
            .'picture or a URL. Changes nothing.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => [
                    'type' => 'string',
                    'maxLength' => ImageLibraryService::MAX_QUERY_LENGTH,
                    'description' => 'Words for what the picture should show, e.g. "human heart labelled diagram". Optional when a curriculum id is given.',
                ],
                'standard_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The class (standard) the slide is for.'],
                'subject_id' => ['type' => 'integer', 'minimum' => 1],
                'chapter_id' => ['type' => 'integer', 'minimum' => 1],
                'topic_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Exact and best: a picture aligned to this topic.'],
                'concept_id' => ['type' => 'integer', 'minimum' => 1],
                'image_type' => [
                    'type' => 'string',
                    'enum' => $this->service->imageTypes(),
                    'description' => 'What kind of picture: a labelled diagram, a chart, a map, a photograph and so on.',
                ],
                'style' => [
                    'type' => 'string',
                    'enum' => $this->service->styles(),
                    'description' => 'How it is drawn: realistic, cartoon, line art and so on. A cartoon suits a lower class, a schematic an upper one.',
                ],
                'min_width' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => ImageLibraryService::MAX_MIN_WIDTH,
                    'description' => 'Smallest original width in pixels. `url` serves at most 1920px; `original_url` is the untouched file.',
                ],
                'use' => [
                    'type' => 'string',
                    'enum' => ImageLibraryService::USES,
                    'default' => 'deck',
                    'description' => 'Where the picture will be used. `video` excludes every picture that is not cleared for video.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => ImageLibraryService::MAX_LIMIT,
                    'default' => ImageLibraryService::DEFAULT_LIMIT,
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    protected function toolAnnotations(): array
    {
        return ['risk' => 'read', 'required_permission' => 'image_library.read'];
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);

        return $this->service->search($context, $arguments);
    }
}

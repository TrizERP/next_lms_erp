<?php

namespace App\Mcp\Tools;

use App\Mcp\AbstractMcpTool;
use App\Services\Mcp\ImageLibraryService;
use App\Services\Mcp\McpRequestContext;

/**
 * One Image Library picture in full, by the `image_id` image_library.search returned.
 *
 * Read-only, and the same rule as the search: a picture that is not listed, or that belongs to another institute, is answered
 * exactly like one that does not exist.
 */
class ImageLibraryGetTool extends AbstractMcpTool
{
    public function __construct(private readonly ImageLibraryService $service)
    {
    }

    public function name(): string
    {
        return ImageLibraryService::GET_TOOL;
    }

    public function description(): string
    {
        return 'One Image Library picture in full: the long description, every rendition with its URL, the licence, the '
            .'ready-to-paste `credit` line, the source and creator, and every topic it is aligned to. Use it to check a '
            .'picture image_library.search returned before putting it in a deck or video. A picture that is not listed or '
            .'not visible to this institute is reported as not found. Changes nothing.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'image_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The `image_id` of a hit from image_library.search.'],
            ],
            'required' => ['image_id'],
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

        return $this->service->get($context, $arguments);
    }
}

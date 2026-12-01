<?php

namespace App\Services\Mcp;

use App\Models\ImageLibrary\ImageAsset;
use App\Services\ImageLibrary\ImagePresenter;
use App\Services\ImageLibrary\ImageSearchService;

/**
 * The Image Library as the agent tools read it: the same search and the same presenter the REST controller uses.
 *
 * Nothing here decides who may see what. ImageSearchService and ImageAsset::visibleTo() do (the platform's listed pictures
 * plus the caller's own), and `status = active` is pinned on top because an agent builds for learners and a candidate,
 * quarantined or rejected picture is a working queue for the school that owns it, not something to put on a slide.
 */
final class EloquentImageLibraryReader implements ImageLibraryReader
{
    public function __construct(
        private readonly ImageSearchService $search,
        private readonly ImagePresenter $presenter,
    ) {
    }

    public function search(array $filters, int $tenant): array
    {
        // Merged over the caller's filters, so no argument can ask for the working queue.
        $page = $this->search->search(array_merge($filters, ['status' => ImageAsset::STATUS_ACTIVE, 'scope' => 'all']), $tenant);

        return ['total' => $page->total(), 'cards' => $this->presenter->cards($page->items(), $tenant)];
    }

    public function find(int $imageId, int $tenant): ?array
    {
        $asset = ImageAsset::query()
            ->visibleTo($tenant)
            ->where('status', ImageAsset::STATUS_ACTIVE)
            ->with(['files', 'alignments', 'provenance'])
            ->find($imageId);

        return $asset ? $this->presenter->detail($asset, $tenant) : null;
    }
}

<?php

namespace App\Services\Mcp;

/**
 * What the Image Library agent tools need from the library, and nothing more.
 *
 * The one implementation wraps ImageSearchService and ImagePresenter, which are final and read the database. This seam is
 * what lets the tools' own rules (use gating, visibility, limits, errors) be tested without one.
 */
interface ImageLibraryReader
{
    /**
     * @param  array<string, mixed>  $filters  as ImageSearchService::search() takes them
     * @return array{total: int, cards: array<int, array<string, mixed>>}  the presenter's cards, best match first
     */
    public function search(array $filters, int $tenant): array;

    /**
     * @return array<string, mixed>|null  the presenter's detail of one ACTIVE picture this school may see, otherwise null
     */
    public function find(int $imageId, int $tenant): ?array;
}

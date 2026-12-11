<?php

namespace App\Domain\Intelligence\Recommend;

/**
 * module => adapter. A module with no adapter is refused with a 422 that lists the ones that exist, so a product
 * learns immediately that, for example, `competency` is not answered by this deployment.
 */
final class RecommendAdapterRegistry
{
    /** The one task_type /recommend answers today: the resolvers rank a single best next action. */
    public const TASK_NEXT_BEST_ACTION = 'next_best_action';

    /** @var array<string, RecommendAdapter> */
    private array $adapters = [];

    /**
     * @param  iterable<RecommendAdapter>  $adapters
     */
    public function __construct(iterable $adapters = [])
    {
        foreach ($adapters as $adapter) {
            $this->adapters[$adapter->module()] = $adapter;
        }
    }

    public function find(string $module): ?RecommendAdapter
    {
        return $this->adapters[$module] ?? null;
    }

    /** @return array<int, string> */
    public function modules(): array
    {
        $modules = array_keys($this->adapters);
        sort($modules);

        return $modules;
    }
}

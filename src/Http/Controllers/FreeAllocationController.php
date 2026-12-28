<?php

namespace Xepare\PterodactylApiAddon\Http\Controllers;

use Pterodactyl\Models\Node;
use Pterodactyl\Transformers\Api\Application\AllocationTransformer;
use Xepare\PterodactylApiAddon\Http\Requests\GetFreeAllocationsRequest;
use Pterodactyl\Http\Controllers\Api\Application\ApplicationApiController;

class FreeAllocationController extends ApplicationApiController
{
    private const MAX_PER_PAGE = 1000;

    /**
     * Return all free allocations that exist for a given node.
     */
    public function __invoke(GetFreeAllocationsRequest $request, Node $node): array
    {
        $perPage = min((int) ($request->validated('per_page') ?? 50), self::MAX_PER_PAGE);
        $allocations = $node->allocations()->whereNull('server_id')->paginate($perPage);

        return $this->fractal->collection($allocations)
            ->transformWith($this->getTransformer(AllocationTransformer::class))
            ->toArray();
    }
}

<?php

namespace Xepare\PterodactylApiAddon\Http\Requests;

use Pterodactyl\Http\Requests\Api\Application\Allocations\GetAllocationsRequest;

class GetFreeAllocationsRequest extends GetAllocationsRequest
{
    public function rules(): array
    {
        return [
            'per_page' => 'nullable|integer|min:1',
        ];
    }
}

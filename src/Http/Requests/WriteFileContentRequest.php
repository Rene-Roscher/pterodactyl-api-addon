<?php

namespace Xepare\PterodactylApiAddon\Http\Requests;

use Pterodactyl\Models\Permission;
use Pterodactyl\Contracts\Http\ClientPermissionsRequest;
use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;

class WriteFileContentRequest extends ClientApiRequest implements ClientPermissionsRequest
{
    /**
     * Returns the permissions string indicating which permission should be used to
     * validate that the authenticated user has permission to perform this action aganist
     * the given resource (server).
     */
    public function permission(): string
    {
        return Permission::ACTION_FILE_CREATE;
    }

    /**
     * If no content is passed that is fine since it just means we want to set the
     * file to be empty.
     */
    public function rules(): array
    {
        return [
            'file' => 'required|string',
            'content' => 'nullable|string',
        ];
    }
}

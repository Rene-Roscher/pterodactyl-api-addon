<?php

namespace Xepare\PterodactylApiAddon\Http\Requests;

use IPTools\Range;
use Pterodactyl\Models\User;
use Pterodactyl\Models\ApiKey;
use Illuminate\Validation\Validator;
use IPTools\Exception\IpToolsException;
use Pterodactyl\Services\Acl\Api\AdminAcl as Acl;
use Pterodactyl\Http\Requests\Api\Application\ApplicationApiRequest;

class StoreUsersApiKeyRequest extends ApplicationApiRequest
{
    protected ?string $resource = Acl::RESOURCE_USERS;

    protected int $permission = Acl::WRITE;

    /**
     * Application keys are restricted by their ACL, account keys of an administrator are
     * not. Do not allow an application key to create one, it could be used to get around
     * the permissions assigned to the application key.
     */
    public function authorize(): bool
    {
        if (!parent::authorize()) {
            return false;
        }

        $token = $this->user()->currentAccessToken();
        if (!$token instanceof ApiKey || $token->key_type === ApiKey::TYPE_ACCOUNT) {
            return true;
        }

        return !$this->parameter('user', User::class)->root_admin;
    }

    public function rules(): array
    {
        $rules = ApiKey::getRules();

        return [
            'description' => $rules['memo'],
            'allowed_ips' => [...$rules['allowed_ips'], 'max:50'],
            'allowed_ips.*' => 'string',
        ];
    }

    /**
     * Check that each of the values entered is actually valid.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if (!is_array($ips = $this->input('allowed_ips'))) {
                return;
            }

            foreach ($ips as $index => $ip) {
                // Already reported by the "string" rule.
                if (!is_string($ip)) {
                    continue;
                }

                $valid = true;
                try {
                    Range::parse($ip);
                } catch (IpToolsException|\TypeError) {
                    $valid = false;
                }

                $validator->errors()->addIf(!$valid, "allowed_ips.{$index}", '"' . $ip . '" is not a valid IP address or CIDR range.');
            }
        });
    }
}

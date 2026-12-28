<?php

namespace Xepare\PterodactylApiAddon\Tests\Integration\Api\Application;

use Pterodactyl\Models\Node;
use Pterodactyl\Models\User;
use Pterodactyl\Models\ApiKey;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Services\Acl\Api\AdminAcl;
use PHPUnit\Framework\Attributes\DataProvider;
use Pterodactyl\Tests\Integration\Api\Application\ApplicationApiIntegrationTestCase;

/**
 * The Panel rolls back every open transaction when it renders an exception, this includes
 * the one wrapping the test. Only make a single failing request per test and make it the
 * last one, there is no data left in the database afterwards.
 */
class ApplicationApiSecurityRegressionTest extends ApplicationApiIntegrationTestCase
{
    #[DataProvider('routeDataProvider')]
    public function testUnauthenticatedRequestIsRejected(string $method, string $route): void
    {
        $uri = $this->uri($route);

        $this->withoutHeader('Authorization')
            ->json($method, $uri)
            ->assertUnauthorized();
    }

    #[DataProvider('routeDataProvider')]
    public function testNonAdminAccountTokenIsRejected(string $method, string $route): void
    {
        $uri = $this->uri($route);

        $this->authenticateWithAccountToken(User::factory()->create(['root_admin' => false]));

        $this->json($method, $uri, ['description' => 'Denied', 'allowed_ips' => []])
            ->assertForbidden();
    }

    #[DataProvider('routeDataProvider')]
    public function testNonAdminSessionIsRejected(string $method, string $route): void
    {
        $uri = $this->uri($route);

        $this->actingAs(User::factory()->create(['root_admin' => false]))
            ->json($method, $uri, ['description' => 'Denied', 'allowed_ips' => []])
            ->assertForbidden();
    }

    #[DataProvider('aclDataProvider')]
    public function testApplicationTokenWithoutRequiredPermissionIsRejected(string $method, string $route, array $permissions): void
    {
        $uri = $this->uri($route);

        $this->createNewDefaultApiKey($this->getApiUser(), $permissions);

        $this->json($method, $uri, ['description' => 'Denied', 'allowed_ips' => []])
            ->assertForbidden();
    }

    public function testApplicationTokenWithReadPermissionCanListKeys(): void
    {
        $target = User::factory()->create();
        $key = $target->createToken('Existing', [])->accessToken;

        $this->createNewDefaultApiKey($this->getApiUser(), ['r_users' => AdminAcl::READ]);

        $this->getJson("/api/application/users/{$target->id}/api-keys")
            ->assertOk()
            ->assertJsonPath('object', 'list')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.identifier', $key->identifier);
    }

    public function testApplicationTokenWithWritePermissionCanCreateAndDeleteKeys(): void
    {
        $target = User::factory()->create();

        $response = $this->postJson("/api/application/users/{$target->id}/api-keys", [
            'description' => 'Regression Key',
            'allowed_ips' => ['127.0.0.1', '192.168.0.0/24'],
        ]);

        $response->assertOk();
        $response->assertJsonPath('object', ApiKey::RESOURCE_NAME);
        $response->assertJsonPath('attributes.description', 'Regression Key');
        $response->assertJsonPath('attributes.allowed_ips', ['127.0.0.1', '192.168.0.0/24']);

        $identifier = $response->json('attributes.identifier');
        $secret = $response->json('meta.secret_token');

        $this->assertTrue(ApiKey::findToken($identifier . $secret)?->user->is($target));
        $this->assertDatabaseHas('api_keys', [
            'user_id' => $target->id,
            'key_type' => ApiKey::TYPE_ACCOUNT,
            'identifier' => $identifier,
            'memo' => 'Regression Key',
        ]);

        $list = $this->getJson("/api/application/users/{$target->id}/api-keys");
        $list->assertOk();
        $this->assertStringNotContainsString($secret, $list->getContent());

        $this->deleteJson("/api/application/users/{$target->id}/api-keys/{$identifier}")
            ->assertNoContent();

        $this->assertDatabaseMissing('api_keys', ['identifier' => $identifier]);
    }

    public function testKeyCreationAndDeletionIsVisibleInTargetUserActivity(): void
    {
        $target = User::factory()->create();

        $identifier = $this->postJson("/api/application/users/{$target->id}/api-keys", [
            'description' => 'Activity',
            'allowed_ips' => [],
        ])->assertOk()->json('attributes.identifier');

        $this->deleteJson("/api/application/users/{$target->id}/api-keys/{$identifier}")->assertNoContent();

        $logs = $target->activity()->get();

        $this->assertEqualsCanonicalizing(
            ['user:api-key.create', 'user:api-key.delete'],
            $logs->pluck('event')->all()
        );
        $logs->each(function (ActivityLog $log) use ($identifier) {
            $this->assertTrue($log->actor->is($this->getApiUser()));
            $this->assertSame($identifier, $log->properties->get('identifier'));
        });
    }

    public function testApplicationTokenCannotCreateKeyForAdministrator(): void
    {
        $admin = User::factory()->admin()->create();

        $this->postJson("/api/application/users/{$admin->id}/api-keys", [
            'description' => 'Escalation',
            'allowed_ips' => [],
        ])->assertForbidden();
    }

    public function testAdministratorAccountTokenCanCreateKeyForAdministrator(): void
    {
        $admin = User::factory()->admin()->create();

        $this->authenticateWithAccountToken($this->getApiUser());

        $this->postJson("/api/application/users/{$admin->id}/api-keys", [
            'description' => 'Allowed',
            'allowed_ips' => [],
        ])->assertOk();

        $this->assertSame(1, $admin->apiKeys()->count());
    }

    #[DataProvider('invalidAllowedIpDataProvider')]
    public function testInvalidAllowedIpIsRejected(mixed $ip): void
    {
        $target = User::factory()->create();

        $this->postJson("/api/application/users/{$target->id}/api-keys", [
            'description' => 'Invalid IP',
            'allowed_ips' => [$ip],
        ])->assertUnprocessable()
            ->assertJsonPath('errors.0.meta.source_field', 'allowed_ips.0');
    }

    public function testKeyOfAnotherUserCannotBeDeleted(): void
    {
        $target = User::factory()->create();
        $other = User::factory()->create()->createToken('Other', [])->accessToken;

        $this->deleteJson("/api/application/users/{$target->id}/api-keys/{$other->identifier}")
            ->assertNotFound();
    }

    public function testApplicationKeysCannotBeDeleted(): void
    {
        $target = User::factory()->create();
        $key = $this->createApiKey($target);

        $this->deleteJson("/api/application/users/{$target->id}/api-keys/{$key->identifier}")
            ->assertNotFound();
    }

    public function testApplicationKeysAreNotListed(): void
    {
        $target = User::factory()->create();
        $this->createApiKey($target);

        $this->getJson("/api/application/users/{$target->id}/api-keys")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function testFreeAllocationsRouteReturnsOnlyUnassignedAllocations(): void
    {
        $server = $this->createServerModel();
        $free = Allocation::factory()->create(['node_id' => $server->node_id, 'server_id' => null]);
        $server->allocation->update(['server_id' => $server->id]);

        $this->createNewDefaultApiKey($this->getApiUser(), ['r_allocations' => AdminAcl::READ]);

        $this->getJson("/api/application/nodes/{$server->node_id}/allocations/free")
            ->assertOk()
            ->assertJsonPath('object', 'list')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.id', $free->id);
    }

    #[DataProvider('perPageDataProvider')]
    public function testFreeAllocationsPageSizeIsLimited(string $query, int $expected): void
    {
        $this->getJson($this->uri('/nodes/{node}/allocations/free') . $query)
            ->assertOk()
            ->assertJsonPath('meta.pagination.per_page', $expected);
    }

    #[DataProvider('invalidPerPageDataProvider')]
    public function testInvalidFreeAllocationsPageSizeIsRejected(string $query): void
    {
        $this->getJson($this->uri('/nodes/{node}/allocations/free') . $query)
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.meta.source_field', 'per_page');
    }

    public static function routeDataProvider(): array
    {
        return [
            'list keys' => ['GET', '/users/{user}/api-keys'],
            'create key' => ['POST', '/users/{user}/api-keys'],
            'delete key' => ['DELETE', '/users/{user}/api-keys/{identifier}'],
            'free allocations' => ['GET', '/nodes/{node}/allocations/free'],
        ];
    }

    public static function aclDataProvider(): array
    {
        return [
            'list keys without permission' => ['GET', '/users/{user}/api-keys', ['r_users' => AdminAcl::NONE]],
            'create key with read' => ['POST', '/users/{user}/api-keys', ['r_users' => AdminAcl::READ]],
            'delete key with read' => ['DELETE', '/users/{user}/api-keys/{identifier}', ['r_users' => AdminAcl::READ]],
            'free allocations without permission' => ['GET', '/nodes/{node}/allocations/free', ['r_allocations' => AdminAcl::NONE]],
        ];
    }

    public static function invalidAllowedIpDataProvider(): array
    {
        return [
            'no ip' => ['not-an-ip'],
            'prefix out of range' => ['1.1.1.1/99'],
            'reversed range' => ['1.1.1.1-0.0.0.1'],
            'number out of range' => [str_repeat('9', 100)],
            'null' => [null],
            'integer' => [5],
            'nested array' => [['1.1.1.1']],
        ];
    }

    public static function perPageDataProvider(): array
    {
        return [
            'default' => ['', 50],
            'empty' => ['?per_page=', 50],
            'custom' => ['?per_page=10', 10],
            'too large' => ['?per_page=1000000', 1000],
        ];
    }

    public static function invalidPerPageDataProvider(): array
    {
        return [
            'zero' => ['?per_page=0'],
            'negative' => ['?per_page=-1'],
            'string' => ['?per_page=abc'],
            'array' => ['?per_page[]=1'],
        ];
    }

    /**
     * Replaces the placeholders with models that exist, a rejected request can not be
     * mistaken for one that failed because of missing data.
     */
    private function uri(string $route): string
    {
        $user = User::factory()->create();
        $key = $user->createToken('Existing', [])->accessToken;
        $node = Node::factory()->create(['location_id' => Location::factory()->create()->id]);

        return '/api/application' . strtr($route, [
            '{user}' => $user->id,
            '{identifier}' => $key->identifier,
            '{node}' => $node->id,
        ]);
    }

    private function authenticateWithAccountToken(User $user): void
    {
        $token = $user->createToken('Account Token', []);

        $this->withHeader('Authorization', 'Bearer ' . $token->accessToken->identifier . $token->plainTextToken);
    }
}

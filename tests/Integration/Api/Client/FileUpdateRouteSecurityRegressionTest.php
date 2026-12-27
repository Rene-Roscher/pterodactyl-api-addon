<?php

namespace Xepare\PterodactylApiAddon\Tests\Integration\Api\Client;

use Pterodactyl\Models\User;
use Illuminate\Http\Response;
use Pterodactyl\Models\ApiKey;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Permission;
use GuzzleHttp\Psr7\Response as Psr7Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Pterodactyl\Repositories\Wings\DaemonFileRepository;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;

class FileUpdateRouteSecurityRegressionTest extends ClientApiIntegrationTestCase
{
    public function testUnauthenticatedRequestCannotAccessFileUpdateRoute(): void
    {
        [, $server] = $this->generateTestAccount();

        $this->postJson("/api/client/servers/{$server->uuid}/files/update", [
            'file' => '/config.yml',
            'content' => 'name: demo',
        ])->assertUnauthorized();
    }

    public function testServerOwnerWithValidSessionCanUpdateFile(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->expectFileWrite($server, '/config.yml', 'name: demo');

        $this->actingAs($user)
            ->postJson("/api/client/servers/{$server->uuid}/files/update", [
                'file' => '/config.yml',
                'content' => 'name: demo',
            ])
            ->assertStatus(Response::HTTP_NO_CONTENT);
    }

    public function testValidAccountTokenCannotUpdateFilesForUnrelatedServer(): void
    {
        $attacker = User::factory()->create();
        [, $victimServer] = $this->generateTestAccount();

        $this->authenticateWithAccountToken($attacker);

        $this->postJson("/api/client/servers/{$victimServer->uuid}/files/update", [
            'file' => '/config.yml',
            'content' => 'name: blocked',
        ])->assertNotFound();
    }

    public function testServerOwnerWithValidAccountTokenCanUpdateFile(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->expectFileWrite($server, '/config.yml', 'name: demo');
        $this->authenticateWithAccountToken($user);

        $this->postJson("/api/client/servers/{$server->uuid}/files/update", [
            'file' => '/config.yml',
            'content' => 'name: demo',
        ])->assertNoContent();
    }

    #[DataProvider('contentDataProvider')]
    public function testContentIsWrittenUnchanged(string $identifier, ?string $content): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->expectFileWrite($server, '/config.yml', $content ?? '');

        $this->actingAs($user)
            ->postJson("/api/client/servers/{$server->{$identifier}}/files/update", [
                'file' => '/config.yml',
                'content' => $content,
            ])
            ->assertNoContent();
    }

    public function testInvalidContentIsRejected(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->actingAs($user)
            ->postJson("/api/client/servers/{$server->uuid}/files/update", [
                'file' => '/config.yml',
                'content' => ['invalid'],
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.meta.source_field', 'content');
    }

    public function testSubuserWithoutFileCreatePermissionIsRejected(): void
    {
        [$user, $server] = $this->generateTestAccount([Permission::ACTION_WEBSOCKET_CONNECT]);

        $this->actingAs($user)
            ->postJson("/api/client/servers/{$server->uuid}/files/update", [
                'file' => '/config.yml',
                'content' => 'name: blocked',
            ])
            ->assertStatus(Response::HTTP_FORBIDDEN);
    }

    public function testSubuserWithFileCreatePermissionCanUpdateFiles(): void
    {
        [$user, $server] = $this->generateTestAccount([Permission::ACTION_FILE_CREATE]);

        $this->expectFileWrite($server, '/config.yml', 'name: allowed');

        $this->actingAs($user)
            ->postJson("/api/client/servers/{$server->uuid}/files/update", [
                'file' => '/config.yml',
                'content' => 'name: allowed',
            ])
            ->assertStatus(Response::HTTP_NO_CONTENT);
    }

    public function testApplicationApiTokenIsRejectedOnClientFileRoute(): void
    {
        $user = User::factory()->create();
        [, $server] = $this->generateTestAccount();

        $applicationKey = ApiKey::factory()->create([
            'user_id' => $user->id,
            'key_type' => ApiKey::TYPE_APPLICATION,
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $applicationKey->identifier . decrypt($applicationKey->token))
            ->postJson("/api/client/servers/{$server->uuid}/files/update", [
                'file' => '/config.yml',
                'content' => 'name: blocked',
            ])
            ->assertStatus(Response::HTTP_FORBIDDEN);
    }

    public function testRequestValidationRunsBeforeFileWrite(): void
    {
        [$user, $server] = $this->generateTestAccount([Permission::ACTION_FILE_CREATE]);

        $this->actingAs($user)
            ->postJson("/api/client/servers/{$server->uuid}/files/update", [
                'content' => 'missing file path',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.meta.source_field', 'file');
    }

    public static function contentDataProvider(): array
    {
        return [
            'zero' => ['uuid', '0'],
            'empty' => ['uuid', ''],
            'null' => ['uuid', null],
            'whitespace with uuid' => ['uuid', "  name: demo\n"],
            'whitespace with short uuid' => ['uuidShort', "  name: demo\n"],
            'whitespace with identifier' => ['identifier', "  name: demo\n"],
        ];
    }

    private function authenticateWithAccountToken(User $user): void
    {
        $token = $user->createToken('Client Key', []);
        $this->withHeader('Authorization', 'Bearer ' . $token->accessToken->identifier . $token->plainTextToken);
    }

    private function expectFileWrite(Server $server, string $file, string $content): void
    {
        $mock = $this->mock(DaemonFileRepository::class);

        $mock->expects('setServer')
            ->with(\Mockery::on(fn (Server $value) => $value->is($server)))
            ->andReturnSelf();

        $mock->expects('putContent')
            ->with($file, $content)
            ->andReturn(new Psr7Response());
    }
}

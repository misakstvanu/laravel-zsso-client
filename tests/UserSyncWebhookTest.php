<?php

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Misakstvanu\ZssoClient\Contracts\SyncsSsoUser;
use Misakstvanu\ZssoClient\SsoUser;
use Misakstvanu\ZssoClient\Webhooks\SyncUserFromWebhook;
use Misakstvanu\ZssoClient\Webhooks\WebhookEnvelope;
use Misakstvanu\ZssoClient\Webhooks\WebhookRegistry;
use Misakstvanu\ZssoClient\ZssoClientServiceProvider;

/**
 * A `SyncsSsoUser` that remembers what it was handed.
 */
class RecordingUserSync implements SyncsSsoUser
{
    /**
     * @var list<array{0: SsoUser, 1: CarbonInterface}>
     */
    public array $synced = [];

    public function sync(SsoUser $user, CarbonInterface $asOf): void
    {
        $this->synced[] = [$user, $asOf];
    }
}

/**
 * @param  array<string, mixed>  $overrides
 */
function userUpdatedEnvelope(array $overrides = []): WebhookEnvelope
{
    return WebhookEnvelope::fromArray(array_merge([
        'id' => '0192a3f4-aaaa-7bbb-8ccc-ddddeeee0001',
        'type' => SyncUserFromWebhook::TYPE,
        'app' => 'zsso',
        'occurred_at' => '2026-12-13T10:00:00+01:00',
        'data' => [
            'sub' => '0192a3f4-1111-2222-3333-444455556666',
            'user' => [
                'email' => 'jana@example.cz',
                'email_verified' => true,
                'name' => 'Jana Nováková',
            ],
        ],
    ], $overrides));
}

test('the handler hands the described user and the change time to the binding', function () {
    $sync = new RecordingUserSync;

    (new SyncUserFromWebhook($sync))->handle(userUpdatedEnvelope());

    expect($sync->synced)->toHaveCount(1);

    [$user, $asOf] = $sync->synced[0];

    expect($user->sub)->toBe('0192a3f4-1111-2222-3333-444455556666')
        ->and($user->email)->toBe('jana@example.cz')
        ->and($user->emailVerified)->toBeTrue()
        ->and($user->name)->toBe('Jana Nováková')
        ->and($user->raw)->not->toHaveKey('nickname')
        ->and($asOf->toIso8601String())->toBe('2026-12-13T10:00:00+01:00');
});

test('the envelope subject wins over a sub inside the user', function () {
    $sync = new RecordingUserSync;

    (new SyncUserFromWebhook($sync))->handle(userUpdatedEnvelope([
        'data' => ['sub' => 'the-real-sub', 'user' => ['sub' => 'another-sub', 'email' => 'a@b.cz']],
    ]));

    expect($sync->synced[0][0]->sub)->toBe('the-real-sub');
});

test('an envelope from an app other than zSSO is ignored', function () {
    Log::spy();
    $sync = new RecordingUserSync;

    (new SyncUserFromWebhook($sync))->handle(userUpdatedEnvelope(['app' => 'zirafa']));

    expect($sync->synced)->toBe([]);
    Log::shouldHaveReceived('warning')->once();
});

test('the server slug is configurable', function () {
    config(['zsso.server_slug' => 'sso']);
    $sync = new RecordingUserSync;

    (new SyncUserFromWebhook($sync))->handle(userUpdatedEnvelope(['app' => 'zsso']));
    (new SyncUserFromWebhook($sync))->handle(userUpdatedEnvelope(['app' => 'sso']));

    expect($sync->synced)->toHaveCount(1);
});

test('an envelope without a subject or a user is ignored', function (array $data) {
    $sync = new RecordingUserSync;

    (new SyncUserFromWebhook($sync))->handle(userUpdatedEnvelope(['data' => $data]));

    expect($sync->synced)->toBe([]);
})->with([
    'no sub' => [['user' => ['email' => 'a@b.cz']]],
    'empty sub' => [['sub' => '', 'user' => ['email' => 'a@b.cz']]],
    'no user' => [['sub' => 'abc']],
]);

test('the handler is registered once every provider has booted, when the app binds SyncsSsoUser', function () {
    expect(app(WebhookRegistry::class)->handles(SyncUserFromWebhook::TYPE))->toBeFalse();

    // On an app that has already booted, `booted()` runs its callback at once,
    // which is what booting the provider again after the binding stands for.
    $this->app->bind(SyncsSsoUser::class, RecordingUserSync::class);
    (new ZssoClientServiceProvider($this->app))->boot();

    expect($this->app->make(WebhookRegistry::class)->handles(SyncUserFromWebhook::TYPE))->toBeTrue();
});

test('a delivered zsso.user.updated reaches the binding', function () {
    config([
        'zsso.server_url' => 'https://zsso.test',
        'zsso.client_id' => 'this-app-client-id',
        'zsso.client_secret' => 'this-app-secret',
        'zsso.app_slug' => 'zirafa',
    ]);

    fakeIntegrationServer(apps: [[
        'slug' => 'zsso',
        'client_id' => 'zsso-client-id',
        'name' => 'zSSO',
        'base_url' => 'https://zsso.test',
        'login_url' => 'https://zsso.test/login',
        'integration_url' => null,
        'webhook_url' => null,
        'icon' => null,
    ]]);

    $sync = new RecordingUserSync;
    app()->instance(SyncsSsoUser::class, $sync);
    app(WebhookRegistry::class)->listen(SyncUserFromWebhook::TYPE, SyncUserFromWebhook::class);

    $this->withToken(integrationToken('zsso-client-id'))
        ->postJson('/api/integration/v1/webhooks', userUpdatedEnvelope()->toArray())
        ->assertOk()
        ->assertJson(['message' => 'Webhook handled.']);

    expect($sync->synced)->toHaveCount(1);
});

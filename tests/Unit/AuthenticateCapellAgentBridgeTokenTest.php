<?php

declare(strict_types=1);

use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\AgentBridge\Data\AuthenticatedAgentBridgeClientData;
use Capell\AgentBridge\Http\Middleware\AuthenticateCapellAgentBridgeToken;
use Capell\AgentBridge\Models\CapellAgentBridgeToken;
use Capell\AgentBridge\Tests\Fixtures\PanelUser;
use Capell\AgentBridge\Tests\Fixtures\RoleUser;
use Capell\AgentBridge\Tests\Fixtures\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

it('rejects requests without an agent bridge bearer token', function (): void {
    $response = (new AuthenticateCapellAgentBridgeToken)->handle(
        Request::create('/agent-bridge/capell'),
        fn (Request $request): never => throw new RuntimeException('Next middleware should not be called.'),
    );

    expect($response->getStatusCode())->toBe(401)
        ->and($response->getContent())->toBe(__('capell-agent-bridge::messages.auth.missing_bearer_token'))
        ->and($response->headers->get('WWW-Authenticate'))->toBe('Bearer realm="capell-agent-bridge", error="invalid_token"');
});

it('rejects invalid agent bridge bearer tokens with a translated message', function (): void {
    $response = (new AuthenticateCapellAgentBridgeToken)->handle(
        Request::create('/agent-bridge/capell', server: ['HTTP_AUTHORIZATION' => 'Bearer invalid-token']),
        fn (Request $request): never => throw new RuntimeException('Next middleware should not be called.'),
    );

    expect($response->getStatusCode())->toBe(401)
        ->and($response->getContent())->toBe(__('capell-agent-bridge::messages.auth.invalid_bearer_token'))
        ->and($response->headers->get('WWW-Authenticate'))->toBe('Bearer realm="capell-agent-bridge", error="invalid_token"');
});

it('rejects agent bridge bearer tokens without a linked user with a translated message', function (): void {
    $token = new CapellAgentBridgeToken;
    $token->forceFill([
        'name' => 'Orphaned middleware token',
        'token_hash' => CapellAgentBridgeToken::hashPlainTextToken('orphaned-token'),
        'user_type' => User::class,
        'user_id' => 999_999,
        'scopes' => ['capell.pages.read'],
    ]);
    $token->save();

    $response = (new AuthenticateCapellAgentBridgeToken)->handle(
        Request::create('/agent-bridge/capell', server: ['HTTP_AUTHORIZATION' => 'Bearer orphaned-token']),
        fn (Request $request): never => throw new RuntimeException('Next middleware should not be called.'),
    );

    expect($response->getStatusCode())->toBe(401)
        ->and($response->getContent())->toBe(__('capell-agent-bridge::messages.auth.unlinked_user'))
        ->and($response->headers->get('WWW-Authenticate'))->toBe('Bearer realm="capell-agent-bridge", error="invalid_token"');
});

it('authenticates valid agent bridge bearer tokens and binds client context', function (): void {
    $user = User::query()->create([
        'name' => 'Middleware User',
        'email' => 'middleware@example.test',
        'password' => 'secret',
    ]);
    $token = new CapellAgentBridgeToken;
    $token->forceFill([
        'name' => 'Middleware token',
        'token_hash' => CapellAgentBridgeToken::hashPlainTextToken('plain-token'),
        'scopes' => ['capell.pages.read'],
    ]);
    $token->user()->associate($user);
    $token->save();

    $contextWasBoundDuringRequest = false;

    $response = (new AuthenticateCapellAgentBridgeToken)->handle(
        Request::create('/agent-bridge/capell', server: ['HTTP_AUTHORIZATION' => 'Bearer plain-token']),
        function (Request $request) use ($token, &$contextWasBoundDuringRequest): Response {
            $contextWasBoundDuringRequest = resolve(CapellAgentBridgeToken::class)->is($token);

            return response('ok');
        },
    );

    expect($response->getStatusCode())->toBe(200)
        ->and($token->refresh()->last_used_at)->not->toBeNull()
        ->and($contextWasBoundDuringRequest)->toBeTrue()
        ->and(app()->bound(CapellAgentBridgeToken::class))->toBeFalse();
});

it('clears bound agent bridge request context after the middleware pipeline returns', function (): void {
    $user = User::query()->create([
        'name' => 'Context Cleanup User',
        'email' => 'context-cleanup@example.test',
        'password' => 'secret',
    ]);
    $token = new CapellAgentBridgeToken;
    $token->forceFill([
        'name' => 'Context cleanup token',
        'token_hash' => CapellAgentBridgeToken::hashPlainTextToken('cleanup-token'),
        'scopes' => ['capell.pages.read'],
    ]);
    $token->user()->associate($user);
    $token->save();

    (new AuthenticateCapellAgentBridgeToken)->handle(
        Request::create('/agent-bridge/capell', server: ['HTTP_AUTHORIZATION' => 'Bearer cleanup-token']),
        fn (Request $request): Response => response('ok'),
    );

    expect(app()->bound(CapellAgentBridgeToken::class))->toBeFalse()
        ->and(app()->bound(AuthenticatedAgentBridgeClientData::class))->toBeFalse();
});

it('hashes agent bridge tokens with the application key', function (): void {
    expect(CapellAgentBridgeToken::hashPlainTextToken('plain-token'))
        ->toBe(hash_hmac('sha256', 'plain-token', (string) config('app.key')))
        ->not->toBe(CapellAgentBridgeToken::legacyHashPlainTextToken('plain-token'));
});

it('authenticates legacy sha256 token hashes and upgrades them on use', function (): void {
    config()->set('capell-agent-bridge.accept_legacy_token_hashes', true);

    $user = User::query()->create([
        'name' => 'Legacy Middleware User',
        'email' => 'legacy-middleware@example.test',
        'password' => 'secret',
    ]);
    $token = new CapellAgentBridgeToken;
    $token->forceFill([
        'name' => 'Legacy middleware token',
        'token_hash' => CapellAgentBridgeToken::legacyHashPlainTextToken('legacy-token'),
        'scopes' => ['capell.pages.read'],
    ]);
    $token->user()->associate($user);
    $token->save();

    $response = (new AuthenticateCapellAgentBridgeToken)->handle(
        Request::create('/agent-bridge/capell', server: ['HTTP_AUTHORIZATION' => 'Bearer legacy-token']),
        fn (Request $request): Response => response('ok'),
    );

    expect($response->getStatusCode())->toBe(200)
        ->and($token->refresh()->token_hash)->toBe(CapellAgentBridgeToken::hashPlainTextToken('legacy-token'));
});

it('rejects legacy sha256 token hashes when the compatibility flag is disabled', function (): void {
    config()->set('capell-agent-bridge.accept_legacy_token_hashes', false);

    $user = User::query()->create([
        'name' => 'Rejected Legacy User',
        'email' => 'rejected-legacy@example.test',
        'password' => 'secret',
    ]);
    $token = new CapellAgentBridgeToken;
    $token->forceFill([
        'name' => 'Rejected legacy token',
        'token_hash' => CapellAgentBridgeToken::legacyHashPlainTextToken('rejected-legacy-token'),
        'scopes' => ['capell.pages.read'],
    ]);
    $token->user()->associate($user);
    $token->save();

    $response = (new AuthenticateCapellAgentBridgeToken)->handle(
        Request::create('/agent-bridge/capell', server: ['HTTP_AUTHORIZATION' => 'Bearer rejected-legacy-token']),
        fn (Request $request): Response => response('ok'),
    );

    expect($response->getStatusCode())->toBe(401);
});

it('rejects revoked or disabled tokens', function (): void {
    $user = User::query()->create([
        'name' => 'Revoked Middleware User',
        'email' => 'revoked-middleware@example.test',
        'password' => 'secret',
    ]);
    $token = new CapellAgentBridgeToken;
    $token->forceFill([
        'name' => 'Revoked middleware token',
        'token_hash' => CapellAgentBridgeToken::hashPlainTextToken('revoked-token'),
        'scopes' => ['capell.pages.read'],
        'is_enabled' => false,
        'revoked_at' => now(),
    ]);
    $token->user()->associate($user);
    $token->save();

    $response = (new AuthenticateCapellAgentBridgeToken)->handle(
        Request::create('/agent-bridge/capell', server: ['HTTP_AUTHORIZATION' => 'Bearer revoked-token']),
        fn (Request $request): Response => response('ok'),
    );

    expect($response->getStatusCode())->toBe(401);
});

it('skips last_used_at update when recently used within throttle window', function (): void {
    config()->set('capell-agent-bridge.last_used_throttle_minutes', 5);

    $user = User::query()->create([
        'name' => 'Throttle User',
        'email' => 'throttle-last-used@example.test',
        'password' => 'secret',
    ]);

    $recentTimestamp = CarbonImmutable::now()->subMinutes(2);

    $token = new CapellAgentBridgeToken;
    $token->forceFill([
        'name' => 'Throttle last_used token',
        'token_hash' => CapellAgentBridgeToken::hashPlainTextToken('throttle-last-used-token'),
        'scopes' => ['capell.pages.read'],
        'last_used_at' => $recentTimestamp,
    ]);
    $token->user()->associate($user);
    $token->save();

    (new AuthenticateCapellAgentBridgeToken)->handle(
        Request::create('/agent-bridge/capell', server: ['HTTP_AUTHORIZATION' => 'Bearer throttle-last-used-token']),
        fn (Request $request): Response => response('ok'),
    );

    $token->refresh();

    throw_if($token->last_used_at === null, RuntimeException::class, 'Expected token last_used_at to remain populated.');

    expect($token->last_used_at->format('Y-m-d H:i:s'))->toBe($recentTimestamp->format('Y-m-d H:i:s'));
});

it('updates last_used_at when outside the throttle window', function (): void {
    config()->set('capell-agent-bridge.last_used_throttle_minutes', 5);

    $user = User::query()->create([
        'name' => 'Stale Throttle User',
        'email' => 'stale-throttle@example.test',
        'password' => 'secret',
    ]);

    $staleTimestamp = CarbonImmutable::now()->subMinutes(10);

    $token = new CapellAgentBridgeToken;
    $token->forceFill([
        'name' => 'Stale last_used token',
        'token_hash' => CapellAgentBridgeToken::hashPlainTextToken('stale-last-used-token'),
        'scopes' => ['capell.pages.read'],
        'last_used_at' => $staleTimestamp,
    ]);
    $token->user()->associate($user);
    $token->save();

    (new AuthenticateCapellAgentBridgeToken)->handle(
        Request::create('/agent-bridge/capell', server: ['HTTP_AUTHORIZATION' => 'Bearer stale-last-used-token']),
        fn (Request $request): Response => response('ok'),
    );

    $token->refresh();

    throw_if($token->last_used_at === null, RuntimeException::class, 'Expected token last_used_at to be populated.');

    expect($token->last_used_at->format('Y-m-d H:i:s'))->not->toBe($staleTimestamp->format('Y-m-d H:i:s'));
});

it('stops a key when its owner may no longer sign in to the admin', function (): void {
    resolve(PanelRegistry::class)->register(Panel::make()->id(AdminPanelEntrypoint::panel())->path('admin'));
    $user = PanelUser::query()->create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'secret']);
    $token = new CapellAgentBridgeToken;
    $token->forceFill([
        'name' => 'Key of Ada',
        'token_hash' => CapellAgentBridgeToken::hashPlainTextToken('key-of-ada'),
        'scopes' => ['capell.pages.read'],
    ]);
    $token->user()->associate($user);
    $token->save();
    $ask = fn (): SymfonyResponse => (new AuthenticateCapellAgentBridgeToken)->handle(
        Request::create('/agent-bridge/capell', server: ['HTTP_AUTHORIZATION' => 'Bearer key-of-ada']),
        fn (Request $request): Response => response('ok'),
    );

    expect($ask()->getStatusCode())->toBe(200);

    $user->update(['name' => 'Left the team']);

    expect($ask()->getStatusCode())->toBe(401)
        ->and($ask()->getContent())->toBe(__('capell-agent-bridge::messages.auth.owner_cannot_sign_in'));
});

it('keeps a key working on a node that has no admin', function (): void {
    $user = PanelUser::query()->create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'secret']);
    $token = new CapellAgentBridgeToken;
    $token->forceFill([
        'name' => 'Key of Ada',
        'token_hash' => CapellAgentBridgeToken::hashPlainTextToken('key-of-ada'),
        'scopes' => ['capell.pages.read'],
    ]);
    $token->user()->associate($user);
    $token->save();

    $status = (new AuthenticateCapellAgentBridgeToken)->handle(
        Request::create('/agent-bridge/capell', server: ['HTTP_AUTHORIZATION' => 'Bearer key-of-ada']),
        fn (Request $request): Response => response('ok'),
    )->getStatusCode();

    expect($status)->toBe(200);
});

/** The answer to a request with a key of this person, on a node where no admin panel is registered. */
function answerWithoutAdmin(FilamentUser&Model $owner): Response
{
    expect(Filament::getPanels())->toBe([]);
    $token = new CapellAgentBridgeToken;
    $token->forceFill([
        'name' => 'Key of a colleague',
        'token_hash' => CapellAgentBridgeToken::hashPlainTextToken('key-of-a-colleague'),
        'scopes' => ['capell.pages.read'],
    ]);
    $token->user()->associate($owner);
    $token->save();

    $response = (new AuthenticateCapellAgentBridgeToken)->handle(
        Request::create('/agent-bridge/capell', server: ['HTTP_AUTHORIZATION' => 'Bearer key-of-a-colleague']),
        fn (Request $request): Response => response('ok'),
    );
    assert($response instanceof Response);

    return $response;
}

it('refuses the key of a person who may no longer sign in, on a node that has no admin', function (): void {
    $owner = PanelUser::query()->create(['name' => 'Left the team', 'email' => 'ada@example.test', 'password' => 'secret']);

    $response = answerWithoutAdmin($owner);

    expect($response->getStatusCode())->toBe(401)
        ->and($response->getContent())->toBe(__('capell-agent-bridge::messages.auth.owner_cannot_sign_in'));
});

it('reads the roles of a person on a node that has no admin', function (?string $role, int $status): void {
    config()->set('filament-shield');
    $owner = RoleUser::query()->create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'secret']);

    if ($role !== null) {
        $owner->assignRole(Role::findOrCreate($role, 'web'));
    }

    expect(answerWithoutAdmin($owner)->getStatusCode())->toBe($status);
})->with([
    'a role that may sign in' => ['panel_user', 200],
    'the highest role' => ['super_admin', 200],
    'another role' => ['reader', 401],
    'no role' => [null, 401],
]);

it('refuses a key and says why when the question cannot be answered', function (): void {
    $owner = PanelUser::query()->create(['name' => 'Cannot be read', 'email' => 'ada@example.test', 'password' => 'secret']);

    $response = answerWithoutAdmin($owner);

    expect($response->getStatusCode())->toBe(401)
        ->and($response->getContent())->toBe(__('capell-agent-bridge::messages.auth.owner_sign_in_unknown'));
});

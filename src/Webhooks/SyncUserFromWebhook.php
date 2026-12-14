<?php

namespace Misakstvanu\ZssoClient\Webhooks;

use Illuminate\Support\Facades\Log;
use Misakstvanu\ZssoClient\Contracts\SyncsSsoUser;
use Misakstvanu\ZssoClient\SsoUser;

/**
 * The package's handler for `zsso.user.updated`: zSSO announcing that a
 * user's profile, e-mail address or its verification changed.
 *
 * ```json
 * { "type": "zsso.user.updated", "app": "zsso",
 *   "data": { "sub": "0192…", "user": { …the C-3 userinfo shape… } } }
 * ```
 *
 * `data.user` is filtered by the scopes this app was granted, exactly like the
 * userinfo response a login gets. Only zSSO itself may send it: an envelope of
 * this type from any other app is dropped, since it would let one app rewrite
 * another app's users.
 */
class SyncUserFromWebhook
{
    public const TYPE = 'zsso.user.updated';

    public function __construct(protected SyncsSsoUser $users) {}

    public function handle(WebhookEnvelope $envelope): void
    {
        $server = (string) config('zsso.server_slug', 'zsso');

        if ($envelope->app !== $server) {
            Log::warning('A zsso.user.updated webhook from an app other than zSSO was ignored.', [
                'id' => $envelope->id,
                'app' => $envelope->app,
            ]);

            return;
        }

        $sub = $envelope->get('sub');
        $userinfo = $envelope->get('user');

        if (! is_string($sub) || $sub === '' || ! is_array($userinfo)) {
            Log::warning('A zsso.user.updated webhook without a subject or a user was ignored.', [
                'id' => $envelope->id,
            ]);

            return;
        }

        $this->users->sync(
            SsoUser::fromUserinfo(array_merge($userinfo, ['sub' => $sub])),
            $envelope->occurredAt,
        );
    }
}

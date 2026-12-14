<?php

namespace Misakstvanu\ZssoClient\Contracts;

use Carbon\CarbonInterface;
use Misakstvanu\ZssoClient\SsoUser;

/**
 * How a change zSSO announces reaches this app's copy of the user: zSSO sends
 * `zsso.user.updated` (contract C-7) whenever a user's profile, e-mail address
 * or its verification changes, and the package hands the user it describes to
 * this binding.
 *
 * Bind it next to `ProvisionsSsoUser`, usually on the same class, so a login
 * and a webhook mirror the user the same way:
 *
 *     $this->app->bind(SyncsSsoUser::class, ProvisionUser::class);
 *
 * An app that binds nothing ignores the webhook (it is still answered `202`).
 */
interface SyncsSsoUser
{
    /**
     * Mirror the user zSSO describes onto the local user with the same `sub`.
     *
     * A subject this app does not know is left alone: a webhook never creates a
     * user, the first login does. `$asOf` is when zSSO made the change, so a
     * webhook that arrives after a newer login or a newer webhook can be
     * recognised as stale and skipped. Keys the payload leaves out (a scope
     * the app was never granted) keep their local value.
     */
    public function sync(SsoUser $user, CarbonInterface $asOf): void;
}

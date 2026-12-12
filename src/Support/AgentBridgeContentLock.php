<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Support;

use Capell\AgentBridge\Exceptions\AgentBridgeMcpV1ContentLockedException;
use Capell\Core\Actions\ContentLocks\AcquireContentLockAction;
use Capell\Core\Actions\ContentLocks\FindConflictingContentLockAction;
use Capell\Core\Actions\ContentLocks\ReleaseContentLockAction;
use Capell\Core\Models\ContentLock;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;

/**
 * Keeps agent writes out of records a person is editing in Capell admin.
 *
 * Admin takes a content lock when someone opens a record for editing. An agent acts
 * as its token's owner, so the owner's own lock never blocks it; anyone else's live
 * lock does. A write holds the lock while it runs, so an editor who opens the record
 * meanwhile sees it as taken, and gives it back afterwards unless the owner already
 * held it.
 */
final class AgentBridgeContentLock
{
    public function assertUnlocked(Model $record, ?Authenticatable $user): void
    {
        throw_if($this->isLockedForOthers($record, $user), AgentBridgeMcpV1ContentLockedException::class, 'Record is locked by another editor.');
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @return TResult
     */
    public function hold(Model $record, ?Authenticatable $user, Closure $write): mixed
    {
        $this->assertUnlocked($record, $user);

        if (! $user instanceof Authenticatable) {
            return $write();
        }

        $alreadyHeld = ContentLock::query()
            ->forModel($record)
            ->where('user_id', $user->getAuthIdentifier())
            ->where('expires_at', '>', Date::now())
            ->exists();

        // Acquiring checks again: someone may have opened the editor since the check above.
        $lock = AcquireContentLockAction::run($record, $user);

        throw_unless($lock->isOwnedBy($user), AgentBridgeMcpV1ContentLockedException::class, 'Record is locked by another editor.');

        try {
            return $write();
        } finally {
            if (! $alreadyHeld) {
                ReleaseContentLockAction::run($record, $user);
            }
        }
    }

    private function isLockedForOthers(Model $record, ?Authenticatable $user): bool
    {
        if ($user instanceof Authenticatable) {
            return FindConflictingContentLockAction::run($record, $user) instanceof ContentLock;
        }

        return ContentLock::query()
            ->forModel($record)
            ->where('expires_at', '>', Date::now())
            ->exists();
    }
}

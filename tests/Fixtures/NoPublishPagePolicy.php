<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Tests\Fixtures;

use Capell\Core\Models\Page;

/**
 * A page policy that says no to publishing, as the real one does for someone who may edit a page but not
 * publish it. A gate without the application's policy map would otherwise judge publishing as an update.
 */
final class NoPublishPagePolicy
{
    public function publish(mixed $user, Page $page): bool
    {
        return false;
    }
}

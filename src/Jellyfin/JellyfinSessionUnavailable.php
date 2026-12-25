<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

/** A failed request for active sessions, distinct from local storage or access errors. */
final class JellyfinSessionUnavailable extends \RuntimeException
{
}

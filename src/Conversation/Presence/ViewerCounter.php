<?php

namespace App\Conversation\Presence;

interface ViewerCounter
{
    /**
     * @throws PresenceUnavailableException
     */
    public function count(): int;
}

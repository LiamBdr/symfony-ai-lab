<?php

namespace App\Conversation;

enum Status: string
{
    case Running = 'running';
    case Paused = 'paused';
    case Unavailable = 'unavailable';
    case Waiting = 'waiting';
}

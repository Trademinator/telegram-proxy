<?php

declare(strict_types=1);

namespace App\Transport;

use Ratchet\RFC6455\Messaging\FrameInterface;
use Ratchet\RFC6455\Messaging\Message;
use Ratchet\RFC6455\Messaging\MessageBuffer;

final class BoundedBuffer extends MessageBuffer
{
    // A byte ceiling alone cannot bound a stream of empty continuations.
    public function newMessage(): Message
    {
        return new class extends Message
        {
            public function addFrame(FrameInterface $fragment)
            {
                if ($this->count() >= 128) {
                    throw new \LengthException;
                }

                return parent::addFrame($fragment);
            }
        };
    }
}

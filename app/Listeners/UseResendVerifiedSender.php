<?php

namespace App\Listeners;

use App\Support\Mail\ResendSenderDomain;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Address;

/** Before any email goes out through Resend, move From/Sender onto a verified domain (see ResendSenderDomain). */
class UseResendVerifiedSender
{
    public function __construct(private ResendSenderDomain $domains)
    {
    }

    public function handle(MessageSending $event): void
    {
        if (config('mail.default') !== 'resend') {
            return;
        }
        $message = $event->message;

        $from = array_map(fn (Address $a) => $this->fix($a), $message->getFrom());
        if ($from !== []) {
            $message->from(...$from);
        }
        if ($sender = $message->getSender()) {
            $message->sender($this->fix($sender));
        }
    }

    private function fix(Address $address): Address
    {
        $resolved = $this->domains->resolve($address->getAddress());

        return $resolved === $address->getAddress() ? $address : new Address($resolved, $address->getName());
    }
}

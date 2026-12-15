<?php // Support/Overrides.php

namespace Nedieyassin\MessagingGateway\Support;

use Nedieyassin\MessagingGateway\Enums\Channel;

/**
 * Test addresses that replace every real recipient of a channel, so a staging app can send through the
 * real gateway without reaching real people. Set them in config (gateway.override) or at runtime with
 * Gateway::override(). One instance is shared by every client the package creates.
 */
final class Overrides
{
    /** @var array<string, list<string>> channel value => addresses */
    private array $addresses = [];

    /** @param array<string, string|list<string>|null> $config channel name => address(es), as in gateway.override */
    public function __construct(array $config = [])
    {
        $this->set($config);
    }

    /**
     * set(Channel::SMS, '0999123456'), set('push', [$token1, $token2]), set(['sms' => ..., 'email' => ...]).
     * A null or empty address turns the override for that channel off. A string may hold several
     * addresses separated by commas.
     */
    public function set(Channel|string|array $channel, string|array|null $address = null): void
    {
        if (is_array($channel)) {
            foreach ($channel as $name => $value) {
                $this->set((string)$name, $value);
            }
            return;
        }

        $channel = $channel instanceof Channel ? $channel : Channel::from(strtolower($channel));
        $values = is_array($address) ? $address : explode(',', (string)$address);
        $values = array_values(array_unique(array_filter(array_map('trim', $values), fn($v) => $v !== '')));

        if ($values === []) {
            unset($this->addresses[$channel->value]);
        } else {
            $this->addresses[$channel->value] = $values;
        }
    }

    /** Turns one channel's override off, or all of them. */
    public function clear(Channel|string|null $channel = null): void
    {
        if ($channel === null) {
            $this->addresses = [];
            return;
        }

        $this->set($channel);
    }

    public function active(Channel $channel): bool
    {
        return isset($this->addresses[$channel->value]);
    }

    /** @return list<string> the test addresses for the channel, empty when it isn't overridden */
    public function for(Channel $channel): array
    {
        return $this->addresses[$channel->value] ?? [];
    }

    /** The first test address: SMS, WhatsApp and email send to one address. */
    public function first(Channel $channel): ?string
    {
        return $this->addresses[$channel->value][0] ?? null;
    }

    /** @return array<string, list<string>> */
    public function all(): array
    {
        return $this->addresses;
    }

    /**
     * The message's refs plus the address it would have gone to, so the gateway shows who the test
     * message was meant for. Skipped when the refs are full or the value is too long for a ref.
     */
    public static function tag(array $refs, string $original): array
    {
        if (count($refs) >= 10 || isset($refs['override_to']) || $original === '' || strlen($original) > 128) {
            return $refs;
        }

        return $refs + ['override_to' => $original];
    }
}

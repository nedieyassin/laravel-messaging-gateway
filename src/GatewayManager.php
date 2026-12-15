<?php

namespace Nedieyassin\MessagingGateway;

use Closure;
use Illuminate\Notifications\Notification;
use Nedieyassin\MessagingGateway\Enums\Channel;
use Nedieyassin\MessagingGateway\Exceptions\GatewayException;
use Nedieyassin\MessagingGateway\Support\Overrides;

/**
 * Picks the credentials for each call. Behind the Gateway facade, so Gateway::sendSms() etc. use the
 * same resolution as the notification channels.
 *
 * Order: notification, notifiable, an active withCredentials() scope, the global resolver, the config default.
 */
final class GatewayManager
{
    private ?Closure $resolver = null;

    /** @var list<GatewayCredentials> */
    private array $scope = [];

    /** @param (Closure(): GatewayAdmin)|null $admin */
    public function __construct(private readonly GatewayClient $default, private readonly ?Closure $admin = null)
    {
    }

    /**
     * Test mode: sends of the channel go to $address instead of the real recipients.
     *   Gateway::override(Channel::SMS, '0999123456');
     *   Gateway::override(['email' => 'qa@example.com', 'push' => [$myDeviceToken]]);
     *   Gateway::override('sms', null);   // off again
     */
    public function override(Channel|string|array $channel, string|array|null $address = null): Overrides
    {
        $overrides = $this->default->overrides();
        $overrides->set($channel, $address);

        return $overrides;
    }

    /** Turns the override off for one channel, or for all. */
    public function clearOverrides(Channel|string|null $channel = null): void
    {
        $this->default->overrides()->clear($channel);
    }

    /** Runs the callback with overrides in place, then restores the previous ones. */
    public function withOverrides(array $addresses, Closure $callback): mixed
    {
        $overrides = $this->default->overrides();
        $previous = $overrides->all();
        $overrides->set($addresses);

        try {
            return $callback();
        } finally {
            $overrides->clear();
            $overrides->set($previous);
        }
    }

    /**
     * The /admin API: clients, tokens and channel credentials. Uses gateway.admin_secret unless a secret
     * (and optionally another gateway URL) is given.
     */
    public function admin(#[\SensitiveParameter] ?string $secret = null, ?string $url = null): GatewayAdmin
    {
        if ($secret === null && $url === null && $this->admin) {
            return ($this->admin)();
        }

        return new GatewayAdmin(
            url: $url ?? config('gateway.url'),
            secret: $secret ?? config('gateway.admin_secret'),
            timeout: (int)config('gateway.timeout', 15),
            client: $this->default,
        );
    }

    /**
     * Called for every send. Receives the notifiable and the notification (both null for direct
     * Gateway:: calls) and returns a token string, an array, GatewayCredentials or null.
     */
    public function resolveCredentialsUsing(?Closure $callback): void
    {
        $this->resolver = $callback;
    }

    /** A client bound to these credentials: Gateway::using($tenant->gateway_token)->sendSms(...) */
    public function using(GatewayCredentials|string|array $credentials, ?string $url = null): GatewayClient
    {
        $credentials = is_string($credentials) && $url ? new GatewayCredentials($credentials, $url) : GatewayCredentials::from($credentials);

        return $this->default->for($credentials);
    }

    /** Everything inside the callback (notify() calls included) sends with these credentials. */
    public function withCredentials(GatewayCredentials|string|array $credentials, Closure $callback): mixed
    {
        $this->scope[] = GatewayCredentials::from($credentials);

        try {
            return $callback();
        } finally {
            array_pop($this->scope);
        }
    }

    public function client(?object $notifiable = null, ?Notification $notification = null): GatewayClient
    {
        $credentials = $this->fromNotification($notification, $notifiable)
            ?? $this->fromNotifiable($notifiable)
            ?? ($this->scope ? $this->scope[array_key_last($this->scope)] : null)
            ?? ($this->resolver ? GatewayCredentials::tryFrom(($this->resolver)($notifiable, $notification)) : null);

        if ($credentials !== null) {
            return $this->default->for($credentials);
        }
        if (!config('gateway.use_default_credentials', true)) {
            throw GatewayException::noCredentials();
        }

        return $this->default;
    }

    private function fromNotification(?Notification $notification, ?object $notifiable): ?GatewayCredentials
    {
        return $notification && method_exists($notification, 'gatewayCredentials')
            ? GatewayCredentials::tryFrom($notification->gatewayCredentials($notifiable))
            : null;
    }

    private function fromNotifiable(?object $notifiable): ?GatewayCredentials
    {
        return $notifiable && method_exists($notifiable, 'gatewayCredentials')
            ? GatewayCredentials::tryFrom($notifiable->gatewayCredentials())
            : null;
    }

    public function __call(string $method, array $arguments): mixed
    {
        return $this->client()->{$method}(...$arguments);
    }
}
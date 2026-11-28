<?php // Channels/GatewayChannel.php

namespace Nedieyassin\MessagingGateway\Channels;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Arr;
use LogicException;
use Nedieyassin\MessagingGateway\Enums\Channel;
use Nedieyassin\MessagingGateway\GatewayClient;
use Nedieyassin\MessagingGateway\GatewayManager;

abstract readonly class GatewayChannel
{
    public function __construct(protected readonly GatewayManager $gateway)
    {
    }

    protected function client(mixed $notifiable, Notification $notification): GatewayClient
    {
        return $this->gateway->client(is_object($notifiable) ? $notifiable : null, $notification);
    }

    abstract protected function channel(): Channel;

    /** @return list<string> the addresses the notifiable has for this channel */
    protected function routes(mixed $notifiable, Notification $notification): array
    {
        if (!method_exists($notifiable, 'routeNotificationFor')) {
            return [];
        }

        $route = $notifiable->routeNotificationFor($this->channel()->driver(), $notification);
        $values = array_map('trim', array_filter(Arr::wrap($route), 'is_string'));
        return array_values(array_unique(array_filter($values, fn(string $v) => $v !== '')));
    }

    protected function build(mixed $notifiable, Notification $notification, string $method): mixed
    {
        if (!method_exists($notification, $method)) {
            throw new LogicException(sprintf(
                '%s must define %s() to be sent through the %s channel.',
                $notification::class, $method, $this->channel()->value,
            ));
        }

        return $notification->{$method}($notifiable);
    }

    /** Fills in the tenant tag when the message doesn't set one: notification first, then the notifiable. */
    protected function withDefaults(object $message, mixed $notifiable, Notification $notification): object
    {
        if ($message->tenantId !== null) {
            return $message;
        }

        $tenant = method_exists($notification, 'gatewayTenantId')
            ? $notification->gatewayTenantId($notifiable)
            : null;

        if (($tenant === null || $tenant === '') && is_object($notifiable) && method_exists($notifiable, 'gatewayTenantId')) {
            $tenant = $notifiable->gatewayTenantId();
        }

        if ($tenant !== null && $tenant !== '') {
            $message->tenant($tenant);
        }

        return $message;
    }

    /**
     * One key per notification, channel and recipient: a queue retry (or a retried HTTP call) gives the
     * gateway the same key and it returns the original message instead of sending again.
     */
    protected function key(Notification $notification, string $address, ?int $part = null): ?string
    {
        if (!config('gateway.idempotency', true) || empty($notification->id)) {
            return null;
        }

        return implode(':', array_filter(
            [$notification->id, $this->channel()->value, substr(sha1($address), 0, 12), $part],
            fn($v) => $v !== null,
        ));
    }
}
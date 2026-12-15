<?php

namespace Nedieyassin\MessagingGateway;

use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\ServiceProvider;
use Nedieyassin\MessagingGateway\Enums\Channel;
use Nedieyassin\MessagingGateway\Support\Overrides;

class GatewayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/gateway.php', 'gateway');

        $this->app->singleton(Overrides::class, fn() => new Overrides((array)config('gateway.override', [])));

        $this->app->singleton(GatewayClient::class, fn($app) => new GatewayClient(
            url: config('gateway.url'),
            token: config('gateway.token'),
            timeout: (int)config('gateway.timeout'),
            retries: (int)config('gateway.retries'),
            overrides: $app->make(Overrides::class),
        ));

        $this->app->singleton(GatewayAdmin::class, fn($app) => new GatewayAdmin(
            url: config('gateway.url'),
            secret: config('gateway.admin_secret'),
            timeout: (int)config('gateway.timeout'),
            client: $app->make(GatewayClient::class),
        ));

        $this->app->singleton(GatewayManager::class, fn($app) => new GatewayManager(
            $app->make(GatewayClient::class),
            fn() => $app->make(GatewayAdmin::class),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/gateway.php' => config_path('gateway.php')], 'gateway-config');
        }

        // gateway_whatsapp, gateway_sms, gateway_email, gateway_push become valid names for via()
        $this->callAfterResolving(ChannelManager::class, function (ChannelManager $manager) {
            foreach (Channel::cases() as $channel) {
                $manager->extend($channel->driver(), fn($app) => $app->make($channel->channelClass()));
            }
        });
    }
}
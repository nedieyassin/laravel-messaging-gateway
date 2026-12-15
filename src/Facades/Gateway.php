<?php

namespace Nedieyassin\MessagingGateway\Facades;

use Closure;
use Illuminate\Support\Facades\Facade;
use Nedieyassin\MessagingGateway\Enums\Channel;
use Nedieyassin\MessagingGateway\GatewayAdmin;
use Nedieyassin\MessagingGateway\GatewayClient;
use Nedieyassin\MessagingGateway\GatewayCredentials;
use Nedieyassin\MessagingGateway\GatewayManager;
use Nedieyassin\MessagingGateway\Support\Overrides;

/**
 * @method static void resolveCredentialsUsing(?Closure $callback)
 * @method static GatewayClient using(GatewayCredentials|string|array $credentials, ?string $url = null)
 * @method static mixed withCredentials(GatewayCredentials|string|array $credentials, Closure $callback)
 * @method static GatewayAdmin admin(?string $secret = null, ?string $url = null)
 * @method static Overrides override(Channel|string|array $channel, string|array|null $address = null)
 * @method static void clearOverrides(Channel|string|null $channel = null)
 * @method static mixed withOverrides(array $addresses, Closure $callback)
 *
 * @mixin GatewayClient
 */
class Gateway extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return GatewayManager::class;
    }
}
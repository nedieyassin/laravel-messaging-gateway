<?php

namespace Nedieyassin\MessagingGateway;

use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Nedieyassin\MessagingGateway\Enums\Channel;
use Nedieyassin\MessagingGateway\Exceptions\GatewayException;

/**
 * Client for the gateway's /admin API: registers clients, issues their tokens and stores their channel
 * credentials. Authenticates with the gateway admin secret, so keep it to trusted back-office code.
 *
 *   $client = Gateway::admin()->createClient('Acme School');
 *   $token  = Gateway::admin()->createToken($client['id'])['token'];   // shown once: store it
 *   Gateway::admin()->putSmsCredentials($client['id'], apiKey: '...', senderId: 'ACME');
 */
final readonly class GatewayAdmin
{
    public function __construct(
        private ?string $url = null,
        #[\SensitiveParameter] private ?string $secret = null,
        private int     $timeout = 15,
        private GatewayClient $client = new GatewayClient(),
    )
    {
    }

    /**
     * A GatewayClient that calls the /v1 API on behalf of a client (admin secret + X-Client-Id). It works
     * even while the client is deactivated, e.g. Gateway::admin()->forClient($id)->templates().
     */
    public function forClient(string $clientId): GatewayClient
    {
        if (! $this->url || ! $this->secret) {
            throw GatewayException::noAdminSecret();
        }

        return $this->client->for(new GatewayCredentials($this->secret, $this->url))->actingAs($clientId);
    }

    // ---------- clients ----------

    /** Registers a client. Names are unique: a duplicate throws CLIENT_EXISTS (409). */
    public function createClient(string $name, ?string $notes = null): array
    {
        return $this->request('post', '/clients', $this->clean(['name' => $name, 'notes' => $notes]));
    }

    /** @return list<array> every client with its enabled channels */
    public function clients(): array
    {
        return $this->request('get', '/clients');
    }

    public function client(string $clientId): array
    {
        return $this->request('get', "/clients/{$clientId}");
    }

    /**
     * Changes name, notes or is_active. Only the keys given are changed; 'notes' => null clears the notes.
     * @param array{name?: string, notes?: ?string, is_active?: bool} $changes
     */
    public function updateClient(string $clientId, array $changes): array
    {
        $changes = array_intersect_key($changes, array_flip(['name', 'notes', 'is_active']));

        return $this->request('patch', "/clients/{$clientId}", $changes);
    }

    /** Clients are never deleted (billing): deactivating stops all their tokens working. */
    public function deactivateClient(string $clientId): array
    {
        return $this->updateClient($clientId, ['is_active' => false]);
    }

    public function activateClient(string $clientId): array
    {
        return $this->updateClient($clientId, ['is_active' => true]);
    }

    // ---------- tokens ----------

    /** Issues a token. The raw value is in ['token'] and is returned only this once. */
    public function createToken(string $clientId, string $name = 'default'): array
    {
        return $this->request('post', "/clients/{$clientId}/tokens", ['name' => $name]);
    }

    /** @return list<array> id, name, prefix, created_at, last_used_at, revoked_at (never the token) */
    public function tokens(string $clientId): array
    {
        return $this->request('get', "/clients/{$clientId}/tokens");
    }

    public function revokeToken(string $clientId, string $tokenId): void
    {
        $this->request('delete', "/clients/{$clientId}/tokens/{$tokenId}");
    }

    // ---------- channel credentials ----------

    /**
     * Creates or replaces a client's credentials for a channel. The gateway validates the whole config
     * (INVALID_CONFIG lists the problems) and stores it encrypted. Returned configs have secrets masked;
     * for WhatsApp the response also carries the webhook_url to give Meta.
     */
    public function putCredentials(string $clientId, Channel|string $channel, array $config, bool $enabled = true): array
    {
        return $this->request('put', "/clients/{$clientId}/credentials/{$this->channel($channel)}", [
            'config' => $config,
            'is_enabled' => $enabled,
        ]);
    }

    /** @param array<string, array> $bots bot name => that bot's settings (see bots()) */
    public function putWhatsAppCredentials(
        string $clientId,
        string $phoneId,
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $appSecret,
        #[\SensitiveParameter] string $verifyToken,
        ?string $wabaId = null,
        ?string $graphVersion = null,
        array $bots = [],
        bool $enabled = true,
    ): array
    {
        return $this->putCredentials($clientId, Channel::WHATSAPP, $this->clean([
            'phone_id' => $phoneId,
            'token' => $token,
            'app_secret' => $appSecret,
            'verify_token' => $verifyToken,
            'waba_id' => $wabaId,              // needed to sync templates
            'graph_version' => $graphVersion,
            'bots' => $bots ? (object)$bots : null,
        ]), $enabled);
    }

    public function putSmsCredentials(
        string $clientId,
        #[\SensitiveParameter] string $apiKey,
        string $senderId,
        bool $enabled = true,
    ): array
    {
        return $this->putCredentials($clientId, Channel::SMS, ['api_key' => $apiKey, 'sender_id' => $senderId], $enabled);
    }

    /** @param 'STARTTLS'|'SSL'|'NONE' $security */
    public function putEmailCredentials(
        string $clientId,
        string $host,
        string $fromAddress,
        int $port = 587,
        string $security = 'STARTTLS',
        string $username = '',
        #[\SensitiveParameter] string $password = '',
        ?string $fromName = null,
        bool $enabled = true,
    ): array
    {
        return $this->putCredentials($clientId, Channel::EMAIL, $this->clean([
            'host' => $host,
            'port' => $port,
            'security' => $security,
            'username' => $username,
            'password' => $password,
            'from_address' => $fromAddress,
            'from_name' => $fromName,
        ]), $enabled);
    }

    /** @param array|string $serviceAccount the Firebase service-account JSON (decoded, a JSON string or a file path) */
    public function putPushCredentials(string $clientId, #[\SensitiveParameter] array|string $serviceAccount, bool $enabled = true): array
    {
        if (is_string($serviceAccount)) {
            $json = is_file($serviceAccount) ? file_get_contents($serviceAccount) : $serviceAccount;
            $serviceAccount = json_decode((string)$json, true, flags: JSON_THROW_ON_ERROR);
        }

        return $this->putCredentials($clientId, Channel::PUSH, ['service_account' => $serviceAccount], $enabled);
    }

    /** @return list<array> channel, is_enabled, config (secrets masked), webhook_url, updated_at */
    public function credentials(string $clientId): array
    {
        return $this->request('get', "/clients/{$clientId}/credentials");
    }

    public function credential(string $clientId, Channel|string $channel): array
    {
        return $this->request('get', "/clients/{$clientId}/credentials/{$this->channel($channel)}");
    }

    public function deleteCredentials(string $clientId, Channel|string $channel): void
    {
        $this->request('delete', "/clients/{$clientId}/credentials/{$this->channel($channel)}");
    }

    /**
     * Tests the stored credentials against the provider. Never throws for a provider failure:
     * @return array{ok: bool, detail?: mixed}
     */
    public function verifyCredentials(string $clientId, Channel|string $channel): array
    {
        return $this->request('post', "/clients/{$clientId}/credentials/{$this->channel($channel)}/verify");
    }

    // ---------- per-client tools ----------

    /** @return array{synced: int} */
    public function syncTemplates(string $clientId): array
    {
        return $this->request('post', "/clients/{$clientId}/templates/sync");
    }

    public function smsBalance(string $clientId): array
    {
        return $this->request('get', "/clients/{$clientId}/sms/balance");
    }

    // ---------- gateway-wide ----------

    /** Bots compiled into the gateway, with the JSON schema of their settings. */
    public function bots(): array
    {
        return $this->request('get', '/bots');
    }

    /**
     * Usage across clients.
     * @param array{client_id?: string, channel?: Channel|string, since?: DateTimeInterface|string,
     *              until?: DateTimeInterface|string, group_by?: string|list<string>} $query
     *        group_by: any of client, channel, day, category
     */
    public function usage(array $query = []): array
    {
        $query = array_map(fn($value) => match (true) {
            $value instanceof Channel => $value->value,
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_array($value) => implode(',', $value),
            default => $value,
        }, $this->clean($query));

        return $this->request('get', '/usage', $query);
    }

    // ---------- internals ----------

    private function http(): PendingRequest
    {
        if (! $this->url || ! $this->secret) {
            throw GatewayException::noAdminSecret();
        }

        return Http::baseUrl(rtrim($this->url, '/').'/admin')
            ->withToken($this->secret)
            ->acceptJson()
            ->timeout($this->timeout)
            ->connectTimeout(5);
    }

    private function channel(Channel|string $channel): string
    {
        return $channel instanceof Channel ? $channel->value : (Channel::tryFrom(strtolower($channel))?->value
            ?? throw new \InvalidArgumentException("Unknown channel [{$channel}]."));
    }

    private function clean(array $data): array
    {
        return array_filter($data, fn($value) => $value !== null);
    }

    private function request(string $method, string $path, array $data = []): array
    {
        try {
            $response = match (true) {
                $method === 'get' => $this->http()->get($path, $data),
                $data === [] => $this->http()->withBody('{}')->send(strtoupper($method), $path),   // a JSON object, never "[]"
                default => $this->http()->asJson()->{$method}($path, $data),
            };
        } catch (ConnectionException $e) {
            throw GatewayException::connection($e);
        }
        if ($response->failed()) {
            throw GatewayException::fromResponse($response);
        }

        return $response->json() ?? [];
    }
}

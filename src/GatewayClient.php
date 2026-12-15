<?php

namespace Nedieyassin\MessagingGateway;

use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Nedieyassin\MessagingGateway\Enums\Channel;
use Nedieyassin\MessagingGateway\Enums\WhatsAppType;
use Nedieyassin\MessagingGateway\Exceptions\GatewayException;
use Nedieyassin\MessagingGateway\Messages\EmailMessage;
use Nedieyassin\MessagingGateway\Messages\PushMessage;
use Nedieyassin\MessagingGateway\Messages\SmsMessage;
use Nedieyassin\MessagingGateway\Messages\WhatsAppMessage;
use Nedieyassin\MessagingGateway\Support\File;
use Nedieyassin\MessagingGateway\Support\Json;
use Nedieyassin\MessagingGateway\Support\Overrides;

/**
 * Thin client for the gateway's /v1 API. Every send returns as soon as the gateway has queued the message.
 * Use Gateway::message($id) to follow its status.
 */
final readonly class GatewayClient
{
    public function __construct(
        private readonly ?string $url = null,
        private readonly ?string $token = null,
        private readonly int     $timeout = 15,
        private readonly int     $retries = 3,
        private readonly ?string $actingAs = null,
        private readonly Overrides $overrides = new Overrides(),
    )
    {
    }

    /** The same client, bound to other credentials. */
    public function for(GatewayCredentials $credentials): GatewayClient
    {
        return new GatewayClient($credentials->url ?? $this->url, $credentials->token, $this->timeout, $this->retries,
            overrides: $this->overrides);
    }

    /** The test addresses that replace real recipients (shared by every client the package creates). */
    public function overrides(): Overrides
    {
        return $this->overrides;
    }

    /**
     * The same client acting as another gateway client (sent as X-Client-Id). Only works when the token
     * is the gateway admin secret: see Gateway::admin()->forClient($clientId).
     */
    public function actingAs(string $clientId): GatewayClient
    {
        return new GatewayClient($this->url, $this->token, $this->timeout, $this->retries, $clientId, $this->overrides);
    }

    // ---------- sending ----------

    public function sendSms(string $to, SmsMessage $m, ?string $key = null): GatewayResponse
    {
        [$to, $refs] = $this->redirect(Channel::SMS, $to, $m->refs);

        return $this->post(Channel::SMS, $this->http(), '/sms', $this->clean([
                'to' => $to,
                'text' => $m->text,
                'priority' => $m->priority ?: null,
                'scheduled_at' => $m->scheduledAt?->toIso8601String(),
                'recipient_name' => $m->recipientName,
            ] + $this->context($m, $key, $refs)));
    }

    /** @param list<string> $numbers the same text to every number, queued in one request */
    public function sendSmsBulk(array $numbers, SmsMessage $m, ?string $key = null): GatewayResponse
    {
        // Overridden: one message to the test number instead of one per real number
        $numbers = $this->overrides->active(Channel::SMS) ? [implode(',', $numbers)] : array_values($numbers);

        $items = array_map(function (string $to) use ($m) {
            [$to, $refs] = $this->redirect(Channel::SMS, $to, $m->refs);

            return $this->clean(['to' => $to, 'text' => $m->text, 'refs' => $refs ?: null]);
        }, $numbers);

        return $this->post(Channel::SMS, $this->http(), '/sms/bulk', $this->clean([
            'messages' => $items,
            'priority' => $m->priority ?: null,
            'scheduled_at' => $m->scheduledAt?->toIso8601String(),
            'tenant_id' => $m->tenantId,
            'idempotency_key' => $m->idempotencyKey ?? $key,
        ]));
    }

    /**
     * @throws \JsonException
     */
    public function sendEmail(string $to, EmailMessage $m, ?string $key = null): GatewayResponse
    {
        $overridden = $this->overrides->active(Channel::EMAIL);
        [$to, $refs] = $this->redirect(Channel::EMAIL, $to, $m->refs);

        $fields = $this->clean([
            'to' => $to,
            'subject' => $m->subject,
            'text' => $m->text,
            'html' => $m->html,
            'cc' => $m->cc && ! $overridden ? implode(',', $m->cc) : null,    // never copy real people in a test
            'bcc' => $m->bcc && ! $overridden ? implode(',', $m->bcc) : null,
            'reply_to' => $m->replyTo,
            'recipient_name' => $m->recipientName,
            'tenant_id' => $m->tenantId,
            'refs' => $refs ? Json::object($refs) : null,
            'idempotency_key' => $m->idempotencyKey ?? $key,
        ]);

        $request = $this->http()->asMultipart();
        foreach ($m->files as $file) {
            $request = $request->attach('files', $file->contents, $file->name);
        }

        return $this->post(Channel::EMAIL, $request, '/email', $fields);
    }

    /** @param list<string> $tokens up to 500; the gateway creates one message per token */
    public function sendPush(array $tokens, PushMessage $m, ?string $key = null): GatewayResponse
    {
        $tokens = $this->overrides->for(Channel::PUSH) ?: array_values($tokens);

        return $this->post(Channel::PUSH, $this->http(), '/push', $this->clean([
                'tokens' => $tokens,
                'title' => $m->title,
                'body' => $m->body,
                'data' => $m->data ?: null,
                'image' => $m->image,
                'scheduled_at' => $m->scheduledAt?->toIso8601String(),
            ] + $this->context($m, $key)));
    }

    /**
     * @throws \JsonException
     */
    public function sendWhatsApp(string $to, WhatsAppMessage $m, ?string $key = null): GatewayResponse
    {
        [$to, $refs] = $this->redirect(Channel::WHATSAPP, $to, $m->refs);
        $context = $this->context($m, $key, $refs);

        if ($m->type === WhatsAppType::TEXT) {
            return $this->post(Channel::WHATSAPP, $this->http(), '/whatsapp/text',
                $this->clean(['to' => $to, 'text' => $m->body] + $context));
        }

        $fields = $this->clean([
            'to' => $to,
            'tenant_id' => $context['tenant_id'] ?? null,
            'refs' => isset($context['refs']) ? Json::object($context['refs']) : null,
            'idempotency_key' => $context['idempotency_key'] ?? null,
        ]);
        $request = $this->http()->asMultipart();

        if ($m->type === WhatsAppType::DOCUMENT) {
            $fields['caption'] = $m->caption;
            $request = $request->attach('file', $m->file->contents, $m->file->name);

            return $this->post(Channel::WHATSAPP, $request, '/whatsapp/document', $this->clean($fields));
        }

        // template: these three must be JSON objects even when empty
        $fields += [
            'template' => $m->template,
            'language' => $m->language,
            'params' => Json::object($m->params),
            'header_params' => Json::object($m->headerParams),
            'button_params' => Json::object($m->buttonParams),
        ];
        if ($m->file) {
            $request = $request->attach('file', $m->file->contents, $m->file->name);
        }

        return $this->post(Channel::WHATSAPP, $request, '/whatsapp/template', $fields);
    }

    // ---------- reading ----------

    /** @return array<string, mixed> the message with its status, error_code, sent_at, delivered_at, ... */
    public function message(string $id): array
    {
        return $this->get("/messages/{$id}");
    }

    /**
     * Downloads the file attached to a message (a sent document, or media a contact sent you).
     * Throws a 404 GatewayException when there is no file, or it is past retention.
     */
    public function media(string $messageId): File
    {
        $response = $this->send('get', "/messages/{$messageId}/media", raw: true);
        $name = self::filename((string)$response->header('Content-Disposition')) ?? $messageId;

        return new File($response->body(), $name);
    }

    public function templates(): array
    {
        return $this->get('/templates');
    }

    /** Pulls the WhatsApp templates from Meta again. @return array{synced: int} */
    public function syncTemplates(): array
    {
        return $this->send('post', '/templates/sync');
    }

    // ---------- inbox (WhatsApp contacts) ----------

    /**
     * A page of WhatsApp contacts, newest conversation first: ['data' => [...], 'next_cursor' => ?string].
     * Each contact has wa_id, profile_name, window_open, window_expires_at, unread_count and last_message.
     *
     * @param array{q?: string, number?: string, tenant_id?: string, unread?: bool, has_messages?: bool,
     *              active_since?: \DateTimeInterface|string, limit?: int, cursor?: string} $filters
     */
    public function contacts(array $filters = []): array
    {
        return $this->get('/contacts', $this->query($filters));
    }

    public function contact(string $contactId): array
    {
        return $this->get("/contacts/{$contactId}");
    }

    /** Marks the conversation read up to $upTo (default: now). The gateway never moves the marker back. */
    public function markContactRead(string $contactId, ?DateTimeInterface $upTo = null): array
    {
        return $this->send('post', "/contacts/{$contactId}/read",
            $upTo ? ['up_to' => $upTo->format(DateTimeInterface::ATOM)] : []);
    }

    public function smsBalance(): array
    {
        return $this->get('/sms/balance');
    }

    /** @param array{channel?: string, since?: string, until?: string, group_by?: string} $query */
    public function usage(array $query = []): array
    {
        return $this->get('/usage', $this->query($query));
    }

    // ---------- internals ----------

    private function http(): PendingRequest
    {
        if (! $this->url || ! $this->token) {
            throw GatewayException::noCredentials();
        }

        $request = Http::baseUrl(rtrim($this->url, '/').'/v1')
            ->withToken($this->token)
            ->acceptJson()
            ->timeout($this->timeout)
            ->connectTimeout(5);

        return $this->actingAs ? $request->withHeaders(['X-Client-Id' => $this->actingAs]) : $request;
    }

    /**
     * The address to send to and the refs to send with it. When the channel is overridden that is the
     * test address, and the real one is kept in the override_to ref.
     * @return array{0: string, 1: array<string, string>}
     */
    private function redirect(Channel $channel, string $to, array $refs): array
    {
        $test = $this->overrides->first($channel);

        return $test === null ? [$to, $refs] : [$test, Overrides::tag($refs, $to)];
    }

    /** Query values the gateway understands: booleans as true/false, dates as ISO 8601, no nulls. */
    private function query(array $query): array
    {
        return array_map(fn($value) => match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
            default => $value,
        }, $this->clean($query));
    }

    private static function filename(string $disposition): ?string
    {
        if (preg_match("/filename\\*=(?:UTF-8'')?([^;]+)/i", $disposition, $m)) {
            return rawurldecode(trim($m[1], '"'));
        }
        if (preg_match('/filename="?([^";]+)"?/i', $disposition, $m)) {
            return $m[1];
        }

        return null;
    }

    private function context(object $m, ?string $key, ?array $refs = null): array
    {
        $refs ??= $m->refs;

        return [
            'tenant_id' => $m->tenantId,
            'refs' => $refs ?: null,
            'idempotency_key' => $m->idempotencyKey ?? $key,
        ];
    }

    private function clean(array $data): array
    {
        return array_filter($data, fn($value) => $value !== null);
    }

    private function post(Channel $channel, PendingRequest $request, string $path, array $data): GatewayResponse
    {
        // Retrying a POST is only safe when the gateway can recognise the repeat
        if (isset($data['idempotency_key'])) {
            $request = $request->retry($this->retries, 250, fn($e) => $e instanceof ConnectionException, throw: false);
        }

        try {
            $response = $request->post($path, $data);
        } catch (ConnectionException $e) {
            throw GatewayException::connection($e);
        }
        if ($response->failed()) {
            throw GatewayException::fromResponse($response);
        }

        $json = $response->json();

        return new GatewayResponse($channel, $json['ids'] ?? array_filter([$json['id'] ?? null]));
    }

    private function get(string $path, array $query = []): array
    {
        return $this->send('get', $path, $query);
    }

    /** A request that isn't a send: returns the JSON body (or the response itself when $raw). */
    private function send(string $method, string $path, array $data = [], bool $raw = false): array|Response
    {
        try {
            $response = $method !== 'get' && $data === []
                ? $this->http()->withBody('{}')->send(strtoupper($method), $path)   // a JSON object, never "[]"
                : $this->http()->{$method}($path, $data);
        } catch (ConnectionException $e) {
            throw GatewayException::connection($e);
        }
        if ($response->failed()) {
            throw GatewayException::fromResponse($response);
        }

        return $raw ? $response : ($response->json() ?? []);
    }
}
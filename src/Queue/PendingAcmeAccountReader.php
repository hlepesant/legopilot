<?php

declare(strict_types=1);

namespace App\Queue;

use App\Entity\AcmeAccount;
use App\Message\AcmeAccountImportRequested;
use App\Message\AcmeAccountRegistrationRequested;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Lists the account registration requests still pending, WITHOUT
 * consuming them, shaped like persisted accounts so the frontend can
 * merge them with the `acme_accounts` table (status `pending`, no
 * database id yet).
 *
 * Two sources are peeked and merged per kind: the raw queue (messages
 * not yet converted by the Celery bridge) and the visibility copies
 * (`acme_accounts_pending` for registrations,
 * `acme_accounts_import_pending` for imports, sanitized without the
 * private key) the bridge publishes and the tasks remove on completion
 * — those copies stay readable while the task runs, when both the raw
 * message (already acknowledged) and the task message (unacked) are
 * invisible to management peeks. Import entries carry
 * `pendingImport: true` (instead of `pendingInQueue`) so the frontend
 * displays them as “pending (import)”.
 *
 * In production (AMQP transport) the queue is peeked through the RabbitMQ
 * Management HTTP API (`ackmode=ack_requeue_true`: messages are requeued),
 * whose URL/credentials/vhost are derived from `MESSENGER_TRANSPORT_DSN`
 * (management port 15672, as in `compose.yaml`). At most
 * {@see self::MAX_PEEKED_MESSAGES} messages are inspected per call. On
 * failure an empty list is returned (and logged) so account listing keeps
 * working from the table.
 *
 * In the test environment the transport is in-memory: its envelopes are
 * returned instead (consuming them there is harmless).
 */
final class PendingAcmeAccountReader
{
    private const QUEUE_NAME = 'acme_accounts';
    private const PENDING_QUEUE_NAME = 'acme_accounts_pending';
    private const IMPORT_QUEUE_NAME = 'acme_accounts_to_import';
    private const IMPORT_PENDING_QUEUE_NAME = 'acme_accounts_import_pending';
    private const MANAGEMENT_PORT = 15672;
    private const MAX_PEEKED_MESSAGES = 100;
    // Lego's default account email for EAB registrations (no --email):
    // displayed for pending requests that carry no email yet.
    private const DEFAULT_EAB_EMAIL = 'noemail@example.com';

    public function __construct(
        #[Autowire(service: 'messenger.transport.acme_accounts')]
        private readonly TransportInterface $transport,
        #[Autowire(service: 'messenger.transport.acme_accounts_to_import')]
        private readonly TransportInterface $importTransport,
        #[Autowire(env: 'MESSENGER_TRANSPORT_DSN')]
        private readonly string $dsn,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<array{id: null, email: string, organization: string, server: string, keyType: string, acceptTos: bool, status: string, createdAt: null, pendingInQueue: bool, pendingImport: bool}>
     */
    public function read(): array
    {
        if ($this->transport instanceof InMemoryTransport) {
            return $this->readFromInMemoryTransport();
        }

        try {
            return $this->peekViaManagementApi();
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not peek the acme_accounts queue: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @return list<array{id: null, email: string, organization: string, server: string, keyType: string, acceptTos: bool, status: string, createdAt: null, pendingInQueue: bool, pendingImport: bool}>
     */
    private function readFromInMemoryTransport(): array
    {
        $items = [];
        foreach ($this->transport->get() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof AcmeAccountRegistrationRequested) {
                $items[] = $this->toItem(
                    $message->organizationId,
                    $message->keyTypeId,
                    $message->serverId,
                    $message->email,
                    $message->acceptTos,
                );
            }
        }
        foreach ($this->importTransport->get() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof AcmeAccountImportRequested) {
                $items[] = $this->toItem(
                    $message->organizationId,
                    $message->keyTypeId,
                    $message->serverId,
                    $message->email,
                    true,
                    true,
                );
            }
        }

        return $items;
    }

    /**
     * @return list<array{id: null, email: string, organization: string, server: string, keyType: string, acceptTos: bool, status: string, createdAt: null, pendingInQueue: bool, pendingImport: bool}>
     */
    private function peekViaManagementApi(): array
    {
        $parts = parse_url($this->dsn);
        if (false === $parts || !isset($parts['host'])) {
            return [];
        }

        $scheme = str_starts_with($this->dsn, 'amqps://') ? 'https' : 'http';
        $baseUrl = $scheme.'://'.$parts['host'].':'.self::MANAGEMENT_PORT;
        $headers = [
            'Authorization: Basic '.base64_encode(
                rawurldecode($parts['user'] ?? 'guest').':'.rawurldecode($parts['pass'] ?? 'guest')
            ),
        ];

        $pathParts = isset($parts['path']) ? explode('/', trim($parts['path'], '/')) : [];
        $vhost = isset($pathParts[0]) && '' !== $pathParts[0] ? rawurldecode($pathParts[0]) : '/';

        $rawItems = $this->peekQueue($baseUrl, $vhost, $headers, self::QUEUE_NAME);
        $copyItems = $this->peekQueue($baseUrl, $vhost, $headers, self::PENDING_QUEUE_NAME, 'registration');

        $rawImportItems = $this->peekQueue($baseUrl, $vhost, $headers, self::IMPORT_QUEUE_NAME, null, true);
        $copyImportItems = $this->peekQueue($baseUrl, $vhost, $headers, self::IMPORT_PENDING_QUEUE_NAME, 'import', true);

        return [
            ...$this->mergeByPayloadCount($rawItems, $copyItems),
            ...$this->mergeByPayloadCount($rawImportItems, $copyImportItems),
        ];
    }

    /**
     * @param list<string> $headers
     *
     * @return list<array{id: null, email: string, organization: string, server: string, keyType: string, acceptTos: bool, status: string, createdAt: null, pendingInQueue: bool, pendingImport: bool}>
     */
    private function peekQueue(string $baseUrl, string $vhost, array $headers, string $queueName, ?string $wrappedKey = null, bool $pendingImport = false): array
    {
        $queueUrl = $baseUrl.'/api/queues/'.rawurlencode($vhost).'/'.rawurlencode($queueName);

        // RabbitMQ 4.x no longer reports the ready-message count in the
        // queue info payload, so peek up to the cap directly: the API
        // returns fewer items when the queue holds less (possibly none).
        $messages = $this->httpJson('POST', $queueUrl.'/get', [
            'count' => self::MAX_PEEKED_MESSAGES,
            'ackmode' => 'ack_requeue_true',
            'encoding' => 'auto',
            'truncate' => 10000,
        ], $headers);
        if (!\is_array($messages)) {
            return [];
        }

        $items = [];
        foreach ($messages as $message) {
            $payload = \is_array($message) ? ($message['payload'] ?? null) : null;
            $payload = \is_string($payload) ? json_decode($payload, true) : null;
            if (null !== $wrappedKey && \is_array($payload)) {
                $payload = $payload[$wrappedKey] ?? null;
            }
            $item = \is_array($payload) ? $this->toItemFromPayload($payload, $pendingImport) : null;
            if (null !== $item) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * Merge raw-queue and visibility-copy items without double-counting
     * the brief overlap (bridge published the copy but has not yet
     * acknowledged the raw message): per identical payload, emit
     * max(raw count, copy count) items.
     *
     * @param list<array> $rawItems
     * @param list<array> $copyItems
     *
     * @return list<array>
     */
    private function mergeByPayloadCount(array $rawItems, array $copyItems): array
    {
        $grouped = [];
        $order = [];
        foreach (['raw' => $rawItems, 'copy' => $copyItems] as $source => $items) {
            foreach ($items as $item) {
                $key = json_encode([
                    $item['organization'], $item['keyType'], $item['server'],
                    $item['email'], $item['acceptTos'],
                ]);
                if (!isset($grouped[$key])) {
                    $grouped[$key] = ['raw' => [], 'copy' => []];
                    $order[] = $key;
                }
                $grouped[$key][$source][] = $item;
            }
        }

        $merged = [];
        foreach ($order as $key) {
            $combined = [...$grouped[$key]['copy'], ...$grouped[$key]['raw']];
            $count = max(\count($grouped[$key]['raw']), \count($grouped[$key]['copy']));
            $merged = [...$merged, ...\array_slice($combined, 0, $count)];
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{id: null, email: string, organization: string, server: string, keyType: string, acceptTos: bool, status: string, createdAt: null, pendingInQueue: bool, pendingImport: bool}|null
     */
    private function toItemFromPayload(array $payload, bool $pendingImport = false): ?array
    {
        $organizationId = $payload['organizationId'] ?? null;
        $keyTypeId = $payload['keyTypeId'] ?? null;
        $serverId = $payload['serverId'] ?? null;
        $email = $payload['email'] ?? null;
        // Import payloads carry no acceptTos (the account already exists
        // at the CA); display them as accepted, like the inserted row.
        $acceptTos = $payload['acceptTos'] ?? ($pendingImport ? true : null);

        if (!\is_int($organizationId) || !\is_int($keyTypeId) || !\is_int($serverId)
            || !\is_string($email) || !\is_bool($acceptTos)) {
            // Legacy payloads ({"accountId": ...}) and invalid messages are skipped.
            // An empty email is kept: it is an EAB registration, whose
            // pending item is displayed with the default EAB email.
            return null;
        }

        return $this->toItem($organizationId, $keyTypeId, $serverId, $email, $acceptTos, $pendingImport);
    }

    /**
     * @return array{id: null, email: string, organization: string, server: string, keyType: string, acceptTos: bool, status: string, createdAt: null, pendingInQueue: bool, pendingImport: bool}
     */
    private function toItem(int $organizationId, int $keyTypeId, int $serverId, string $email, bool $acceptTos, bool $pendingImport = false): array
    {
        return [
            'id' => null,
            'email' => '' === $email ? self::DEFAULT_EAB_EMAIL : $email,
            'organization' => '/api/organizations/'.$organizationId,
            'server' => '/api/acme_servers/'.$serverId,
            'keyType' => '/api/acme_key_types/'.$keyTypeId,
            'acceptTos' => $acceptTos,
            'status' => AcmeAccount::STATUS_PENDING,
            'createdAt' => null,
            'pendingInQueue' => !$pendingImport,
            'pendingImport' => $pendingImport,
        ];
    }

    /**
     * @param array<string, mixed>|null $body
     * @param list<string>             $headers
     */
    private function httpJson(string $method, string $url, ?array $body, array $headers): mixed
    {
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", [...$headers, 'Content-Type: application/json']),
                'content' => null === $body ? '' : json_encode($body, \JSON_THROW_ON_ERROR),
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ]);

        $response = @file_get_contents($url, false, $context);
        if (false === $response) {
            return null;
        }

        $statusLine = $http_response_header[0] ?? '';
        if (!str_contains($statusLine, ' 200')) {
            return null;
        }

        return json_decode($response, true);
    }
}

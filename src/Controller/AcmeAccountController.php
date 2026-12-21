<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use App\Archive\ZipWriter;
use App\Entity\AcmeAccount;
use App\Entity\AcmeKeyType;
use App\Entity\AcmeServer;
use App\Entity\Organization;
use App\Message\AcmeAccountImportRequested;
use App\Message\AcmeAccountKeyRolloverRequested;
use App\Message\AcmeAccountRecoveryRequested;
use App\Queue\PendingAcmeAccountReader;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Messenger\MessageBusInterface;

final class AcmeAccountController extends AbstractController
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly PendingAcmeAccountReader $pendingAcmeAccounts,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    /**
     * Queues a key rollover for the account: publishes an
     * {@see AcmeAccountKeyRolloverRequested} message for the Python
     * worker, which runs `lego accounts keyrollover` (same key type),
     * then stores the new key material back and flips the status from
     * `pending` (set here) to `ready` — or to `error` on failure.
     */
    public function rolloverKey(Request $request): JsonResponse
    {
        $id = (int) $request->attributes->get('id');
        $manager = $this->registry->getManager();
        $account = $manager->getRepository(AcmeAccount::class)->find($id);

        if (null === $account) {
            return $this->json(['detail' => 'ACME account not found.'], Response::HTTP_NOT_FOUND);
        }

        if (AcmeAccount::STATUS_READY !== $account->getStatus()) {
            return $this->json(
                ['detail' => sprintf('ACME account is not ready (status: %s) and cannot be rolled over.', $account->getStatus())],
                Response::HTTP_CONFLICT,
            );
        }

        $this->messageBus->dispatch(AcmeAccountKeyRolloverRequested::fromEntity($account));

        $account->setStatus(AcmeAccount::STATUS_PENDING);
        $manager->flush();

        return $this->json(
            ['status' => 'rollover-queued', 'accountId' => $id],
            Response::HTTP_ACCEPTED,
        );
    }

    /**
     * Queues the import of an existing ACME account from a private key:
     * validates the form (organization, enabled server/key type, email,
     * PEM private key matching the declared type), then publishes an
     * {@see AcmeAccountImportRequested} message for the Python worker,
     * which restores the key into the lego storage, runs
     * `lego accounts recover` with it and inserts the account row
     * (`ready` on success, `error` on failure) — like registration,
     * nothing is persisted here at submission time.
     */
    public function import(Request $request): JsonResponse
    {
        try {
            $data = [] === trim($request->getContent()) ? [] : $request->toArray();
        } catch (\Symfony\Component\HttpKernel\Exception\BadRequestException) {
            $data = [];
        }

        $violations = [];
        $violation = static function (string $propertyPath, string $message) use (&$violations): void {
            $violations[] = ['propertyPath' => $propertyPath, 'message' => $message];
        };
        $iriId = static function (mixed $value): ?int {
            if (\is_int($value)) {
                return $value;
            }

            return \is_string($value) && 1 === preg_match('#/(\d+)$#', $value, $m) ? (int) $m[1] : null;
        };

        $manager = $this->registry->getManager();
        $organizationId = $iriId($data['organization'] ?? null);
        $organization = null !== $organizationId
            ? $manager->getRepository(Organization::class)->find($organizationId)
            : null;
        if (null === $organization) {
            $violation('organization', 'The selected organization does not exist.');
        }

        $email = \is_string($data['email'] ?? null) ? trim($data['email']) : '';
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            $violation('email', 'Invalid email address.');
        }

        $serverId = $iriId($data['server'] ?? null);
        $server = null !== $serverId
            ? $manager->getRepository(AcmeServer::class)->find($serverId)
            : null;
        if (null === $server) {
            $violation('server', 'The selected server does not exist.');
        } elseif (AcmeServer::STATUS_ENABLE !== $server->getStatus()) {
            $violation('server', 'The selected server is not enabled.');
        }

        $keyTypeId = $iriId($data['keyType'] ?? null);
        $keyType = null !== $keyTypeId
            ? $manager->getRepository(AcmeKeyType::class)->find($keyTypeId)
            : null;
        if (null === $keyType) {
            $violation('keyType', 'The selected key type does not exist.');
        } elseif (AcmeKeyType::STATUS_ENABLE !== $keyType->getStatus()) {
            $violation('keyType', 'The selected key type is not enabled.');
        }

        $privateKey = \is_string($data['privateKey'] ?? null) ? trim($data['privateKey']) : '';
        if ('' === $privateKey || !str_contains($privateKey, '-----BEGIN PRIVATE KEY-----')) {
            $violation('privateKey', 'A PEM private key is required.');
        } elseif (null !== $keyType) {
            $parsed = @openssl_pkey_get_private($privateKey);
            if (false === $parsed) {
                // ML-DSA keys may not parse through PHP/OpenSSL here:
                // the worker (lego) remains the final validator for them.
                if (!str_starts_with($keyType->getType(), 'MLDSA')) {
                    $violation('privateKey', 'Invalid PEM private key.');
                }
            } else {
                $details = openssl_pkey_get_details($parsed);
                $derived = match ($details['type'] ?? null) {
                    \OPENSSL_KEYTYPE_EC => 'EC'.($details['bits'] ?? 0),
                    \OPENSSL_KEYTYPE_RSA => 'RSA'.($details['bits'] ?? 0),
                    default => null,
                };
                if ($derived !== $keyType->getType()) {
                    $violation('keyType', sprintf('The key type does not match the private key (expected %s).', $derived ?? 'an EC/RSA key'));
                }
            }
        }

        if ([] !== $violations) {
            return $this->json(['violations' => $violations], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->messageBus->dispatch(new AcmeAccountImportRequested(
            organizationId: (int) $organization->getId(),
            keyTypeId: (int) $keyType->getId(),
            serverId: (int) $server->getId(),
            email: $email,
            privateKey: $privateKey,
        ));

        return $this->json(
            ['status' => 'import-queued', 'email' => $email],
            Response::HTTP_ACCEPTED,
        );
    }

    /**
     * Account registration requests still waiting in the RabbitMQ
     * `acme_accounts` queue (peeked without consuming), shaped like
     * persisted accounts for display alongside the table contents.
     */
    public function pending(): JsonResponse
    {
        return $this->json($this->pendingAcmeAccounts->read());
    }

    public function used(Request $request): JsonResponse
    {
        $id = (int) $request->attributes->get('id');
        $connection = $this->registry->getManager()->getConnection();
        $usedRows = $connection->fetchAllAssociative(
            'SELECT DISTINCT account_id FROM acme_certificate_requests WHERE account_id = :account_id ORDER BY account_id',
            ['account_id' => $id],
        );

        return $this->json(['used' => [] !== $usedRows]);
    }

    /**
     * Queues the recovery of an unregistered account: publishes an
     * {@see AcmeAccountRecoveryRequested} message for the Python
     * worker, which restores the private key into the lego storage
     * from the database content, runs `lego accounts recover` with it,
     * then stores the refreshed account data and flips the status from
     * `pending` (set here) back to `ready` — or back to `unregistered`
     * on failure (e.g. an account deactivated at the CA cannot be
     * recovered by Let's Encrypt).
     */
    public function recover(Request $request): JsonResponse
    {
        $id = (int) $request->attributes->get('id');
        $manager = $this->registry->getManager();
        $account = $manager->getRepository(AcmeAccount::class)->find($id);

        if (null === $account) {
            return $this->json(['detail' => 'ACME account not found.'], Response::HTTP_NOT_FOUND);
        }

        if (AcmeAccount::STATUS_UNREGISTERED !== $account->getStatus()) {
            return $this->json(
                ['detail' => sprintf('ACME account is not unregistered (status: %s) and cannot be recovered.', $account->getStatus())],
                Response::HTTP_CONFLICT,
            );
        }

        $this->messageBus->dispatch(AcmeAccountRecoveryRequested::fromEntity($account));

        $account->setStatus(AcmeAccount::STATUS_PENDING);
        $manager->flush();

        return $this->json(
            ['status' => 'recovery-queued', 'accountId' => $id],
            Response::HTTP_ACCEPTED,
        );
    }

    /**
     * Downloads the stored lego account files as a ZIP archive:
     * `account.json` rebuilt from the `account_json` column and the
     * `<email>.key` file from `account_key`. Both columns are otherwise
     * never exposed by the API; this endpoint is the deliberate,
     * authenticated way out for a ready account.
     */
    public function download(Request $request): Response
    {
        $id = (int) $request->attributes->get('id');
        $account = $this->registry->getRepository(AcmeAccount::class)->find($id);

        if (null === $account) {
            return $this->json(['detail' => 'ACME account not found.'], Response::HTTP_NOT_FOUND);
        }

        if (AcmeAccount::STATUS_READY !== $account->getStatus()) {
            return $this->json(
                ['detail' => sprintf('ACME account is not ready (status: %s).', $account->getStatus())],
                Response::HTTP_CONFLICT,
            );
        }

        if (null === $account->getAccountJson() || null === $account->getAccountKey() || '' === trim($account->getAccountKey())) {
            return $this->json(
                ['detail' => 'ACME account has no stored account.json / key data.'],
                Response::HTTP_CONFLICT,
            );
        }

        $accountJson = json_encode(
            $account->getAccountJson(),
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR,
        )."\n";

        $zip = ZipWriter::create([
            'account.json' => $accountJson,
            $account->getEmail().'.key' => $account->getAccountKey(),
        ]);

        $safeEmail = trim((string) preg_replace('/[^A-Za-z0-9._@-]+/', '_', $account->getEmail()), '._');
        $filename = ('' !== $safeEmail ? $safeEmail : 'acme-account-'.$id).'.zip';

        $response = new Response($zip, Response::HTTP_OK, [
            'Content-Type' => 'application/zip',
        ]);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $filename,
        ));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}

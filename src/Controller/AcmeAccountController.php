<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use App\Archive\ZipWriter;
use App\Entity\AcmeAccount;
use App\Message\AcmeAccountKeyRolloverRequested;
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

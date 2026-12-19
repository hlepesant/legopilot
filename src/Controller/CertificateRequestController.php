<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Certificate;
use App\Entity\CertificateRequest;
use App\Message\CertificateRenewalRequested;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

final class CertificateRequestController extends AbstractController
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    /**
     * Queues the renewal of the latest certificate of a request:
     * publishes a {@see CertificateRenewalRequested} message for the
     * Python worker, which runs `lego run --renew-force` and appends
     * the new certificate as a new row (previous certificates are
     * kept). The request is marked `processing` until the worker
     * reports the outcome, which also guards against double renewals.
     */
    public function renew(Request $request): JsonResponse
    {
        $id = (int) $request->attributes->get('id');
        $manager = $this->registry->getManager();
        $certificateRequest = $manager->getRepository(CertificateRequest::class)->find($id);

        if (null === $certificateRequest) {
            return $this->json(['detail' => 'Certificate request not found.'], Response::HTTP_NOT_FOUND);
        }

        if ('processing' === $certificateRequest->getStatus()) {
            return $this->json(
                ['detail' => 'A certificate operation is already in progress for this request.'],
                Response::HTTP_CONFLICT,
            );
        }

        $certificates = $manager->getRepository(Certificate::class)->count(['certificateRequest' => $certificateRequest]);
        if (0 === $certificates) {
            return $this->json(
                ['detail' => 'This request has no certificate to renew yet.'],
                Response::HTTP_CONFLICT,
            );
        }

        $this->messageBus->dispatch(new CertificateRenewalRequested(
            requestId: $id,
            requestedAt: (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ));

        $certificateRequest->setStatus('processing');
        $manager->flush();

        return $this->json(
            ['status' => 'renewal-queued', 'certificateRequestId' => $id],
            Response::HTTP_ACCEPTED,
        );
    }
}

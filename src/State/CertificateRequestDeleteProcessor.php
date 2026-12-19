<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Certificate;
use App\Entity\CertificateRequest;
use App\Message\CertificateRequestDeletionRequested;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Deletes a certificate request.
 *
 * When the request still has `valid` certificates, they must be
 * revoked at the CA before being removed: a
 * {@see CertificateRequestDeletionRequested} message is queued for the
 * Python worker, which revokes every valid certificate first and only
 * then deletes the certificate rows and the request (aborting if a
 * revocation fails). The request is marked `processing` meanwhile and
 * disappears from the API once the worker finishes.
 *
 * Without any valid certificate, the child certificates are deleted
 * explicitly first, then the request itself. The database foreign key
 * also cascades, but doing it explicitly here guarantees no
 * certificate row is left behind even if that constraint were ever
 * dropped.
 *
 * @implements ProcessorInterface<CertificateRequest, CertificateRequest>
 */
final class CertificateRequestDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.remove_processor')]
        private readonly ProcessorInterface $removeProcessor,
        private readonly ManagerRegistry $registry,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof CertificateRequest && null !== $data->getId()) {
            $manager = $this->registry->getManager();
            $certificates = $manager->getRepository(Certificate::class)->findBy([
                'certificateRequest' => $data,
            ]);

            $hasValidCertificate = false;
            foreach ($certificates as $certificate) {
                if ('valid' === $certificate->getStatus()) {
                    $hasValidCertificate = true;
                    break;
                }
            }

            if ($hasValidCertificate) {
                $this->messageBus->dispatch(
                    new CertificateRequestDeletionRequested((int) $data->getId()),
                );
                $data->setStatus('processing');
                $manager->flush();

                return null;
            }

            foreach ($certificates as $certificate) {
                $manager->remove($certificate);
            }
            if ([] !== $certificates) {
                $manager->flush();
            }
        }

        return $this->removeProcessor->process($data, $operation, $uriVariables, $context);
    }
}

<?php

declare(strict_types=1);

namespace App\Controller;

use App\Archive\ZipWriter;
use App\Entity\Certificate;
use App\Message\CertificateRevocationRequested;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Messenger\MessageBusInterface;

final class CertificateController extends AbstractController
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    /**
     * Queues the revocation of a certificate: publishes a
     * {@see CertificateRevocationRequested} message for the Python
     * worker, which runs `lego certificates revoke` (it owns the lego
     * account files/signing key) and only then sets the status to
     * `revoked`. The certificate therefore stays `valid` here until
     * the revocation actually succeeded at the CA.
     */
    public function revoke(Request $request): JsonResponse
    {
        $id = (int) $request->attributes->get('id');
        $certificate = $this->registry->getRepository(Certificate::class)->find($id);

        if (null === $certificate) {
            return $this->json(['detail' => 'Certificate not found.'], Response::HTTP_NOT_FOUND);
        }

        if ('valid' !== $certificate->getStatus()) {
            return $this->json(
                ['detail' => sprintf('Certificate is not valid (status: %s) and cannot be revoked.', $certificate->getStatus())],
                Response::HTTP_CONFLICT,
            );
        }

        $this->messageBus->dispatch(CertificateRevocationRequested::fromEntity($certificate));

        return $this->json(
            ['status' => 'revocation-queued', 'certificateId' => $id],
            Response::HTTP_ACCEPTED,
        );
    }

    /**
     * Downloads one of the files stored by the worker for a certificate
     * (`crt`, `issuer-crt` or `key`): the corresponding `*_content`
     * column, which is otherwise never exposed by the API for the
     * private key. This endpoint is the deliberate, authenticated way
     * out for the stored certificate files.
     */
    public function download(Request $request): Response
    {
        $id = (int) $request->attributes->get('id');
        $file = (string) $request->attributes->get('file');
        $certificate = $this->registry->getRepository(Certificate::class)->find($id);

        if (null === $certificate) {
            return $this->json(['detail' => 'Certificate not found.'], Response::HTTP_NOT_FOUND);
        }

        [$content, $suffix] = match ($file) {
            'crt' => [$certificate->getCrtContent(), '.crt'],
            'issuer-crt' => [$certificate->getIssuerCrtContent(), '.issuer.crt'],
            'key' => [$certificate->getKeyContent(), '.key'],
            default => [null, ''],
        };

        if (null === $content || '' === $content) {
            return $this->json(
                ['detail' => sprintf('Certificate has no stored %s content.', $file)],
                Response::HTTP_CONFLICT,
            );
        }

        $response = new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $this->downloadFilename($certificate, $id).$suffix,
        ));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * Downloads all the files stored for a certificate as a ZIP archive:
     * `<name>.crt`, `<name>.issuer.crt`, `<name>.key` and `<name>.json`
     * rebuilt from the `*_content` columns (only the ones present).
     * Like {@see download()}, this is an authenticated way out for the
     * contents, including the private key which the API never serializes.
     */
    public function downloadArchive(Request $request): Response
    {
        $id = (int) $request->attributes->get('id');
        $certificate = $this->registry->getRepository(Certificate::class)->find($id);

        if (null === $certificate) {
            return $this->json(['detail' => 'Certificate not found.'], Response::HTTP_NOT_FOUND);
        }

        $base = $this->downloadFilename($certificate, $id);
        $files = [];
        if (null !== $certificate->getCrtContent() && '' !== $certificate->getCrtContent()) {
            $files[$base.'.crt'] = $certificate->getCrtContent();
        }
        if (null !== $certificate->getIssuerCrtContent() && '' !== $certificate->getIssuerCrtContent()) {
            $files[$base.'.issuer.crt'] = $certificate->getIssuerCrtContent();
        }
        if (null !== $certificate->getKeyContent() && '' !== $certificate->getKeyContent()) {
            $files[$base.'.key'] = $certificate->getKeyContent();
        }
        if (null !== $certificate->getJsonContent()) {
            $files[$base.'.json'] = json_encode(
                $certificate->getJsonContent(),
                \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR,
            )."\n";
        }

        if ([] === $files) {
            return $this->json(
                ['detail' => 'Certificate has no stored file contents.'],
                Response::HTTP_CONFLICT,
            );
        }

        $response = new Response(ZipWriter::create($files), Response::HTTP_OK, [
            'Content-Type' => 'application/zip',
        ]);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $base.'.zip',
        ));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * File base name derived from the stored lego path
     * (`/app/.lego/certificates/<name>.crt` -> `<name>`), falling back
     * to the certificate id when no usable name is available.
     */
    private function downloadFilename(Certificate $certificate, int $id): string
    {
        $base = basename((string) $certificate->getStoragePath());
        if (str_ends_with($base, '.crt')) {
            $base = substr($base, 0, -4);
        }

        $safe = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $base), '._');

        return '' !== $safe ? $safe : 'certificate-'.$id;
    }
}

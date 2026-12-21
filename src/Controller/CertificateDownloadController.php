<?php

declare(strict_types=1);

namespace App\Controller;

use App\Archive\ZipWriter;
use App\Entity\ApiKey;
use App\Entity\ApiKeyCertificateRequest;
use App\Entity\Certificate;
use App\Entity\CertificateRequest;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Downloads the latest valid certificate of a certificate request,
 * authenticated by an organization API key (`X-API-Key` header)
 * instead of a JWT: the key must be enabled, unexpired, and linked
 * to the request in `api_key_certificate_requests`.
 *
 * `?file=archive` (default) returns a ZIP of every stored file
 * (`.crt`, `.issuer.crt`, `.key`, `.json`); `?file=crt|issuer-crt|key|json`
 * returns the single stored file content.
 */
final class CertificateDownloadController extends AbstractController
{
    public function __construct(
        private readonly ManagerRegistry $registry,
    ) {
    }

    public function download(Request $request): JsonResponse|Response
    {
        $token = trim((string) $request->headers->get('x-api-key', ''));
        if ('' === $token) {
            return $this->json(['detail' => 'Missing API key.'], Response::HTTP_UNAUTHORIZED);
        }

        $manager = $this->registry->getManager();
        $apiKey = $manager->getRepository(ApiKey::class)->findOneBy([
            'keyHash' => hash('sha256', $token),
        ]);
        if (null === $apiKey || ApiKey::STATUS_ENABLE !== $apiKey->getStatus()) {
            return $this->json(['detail' => 'Invalid API key.'], Response::HTTP_UNAUTHORIZED);
        }
        if (null !== $apiKey->getExpiresAt() && $apiKey->getExpiresAt() <= new \DateTimeImmutable()) {
            return $this->json(['detail' => 'API key has expired.'], Response::HTTP_UNAUTHORIZED);
        }

        $id = (int) $request->attributes->get('id');
        $certificateRequest = $manager->getRepository(CertificateRequest::class)->find($id);
        if (null === $certificateRequest) {
            return $this->json(['detail' => 'Certificate request not found.'], Response::HTTP_NOT_FOUND);
        }

        $link = $manager->getRepository(ApiKeyCertificateRequest::class)->findOneBy([
            'apiKey' => $apiKey,
            'certificateRequest' => $certificateRequest,
        ]);
        if (null === $link) {
            return $this->json(
                ['detail' => 'API key is not allowed to download certificates for this request.'],
                Response::HTTP_FORBIDDEN,
            );
        }

        $certificate = $manager->getRepository(Certificate::class)->findOneBy(
            ['certificateRequest' => $certificateRequest, 'status' => 'valid'],
            ['createdAt' => 'DESC', 'id' => 'DESC'],
        );
        if (null === $certificate) {
            return $this->json(
                ['detail' => 'No valid certificate for this request.'],
                Response::HTTP_CONFLICT,
            );
        }

        $file = (string) $request->query->get('file', 'archive');
        if (!\in_array($file, ['archive', 'crt', 'issuer-crt', 'key', 'json'], true)) {
            return $this->json(['detail' => 'Invalid file parameter.'], Response::HTTP_BAD_REQUEST);
        }

        $base = $this->downloadBaseName($certificate, (int) $certificate->getId());

        $response = 'archive' === $file
            ? $this->archiveResponse($certificate, $base)
            : $this->fileResponse($certificate, $file, $base);
        if (!$response instanceof Response) {
            return $response;
        }

        $apiKey->setLastUsedAt(new \DateTimeImmutable());
        $apiKey->setCounter($apiKey->getCounter() + 1);
        $manager->flush();

        return $response;
    }

    private function fileResponse(Certificate $certificate, string $file, string $base): JsonResponse|Response
    {
        [$content, $suffix] = match ($file) {
            'crt' => [$certificate->getCrtContent(), '.crt'],
            'issuer-crt' => [$certificate->getIssuerCrtContent(), '.issuer.crt'],
            'key' => [$certificate->getKeyContent(), '.key'],
            'json' => [
                null !== $certificate->getJsonContent()
                    ? json_encode($certificate->getJsonContent(), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n"
                    : null,
                '.json',
            ],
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
            $base.$suffix,
        ));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function archiveResponse(Certificate $certificate, string $base): JsonResponse|Response
    {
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
     * Same derivation as {@see CertificateController::downloadArchive()}:
     * file base name from the stored lego path.
     */
    private function downloadBaseName(Certificate $certificate, int $id): string
    {
        $base = basename((string) $certificate->getStoragePath());
        if (str_ends_with($base, '.crt')) {
            $base = substr($base, 0, -4);
        }

        $safe = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $base), '._');

        return '' !== $safe ? $safe : 'certificate-'.$id;
    }
}

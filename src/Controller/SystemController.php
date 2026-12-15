<?php

declare(strict_types=1);

namespace App\Controller;

use App\Encryption\SecretValueEncryptor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;

final class SystemController extends AbstractController
{
    /**
     * Reports whether APP_ENCRYPTION_KEY is configured, so pages dealing
     * with secret provider parameters can warn when it is missing. The
     * key itself is never exposed.
     */
    public function encryptionKeyStatus(): JsonResponse
    {
        return $this->json([
            'encryptionKeyConfigured' => SecretValueEncryptor::isConfigured(),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AcmeKeyType;

final class AcmeKeyTypeTest extends ApiTestCase
{
    public function testSeededKeyTypesDefaultToDisable(): void
    {
        $response = $this->request('GET', '/api/acme_key_types');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $keyTypes = $this->json($response);
        self::assertNotEmpty($keyTypes);
        foreach ($keyTypes as $keyType) {
            self::assertSame(AcmeKeyType::STATUS_DISABLE, $keyType['status']);
        }
    }

    public function testPatchTogglesStatusBetweenDisableAndEnable(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $response = $this->request('POST', '/api/acme_key_types', ['type' => 'TMP-TOGGLE-'.$suffix]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $id = $this->json($response)['id'];
        self::assertSame('disable', $this->json($response)['status']);

        try {
            $response = $this->request('PATCH', '/api/acme_key_types/'.$id, ['status' => 'enable']);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('enable', $this->json($response)['status']);

            $response = $this->request('PATCH', '/api/acme_key_types/'.$id, ['status' => 'disable']);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('disable', $this->json($response)['status']);

            $response = $this->request('PATCH', '/api/acme_key_types/'.$id, ['status' => 'bogus']);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        } finally {
            $this->request('DELETE', '/api/acme_key_types/'.$id);
        }
    }

    public function testFilterByStatus(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $response = $this->request('POST', '/api/acme_key_types', [
            'type' => 'TMP-FILTER-'.$suffix,
            'status' => 'enable',
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $enabledId = $this->json($response)['id'];

        try {
            $response = $this->request('GET', '/api/acme_key_types?status=enable');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            $keyTypes = $this->json($response);
            self::assertContains($enabledId, array_column($keyTypes, 'id'));
            foreach ($keyTypes as $keyType) {
                self::assertSame('enable', $keyType['status']);
            }
        } finally {
            $this->request('DELETE', '/api/acme_key_types/'.$enabledId);
        }
    }
}

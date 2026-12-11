<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AcmeServer;

final class AcmeServerTest extends ApiTestCase
{
    public function testSeededServersDefaultToDisable(): void
    {
        $response = $this->request('GET', '/api/acme_servers');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $servers = $this->json($response);
        self::assertNotEmpty($servers);
        foreach ($servers as $server) {
            self::assertSame(AcmeServer::STATUS_DISABLE, $server['status']);
        }
    }

    public function testFilterByStatus(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $response = $this->request('POST', '/api/acme_servers', [
            'shortcode' => 'tmp-filter-enabled-'.$suffix,
            'status' => 'enable',
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $enabledId = $this->json($response)['id'];

        try {
            $response = $this->request('GET', '/api/acme_servers?status=enable');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            $servers = $this->json($response);
            self::assertContains($enabledId, array_column($servers, 'id'));
            foreach ($servers as $server) {
                self::assertSame('enable', $server['status']);
            }
        } finally {
            $this->request('DELETE', '/api/acme_servers/'.$enabledId);
        }
    }

    public function testCreateServerDefaultsToDisableAndAcceptsStatus(): void
    {
        $suffix = bin2hex(random_bytes(4));

        $response = $this->request('POST', '/api/acme_servers', ['shortcode' => 'tmp-status-'.$suffix]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $created = $this->json($response);
        self::assertSame('disable', $created['status']);

        try {
            $response = $this->request('POST', '/api/acme_servers', [
                'shortcode' => 'tmp-status-enabled-'.$suffix,
                'status' => 'enable',
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('enable', $this->json($response)['status']);
            $enabledId = $this->json($response)['id'];
        } finally {
            $this->request('DELETE', '/api/acme_servers/'.$created['id']);
            if (isset($enabledId)) {
                $this->request('DELETE', '/api/acme_servers/'.$enabledId);
            }
        }
    }
}

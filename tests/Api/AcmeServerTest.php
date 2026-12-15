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

    public function testSeededServersHaveDirectoryUrls(): void
    {
        // Directory URLs from https://go-acme.github.io/lego/advanced/caservers/
        $expected = [
            'actalis' => 'https://acme-api.actalis.com/acme/directory',
            'digicert' => 'https://one.digicert.com/mpki/api/v1/acme/v2/directory',
            'freessl' => 'https://acmepro.freessl.cn/v2/DV',
            'globalsign' => 'https://emea.acme.atlas.globalsign.com/directory',
            'googletrust' => 'https://dv.acme-v02.api.pki.goog/directory',
            'googletrust-staging' => 'https://dv.acme-v02.test-api.pki.goog/directory',
            'letsencrypt' => 'https://acme-v02.api.letsencrypt.org/directory',
            'letsencrypt-staging' => 'https://acme-staging-v02.api.letsencrypt.org/directory',
            'litessl' => 'https://acme.litessl.com/acme/v2/directory',
            'peeringhub' => 'https://stica.peeringhub.io/acme',
            'sslcomecc' => 'https://acme.ssl.com/sslcom-dv-ecc',
            'sslcomrsa' => 'https://acme.ssl.com/sslcom-dv-rsa',
            'sectigo' => 'https://acme.sectigo.com/v2/DV',
            'sectigoev' => 'https://acme.sectigo.com/v2/EV',
            'sectigoov' => 'https://acme.sectigo.com/v2/OV',
            'zerossl' => 'https://acme.zerossl.com/v2/DV90',
        ];

        $response = $this->request('GET', '/api/acme_servers');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $byShortcode = [];
        $hostnameByShortcode = [];
        foreach ($this->json($response) as $server) {
            $byShortcode[$server['shortcode']] = $server['directoryUrl'] ?? null;
            $hostnameByShortcode[$server['shortcode']] = $server['directoryApi'] ?? null;
        }
        self::assertSame($expected, array_intersect_key($byShortcode, $expected));

        // directory_api is the host part of directory_url.
        foreach ($expected as $shortcode => $directoryUrl) {
            self::assertSame(
                parse_url($directoryUrl, \PHP_URL_HOST),
                $hostnameByShortcode[$shortcode] ?? null,
                $shortcode,
            );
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

    public function testPatchTogglesStatusBetweenDisableAndEnable(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $response = $this->request('POST', '/api/acme_servers', ['shortcode' => 'tmp-toggle-'.$suffix]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $id = $this->json($response)['id'];
        self::assertSame('disable', $this->json($response)['status']);

        try {
            $response = $this->request('PATCH', '/api/acme_servers/'.$id, ['status' => 'enable']);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('enable', $this->json($response)['status']);

            $response = $this->request('PATCH', '/api/acme_servers/'.$id, ['status' => 'disable']);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('disable', $this->json($response)['status']);

            $response = $this->request('PATCH', '/api/acme_servers/'.$id, ['status' => 'bogus']);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        } finally {
            $this->request('DELETE', '/api/acme_servers/'.$id);
        }
    }

    public function testCreateServerDefaultsToDisableAndAcceptsStatus(): void
    {
        $suffix = bin2hex(random_bytes(4));

        $response = $this->request('POST', '/api/acme_servers', ['shortcode' => 'tmp-status-'.$suffix]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $created = $this->json($response);
        self::assertSame('disable', $created['status']);
        self::assertNull($created['directoryUrl']);
        self::assertNull($created['directoryApi']);

        try {
            $response = $this->request('POST', '/api/acme_servers', [
                'shortcode' => 'tmp-status-enabled-'.$suffix,
                'status' => 'enable',
                'directoryUrl' => 'https://example.invalid/acme/directory',
                'directoryApi' => 'acme.example.invalid',
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('enable', $this->json($response)['status']);
            self::assertSame('https://example.invalid/acme/directory', $this->json($response)['directoryUrl']);
            self::assertSame('acme.example.invalid', $this->json($response)['directoryApi']);
            $enabledId = $this->json($response)['id'];
        } finally {
            $this->request('DELETE', '/api/acme_servers/'.$created['id']);
            if (isset($enabledId)) {
                $this->request('DELETE', '/api/acme_servers/'.$enabledId);
            }
        }
    }
}

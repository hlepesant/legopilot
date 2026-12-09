<?php

declare(strict_types=1);

namespace App\Tests\Api;

use Symfony\Component\HttpFoundation\Response;

final class AuthTest extends ApiTestCase
{
    protected bool $autoAuthenticate = false;

    public function testLoginReturnsAToken(): void
    {
        $response = $this->loginRequest('hugues@example.com', 'changeme');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = $this->json($response);
        self::assertArrayHasKey('token', $data);
        self::assertNotEmpty($data['token']);
    }

    public function testLoginWithWrongPasswordIsRejected(): void
    {
        self::assertSame(401, $this->loginRequest('hugues@example.com', 'wrong-password')->getStatusCode());
    }

    public function testLoginWithUnknownEmailIsRejected(): void
    {
        self::assertSame(401, $this->loginRequest('nobody@example.com', 'changeme')->getStatusCode());
    }

    public function testApiRequiresAuthentication(): void
    {
        self::assertSame(401, $this->request('GET', '/api/organizations')->getStatusCode());
    }

    public function testInvalidTokenIsRejected(): void
    {
        $this->token = 'not.a.token';

        self::assertSame(401, $this->request('GET', '/api/organizations')->getStatusCode());
    }

    public function testValidTokenGivesAccessToTheApi(): void
    {
        $this->token = $this->json($this->loginRequest('hugues@example.com', 'changeme'))['token'];

        $response = $this->request('GET', '/api/organizations');
        self::assertSame(200, $response->getStatusCode());
    }

    public function testMeReturnsTheAuthenticatedUser(): void
    {
        $this->token = $this->json($this->loginRequest('hugues@example.com', 'changeme'))['token'];

        $response = $this->request('GET', '/api/me');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = $this->json($response);
        self::assertSame('hugues@example.com', $data['email']);
        self::assertSame('admin', $data['role']);
    }

    private function loginRequest(string $email, string $password): Response
    {
        return $this->request('POST', '/api/login', ['email' => $email, 'password' => $password]);
    }
}

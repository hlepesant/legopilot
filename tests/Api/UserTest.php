<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\User;

final class UserTest extends ApiTestCase
{
    public function testCollectionContainsSeededUser(): void
    {
        $response = $this->request('GET', '/api/users');

        self::assertSame(200, $response->getStatusCode());
        $usernames = array_column($this->json($response), 'username');
        self::assertContains('Hugues', $usernames);
    }

    public function testCrudLifecycleAndFilters(): void
    {
        $organization = $this->createOrganization('User Test Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $username = 'user-'.bin2hex(random_bytes(4));
        $email = $username.'@example.com';

        $response = $this->request('POST', '/api/users', [
            'username' => $username,
            'email' => $email,
            'password' => 's3cret-pass',
            'role' => 'member',
            'organization' => $organizationIri,
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $user = $this->json($response);
        $userUri = '/api/users/'.$user['id'];
        self::assertSame($organizationIri, $user['organization']);
        self::assertSame($email, $user['email']);
        self::assertSame('member', $user['role']);
        self::assertArrayNotHasKey('password', $user);

        try {
            $response = $this->request('GET', '/api/users?organization='.urlencode($organizationIri));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame([$username], array_column($this->json($response), 'username'));

            $response = $this->request('PATCH', $userUri, ['role' => 'admin']);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('admin', $this->json($response)['role']);

            $response = $this->request('GET', '/api/users?role=admin&organization='.urlencode($organizationIri));
            self::assertSame([$username], array_column($this->json($response), 'username'));

            $response = $this->request('GET', '/api/users?username='.urlencode(substr($username, 0, 10)));
            self::assertContains($username, array_column($this->json($response), 'username'));

            $response = $this->request('GET', '/api/users?email='.urlencode($email));
            self::assertContains($username, array_column($this->json($response), 'username'));
        } finally {
            $this->request('DELETE', $userUri);
            $this->request('DELETE', $organizationIri);
        }

        self::assertSame(404, $this->request('GET', $userUri)->getStatusCode());
    }

    public function testPasswordIsHashedAndNeverReturned(): void
    {
        $organization = $this->createOrganization('Password Org '.bin2hex(random_bytes(4)));
        $password = 'plain-password-123';

        $response = $this->request('POST', '/api/users', [
            'username' => 'hashed-'.bin2hex(random_bytes(4)),
            'email' => 'hashed-'.bin2hex(random_bytes(4)).'@example.com',
            'password' => $password,
            'organization' => '/api/organizations/'.$organization['id'],
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $user = $this->json($response);
        self::assertArrayNotHasKey('password', $user);

        try {
            $response = $this->request('GET', '/api/users/'.$user['id']);
            self::assertArrayNotHasKey('password', $this->json($response));

            $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
            $stored = $entityManager->getRepository(User::class)->find($user['id'])->getPassword();
            self::assertNotSame($password, $stored);
            self::assertTrue(password_verify($password, $stored));
        } finally {
            $this->request('DELETE', '/api/users/'.$user['id']);
            $this->request('DELETE', '/api/organizations/'.$organization['id']);
        }
    }

    public function testPasswordIsRequiredOnCreation(): void
    {
        $response = $this->request('POST', '/api/users', [
            'username' => 'no-password-'.bin2hex(random_bytes(4)),
            'email' => 'no-password-'.bin2hex(random_bytes(4)).'@example.com',
            'organization' => '/api/organizations/1',
        ]);

        self::assertSame(422, $response->getStatusCode());
    }

    public function testInvalidEmailIsRejected(): void
    {
        $response = $this->request('POST', '/api/users', [
            'username' => 'bad-email-'.bin2hex(random_bytes(4)),
            'email' => 'not-an-email',
            'password' => 's3cret-pass',
            'organization' => '/api/organizations/1',
        ]);

        self::assertSame(422, $response->getStatusCode());
    }

    public function testInvalidRoleIsRejected(): void
    {
        $organization = $this->createOrganization('Validation Org '.bin2hex(random_bytes(4)));

        try {
            $response = $this->request('POST', '/api/users', [
                'username' => 'bad-role-'.bin2hex(random_bytes(4)),
                'email' => 'bad-role-'.bin2hex(random_bytes(4)).'@example.com',
                'password' => 's3cret-pass',
                'role' => 'superadmin',
                'organization' => '/api/organizations/'.$organization['id'],
            ]);
            self::assertSame(422, $response->getStatusCode());
        } finally {
            $this->request('DELETE', '/api/organizations/'.$organization['id']);
        }
    }

    public function testOrganizationIsRequired(): void
    {
        $response = $this->request('POST', '/api/users', [
            'username' => 'no-org-'.bin2hex(random_bytes(4)),
            'email' => 'no-org-'.bin2hex(random_bytes(4)).'@example.com',
            'password' => 's3cret-pass',
        ]);

        self::assertSame(422, $response->getStatusCode());
    }

    public function testDuplicateUsernameIsRejected(): void
    {
        $organization = $this->createOrganization('Duplicate User Org '.bin2hex(random_bytes(4)));
        $username = 'duplicate-'.bin2hex(random_bytes(4));

        try {
            $response = $this->request('POST', '/api/users', [
                'username' => $username,
                'email' => $username.'@example.com',
                'password' => 's3cret-pass',
                'organization' => '/api/organizations/'.$organization['id'],
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $user = $this->json($response);

            $response = $this->request('POST', '/api/users', [
                'username' => $username,
                'email' => 'other-'.$username.'@example.com',
                'password' => 's3cret-pass',
                'organization' => '/api/organizations/'.$organization['id'],
            ]);
            self::assertSame(422, $response->getStatusCode());

            $this->request('DELETE', '/api/users/'.$user['id']);
        } finally {
            $this->request('DELETE', '/api/organizations/'.$organization['id']);
        }
    }

    public function testDuplicateEmailIsRejected(): void
    {
        $organization = $this->createOrganization('Duplicate Email Org '.bin2hex(random_bytes(4)));
        $email = 'shared-'.bin2hex(random_bytes(4)).'@example.com';

        try {
            $response = $this->request('POST', '/api/users', [
                'username' => 'first-'.bin2hex(random_bytes(4)),
                'email' => $email,
                'password' => 's3cret-pass',
                'organization' => '/api/organizations/'.$organization['id'],
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $user = $this->json($response);

            $response = $this->request('POST', '/api/users', [
                'username' => 'second-'.bin2hex(random_bytes(4)),
                'email' => $email,
                'password' => 's3cret-pass',
                'organization' => '/api/organizations/'.$organization['id'],
            ]);
            self::assertSame(422, $response->getStatusCode());

            $this->request('DELETE', '/api/users/'.$user['id']);
        } finally {
            $this->request('DELETE', '/api/organizations/'.$organization['id']);
        }
    }

    public function testSoftDeletingOrganizationKeepsUsers(): void
    {
        $organization = $this->createOrganization('Cascade Org '.bin2hex(random_bytes(4)));
        $response = $this->request('POST', '/api/users', [
            'username' => 'cascade-'.bin2hex(random_bytes(4)),
            'email' => 'cascade-'.bin2hex(random_bytes(4)).'@example.com',
            'password' => 's3cret-pass',
            'organization' => '/api/organizations/'.$organization['id'],
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $userUri = '/api/users/'.$this->json($response)['id'];

        // The organization is soft-deleted: its users are kept.
        self::assertSame(204, $this->request('DELETE', '/api/organizations/'.$organization['id'])->getStatusCode());
        self::assertSame(200, $this->request('GET', $userUri)->getStatusCode());

        $this->request('DELETE', $userUri);
    }

    public function testDisabledUserCannotLogIn(): void
    {
        $organization = $this->createOrganization('Disabled Org '.bin2hex(random_bytes(4)));
        $username = 'disabled-'.bin2hex(random_bytes(4));
        $email = $username.'@example.com';

        $response = $this->request('POST', '/api/users', [
            'username' => $username,
            'email' => $email,
            'password' => 's3cret-pass',
            'organization' => '/api/organizations/'.$organization['id'],
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $user = $this->json($response);
        $userUri = '/api/users/'.$user['id'];
        self::assertSame('active', $user['status']);

        try {
            $response = $this->request('PATCH', $userUri, ['status' => 'disabled']);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('disabled', $this->json($response)['status']);

            self::assertSame(401, $this->login($email, 's3cret-pass')->getStatusCode());

            // Disabled users are still listed.
            $response = $this->request('GET', '/api/users?username='.urlencode($username));
            self::assertContains($user['id'], array_column($this->json($response), 'id'));

            $response = $this->request('PATCH', $userUri, ['status' => 'active']);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(200, $this->login($email, 's3cret-pass')->getStatusCode());
        } finally {
            $this->request('DELETE', $userUri);
            $this->request('DELETE', '/api/organizations/'.$organization['id']);
        }
    }

    public function testInvalidStatusIsRejected(): void
    {
        $response = $this->request('PATCH', '/api/users/1', ['status' => 'deleted']);

        self::assertSame(422, $response->getStatusCode());
    }

    private function login(string $email, string $password): \Symfony\Component\HttpFoundation\Response
    {
        $this->client->request(
            'POST',
            '/api/login',
            server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => $email, 'password' => $password], \JSON_THROW_ON_ERROR),
        );

        return $this->client->getResponse();
    }
}

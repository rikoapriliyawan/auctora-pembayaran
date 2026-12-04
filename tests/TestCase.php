<?php

namespace Tests;

use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.jwt.secret' => 'rahasia-uji-minimal-32-karakter-aman-sekali']);
        $this->withToken($this->buatToken('pemilik'));
    }

    protected function buatToken(string $role, int $berlakuDetik = 3600): string
    {
        return JWT::encode([
            'iss' => 'auctora-auth',
            'sub' => 'pengguna-uji',
            'username' => $role.'-uji',
            'role' => $role,
            'iat' => time() - 10,
            'exp' => time() + $berlakuDetik,
        ], config('services.jwt.secret'), 'HS256');
    }
}
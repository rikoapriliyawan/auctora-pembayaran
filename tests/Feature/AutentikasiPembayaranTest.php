<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AutentikasiPembayaranTest extends TestCase
{
    use RefreshDatabase;

    private const PESANAN_ID = '5f1c2a6e-8a47-4d52-9b1e-3c7f0d2a9e11';
    private const ID_ACAK = '0b6d1e7c-4f2a-4a3e-8f55-1d9c7a2b3e44';

    public function test_tanpa_token_menghasilkan_401(): void
    {
        $this->flushHeaders();

        $respons = $this->getJson('/api/v1/pembayaran');

        $respons->assertStatus(401)->assertJsonPath('title', 'Token tidak ada');
        $this->assertStringStartsWith('application/problem+json', $respons->headers->get('Content-Type'));
        $this->assertSame('Bearer', $respons->headers->get('WWW-Authenticate'));
    }

    public function test_token_tidak_valid_menghasilkan_401(): void
    {
        $this->flushHeaders();
        $this->withToken('bukan.token.valid');

        $this->getJson('/api/v1/pembayaran')
            ->assertStatus(401)
            ->assertJsonPath('title', 'Token tidak valid');
    }

    public function test_token_kedaluwarsa_menghasilkan_401(): void
    {
        $this->flushHeaders();
        $this->withToken($this->buatToken('pemilik', -60));

        $this->getJson('/api/v1/pembayaran')
            ->assertStatus(401)
            ->assertJsonPath('title', 'Token kedaluwarsa');
    }

    public function test_operator_tidak_boleh_melihat_daftar_pembayaran(): void
    {
        $this->flushHeaders();
        $this->withToken($this->buatToken('operator'));

        $this->getJson('/api/v1/pembayaran')
            ->assertStatus(403)
            ->assertJsonPath('status', 403);
    }

    public function test_operator_tidak_boleh_mengonfirmasi_pembayaran(): void
    {
        $this->flushHeaders();
        $this->withToken($this->buatToken('operator'));

        $this->postJson('/api/v1/pembayaran/'.self::ID_ACAK.'/konfirmasi', ['nominal_diterima' => 185000])
            ->assertStatus(403)
            ->assertJsonPath('title', 'Akses ditolak');
    }

    public function test_operator_boleh_membuat_pembayaran(): void
    {
        Http::fake(['*/pesanan/*' => Http::response(['id' => self::PESANAN_ID], 200)]);
        $this->flushHeaders();
        $this->withToken($this->buatToken('operator'));

        $this->postJson('/api/v1/pembayaran', [
            'pesanan_id' => self::PESANAN_ID,
            'nominal' => 185000,
            'metode' => 'transfer_bank',
        ])->assertCreated();
    }

    public function test_role_tidak_dikenal_ditolak(): void
    {
        $this->flushHeaders();
        $this->withToken($this->buatToken('tamu'));

        $this->getJson('/api/v1/pembayaran/'.self::ID_ACAK)->assertStatus(403);
    }
}
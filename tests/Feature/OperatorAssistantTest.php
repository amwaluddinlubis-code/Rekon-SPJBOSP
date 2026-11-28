<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Asisten Operator (halaman + widget Ollama) DIHAPUS atas
 * permintaan pengguna 2026-11-28. Tes ini menjaga agar rutenya
 * tidak hidup lagi tanpa sengaja: ketiganya harus 404 dan
 * sidebar tidak lagi memuat tautan Asisten.
 */
class OperatorAssistantTest extends TestCase
{
    use RefreshDatabase;

    public function test_assistant_routes_are_gone(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/asisten')->assertNotFound();
        $this->post('/asisten/tanya', ['question' => 'halo'])->assertNotFound();
        $this->get('/asisten/status/00000000-0000-0000-0000-000000000000')->assertNotFound();
    }

    public function test_guest_is_redirected_to_login_not_assistant(): void
    {
        $this->get('/asisten')->assertNotFound();
    }
}

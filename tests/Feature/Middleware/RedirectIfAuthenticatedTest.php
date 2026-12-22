<?php

declare(strict_types=1);

namespace Tests\Feature\Middleware;

use App\Models\User;
use Tests\Feature\TestCase;

class RedirectIfAuthenticatedTest extends TestCase
{
    public function test_ログイン中に再びログインするとマイページへ移る(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/auth/login', ['email' => 'a@example.com', 'password' => 'dummy'])
            ->assertRedirect(route('mypage.index'));
    }

    public function test_管理者は管理画面へ移る(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post('/auth/login', ['email' => 'a@example.com', 'password' => 'dummy'])
            ->assertRedirect('/admin');
    }
}

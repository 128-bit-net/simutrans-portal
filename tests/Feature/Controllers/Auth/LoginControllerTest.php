<?php

declare(strict_types=1);

namespace Tests\Feature\Controllers\Auth;

use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\TestCase;

class LoginControllerTest extends TestCase
{
    public function test_show_login_guest(): void
    {
        $testResponse = $this->get(route('login'));

        $testResponse->assertOk();
    }

    public function test_show_login_authenticated(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $testResponse = $this->get(route('login'));

        $testResponse->assertRedirect(route('mypage.index'));
    }

    public function test_ログイン後に元のページへ戻る(): void
    {
        $user = User::factory()->create(['password' => bcrypt('password')]);

        $this->get(route('login', ['redirect' => '/search?word=a&sort=popular']))->assertOk();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(url('/search?word=a&sort=popular'));

        $this->get(route('login', ['redirect' => '/tags']))->assertRedirect(url('/tags'));
    }

    #[DataProvider('externalUrls')]
    public function test_外部サイトへは戻さない(string $redirect): void
    {
        $this->get(route('login', ['redirect' => $redirect]))->assertOk()->assertSessionMissing('url.intended');

        $this->actingAs(User::factory()->create())
            ->get(route('login', ['redirect' => $redirect]))->assertRedirect(route('mypage.index'));
    }

    public static function externalUrls(): \Generator
    {
        yield 'URL' => ['https://evil.example/'];
        yield 'スキーム無し' => ['//evil.example'];
        yield 'バックスラッシュ' => ['/\\evil.example'];
        yield 'タブ' => ["/\t/evil.example"];
        yield '改行' => ["/a\nb"];
        yield '相対' => ['evil.example'];
    }

    public function test_公開ページのログインのリンクは今のページを戻り先にする(): void
    {
        $this->get('/tags?page=1')->assertOk()
            ->assertSee(e(route('login', ['redirect' => '/tags?page=1'])), false);
    }
}

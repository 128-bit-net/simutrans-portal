<?php

declare(strict_types=1);

namespace Database\Seeders\Verification;

use App\Actions\DataMask\MaskPersonalData;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Laravel\Fortify\Fortify;

/**
 * 役割・状態ごとのログイン用アカウント
 */
class AccountSeeder extends Seeder
{
    public const string ADMIN = 'admin@example.com';

    public const string AUTHOR = 'author@example.com';

    public const string NEWCOMER = 'newcomer@example.com';

    public const string UNVERIFIED = 'unverified@example.com';

    public const string TWO_FACTOR = 'two-factor@example.com';

    public const string EDGE = 'edge@example.com';

    public const string WITHDRAWN = 'withdrawn@example.com';

    /** /invite/{code} で招待登録の画面を開ける */
    public const string INVITATION_CODE = '00000000-0000-4000-8000-000000000001';

    /** 二段階認証の秘密鍵（TOTP の生成に使う） */
    public const string TWO_FACTOR_SECRET = 'JBSWY3DPEHPK3PXP';

    /** @var array<string, array{name: string, nickname: string|null, purpose: string}> */
    public const array ACCOUNTS = [
        self::ADMIN => ['name' => '検証用管理者', 'nickname' => 'sample-admin', 'purpose' => '管理者。お知らせを投稿できる'],
        self::AUTHOR => ['name' => 'サンプル製作所', 'nickname' => 'sample-author', 'purpose' => '記事・マイリスト・閲覧数・招待コードを持つ投稿者'],
        self::NEWCOMER => ['name' => '検証用新規さん', 'nickname' => null, 'purpose' => '登録直後で何も持たないユーザー'],
        self::UNVERIFIED => ['name' => '検証用メール未確認', 'nickname' => null, 'purpose' => 'メールアドレスの確認が済んでいないユーザー'],
        self::TWO_FACTOR => ['name' => '検証用二段階認証', 'nickname' => null, 'purpose' => '二段階認証が有効（秘密鍵 '.self::TWO_FACTOR_SECRET.'）'],
        self::EDGE => ['name' => '検証用エッジケース', 'nickname' => 'sample-edge', 'purpose' => '境界値・欠落・全公開状態の記事を持つ投稿者'],
        self::WITHDRAWN => ['name' => '検証用退会者', 'nickname' => null, 'purpose' => '退会済み。ログインできず、記事も公開されない'],
    ];

    public function run(): void
    {
        $password = Hash::make(MaskPersonalData::PASSWORD);

        foreach (self::ACCOUNTS as $email => $account) {
            User::factory()->create([
                'role' => $email === self::ADMIN ? UserRole::Admin : UserRole::User,
                'name' => $account['name'],
                'nickname' => $account['nickname'],
                'email' => $email,
                'email_verified_at' => $email === self::UNVERIFIED ? null : now(),
                'password' => $password,
                'invitation_code' => $email === self::AUTHOR ? self::INVITATION_CODE : null,
            ]);
        }

        $author = User::where('email', self::AUTHOR)->firstOrFail();
        User::where('email', self::NEWCOMER)->update(['invited_by' => $author->id]);

        $encrypter = Fortify::currentEncrypter();
        User::where('email', self::TWO_FACTOR)->firstOrFail()->forceFill([
            'two_factor_secret' => $encrypter->encrypt(self::TWO_FACTOR_SECRET),
            'two_factor_recovery_codes' => $encrypter->encrypt((string) json_encode(['verification-recovery-1', 'verification-recovery-2'])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        User::where('email', self::WITHDRAWN)->firstOrFail()->delete();
    }
}

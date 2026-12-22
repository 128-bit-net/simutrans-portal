<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $blueprint): void {
            $blueprint->timestamp('original_published_at')->nullable()->after('published_at')
                ->comment('予約にする前の公開日時。予約中だけ値を持つ');
            $blueprint->boolean('notify_on_publish')->default(false)->after('original_published_at')
                ->comment('予約した記事を公開するときに通知するか。予約中だけ true になる');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('articles', function (Blueprint $blueprint): void {
            $blueprint->dropColumn(['original_published_at', 'notify_on_publish']);
        });
    }
};

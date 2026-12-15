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
        Schema::create('upload_backup_files', function (Blueprint $blueprint): void {
            $blueprint->id();
            // 同期元(storage/app/public/user)からの相対パス。大文字小文字・濁点の有無・末尾の空白を区別するためバイナリ照合にする
            // (既定のutf8mb4_unicode_ciだと「ハハ」と「パパ」、「Abc」と「abc」、末尾の空白の有無が同じ扱いになり、2つのファイルが1行を取り合う)。
            // utf8mb4_binは末尾の空白を無視する(PAD SPACE)ため、末尾の空白も区別するNO PADのutf8mb4_0900_bin(MySQL 8.0以降)を使う
            $blueprint->string('path')->unique()->collation('utf8mb4_0900_bin');
            // Dropboxへの送信が完了した時点のファイルのサイズ・更新時刻(UNIX秒)。ここが現在のファイルと一致すれば再送しない
            $blueprint->unsignedBigInteger('synced_size')->nullable();
            $blueprint->unsignedBigInteger('synced_mtime')->nullable();
            // 分割アップロード(upload session)の途中経過。次回の実行で続きから送る
            $blueprint->string('session_id')->nullable();
            $blueprint->unsignedBigInteger('session_offset')->default(0);
            $blueprint->unsignedBigInteger('session_size')->nullable();
            $blueprint->unsignedBigInteger('session_mtime')->nullable();
            $blueprint->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('upload_backup_files');
    }
};

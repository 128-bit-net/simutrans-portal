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
            // 同期元(storage/app/public/user)からの相対パス
            $blueprint->string('path')->unique();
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

<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\UploadBackupFile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UploadBackupFile>
 */
class UploadBackupFileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function definition(): array
    {
        return [
            'path' => $this->faker->numberBetween(1, 999).'/'.$this->faker->unique()->regexify('[A-Za-z0-9]{40}').'.zip',
            'synced_size' => $this->faker->numberBetween(1, 1_000_000),
            'synced_mtime' => $this->faker->numberBetween(1_700_000_000, 1_800_000_000),
            'session_id' => null,
            'session_offset' => 0,
            'session_size' => null,
            'session_mtime' => null,
        ];
    }

    /**
     * 分割アップロードの途中の状態。
     */
    public function inSession(string $sessionId, int $offset, int $size, int $mtime): static
    {
        return $this->state([
            'synced_size' => null,
            'synced_mtime' => null,
            'session_id' => $sessionId,
            'session_offset' => $offset,
            'session_size' => $size,
            'session_mtime' => $mtime,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Repositories\User;

use App\Models\User;
use App\Repositories\User\ProfileRepository;
use Tests\Feature\TestCase;

class ProfileRepositoryTest extends TestCase
{
    private ProfileRepository $profileRepository;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->profileRepository = app(ProfileRepository::class);
    }

    public function test_update(): void
    {
        $profile = User::factory()->create()->profile;
        $this->assertNotNull($profile);

        $this->profileRepository->update($profile, ['data' => ['description' => 'updated']]);

        $this->assertSame('updated', $profile->fresh()?->data->description);
    }
}

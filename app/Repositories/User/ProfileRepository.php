<?php

declare(strict_types=1);

namespace App\Repositories\User;

use App\Models\User\Profile;

class ProfileRepository
{
    /**
     * @param  array<mixed>  $data
     */
    public function update(Profile $profile, array $data): void
    {
        $profile->update($data);
    }
}

<?php
declare(strict_types=1);

namespace App\Domains\School\DTOs;

use App\Models\User;

final readonly class SchoolAdminTemporaryPasswordResult
{
    public function __construct(
        public User $user,
        public string $plainPassword,
    ) {
    }
}

<?php

namespace GemaDigital\Auth;

use App\Models\User;
use Illuminate\Support\Str;

trait FindsUserByEmail
{
    /**
     * The user of exactly this email. Databases may ignore accents: MySQL's utf8mb4_unicode_ci takes
     * admin@exámple.com for admin@example.com, and whoever owns that other domain would log in as the user.
     */
    protected function userByEmail(?string $email): ?User
    {
        $user = $email ? User::query()->where('email', $email)->first() : null;

        return $user && Str::lower(trim($user->email)) === Str::lower(trim($email)) ? $user : null;
    }
}

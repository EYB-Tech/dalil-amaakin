<?php

namespace App\Enums;

/**
 * Roles from PRD section 4. "Visitor" is the unauthenticated state and is not stored.
 */
enum UserRole: string
{
    case User = 'user';
    case Owner = 'owner';
    case Reviewer = 'reviewer';
    case Admin = 'admin';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }

    /** Roles a person may pick for themselves at sign-up. */
    public static function selfAssignable(): array
    {
        return [self::User, self::Owner];
    }

    public function canReview(): bool
    {
        return in_array($this, [self::Reviewer, self::Admin], true);
    }

    public function canManageUsers(): bool
    {
        return $this === self::Admin;
    }

    public function canOwnPlaces(): bool
    {
        return $this === self::Owner;
    }

    public function canWriteContent(): bool
    {
        return true; // any signed-in role may post reviews and photos
    }
}

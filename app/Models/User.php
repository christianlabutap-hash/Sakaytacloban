<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * A TOMECO administrative account.
 *
 * Accounts and roles live in the database and are authenticated by Laravel's
 * standard web guard. The role is the only permission dimension: editors can
 * prepare drafts, while administrators and publishers may verify and publish.
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** Full system administrator: every action, including publishing. */
    public const ROLE_ADMINISTRATOR = 'administrator';

    /** TOMECO reviewer/publisher: may verify and publish routes and fares. */
    public const ROLE_PUBLISHER = 'tomeco_publisher';

    /** TOMECO route editor: may draft and submit work for review only. */
    public const ROLE_EDITOR = 'tomeco_editor';

    /** Roles allowed to verify or publish transportation records. */
    public const PUBLISHING_ROLES = [self::ROLE_ADMINISTRATOR, self::ROLE_PUBLISHER];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /** True when this account may verify or publish records. */
    public function canPublish(): bool
    {
        return in_array($this->role, self::PUBLISHING_ROLES, true);
    }

    /** Human-readable label for this account's stored role. */
    public function roleLabel(): string
    {
        return self::roleLabelFor($this->role);
    }

    /** Human-readable label for any stored role value. */
    public static function roleLabelFor(?string $role): string
    {
        return match ($role) {
            self::ROLE_ADMINISTRATOR => 'System administrator',
            self::ROLE_PUBLISHER => 'TOMECO reviewer / publisher',
            default => 'TOMECO route editor',
        };
    }
}

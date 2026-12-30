<?php

declare(strict_types=1);

namespace Pushery\Billing\Models\Concerns;

use Illuminate\Support\Str;

/**
 * Gives a declaration the random token it is addressed by.
 *
 * @internal
 */
trait IssuesDeclarationToken
{
    /** Not `booted()`, because a subclass replaces that method when it writes its own. */
    protected static function bootIssuesDeclarationToken(): void
    {
        self::creating(static function (self $declaration): void {
            if ($declaration->getAttribute('token') === null) {
                $declaration->setAttribute('token', Str::lower(Str::random(40)));
            }
        });
    }
}

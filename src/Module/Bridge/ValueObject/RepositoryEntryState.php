<?php

declare(strict_types=1);

namespace App\Module\Bridge\ValueObject;

/** How the repository file of a project compares with the copy that the owner of a bridge confirmed. */
enum RepositoryEntryState: string
{
    case None = 'none';
    case Confirmed = 'confirmed';
    case Pending = 'pending';
    case Invalid = 'invalid';
    /** The bridge could not tell, so the answer of the last read still counts. */
    case Unreadable = 'unreadable';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

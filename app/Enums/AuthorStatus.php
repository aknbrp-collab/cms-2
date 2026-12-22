<?php

namespace App\Enums;

/**
 * Who wrote a Rubrik article: a santri (with their class) or an alumnus.
 */
enum AuthorStatus: string
{
    case Santri = 'santri';
    case Alumni = 'alumni';

    public function label(): string
    {
        return match ($this) {
            self::Santri => 'Santri',
            self::Alumni => 'Alumni',
        };
    }
}

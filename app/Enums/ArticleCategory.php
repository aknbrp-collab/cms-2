<?php

namespace App\Enums;

/**
 * Section of the website's Artikel pages for an article written in SIAKAD
 * (contract 1.3, field "category"). The value is also the address segment:
 * /artikel/{category}/{slug}. The list is fixed by SIAKAD; a new one comes
 * with a new contract version.
 */
enum ArticleCategory: string
{
    case KajianHadits = 'kajian-hadits';
    case KajianUmum = 'kajian-umum';
    case Mozaik = 'mozaik';

    public function label(): string
    {
        return match ($this) {
            self::KajianHadits => 'Kajian Hadits',
            self::KajianUmum => 'Kajian Umum',
            self::Mozaik => 'Mozaik',
        };
    }
}

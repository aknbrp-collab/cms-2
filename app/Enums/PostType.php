<?php

namespace App\Enums;

use App\Models\Site;

enum PostType: string
{
    case News = 'news';
    case Announcement = 'announcement';
    case Article = 'article';
    /** Articles by santri and alumni, on their own pages (module "rubrik"). */
    case Rubrik = 'rubrik';

    public function label(): string
    {
        return match ($this) {
            self::News => __('News'),
            self::Announcement => __('Announcement'),
            self::Article => __('Article'),
            self::Rubrik => __('Rubrik'),
        };
    }

    /**
     * Types a post of the site can have.
     *
     * @return list<self>
     */
    public static function forSite(?Site $site): array
    {
        return array_filter(
            self::cases(),
            fn (self $type) => $type !== self::Rubrik || ! $site || $site->hasModule('rubrik'),
        );
    }
}

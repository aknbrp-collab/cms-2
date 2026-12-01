<?php

namespace App\Enums;

/**
 * Kind of publication. "article" (SIAKAD contract 1.3) is an article written
 * in SIAKAD, shown in the website's Artikel section under its category; the
 * others are academic publications.
 */
enum PublicationType: string
{
    case Article = 'article';
    case Research = 'research';
    case JournalArticle = 'journal_article';
    case BahtsulMasail = 'bahtsul_masail';
    case Thesis = 'thesis';
    case Book = 'book';

    public function label(): string
    {
        return match ($this) {
            self::Article => __('Artikel'),
            self::Research => __('Artikel & Riset'),
            self::JournalArticle => __('Artikel Jurnal'),
            self::BahtsulMasail => __('Bahtsul Masail'),
            self::Thesis => __('Risalah & Skripsi'),
            self::Book => __('Buku & Tahqiq'),
        };
    }
}

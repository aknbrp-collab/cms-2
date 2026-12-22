<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The groups of data the Superadmin may delete on the Data page (after the
 * SIAKAD design). Each group names the tables it empties. Their SEO data and
 * uploaded files (spatie media records of their models) go with them.
 *
 * References between groups are "set null" or "cascade" in the database, so
 * no group needs another: posts lose their image when the media library is
 * emptied, gallery photos go with it. Tables in KEPT are never touched.
 */
final class DataGroups
{
    public const STAFF = 'staf';

    public const LOG = 'log';

    /**
     * group => tables it empties.
     *
     * @var array<string, list<string>>
     */
    public const TABLES = [
        'konten' => ['posts', 'categories', 'events', 'faqs', 'galleries', 'gallery_items', 'downloads'],
        'profil' => [
            'leaders', 'facilities', 'achievements', 'extracurriculars', 'education_units', 'education_unit_subjects',
            'programs', 'courses', 'lecturers', 'organizations', 'hero_slides',
        ],
        'publikasi' => ['publications', 'journals', 'legal_questions', 'siakad_articles'],
        'pendaftaran' => ['admission_periods', 'admission_requirements', 'admission_registrations', 'admission_documents', 'admission_messages'],
        'alumni' => ['alumni', 'testimonials'],
        'halaman' => ['pages', 'menus', 'menu_items'],
        'sosial' => ['social_accounts', 'social_posts', 'social_post_targets'],
        'media' => ['media_assets'],
        self::STAFF => [],
        self::LOG => ['notifications', 'integration_logs', 'failed_jobs', 'audit_logs'],
    ];

    /**
     * Never deleted: the Superadmin accounts, both sites with their settings
     * and branding, roles and permissions, application settings, and what
     * the framework needs to run. ("media" and "seo_meta" rows go with the
     * records they belong to.)
     *
     * @var list<string>
     */
    public const KEPT = [
        'users', 'sites', 'app_settings', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions',
        'migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'password_reset_tokens', 'passkeys',
        'media', 'seo_meta',
    ];

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'konten' => __('News & content'),
            'profil' => __('Profile & programs'),
            'publikasi' => __('Publications & Tanya Hukum'),
            'pendaftaran' => __('Admissions'),
            'alumni' => __('Alumni'),
            'halaman' => __('Pages & menus'),
            'sosial' => __('Social media'),
            'media' => __('Media library'),
            self::STAFF => __('Staff accounts'),
            self::LOG => __('Notifications & logs'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function descriptions(): array
    {
        return [
            'konten' => __('Posts, categories, agenda, FAQ, galleries, downloads.'),
            'profil' => __('Leaders, facilities, achievements, extracurriculars, education units, programs and courses, lecturers, organizations, homepage slides.'),
            'publikasi' => __('Publications, journals, Tanya Hukum questions, incoming SIAKAD articles.'),
            'pendaftaran' => __('Admission periods and requirements, registrations with their documents and WhatsApp messages.'),
            'alumni' => __('Alumni directory and testimonials.'),
            'halaman' => __('Pages and the menus of both sites.'),
            'sosial' => __('Connected social accounts and social posts.'),
            'media' => __('Every file in the media library. Content that used them loses its pictures.'),
            self::STAFF => __('Every account except Superadmins. What they wrote stays, without an author.'),
            self::LOG => __('Notifications, integration log, failed jobs and the audit log.'),
        ];
    }

    /**
     * The chosen groups, known ones only, in a steady order.
     *
     * @param  list<string>  $groups
     * @return list<string>
     */
    public static function normalize(array $groups): array
    {
        return array_values(array_intersect(array_keys(self::TABLES), $groups));
    }

    /**
     * @param  list<string>  $groups
     * @return list<string>
     */
    public static function tables(array $groups): array
    {
        $tables = [];

        foreach (self::normalize($groups) as $group) {
            $tables = [...$tables, ...self::TABLES[$group]];
        }

        return array_values(array_unique($tables));
    }

    /**
     * Morph aliases of the models stored in these tables (for their SEO data
     * and files).
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    public static function morphAliases(array $tables): array
    {
        $aliases = [];

        foreach (Relation::morphMap() as $alias => $class) {
            if (in_array((new $class)->getTable(), $tables, true)) {
                $aliases[] = (string) $alias;
            }
        }

        return $aliases;
    }

    /**
     * Ids of the accounts the staff group deletes: everyone without the
     * Superadmin role.
     *
     * @return Collection<int, string>
     */
    public static function staffIds(): Collection
    {
        /** @var Collection<int, string> */
        return User::query()
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', Role::Superadmin->value))
            ->pluck('id');
    }

    /**
     * Rows per group.
     *
     * @return array<string, int>
     */
    public static function counts(): array
    {
        $counts = [];

        foreach (self::TABLES as $group => $tables) {
            $counts[$group] = $group === self::STAFF
                ? self::staffIds()->count()
                : array_sum(array_map(fn (string $table) => DB::table($table)->count(), $tables));
        }

        return $counts;
    }
}

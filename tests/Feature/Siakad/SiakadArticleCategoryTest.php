<?php

use App\Enums\ArticleCategory;
use App\Enums\PublicationType;
use App\Enums\Role;
use App\Enums\SiteKey;
use App\Models\Publication;
use App\Models\SiakadArticle;
use App\Siakad\ArticleInbox;
use Livewire\Livewire;

/*
 * Behaviour added in version 1.3 of docs/siakad-api-spec.md: articles written
 * in SIAKAD (type "article") with a category.
 * Uses siakadCall() and articlePayload() from tests/Pest.php.
 */

beforeEach(function () {
    seedCms();
    config(['siakad.webhook_secret' => 'test-secret', 'siakad.site' => 'mahad']);
});

function categoryArticle(array $overrides = []): array
{
    return articlePayload(['id' => 'ART-7', 'type' => 'article', 'category' => 'kajian-hadits', 'title' => 'Sanad dan Matan', ...$overrides]);
}

test('an article needs a known category, which approval copies and the public url uses', function () {
    siakadCall('POST', route('webhooks.siakad.articles'), categoryArticle(['category' => null]))
        ->assertUnprocessable()->assertJsonValidationErrors('category');
    siakadCall('POST', route('webhooks.siakad.articles'), categoryArticle(['category' => 'fiqh']))
        ->assertUnprocessable()->assertJsonValidationErrors('category');

    siakadCall('POST', route('webhooks.siakad.articles'), categoryArticle())->assertCreated();

    $article = SiakadArticle::query()->sole();
    expect($article->type)->toBe(PublicationType::Article)
        ->and($article->category)->toBe(ArticleCategory::KajianHadits);

    $publication = app(ArticleInbox::class)->approve($article, cmsUser(Role::ManagingEditor));
    expect($publication->category)->toBe(ArticleCategory::KajianHadits)
        ->and($publication->publicPath())->toBe('artikel/kajian-hadits/'.$publication->slug);

    siakadCall('GET', route('webhooks.siakad.articles.show', 'ART-7'))
        ->assertOk()->assertJson(['public_url' => 'http://mahad.test/artikel/kajian-hadits/'.$publication->slug]);

    // A new category from SIAKAD waits for review like any change, then moves the article.
    siakadCall('POST', route('webhooks.siakad.articles'), categoryArticle(['category' => 'mozaik']))->assertOk();
    app(ArticleInbox::class)->approve($article->refresh(), cmsUser(Role::ManagingEditor));
    expect($publication->refresh()->category)->toBe(ArticleCategory::Mozaik);
});

test('the category is ignored for other types', function () {
    siakadCall('POST', route('webhooks.siakad.articles'), articlePayload(['category' => 'tidak-dikenal']))->assertCreated();

    expect(SiakadArticle::query()->sole()->category)->toBeNull();
});

test('the inbox shows and filters by category', function () {
    $this->actingAs(cmsUser(Role::Superadmin));
    siakadCall('POST', route('webhooks.siakad.articles'), categoryArticle())->assertCreated();
    siakadCall('POST', route('webhooks.siakad.articles'), categoryArticle(['id' => 'ART-8', 'category' => 'mozaik', 'title' => 'Catatan dari Pesantren']))->assertCreated();

    Livewire::test('pages::admin.siakad-articles.index')
        ->assertSee(['Kajian Hadits', 'Mozaik'])
        ->set('category', 'mozaik')
        ->assertSee('Catatan dari Pesantren')
        ->assertDontSee('Sanad dan Matan');
});

test('articles are read-only in the publications editor and cannot be made by hand', function () {
    siakadCall('POST', route('webhooks.siakad.articles'), categoryArticle())->assertCreated();
    $publication = app(ArticleInbox::class)->approve(SiakadArticle::query()->sole(), cmsUser(Role::ManagingEditor));

    $this->actingAs(cmsUser(Role::Superadmin));
    onSite(SiteKey::Mahad);

    Livewire::test('pages::admin.publications.edit', ['publication' => $publication])
        ->assertSee(['can only be changed there', 'Kajian Hadits'])
        ->assertSet('canEdit', false)
        ->set('title', 'Diubah')
        ->call('save')
        ->assertForbidden();
    expect($publication->refresh()->title)->toBe('Sanad dan Matan');

    Livewire::test('pages::admin.publications.index')->assertSee(['Sanad dan Matan', 'Kajian Hadits']);

    Livewire::test('pages::admin.publications.edit')
        ->assertDontSeeHtml('value="article"')
        ->set('type', 'article')
        ->set('title', 'Buatan tangan')
        ->set('authors', 'Penulis')
        ->call('save')
        ->assertHasErrors('type');
    expect(Publication::query()->withoutGlobalScopes()->where('title', 'Buatan tangan')->exists())->toBeFalse();
});

test('the simulator sends an article with a category', function () {
    $this->artisan('siakad:simulate', ['action' => 'article', '--id' => 'ART-SIM', '--type' => 'article', '--category' => 'mozaik'])->assertSuccessful();

    expect(SiakadArticle::query()->sole()->category)->toBe(ArticleCategory::Mozaik);
});

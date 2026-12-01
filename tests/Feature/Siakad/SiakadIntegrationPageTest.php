<?php

use App\Enums\Role;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\IntegrationLog;
use App\Siakad\FakeSiakadClient;
use App\Siakad\HttpSiakadClient;
use App\Siakad\SiakadClient;
use App\Siakad\SiakadSettings;
use App\Siakad\Signature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    seedCms();
    config(['siakad.driver' => 'fake', 'siakad.base_url' => '', 'siakad.api_key' => null, 'siakad.webhook_secret' => null]);
});

function saveSiakad(array $values): Testable
{
    $component = Livewire::test('pages::admin.siakad-integration');
    foreach ($values as $property => $value) {
        $component->set($property, $value);
    }

    return $component->call('save');
}

test('the connection is saved, secrets encrypted and never shown again, and applied to the config', function () {
    $this->actingAs(cmsUser(Role::Superadmin));

    $component = Livewire::test('pages::admin.siakad-integration')
        ->assertSee(['Connection', 'Off: questions are not sent to SIAKAD', 'Queue worker', 'CMS_WEBHOOK_URL=http://admin.pondok.test/api/webhooks/siakad'])
        ->call('generate', 'webhookSecret')
        ->assertSee('Copy the new values into SIAKAD');
    $secret = $component->get('webhookSecret');
    expect($secret)->toHaveLength(64);

    $component
        ->set('enabled', true)
        ->set('baseUrl', 'https://siamad.madutragung.my.id/api/cms/')
        ->set('apiKey', 'kunci-api-siakad-1234567890')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('apiKey', '')
        ->assertSet('webhookSecret', '')
        ->assertDontSee('kunci-api-siakad-1234567890')
        ->assertDontSee($secret)
        ->assertSee('Saved. Type or generate a new one to replace it.');

    expect(AppSetting::read('siakad.api_key'))->not->toBe('kunci-api-siakad-1234567890')
        ->and(AppSetting::readSecret('siakad.api_key'))->toBe('kunci-api-siakad-1234567890')
        ->and(config('siakad.driver'))->toBe('http')
        ->and(config('siakad.base_url'))->toBe('https://siamad.madutragung.my.id/api/cms')
        ->and(config('siakad.webhook_secret'))->toBe($secret)
        ->and(app(SiakadClient::class))->toBeInstanceOf(HttpSiakadClient::class)
        ->and(json_encode(AuditLog::query()->where('event', 'siakad.settings_updated')->sole()->meta))
        ->not->toContain('kunci-api')->not->toContain($secret);

    // Saving again without new values keeps the secrets; switching off goes back to the simulation.
    saveSiakad(['enabled' => false])->assertHasNoErrors();
    expect(config('siakad.api_key'))->toBe('kunci-api-siakad-1234567890')
        ->and(app(SiakadClient::class))->toBeInstanceOf(FakeSiakadClient::class);

    // Settings survive a fresh boot (applied from the database).
    config(['siakad.webhook_secret' => null]);
    SiakadSettings::apply();
    expect(config('siakad.webhook_secret'))->toBe($secret);
});

test('switching on needs the address, the key and a long enough secret', function () {
    $this->actingAs(cmsUser(Role::Superadmin));

    saveSiakad(['enabled' => true])->assertHasErrors(['baseUrl']);
    saveSiakad(['enabled' => true, 'baseUrl' => 'https://siakad.example.test/api/cms'])->assertHasErrors(['apiKey']);
    saveSiakad(['enabled' => true, 'baseUrl' => 'https://siakad.example.test/api/cms', 'apiKey' => 'kunci-api-siakad-1234567890', 'webhookSecret' => 'pendek'])
        ->assertHasErrors(['webhookSecret']);

    expect(AppSetting::read('siakad.enabled'))->toBeNull();
});

test('incoming SIAKAD calls are checked with the saved secret', function () {
    $this->actingAs(cmsUser(Role::Superadmin));
    $secret = str_repeat('a1', 20);
    saveSiakad(['webhookSecret' => $secret])->assertHasNoErrors();

    siakadCall('GET', 'http://admin.pondok.test/api/webhooks/siakad/articles/TIDAK-ADA', secret: $secret)->assertNotFound();
    siakadCall('GET', 'http://admin.pondok.test/api/webhooks/siakad/articles/TIDAK-ADA', secret: 'salah')->assertUnauthorized();
});

test('the connection test explains each answer from SIAKAD', function (int|string $answer, bool $ok, string $message) {
    config(['siakad.base_url' => 'https://siakad.example.test/api/cms', 'siakad.api_key' => 'kunci', 'siakad.webhook_secret' => str_repeat('s', 40)]);
    Http::fake(['siakad.example.test/*' => $answer === 'offline'
        ? fn () => throw new ConnectionException('Could not resolve host')
        : Http::response(is_int($answer) && $answer === 401 ? ['message' => $message === 'API key' ? 'Invalid API key.' : 'Invalid signature.'] : ['message' => 'x'], (int) $answer)]);

    $result = SiakadSettings::testConnection();

    expect($result['ok'])->toBe($ok)->and($result['message'])->toContain($message === 'API key' ? 'refused the API key' : $message);
    expect(IntegrationLog::query()->where('action', 'connection_test')->sole()->status)->toBe($ok ? 'success' : 'failed');
    if ($answer !== 'offline') {
        Http::assertSent(fn (Request $request) => $request->url() === 'https://siakad.example.test/api/cms/legal-questions'
            && $request->body() === '{}'
            && $request->header('Authorization') === ['Bearer kunci']
            && Signature::verify('{}', $request->header(Signature::TIMESTAMP_HEADER)[0], $request->header(Signature::SIGNATURE_HEADER)[0], str_repeat('s', 40), 300));
    }
})->with([
    'connected' => [422, true, 'Connected'],
    'wrong key' => [401, false, 'API key'],
    'wrong secret' => ['401', false, 'refused the signature'],
    'not set up' => [403, false, 'not set up there'],
    'wrong address' => [404, false, 'Not found (404)'],
    'unreachable' => ['offline', false, 'could not be reached'],
]);

test('only superadmins manage the integration', function () {
    $this->actingAs(cmsUser(Role::ManagingEditor));
    Livewire::test('pages::admin.siakad-integration')->assertForbidden();
    $this->get(route('admin.siakad-integration'))->assertForbidden();
});

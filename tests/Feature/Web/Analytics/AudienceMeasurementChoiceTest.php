<?php

declare(strict_types=1);

use App\Models\User;
use Falcon\Analytics\Enums\MeasureState;
use Falcon\Analytics\Facades\Analytics;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

/*
 | Mesure d'audience sans bandeau (decision de Micha du 24/11/2026) : un navigateur est reconnu d'une visite a
 | l'autre d'office, et chacun peut refuser d'etre compte depuis la politique de confidentialite. Depuis Falcon
 | Analytics 1.0.0, le geste est celui du paquet (route analytics.web.choice), qui garde le refus dans le cookie
 | que le site posait lui-meme auparavant (decision de Micha du 04/12/2026) : les refus deja donnes restent valables.
 */

uses(RefreshDatabase::class);

const REFUSAL_COOKIE = 'festilaw_no_measurement';

/**
 * Ce que la page donne au collecteur, lu dans la page rendue · null quand elle ne pose pas le collecteur.
 *
 * @return array<string, mixed>|null
 */
function collectorConfiguration(string $page): ?array
{
    if (preg_match('/window\.__falconAnalytics=(\{.*?\});<\/script>/s', $page, $match) !== 1) {
        return null;
    }

    return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
}

it('recognises a browser from one visit to the next without asking for consent', function () {
    $page = get('/')->assertOk()->getContent();

    expect(Analytics::state())->toBe(MeasureState::Measured)
        ->and(Analytics::state()->isDurable())->toBeTrue()
        ->and(collectorConfiguration($page))->toHaveKeys(['endpoint', 'renewal', 'choice']);
});

it('lets a visitor refuse the measurement from the privacy policy, in the language of the page', function () {
    get('/fr/privacy-policy')->assertOk()
        ->assertSee('Vos visites sont comptées dans la mesure d\'audience.')
        ->assertSee('data-measurement-state="measured"', false)
        ->assertSee('action="'.route('analytics.web.choice').'"', false)
        ->assertSee('name="return" value="/fr/privacy-policy#audience-measurement"', false)
        ->assertSee('name="choice" value="refuse"', false)
        ->assertSee('data-track-label="Mesure d&#039;audience, ne plus compter"', false);

    // Le retour suit l'adresse que porte le formulaire, jamais l'adresse precedente que le visiteur peut fausser.
    post(route('analytics.web.choice'), ['choice' => 'refuse', 'return' => '/fr/privacy-policy#audience-measurement'], ['Referer' => 'https://example.org/ailleurs'])
        ->assertRedirect(localized_route('privacy-policy', [], 'fr').'#audience-measurement')
        ->assertPlainCookie(REFUSAL_COOKIE, '1')
        ->assertCookieExpired('fa_vid');
});

it('stops measuring a browser that refused, a refusal given before the package took the choice over included, until it resumes', function () {
    // Le cookie tel que le site le posait avant Falcon Analytics 1.0.0 : en clair, valeur « 1 ».
    $this->withUnencryptedCookie(REFUSAL_COOKIE, '1');

    $page = get('/')->assertOk()->getContent();

    // Le collecteur est la, pour effacer ce que le navigateur gardait, mais il n'a de quoi rien envoyer.
    expect($page)->toContain('vendor/falcon/analytics/analytics.js')
        ->and(array_keys(collectorConfiguration($page) ?? []))->toBe(['choice'])
        ->and(Analytics::state())->toBe(MeasureState::Refused)
        ->and(Analytics::currentSession())->toBeNull();

    get('/es/privacy-policy')->assertOk()
        ->assertSee('Sus visitas ya no se cuentan en la medición de audiencia.')
        ->assertSee('data-measurement-state="refused"', false)
        ->assertSee('name="choice" value="resume"', false);

    post(route('analytics.web.choice'), ['choice' => 'resume', 'return' => '/es/privacy-policy#audience-measurement'])
        ->assertRedirect(localized_route('privacy-policy', [], 'es').'#audience-measurement')
        ->assertCookieExpired(REFUSAL_COOKIE);
});

it('keeps measuring a visitor who said nothing, and never a signed-in back-office account', function () {
    expect(get('/')->assertOk()->getContent())->toContain('vendor/falcon/analytics/analytics.js')
        ->and(Analytics::isExcluded())->toBeFalse();

    actingAs(User::factory()->create());

    expect(Analytics::isExcluded())->toBeTrue()
        ->and(get('/')->assertOk()->getContent())->not->toContain('vendor/falcon/analytics/analytics.js');
});

it('refuses an unknown choice without touching the cookies', function () {
    post(route('analytics.web.choice'), ['choice' => 'maybe', 'return' => '/fr/privacy-policy#audience-measurement'])
        ->assertRedirect(localized_route('privacy-policy', [], 'fr').'#audience-measurement')
        ->assertSessionHasErrors('choice')
        ->assertCookieMissing(REFUSAL_COOKIE);
});

it('never sends the visitor to another site, whatever the form says', function () {
    post(route('analytics.web.choice'), ['choice' => 'refuse', 'return' => '//example.org/ailleurs'])
        ->assertRedirect('/')
        ->assertPlainCookie(REFUSAL_COOKIE, '1');
});

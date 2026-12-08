<?php

use App\Data\Blog\Generation\GenerationStepResult;
use App\Enums\Blog\Generation\BlogGenerationStatus;
use App\Models\BlogGeneration;
use App\Services\Blog\Generation\BlogGenerationWorkerRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Tests\Support\FakeGenerationPipeline;
use Tests\Support\UnavailableTable;

/*
 | Worker des generations : la commande relancee chaque minute (sa propre ligne de cron en production, le
 | planificateur en local). Elle reste a l'ecoute (une verification toutes les 2 secondes), traite ce qui
 | arrive, et s'arrete quand un worker plus recent a pris le relais ou qu'aucune releve ne vient. Les attentes sont simulees et font avancer l'horloge du
 | test (reglages de config/blog.php : 2 s, releve verifiee toutes les 10 s, 90 s a vide au plus, generation
 | rendue entre deux etapes apres 60 s de vie).
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    Http::preventStrayRequests();
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    FakeGenerationPipeline::bind();
});

it('processes a waiting generation in a single pass', function () {
    $generation = BlogGeneration::factory()->create();

    $this->artisan('festilaw:blog-generation-worker', ['--once' => true])
        ->expectsOutputToContain('1 working pass(es), 0 failed pass(es)')
        ->assertSuccessful();

    expect($generation->refresh()->status)->toBe(BlogGenerationStatus::Completed)
        ->and(app(BlogGenerationWorkerRegistry::class)->lastStartedAt())->not->toBeNull();
    Sleep::assertNeverSlept();
});

it('leaves no trace when there is nothing to do', function () {
    $this->artisan('festilaw:blog-generation-worker', ['--once' => true])
        ->doesntExpectOutputToContain('Blog generation worker')
        ->assertSuccessful();
});

it('keeps listening, then stops by itself when no newer worker takes over', function () {
    $this->artisan('festilaw:blog-generation-worker')->assertSuccessful();

    // 90 secondes a vide, une verification toutes les 2 secondes.
    Sleep::assertSleptTimes(45);
});

it('stops as soon as a newer worker has taken over', function () {
    $registry = app(BlogGenerationWorkerRegistry::class);
    $sleeps = 0;
    Sleep::whenFakingSleep(function () use ($registry, &$sleeps): void {
        if (++$sleeps === 3) {
            $registry->register('newer-worker');
        }
    });

    $this->artisan('festilaw:blog-generation-worker')->assertSuccessful();

    // Le nouveau worker s'inscrit a la 6e seconde ; l'ancien le voit a sa verification suivante (10e seconde).
    Sleep::assertSleptTimes(5);
    expect($registry->isCurrent('newer-worker'))->toBeTrue();
});

it('picks up a generation requested while it is listening', function () {
    $sleeps = 0;
    Sleep::whenFakingSleep(function () use (&$sleeps): void {
        if (++$sleeps === 2) {
            BlogGeneration::factory()->create();
        }
    });

    $this->artisan('festilaw:blog-generation-worker')
        ->expectsOutputToContain('1 working pass(es)')
        ->assertSuccessful();

    expect(BlogGeneration::query()->sole()->status)->toBe(BlogGenerationStatus::Completed);
    // 2 attentes avant la demande, puis 90 secondes a vide apres l'avoir traitee.
    Sleep::assertSleptTimes(47);
});

it('does not start anything while the site is in maintenance', function () {
    $generation = BlogGeneration::factory()->create();
    $maintenance = Mockery::mock(MaintenanceMode::class);
    $maintenance->shouldReceive('active')->andReturn(true);
    $this->app->instance(MaintenanceMode::class, $maintenance);

    $this->artisan('festilaw:blog-generation-worker')->assertSuccessful();

    expect($generation->refresh()->status)->toBe(BlogGenerationStatus::Queued);
    Sleep::assertNeverSlept();
});

it('reports a failing pass instead of dying, and says so with its exit code', function () {
    Log::spy();

    // Panne simulee : les requetes sur la table des generations echouent (Tests\Support\UnavailableTable).
    UnavailableTable::make('blog_generations');

    $this->artisan('festilaw:blog-generation-worker', ['--once' => true])
        ->expectsOutputToContain('0 working pass(es), 1 failed pass(es)')
        ->assertFailed();

    Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'Blog generation worker pass failed'));

    UnavailableTable::restore();
});

it('reports a worker that cannot register at start instead of dying, and takes nothing', function () {
    // Maintenance de la base chez Hostinger le 07/12 : l'inscription du worker echouait hors de son filet, et
    // l'erreur sortait de la commande telle quelle.
    $generation = BlogGeneration::factory()->create();
    Log::spy();
    UnavailableTable::make('settings');

    $this->artisan('festilaw:blog-generation-worker')
        ->expectsOutputToContain('Blog generation worker could not start')
        ->assertFailed();

    Log::shouldHaveReceived('error')->once()->with('Blog generation worker could not start; the next worker will try again.', Mockery::any());
    UnavailableTable::restore();
    expect($generation->refresh()->status)->toBe(BlogGenerationStatus::Queued);
    Sleep::assertNeverSlept();
});

it('hands a long generation over to the next worker instead of living on', function () {
    $generation = BlogGeneration::factory()->create();
    $registry = app(BlogGenerationWorkerRegistry::class);
    FakeGenerationPipeline::bind()->on('topic', function () use ($registry): GenerationStepResult {
        // L'etape dure plus que la vie prevue du worker, et le worker de la minute suivante s'est inscrit.
        $this->travel(70)->seconds();
        $registry->register('next-worker');

        return GenerationStepResult::continue();
    });

    $this->artisan('festilaw:blog-generation-worker')
        ->expectsOutputToContain('1 working pass(es)')
        ->assertSuccessful();

    expect($generation->refresh()->status)->toBe(BlogGenerationStatus::Running)
        ->and($generation->lock_owner)->toBeNull()
        ->and($generation->locked_until)->toBeNull()
        ->and($generation->steps->pluck('step')->all())->toBe(['topic']);
    Sleep::assertNeverSlept();

    // Le worker suivant reprend a l'etape d'apres, sans refaire la premiere, et termine.
    $pipeline = FakeGenerationPipeline::bind();
    $this->artisan('festilaw:blog-generation-worker', ['--once' => true])->assertSuccessful();

    expect($generation->refresh()->status)->toBe(BlogGenerationStatus::Completed)
        ->and($pipeline->calls('topic'))->toBe(0)
        ->and($pipeline->calls('writing'))->toBe(1);
});

it('goes on by itself, one step at a time, when no newer worker shows up', function () {
    $generation = BlogGeneration::factory()->create();
    $pipeline = FakeGenerationPipeline::bind()->on('topic', function (): GenerationStepResult {
        $this->travel(70)->seconds();

        return GenerationStepResult::continue();
    });

    $this->artisan('festilaw:blog-generation-worker')
        ->expectsOutputToContain('3 working pass(es)')
        ->assertSuccessful();

    expect($generation->refresh()->status)->toBe(BlogGenerationStatus::Completed)
        ->and($pipeline->calls('topic'))->toBe(1)
        ->and($pipeline->calls('writing'))->toBe(1)
        ->and($pipeline->calls('assembly'))->toBe(1);
});

it('leaves the worker to its own cron line in production, runs it every minute in the background locally, and checks the batch every hour', function () {
    // Recette du CDC (point P1) : sans ces inscriptions, rien ne genere. Constat du 27/11 en production : Hostinger
    // attend aussi un worker lance en arriere-plan avant de relancer le cron, qui ne passait qu'une minute sur deux.
    // En production, le worker a donc sa propre ligne de cron, et le planificateur ne le lance plus.
    $events = collect(app(Schedule::class)->events());
    $worker = $events->first(fn ($event): bool => str_contains((string) $event->command, 'festilaw:blog-generation-worker'));
    $batch = $events->first(fn ($event): bool => str_contains((string) $event->command, 'festilaw:blog-generation-schedule'));

    expect($worker?->expression)->toBe('* * * * *')
        ->and($worker?->runInBackground)->toBeTrue()
        ->and($worker?->runsInEnvironment('local'))->toBeTrue()
        ->and($worker?->runsInEnvironment('production'))->toBeFalse()
        ->and($batch?->expression)->toBe('0 * * * *')
        ->and($batch?->runsInEnvironment('production'))->toBeTrue();
});

it('lets the scheduled tasks lock themselves for a bounded time, so a killed run never blocks them for a day', function () {
    // jobs-queues.md : le verrou de withoutOverlapping() expire par defaut au bout de 24 heures.
    $locked = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => $event->withoutOverlapping && str_contains((string) $event->command, 'festilaw:'));

    expect($locked)->not->toBeEmpty()
        ->and($locked->every(fn ($event): bool => $event->expiresAt <= 60))->toBeTrue();
});

it('stops a worker after a failed pass, leaving the next minute to the next worker', function () {
    // Controle du 20/11 : une panne qui dure ecrivait une trace complete toutes les deux secondes. Sans --once, le
    // worker continuerait jusqu'a son inactivite ; il s'arrete au premier passage en echec.
    Log::spy();
    UnavailableTable::make('blog_generations');

    $this->artisan('festilaw:blog-generation-worker')
        ->expectsOutputToContain('0 working pass(es), 1 failed pass(es)')
        ->assertFailed();

    Log::shouldHaveReceived('error')->once()->with('Blog generation worker pass failed; the generation will be retried.', Mockery::any());
    UnavailableTable::restore();
});

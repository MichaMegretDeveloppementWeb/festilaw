<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Support\UnavailableTable;

abstract class TestCase extends BaseTestCase
{
    /**
     * Audit du 23/11 : aucun test n'appelle un vrai service par megarde (un appel oublie echoue au lieu de partir),
     * et aucun n'ecrit dans les journaux du poste, ni par le canal par defaut ni par les canaux nommes.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config(['logging.default' => 'null']);

        foreach (['payments', 'signature', 'analytics'] as $channel) {
            config(["logging.channels.{$channel}" => config('logging.channels.null')]);
        }
    }

    /** Une table rendue indisponible par un test ne l'est plus pour le suivant, meme si le test a echoue avant. */
    protected function tearDown(): void
    {
        UnavailableTable::restore();

        parent::tearDown();
    }

    /**
     * Avant que RefreshDatabase ne vide et ne remigre la base (suite sous MySQL depuis le 04/12/2026) : seule une
     * base de test est acceptee, festilaw_test ou celle d'un processus parallele (festilaw_test_test_1...). Une
     * erreur de configuration viderait sinon la base de developpement. Le controle vit ici et non dans
     * beforeRefreshingDatabase(), que le trait RefreshDatabase redefinit, vide, dans chaque classe de test.
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits()
    {
        $uses = $this->traitsUsedByTest ?? class_uses_recursive(static::class);

        if (isset($uses[RefreshDatabase::class])) {
            $this->refuseADatabaseThatIsNotForTests();
        }

        return parent::setUpTraits();
    }

    private function refuseADatabaseThatIsNotForTests(): void
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');

        if (preg_match('/_test(_test_\d+)?\z/', $database) !== 1) {
            throw new RuntimeException("Refusing to run the tests on the database [{$database}]: its name must end in _test.");
        }
    }
}

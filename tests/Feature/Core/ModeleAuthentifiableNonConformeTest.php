<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Modules\Core\Exceptions\ModeleAuthentifiableNonConforme;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\OrigineContact;
use Tests\Support\UtilisateurFictif;
use Tests\TestCase;

/**
 * ARCHI-L1-ADDENDUM, ADR-L1-13 point (5) —
 * conventions.strategie_tests.test_du_modele_non_conforme : « le modele
 * authentifie ne portant pas ExposeFilialesAutorisees : zero ligne rendue
 * sur une table peuplee, exception dediee levee, ligne de log critical
 * presente ». Remplace la mesure d'audit QA (storage/app/qa-l1/POINT-E.txt,
 * 0 ligne sur 7 presentes en base) par un test PERMANENT.
 *
 * ADR-L1-13 REQUALIFIE ADR-L1-01 : l'impossibilite de coexistence d'un
 * modele authentifiable non conforme n'est pas structurelle, elle est
 * CONVENTIONNELLE — d'ou le garde restaure dans
 * Modules\Core\Models\Scopes\FiltragePerimetreFiliale, dont ce test prouve
 * le mode d'echec FERME (jamais un tableau vide rendu en silence).
 */
class ModeleAuthentifiableNonConformeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Auth::logout();

        parent::tearDown();
    }

    public function test_le_scope_ferme_le_systeme_et_journalise_en_critique(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filiale, 'filiale')->count(7)->create();

        Log::shouldReceive('critical')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'RGL0-05'));

        Auth::login(new UtilisateurFictif);

        $this->expectException(ModeleAuthentifiableNonConforme::class);

        OrigineContact::query()->count();
    }

    public function test_lexception_rend_bien_500_avec_lenveloppe_et_le_code_rgl0_05(): void
    {
        Log::shouldReceive('critical')->once();

        $exception = new ModeleAuthentifiableNonConforme(UtilisateurFictif::class);

        $reponse = $exception->render(request());

        $this->assertSame(500, $reponse->getStatusCode());
        $this->assertSame('RGL0-05', $reponse->getData(true)['code']);
        $this->assertArrayHasKey('message', $reponse->getData(true));
    }
}

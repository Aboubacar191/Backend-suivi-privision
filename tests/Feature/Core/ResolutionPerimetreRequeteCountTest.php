<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * ARCHI-L1 § seuils_qualite.requetes_max_resolution_perimetre = 1,
 * ADR-L1-03.tenue_de_CA_15 — la resolution du perimetre doit couter
 * EXACTEMENT une requete par requete HTTP, quelle que soit la taille de la
 * page. C'est le garde-fou qui interdit a la fois le N+1 et la tentation de
 * mettre le perimetre en cache.
 *
 * Chaque mesure utilise une INSTANCE FRAICHE d'Utilisateur (Auth::login()
 * sur un modele rechargeant depuis la base), pour simuler fidelement deux
 * requetes HTTP INDEPENDANTES : reutiliser la meme instance memoiserait le
 * perimetre entre les deux mesures et fausserait la comparaison.
 */
class ResolutionPerimetreRequeteCountTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    public function test_le_nombre_de_requetes_est_identique_a_par_page_1_et_100(): void
    {
        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        OrigineContact::factory()->for($filialeA, 'filiale')->count(60)->create();
        OrigineContact::factory()->for($filialeB, 'filiale')->count(60)->create();

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        $admin = Utilisateur::factory()->compteGroupe()->create();

        foreach ([$filialeA, $filialeB] as $filiale) {
            PerimetreSupervision::query()->create([
                'utilisateur_id' => $dirigeant->getKey(),
                'filiale_id' => $filiale->getKey(),
                'attribue_par' => $admin->getKey(),
                'attribue_at' => now(),
            ]);
        }

        $requetesPage1 = $this->compterRequetesPourPage($dirigeant->getKey(), 1);
        $requetesPage100 = $this->compterRequetesPourPage($dirigeant->getKey(), 100);

        $this->assertSame(
            $requetesPage1,
            $requetesPage100,
            'Le nombre de requetes SQL pour resoudre le perimetre et lister la page ne doit pas varier avec la taille de la page (N+1 ou re-resolution).'
        );
    }

    // La memoisation d'instance (ADR-L1-03) : au-dela du PREMIER appel
    // (qui charge les roles ET lit core_perimetre_supervision), aucun appel
    // supplementaire a filialesAutorisees() sur la MEME instance n'ajoute de
    // requete — c'est precisement ce qui rend CA-15 vrai par construction.
    public function test_les_appels_suivants_najoutent_aucune_requete(): void
    {
        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        $admin = Utilisateur::factory()->compteGroupe()->create();

        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filiale->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        // Premier appel : charge la relation "roles" ET lit
        // core_perimetre_supervision — deux requetes distinctes, hors du
        // perimetre de cette assertion (elle porte sur la MEMOISATION, pas
        // sur le cout du tout premier appel).
        $dirigeant->filialesAutorisees();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $dirigeant->filialesAutorisees();
        $dirigeant->filialesAutorisees();

        $this->assertCount(0, DB::getQueryLog());

        DB::disableQueryLog();
    }

    private function compterRequetesPourPage(int $utilisateurId, int $parPage): int
    {
        // Instance FRAICHE : simule une nouvelle requete HTTP (ADR-L1-03,
        // memoisation par requete — jamais entre deux requetes).
        $utilisateur = Utilisateur::query()->findOrFail($utilisateurId);
        Auth::login($utilisateur);

        DB::flushQueryLog();
        DB::enableQueryLog();

        OrigineContact::query()->paginate($parPage);

        $nombre = count(DB::getQueryLog());

        DB::disableQueryLog();
        Auth::logout();

        return $nombre;
    }
}

<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * D1 (audit du 2026-12-06, architecture rôles partagés) — "devis émis" était
 * calculé dans TROIS endroits distincts de Modules\Suivi\Services\
 * TableauDeBord (ficheCommerciale(), equipe(), classementCommerciaux()),
 * avec une fenêtre temporelle INCOHÉRENTE : ficheCommerciale() figeait 30
 * jours glissants sans paramètre, equipe()/classementCommerciaux()
 * acceptaient déjà une fenêtre libre explicite. La logique SQL sous-jacente
 * (date_emission non nulle, bornée par du/au) était déjà identique dans les
 * trois — seule la fenêtre divergeait.
 *
 * CE TEST (finding 6.1 de l'audit) : pour UN MÊME commercial et UNE MÊME
 * fenêtre explicite du/au, les trois endpoints doivent rendre EXACTEMENT la
 * même valeur de devis_emis. Avant le correctif de ficheCommerciale()
 * (ajout du paramètre $filtres optionnel), ce test échouait — c'était le
 * signal de succès recherché par l'audit.
 */
class DevisEmisReconciliationTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private function requeteAvec(Utilisateur $utilisateur): static
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$utilisateur->createToken('api')->plainTextToken);
    }

    public function test_devis_emis_est_identique_entre_fiche_equipe_et_classement_commerciaux_pour_le_meme_commercial_et_la_meme_fenetre(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filialeA->getKey(), 'module' => 'suivi', 'actif' => true]);

        $this->creeLesRoles();

        $equipe = Equipe::factory()->for($filialeA, 'filiale')->create();

        $responsable = Utilisateur::factory()->for($filialeA, 'filiale')->create(['equipe_id' => $equipe->getKey()]);
        $responsable->assignRole('responsable_commercial');

        $alice = Utilisateur::factory()->for($filialeA, 'filiale')->create(['equipe_id' => $equipe->getKey()]);
        $alice->assignRole('commercial');

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $tiers = Tiers::factory()->for($filialeA, 'filiale')->create();
        $piste = Piste::factory()->for($filialeA, 'filiale')->for($tiers, 'tiers')->for($alice, 'porteur')->create();

        $du = '2026-11-01';
        $au = '2026-11-30';

        // DANS la fenetre : doivent compter.
        Devis::factory()->for($filialeA, 'filiale')->for($piste, 'piste')->create([
            'statut' => 'emis', 'total_ht' => 1_200_000, 'date_emission' => '2026-11-05',
        ]);
        Devis::factory()->for($filialeA, 'filiale')->for($piste, 'piste')->create([
            'statut' => 'accepte', 'total_ht' => 800_000, 'date_emission' => '2026-11-20', 'date_acceptation' => '2026-11-25',
        ]);

        // HORS fenetre (avant/apres) : ne doivent PAS compter — c'est ce qui
        // prouve que les trois endpoints appliquent bien la MEME fenetre
        // explicite, pas seulement « aucun filtre ».
        Devis::factory()->for($filialeA, 'filiale')->for($piste, 'piste')->create([
            'statut' => 'emis', 'total_ht' => 500_000, 'date_emission' => '2026-10-15',
        ]);
        Devis::factory()->for($filialeA, 'filiale')->for($piste, 'piste')->create([
            'statut' => 'emis', 'total_ht' => 300_000, 'date_emission' => '2026-12-05',
        ]);

        $attendu = ['nombre' => 2, 'montant_total_ht' => 2_000_000];

        // 1. Fiche commerciale — responsable_commercial consulte un membre
        // de son equipe (voirCommercial), avec la fenetre explicite.
        $reponseFiche = $this->requeteAvec($responsable)->getJson(
            '/api/v1/suivi/tableaux-de-bord/commercial/fiche?commercial_id='.$alice->getKey()."&du={$du}&au={$au}"
        );
        $reponseFiche->assertOk();
        $this->assertSame($attendu, $reponseFiche->json('devis_emis'), 'ficheCommerciale() diverge de la fenetre explicite demandee.');

        // 2. Equipe — meme responsable, meme fenetre, ventilation par membre.
        $reponseEquipe = $this->requeteAvec($responsable)->getJson(
            "/api/v1/suivi/tableaux-de-bord/equipe?du={$du}&au={$au}"
        );
        $reponseEquipe->assertOk();
        $ligneAliceEquipe = collect($reponseEquipe->json('activites_par_commercial'))
            ->firstWhere('commercial.id', $alice->getKey());
        $this->assertNotNull($ligneAliceEquipe, 'alice absente de activites_par_commercial.');
        $this->assertSame($attendu, $ligneAliceEquipe['devis_emis'], 'equipe() diverge de ficheCommerciale() pour la meme fenetre.');

        // 3. Classement commerciaux — dirigeant_groupe, meme fenetre,
        // perimetre multi-filiale (ici reduit a filialeA).
        $reponseClassement = $this->requeteAvec($dirigeant)->getJson(
            "/api/v1/suivi/tableaux-de-bord/classement-commerciaux?du={$du}&au={$au}"
        );
        $reponseClassement->assertOk();
        $ligneAliceClassement = collect($reponseClassement->json('classement'))
            ->firstWhere('commercial.id', $alice->getKey());
        $this->assertNotNull($ligneAliceClassement, 'alice absente du classement.');
        $this->assertSame($attendu, $ligneAliceClassement['devis_emis'], 'classementCommerciaux() diverge de ficheCommerciale() pour la meme fenetre.');
    }
}

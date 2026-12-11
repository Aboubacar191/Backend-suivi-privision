<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ParametreFiliale;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Mission dev-backend (ecrans 95/96/97 « Parametrage ») — GET + PATCH
 * /filiales/{id}/parametres etendu aux treize cles de la liste blanche
 * (docs/schema-donnees.md lignes 148-164), et correction du bug de module
 * code en dur ('pilotage' pour toute cle) dans ParametreFilialeController::update().
 */
class ParametreFilialeHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $dgFiliale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->dgFiliale = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->dgFiliale->assignRole('dg_filiale');
    }

    private function jeton(Utilisateur $utilisateur): string
    {
        return $utilisateur->createToken('api')->plainTextToken;
    }

    private function requeteAvec(Utilisateur $utilisateur): static
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$this->jeton($utilisateur));
    }

    public function test_lecture_rend_les_treize_cles_avec_defauts_documentes_en_labsence_de_toute_ligne(): void
    {
        $reponse = $this->requeteAvec($this->dgFiliale)
            ->getJson('/api/v1/filiales/'.$this->filiale->getKey().'/parametres');

        $reponse->assertOk();
        $reponse->assertJsonPath('data.filiale_id', $this->filiale->getKey());
        $reponse->assertJsonPath('data.delai_modification_activite_heures', 48);
        $reponse->assertJsonPath('data.delai_piste_dormante_jours', 30);
        $reponse->assertJsonPath('data.delai_relance_avant_echeance_jours', 3);
        $reponse->assertJsonPath('data.delai_client_ancien_mois', 24);
        $reponse->assertJsonPath('data.validation_conversion_active', true);
        $reponse->assertJsonPath('data.delai_compte_non_travaille_jours', 15);
        $reponse->assertJsonPath('data.lignes_libres_autorisees', true);
        $reponse->assertJsonPath('data.delai_score_perime_jours', 30);
        $reponse->assertJsonPath('data.duree_comptabilisation_mois', 12);
        $reponse->assertJsonPath('data.seuil_ecart_hypothese_pct', '10');
        $reponse->assertJsonPath('data.seuil_ecart_alerte_pct', '10');

        // AUCUN DEFAUT FABRIQUE pour les deux seuils de validation (RG-31).
        $reponse->assertJsonPath('data.seuil_validation_devis_niveau_1', null);
        $reponse->assertJsonPath('data.seuil_validation_devis_niveau_2', null);
    }

    public function test_ecriture_dune_cle_core_pose_le_bon_module_en_base(): void
    {
        // PREUVE DU BUG CORRIGE : avant correction, update() ecrivait
        // module='pilotage' pour TOUTE cle, y compris 'delai_client_ancien_mois'
        // qui est de module 'core'.
        $reponse = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filiale->getKey().'/parametres', [
                'delai_client_ancien_mois' => 36,
            ]);

        $reponse->assertOk();
        $reponse->assertJsonPath('data.delai_client_ancien_mois', 36);

        $ligne = ParametreFiliale::query()
            ->where('filiale_id', $this->filiale->getKey())
            ->where('cle', 'delai_client_ancien_mois')
            ->first();

        $this->assertNotNull($ligne);
        $this->assertSame('core', $ligne->module);
        $this->assertSame('entier', $ligne->type);
        $this->assertSame('36', $ligne->valeur);
    }

    public function test_ecriture_dune_cle_suivi_pose_le_bon_module_en_base(): void
    {
        $reponse = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filiale->getKey().'/parametres', [
                'seuil_validation_devis_niveau_1' => 5000000,
                'seuil_validation_devis_niveau_2' => 15000000,
            ]);

        $reponse->assertOk();
        $reponse->assertJsonPath('data.seuil_validation_devis_niveau_1', 5000000);
        $reponse->assertJsonPath('data.seuil_validation_devis_niveau_2', 15000000);

        $ligne1 = ParametreFiliale::query()
            ->where('filiale_id', $this->filiale->getKey())
            ->where('cle', 'seuil_validation_devis_niveau_1')
            ->first();

        $this->assertSame('suivi', $ligne1->module);
        $this->assertSame('montant', $ligne1->type);
    }

    public function test_ecriture_dun_booleen_pose_0_ou_1_en_base_jamais_une_chaine_vide(): void
    {
        $reponse = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filiale->getKey().'/parametres', [
                'lignes_libres_autorisees' => false,
            ]);

        $reponse->assertOk();
        $reponse->assertJsonPath('data.lignes_libres_autorisees', false);

        $ligne = ParametreFiliale::query()
            ->where('filiale_id', $this->filiale->getKey())
            ->where('cle', 'lignes_libres_autorisees')
            ->first();

        // PREUVE QU'UN CAST (string) FALSE (qui rendrait '') N'EST PLUS
        // UTILISE POUR LES BOOLEENS : la colonne CHECK n'admet que '0'/'1'.
        $this->assertSame('0', $ligne->valeur);
    }

    public function test_ecriture_refusee_a_un_commercial(): void
    {
        $commercial = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $commercial->assignRole('commercial');

        $reponse = $this->requeteAvec($commercial)
            ->patchJson('/api/v1/filiales/'.$this->filiale->getKey().'/parametres', [
                'delai_client_ancien_mois' => 36,
            ]);

        $reponse->assertStatus(403);
    }

    public function test_corps_vide_est_refuse_en_422(): void
    {
        $reponse = $this->requeteAvec($this->dgFiliale)
            ->patchJson('/api/v1/filiales/'.$this->filiale->getKey().'/parametres', []);

        $reponse->assertStatus(422);
    }
}

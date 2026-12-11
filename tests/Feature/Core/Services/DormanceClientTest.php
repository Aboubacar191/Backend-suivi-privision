<?php

namespace Tests\Feature\Core\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\HistoriqueStatutPiste;
use Modules\Core\Models\ParametreFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\DormanceClient;
use Tests\TestCase;

/**
 * RG-26, EF-4.6, premier volet — un client sans piste gagnee depuis le
 * delai parametre PAR FILIALE (delai_client_ancien_mois) passe
 * automatiquement au statut Ancien client. Date de reference : la derniere
 * piste de ce tiers marquee 'gagnee' (core_historique_statut_piste) ; a
 * defaut, tiers.converti_at. Aucune des deux : jamais de bascule.
 */
class DormanceClientTest extends TestCase
{
    use RefreshDatabase;

    private function fixerDelai(int $filialeId, int $mois): void
    {
        ParametreFiliale::factory()->create([
            'filiale_id' => $filialeId,
            'cle' => 'delai_client_ancien_mois',
            'valeur' => (string) $mois,
        ]);
    }

    public function test_un_client_sans_piste_gagnee_depuis_plus_que_le_delai_bascule_en_ancien_client(): void
    {
        $filiale = Filiale::factory()->create();
        $this->fixerDelai($filiale->getKey(), 6);

        $tiers = Tiers::factory()->client()->create([
            'filiale_id' => $filiale->getKey(),
            'converti_at' => now()->subMonths(10)->toDateString(),
        ]);

        app(DormanceClient::class)->basculerTousLesEligibles(Carbon::now());

        $this->assertSame('ancien_client', $tiers->refresh()->statut);
    }

    public function test_un_client_converti_depuis_moins_que_le_delai_nest_pas_bascule(): void
    {
        $filiale = Filiale::factory()->create();
        $this->fixerDelai($filiale->getKey(), 6);

        $tiers = Tiers::factory()->client()->create([
            'filiale_id' => $filiale->getKey(),
            'converti_at' => now()->subMonths(2)->toDateString(),
        ]);

        app(DormanceClient::class)->basculerTousLesEligibles(Carbon::now());

        $this->assertSame('client', $tiers->refresh()->statut);
    }

    public function test_une_piste_gagnee_recente_protege_le_client_malgre_une_conversion_ancienne(): void
    {
        $filiale = Filiale::factory()->create();
        $this->fixerDelai($filiale->getKey(), 6);

        $tiers = Tiers::factory()->client()->create([
            'filiale_id' => $filiale->getKey(),
            'converti_at' => now()->subMonths(10)->toDateString(),
        ]);
        $piste = Piste::factory()->create(['filiale_id' => $filiale->getKey(), 'tiers_id' => $tiers->getKey(), 'statut' => 'gagnee']);
        $auteur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);

        HistoriqueStatutPiste::query()->create([
            'filiale_id' => $filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'ancien_statut' => 'negociation',
            'nouveau_statut' => 'gagnee',
            'date' => now()->subMonths(2),
            'auteur_id' => $auteur->getKey(),
        ]);

        app(DormanceClient::class)->basculerTousLesEligibles(Carbon::now());

        $this->assertSame('client', $tiers->refresh()->statut);
    }

    public function test_une_piste_gagnee_ancienne_fait_tout_de_meme_basculer_le_client_malgre_une_conversion_recente(): void
    {
        $filiale = Filiale::factory()->create();
        $this->fixerDelai($filiale->getKey(), 6);

        $tiers = Tiers::factory()->client()->create([
            'filiale_id' => $filiale->getKey(),
            'converti_at' => now()->subMonth()->toDateString(),
        ]);
        $piste = Piste::factory()->create(['filiale_id' => $filiale->getKey(), 'tiers_id' => $tiers->getKey(), 'statut' => 'gagnee']);
        $auteur = Utilisateur::factory()->create(['filiale_id' => $filiale->getKey()]);

        HistoriqueStatutPiste::query()->create([
            'filiale_id' => $filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'ancien_statut' => 'negociation',
            'nouveau_statut' => 'gagnee',
            'date' => now()->subMonths(10),
            'auteur_id' => $auteur->getKey(),
        ]);

        app(DormanceClient::class)->basculerTousLesEligibles(Carbon::now());

        // La derniere piste gagnee prime toujours sur converti_at comme date
        // de reference (DormanceClient::basculerPourFiliale()).
        $this->assertSame('ancien_client', $tiers->refresh()->statut);
    }

    public function test_un_client_sans_aucune_reference_nest_jamais_bascule(): void
    {
        $filiale = Filiale::factory()->create();
        $this->fixerDelai($filiale->getKey(), 6);

        $tiers = Tiers::factory()->create([
            'filiale_id' => $filiale->getKey(),
            'statut' => 'client',
            'converti_at' => null,
        ]);

        app(DormanceClient::class)->basculerTousLesEligibles(Carbon::now());

        $this->assertSame('client', $tiers->refresh()->statut);
    }

    public function test_le_delai_est_lu_par_filiale_jamais_code_en_dur(): void
    {
        $filialeCourte = Filiale::factory()->create();
        $filialeLongue = Filiale::factory()->create();
        $this->fixerDelai($filialeCourte->getKey(), 3);
        $this->fixerDelai($filialeLongue->getKey(), 36);

        $tiersCourte = Tiers::factory()->client()->create([
            'filiale_id' => $filialeCourte->getKey(),
            'converti_at' => now()->subMonths(5)->toDateString(),
        ]);
        $tiersLongue = Tiers::factory()->client()->create([
            'filiale_id' => $filialeLongue->getKey(),
            'converti_at' => now()->subMonths(5)->toDateString(),
        ]);

        app(DormanceClient::class)->basculerTousLesEligibles(Carbon::now());

        $this->assertSame('ancien_client', $tiersCourte->refresh()->statut);
        $this->assertSame('client', $tiersLongue->refresh()->statut);
    }

    public function test_un_prospect_nest_jamais_concerne(): void
    {
        $filiale = Filiale::factory()->create();
        $this->fixerDelai($filiale->getKey(), 6);

        $tiers = Tiers::factory()->create(['filiale_id' => $filiale->getKey(), 'statut' => 'prospect']);

        app(DormanceClient::class)->basculerTousLesEligibles(Carbon::now());

        $this->assertSame('prospect', $tiers->refresh()->statut);
    }

    public function test_une_ligne_dhistorique_est_ecrite_sans_acteur_humain(): void
    {
        $filiale = Filiale::factory()->create();
        $this->fixerDelai($filiale->getKey(), 6);

        $tiers = Tiers::factory()->client()->create([
            'filiale_id' => $filiale->getKey(),
            'converti_at' => now()->subMonths(10)->toDateString(),
        ]);

        app(DormanceClient::class)->basculerTousLesEligibles(Carbon::now());

        $this->assertDatabaseHas('core_historique_statut_tiers', [
            'tiers_id' => $tiers->getKey(),
            'ancien_statut' => 'client',
            'nouveau_statut' => 'ancien_client',
            'valide_par' => null,
            'created_by' => null,
        ]);
    }

    public function test_le_volume_bascule_est_retourne(): void
    {
        $filiale = Filiale::factory()->create();
        $this->fixerDelai($filiale->getKey(), 6);

        Tiers::factory()->client()->count(2)->create([
            'filiale_id' => $filiale->getKey(),
            'converti_at' => now()->subMonths(10)->toDateString(),
        ]);
        Tiers::factory()->client()->create([
            'filiale_id' => $filiale->getKey(),
            'converti_at' => now()->subMonths(2)->toDateString(),
        ]);

        $volume = app(DormanceClient::class)->basculerTousLesEligibles(Carbon::now());

        $this->assertSame(2, $volume);
    }
}

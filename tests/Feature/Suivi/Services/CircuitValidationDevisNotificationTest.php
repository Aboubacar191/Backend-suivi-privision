<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Modules\Core\Contracts\EmetteurNotification;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ParametreFiliale as ParametreFilialeModele;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\DemandeNotification;
use Modules\Core\Services\ResolutionDestinataires;
use Modules\Suivi\Models\ValidationDevis;
use Modules\Suivi\Services\CircuitValidationDevis;
use Modules\Suivi\Services\ControleRemise;
use Modules\Suivi\Services\NumerotationDevis;
use Modules\Suivi\Services\ParametreFiliale;
use Tests\Support\CreeLesRoles;
use Tests\Support\EmetteurNotificationEnregistreur;
use Tests\TestCase;
use Throwable;

/**
 * ARCHI-L7 § ADR-L7-01, ADR-L7-02, ADR-L7-08 (L7b) — LES TROIS
 * NOTIFICATIONS DE CIRCUIT QUE L4 AVAIT DUES ABANDONNER (devis_a_valider,
 * devis_valide, devis_rejete), REELLEMENT EMISES au bon moment du circuit,
 * avec le bon destinataire.
 *
 * COMMENT L'OBSTACLE DB::afterCommit EST TRAITE (voir Tests\Support\
 * EmetteurNotificationEnregistreur) : Core\Contracts\EmetteurNotification
 * est substitue par un double qui CAPTURE la DemandeNotification recue,
 * sans rien persister. Cela prouve que Suivi\Services\CircuitValidationDevis
 * invoque REELLEMENT le contrat au bon moment, avec le bon type et les bons
 * destinataires DEJA RESOLUS depuis des utilisateurs REELS de la base
 * (Core\Services\ResolutionDestinataires, non substitue ici). La
 * persistance elle-meme (insertion groupee en base, cycle de vie par canal)
 * est prouvee INDEPENDAMMENT par tests/Feature/Core/Services/
 * EmissionNotificationTest.php, qui couvre deja explicitement le type
 * 'devis_a_valider'.
 */
class CircuitValidationDevisNotificationTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private Filiale $filiale;

    private Equipe $equipe;

    private EmetteurNotificationEnregistreur $enregistreur;

    private CircuitValidationDevis $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->filiale = Filiale::factory()->for(Groupe::factory())->create();
        $this->equipe = Equipe::factory()->for($this->filiale, 'filiale')->create();

        $this->creerSeuils(5_000_000, 20_000_000);

        $this->enregistreur = new EmetteurNotificationEnregistreur;

        $this->service = new CircuitValidationDevis(
            new ControleRemise(new ParametreFiliale),
            new NumerotationDevis,
            $this->enregistreur,
            new ResolutionDestinataires,
        );
    }

    public function test_soumettre_avec_declencheur_emet_devis_a_valider_vers_les_responsables_commerciaux_de_la_filiale(): void
    {
        $rc1 = $this->creerUtilisateur('responsable_commercial');
        $rc2 = $this->creerUtilisateur('responsable_commercial');
        $dg = $this->creerUtilisateur('dg_filiale');

        $auteur = $this->creerUtilisateur('commercial');
        $devis = $this->creerDevisBrouillon($auteur);

        $this->service->soumettre($devis, [$this->ligneHorsCatalogue()], totalHt: 100_000);

        $emises = $this->enregistreur->recuesDeType('devis_a_valider');
        $this->assertCount(1, $emises);

        $demande = $emises[0];
        $this->assertSame($this->filiale->getKey(), $demande->filialeId);
        $this->assertSame('devis', $demande->objetType);
        $this->assertSame($devis->getKey(), $demande->objetId);
        $this->assertEqualsCanonicalizing([$rc1->getKey(), $rc2->getKey()], $demande->destinataires);
        $this->assertNotContains($dg->getKey(), $demande->destinataires, 'Le niveau 1 seul ne notifie pas encore le directeur general.');
    }

    public function test_valider_le_dernier_niveau_emet_devis_valide_vers_lauteur(): void
    {
        $auteur = $this->creerUtilisateur('commercial', equipe: $this->equipe);
        $devis = $this->creerDevisBrouillon($auteur);
        $this->creerUtilisateur('responsable_commercial');
        $this->service->soumettre($devis, [$this->ligneHorsCatalogue()], totalHt: 100_000);

        $validation = ValidationDevis::query()->where('devis_id', $devis->getKey())->first();
        $responsable = $this->creerUtilisateur('responsable_commercial', equipe: $this->equipe);

        $this->service->valider($validation, $responsable, 'Conforme.');

        $emises = $this->enregistreur->recuesDeType('devis_valide');
        $this->assertCount(1, $emises);
        $this->assertSame([$auteur->getKey()], $emises[0]->destinataires);
        $this->assertSame('devis', $emises[0]->objetType);
        $this->assertSame($devis->getKey(), $emises[0]->objetId);
    }

    public function test_valider_le_niveau_1_dun_devis_a_deux_niveaux_emet_un_second_devis_a_valider_vers_le_directeur_general(): void
    {
        $auteur = $this->creerUtilisateur('commercial', equipe: $this->equipe);
        $devis = $this->creerDevisBrouillon($auteur);
        $this->creerUtilisateur('responsable_commercial');
        $this->service->soumettre($devis, [$this->ligneSage()], totalHt: 21_000_000);

        // Le premier devis_a_valider (niveau 1) est deja capture par
        // soumettre() ci-dessus : on ne s'interesse ici qu'au SECOND, celui
        // que l'approbation du niveau 1 declenche pour le niveau 2.
        $niveau1 = ValidationDevis::query()->where('devis_id', $devis->getKey())->where('niveau', 1)->first();
        $dg = $this->creerUtilisateur('dg_filiale');
        $autreDg = $this->creerUtilisateur('dg_filiale');

        $this->service->valider($niveau1, $dg);

        $emisesAValider = $this->enregistreur->recuesDeType('devis_a_valider');
        $this->assertCount(2, $emisesAValider, 'Niveau 1 (soumettre) + niveau 2 (valider) = deux emissions devis_a_valider.');

        $second = $emisesAValider[1];
        $this->assertEqualsCanonicalizing([$dg->getKey(), $autreDg->getKey()], $second->destinataires);
        $this->assertSame([], $this->enregistreur->recuesDeType('devis_valide'), 'Le devis nest pas encore valide : le niveau 2 reste en attente.');
    }

    public function test_rejeter_emet_devis_rejete_vers_lauteur(): void
    {
        $auteur = $this->creerUtilisateur('commercial');
        $devis = $this->creerDevisBrouillon($auteur);
        $this->creerUtilisateur('dg_filiale');
        $this->service->soumettre($devis, [$this->ligneSage()], totalHt: 21_000_000);

        $niveau1 = ValidationDevis::query()->where('devis_id', $devis->getKey())->where('niveau', 1)->first();
        $dg = $this->creerUtilisateur('dg_filiale');

        $this->service->rejeter($niveau1, $dg, 'Remise a revoir.');

        $emises = $this->enregistreur->recuesDeType('devis_rejete');
        $this->assertCount(1, $emises);
        $this->assertSame([$auteur->getKey()], $emises[0]->destinataires);
        $this->assertStringContainsString('Remise a revoir.', $emises[0]->message);
    }

    /**
     * ADR-L7-08 — « un devis se valide meme si la notification part mal ».
     * Le double ci-dessous REPRODUIT le contrat exact de
     * Core\Contracts\EmetteurNotification::emettre() (« n'echoue jamais du
     * point de vue de l'appelant ») EN SIMULANT une defaillance interne
     * (Throwable interceptee et journalisee, RIEN N'EST PERSISTE) —
     * exactement ce que fait reellement Core\Services\EmissionNotification
     * en cas de panne (contrainte violee, base indisponible, file en
     * panne). Ce test prouve que Suivi\Services\CircuitValidationDevis,
     * l'APPELANT, NE FAIT RIEN QUI SUPPOSERAIT le succes de l'emission : ni
     * verification de retour, ni try/catch autour de l'appel (ce qui
     * avalerait la journalisation de l'implementation reelle, l'ecart
     * exact que le contrat interdit).
     */
    public function test_une_emission_qui_echoue_ne_fait_pas_echouer_lacte_metier(): void
    {
        $emetteurDefaillant = new class implements EmetteurNotification
        {
            public int $appels = 0;

            public function emettre(DemandeNotification $demande): void
            {
                $this->appels++;

                try {
                    throw new \RuntimeException('Panne simulee du canal de notification.');
                } catch (Throwable $exception) {
                    Log::error('core.notification.emission_echouee', ['exception' => $exception->getMessage()]);
                }
            }
        };

        $service = new CircuitValidationDevis(
            new ControleRemise(new ParametreFiliale),
            new NumerotationDevis,
            $emetteurDefaillant,
            new ResolutionDestinataires,
        );

        $log = Log::spy();

        $auteur = $this->creerUtilisateur('commercial');
        $devis = $this->creerDevisBrouillon($auteur);

        // ligneHorsCatalogue -> declenche le niveau 1 (branche qui emet
        // 'devis_a_valider'), c'est la branche EXERCEE par ce test : l'acte
        // metier ici est le PASSAGE en 'en_validation', pas la validation
        // finale.
        $resultat = $service->soumettre($devis, [$this->ligneHorsCatalogue()], totalHt: 100_000);

        $this->assertSame('en_validation', $resultat['statut']);
        $this->assertNull($resultat['numero']);

        $devis->refresh();
        $this->assertSame('en_validation', $devis->statut);
        $this->assertSame(1, ValidationDevis::query()->where('devis_id', $devis->getKey())->count(), 'la ligne de validation a bien ete creee malgre la panne simulee de notification.');

        $this->assertSame(1, $emetteurDefaillant->appels, 'aucun appel du service ne devrait avoir ete evite ni double.');
        $log->shouldHaveReceived('error')->once()->withArgs(
            fn (string $message): bool => $message === 'core.notification.emission_echouee'
        );
    }

    /**
     * @return array{article_id: ?int, prix_unitaire_ht: int, remise_pct: string, prix_plancher: ?int, remise_max: ?string}
     */
    private function ligneSage(): array
    {
        return ['article_id' => 1, 'prix_unitaire_ht' => 100_000, 'remise_pct' => '0.00', 'prix_plancher' => null, 'remise_max' => null];
    }

    /**
     * @return array{article_id: ?int, prix_unitaire_ht: int, remise_pct: string, prix_plancher: ?int, remise_max: ?string}
     */
    private function ligneHorsCatalogue(): array
    {
        return ['article_id' => null, 'prix_unitaire_ht' => 100_000, 'remise_pct' => '0.00', 'prix_plancher' => null, 'remise_max' => null];
    }

    private function creerUtilisateur(string $role, ?Equipe $equipe = null): Utilisateur
    {
        $utilisateur = Utilisateur::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'equipe_id' => $equipe?->getKey(),
        ]);
        $utilisateur->assignRole($role);

        return $utilisateur;
    }

    private function creerDevisBrouillon(?Utilisateur $auteur): Devis
    {
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $auteur?->getKey() ?? Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()])->getKey(),
        ]);

        return Devis::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'statut' => 'brouillon',
            'numero' => null,
            'created_by' => $auteur?->getKey(),
        ]);
    }

    private function creerSeuils(int $niveau1, int $niveau2): void
    {
        ParametreFilialeModele::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'seuil_validation_devis_niveau_1',
            'valeur' => (string) $niveau1,
            'type' => 'montant',
            'module' => 'suivi',
        ]);

        ParametreFilialeModele::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'cle' => 'seuil_validation_devis_niveau_2',
            'valeur' => (string) $niveau2,
            'type' => 'montant',
            'module' => 'suivi',
        ]);
    }
}

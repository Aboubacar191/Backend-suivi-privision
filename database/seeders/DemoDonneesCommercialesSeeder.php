<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Activite;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\MotifPerte;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\AffectationCompte;
use Modules\Suivi\Models\Article;
use Modules\Suivi\Models\ActionSuivi;
use Modules\Suivi\Models\LigneDevis;

/**
 * Remplissage de demonstration pour la filiale du jeu de comptes de
 * connexion (commercial.test@pilocom.local / respco.test@pilocom.local,
 * filiale_id=1) : la base restait quasi vide hors ces deux comptes et deux
 * pistes (decision utilisateur du 2026-12-01). Idempotent (firstOrCreate sur
 * une cle metier) : relancable sans dupliquer.
 *
 * Perimetre volontairement limite a Core + Suivi de la filiale 1 — celle
 * visible depuis crm-b2b-frontend avec le compte commercial de demo.
 * Pilotage et les filiales d'audit (2, 3) ne sont pas touches (CLAUDE.md
 * regle 1 et 2).
 */
class DemoDonneesCommercialesSeeder extends Seeder
{
    private const FILIALE_ID = 1;

    private const COMMERCIAL_ID = 1; // commercial.test@pilocom.local

    private const MANAGER_ID = 2; // respco.test@pilocom.local (dg_filiale)

    public function run(): void
    {
        \Illuminate\Support\Facades\DB::transaction(fn () => $this->semer());
    }

    private function semer(): void
    {
        $filiale = Filiale::query()->findOrFail(self::FILIALE_ID);

        $equipe = $this->semerEquipe();
        $this->rattacherEquipe($equipe->id);

        [$categorieTelephonie, $categorieReseau, $categorieSecurite, $categorieCloud] = $this->semerCategoriesSolution();
        $articles = $this->semerArticles($categorieTelephonie, $categorieReseau, $categorieSecurite, $categorieCloud);
        $typesActivite = $this->semerTypesActivite();
        $motifPerte = $this->semerMotifPerte();

        $tiersExistants = Tiers::query()->where('filiale_id', self::FILIALE_ID)->get();
        foreach ($tiersExistants as $tiers) {
            if ($tiers->titulaire_id === null) {
                $tiers->forceFill(['titulaire_id' => self::COMMERCIAL_ID, 'updated_by' => self::COMMERCIAL_ID])->save();
            }
        }

        $nouveauxTiers = $this->semerNouveauxTiers();
        $tousTiers = $tiersExistants->concat($nouveauxTiers);

        $this->semerContacts($tousTiers);
        $this->semerAffectationsCompte($tousTiers);

        $nouvellesPistes = $this->semerNouvellesPistes($nouveauxTiers, $motifPerte);
        $toutesPistes = Piste::query()->where('filiale_id', self::FILIALE_ID)->get();

        $this->semerActivites($toutesPistes, $typesActivite);
        $this->semerActionsSuivi($toutesPistes);
        $this->semerDevisSupplementaires($nouvellesPistes, $articles);
    }

    private function semerEquipe(): Equipe
    {
        return Equipe::query()->firstOrCreate(
            ['filiale_id' => self::FILIALE_ID, 'libelle' => 'Équipe Commerciale Abidjan'],
            ['responsable_id' => self::MANAGER_ID, 'actif' => true, 'created_by' => self::MANAGER_ID, 'updated_by' => self::MANAGER_ID]
        );
    }

    private function rattacherEquipe(int $equipeId): void
    {
        Utilisateur::query()
            ->whereIn('id', [self::COMMERCIAL_ID, self::MANAGER_ID])
            ->whereNull('equipe_id')
            ->update(['equipe_id' => $equipeId]);
    }

    /**
     * @return array{0: CategorieSolution, 1: CategorieSolution, 2: CategorieSolution, 3: CategorieSolution}
     */
    private function semerCategoriesSolution(): array
    {
        $libelles = ['Téléphonie IP', 'Connectivité & Réseaux', 'Cybersécurité', 'Cloud & Hébergement'];

        $categories = [];
        foreach ($libelles as $i => $libelle) {
            $categories[] = CategorieSolution::query()->firstOrCreate(
                ['filiale_id' => self::FILIALE_ID, 'libelle' => $libelle],
                ['ordre' => $i, 'actif' => true]
            );
        }

        return $categories;
    }

    /**
     * @return array<int, Article>
     */
    private function semerArticles(
        CategorieSolution $telephonie,
        CategorieSolution $reseau,
        CategorieSolution $securite,
        CategorieSolution $cloud,
    ): array {
        $catalogue = [
            ['categorie' => $telephonie, 'reference' => 'TEL-IPBX-100', 'designation' => 'Standard téléphonique IPBX 100 postes', 'type' => 'materiel', 'prix_ht' => 4_500_000, 'recurrent' => false],
            ['categorie' => $telephonie, 'reference' => 'TEL-LIC-SIP', 'designation' => "Licence trunk SIP (par canal)", 'type' => 'licence', 'prix_ht' => 25_000, 'recurrent' => true, 'periodicite' => 'mensuel'],
            ['categorie' => $reseau, 'reference' => 'RES-FO-100M', 'designation' => 'Liaison fibre optique dédiée 100 Mbps', 'type' => 'abonnement', 'prix_ht' => 350_000, 'recurrent' => true, 'periodicite' => 'mensuel'],
            ['categorie' => $reseau, 'reference' => 'RES-INSTALL', 'designation' => "Installation et câblage réseau site client", 'type' => 'service', 'prix_ht' => 800_000, 'recurrent' => false],
            ['categorie' => $securite, 'reference' => 'SEC-FIREWALL', 'designation' => 'Pare-feu nouvelle génération + supervision', 'type' => 'materiel', 'prix_ht' => 3_200_000, 'recurrent' => false],
            ['categorie' => $securite, 'reference' => 'SEC-SOC-MENS', 'designation' => "Supervision sécurité (SOC) mensuelle", 'type' => 'abonnement', 'prix_ht' => 450_000, 'recurrent' => true, 'periodicite' => 'mensuel'],
            ['categorie' => $cloud, 'reference' => 'CLD-SRV-VM', 'designation' => 'Serveur virtuel cloud (4 vCPU/8 Go)', 'type' => 'abonnement', 'prix_ht' => 120_000, 'recurrent' => true, 'periodicite' => 'mensuel'],
            ['categorie' => $cloud, 'reference' => 'CLD-BACKUP', 'designation' => 'Sauvegarde externalisée (1 To)', 'type' => 'abonnement', 'prix_ht' => 60_000, 'recurrent' => true, 'periodicite' => 'annuel'],
        ];

        $articles = [];
        foreach ($catalogue as $a) {
            $articles[] = Article::query()->firstOrCreate(
                ['filiale_id' => self::FILIALE_ID, 'reference' => $a['reference']],
                [
                    'categorie_solution_id' => $a['categorie']->id,
                    'designation' => $a['designation'],
                    'description' => null,
                    'type' => $a['type'],
                    'unite' => 'unite',
                    'prix_ht' => $a['prix_ht'],
                    'taux_tva' => '18.00',
                    'prix_plancher' => null,
                    'remise_max' => '15.00',
                    'prix_revient' => null,
                    'recurrent' => $a['recurrent'],
                    'periodicite' => $a['periodicite'] ?? null,
                    'duree_engagement_defaut' => $a['recurrent'] ? 12 : null,
                    'actif' => true,
                    'created_by' => self::MANAGER_ID,
                    'updated_by' => self::MANAGER_ID,
                ]
            );
        }

        return $articles;
    }

    /**
     * @return array<int, TypeActivite>
     */
    private function semerTypesActivite(): array
    {
        $libelles = [
            ['libelle' => 'Appel téléphonique', 'compte_rdv' => false],
            ['libelle' => 'Rendez-vous client', 'compte_rdv' => true],
            ['libelle' => 'Visite terrain', 'compte_rdv' => true],
            ['libelle' => 'Relance e-mail', 'compte_rdv' => false],
        ];

        $types = [];
        foreach ($libelles as $i => $t) {
            $types[] = TypeActivite::query()->firstOrCreate(
                ['filiale_id' => self::FILIALE_ID, 'libelle' => $t['libelle']],
                ['ordre' => $i, 'compte_rdv' => $t['compte_rdv'], 'actif' => true]
            );
        }

        return $types;
    }

    private function semerMotifPerte(): MotifPerte
    {
        return MotifPerte::query()->firstOrCreate(
            ['filiale_id' => self::FILIALE_ID, 'libelle' => "Choix d'un concurrent"],
            ['ordre' => 0, 'actif' => true]
        );
    }

    /**
     * @return \Illuminate\Support\Collection<int, Tiers>
     */
    private function semerNouveauxTiers(): \Illuminate\Support\Collection
    {
        $definitions = [
            ['raison_sociale' => 'SIVOP Industries', 'activite' => 'Industrie agroalimentaire', 'ville' => 'Abidjan', 'statut' => 'client', 'converti_at' => Carbon::now()->subMonths(4)->toDateString()],
            ['raison_sociale' => 'Groupe Atlantique BTP', 'activite' => 'BTP & Construction', 'ville' => 'Abidjan', 'statut' => 'prospect'],
            ['raison_sociale' => 'Pharma Ivoire SA', 'activite' => 'Santé & Pharmacie', 'ville' => 'Abidjan', 'statut' => 'prospect'],
        ];

        $tiers = collect();
        foreach ($definitions as $d) {
            $tiers->push(Tiers::query()->firstOrCreate(
                ['filiale_id' => self::FILIALE_ID, 'raison_sociale' => $d['raison_sociale']],
                [
                    'activite' => $d['activite'],
                    'ville' => $d['ville'],
                    'statut' => $d['statut'],
                    'converti_at' => $d['converti_at'] ?? null,
                    'titulaire_id' => self::COMMERCIAL_ID,
                    'complete_pct' => 40,
                    'created_by' => self::COMMERCIAL_ID,
                    'updated_by' => self::COMMERCIAL_ID,
                ]
            ));
        }

        return $tiers;
    }

    private function semerContacts(\Illuminate\Support\Collection $tousTiers): void
    {
        $prenoms = ['Jean', 'Aïcha', 'Marc', 'Fatoumata', 'Yves'];
        $noms = ['Koffi', 'Bamba', 'Tano', 'Ouattara', 'Gnamien'];
        $fonctions = ['Directeur Général', 'Responsable Achats', 'Directeur Financier', 'Responsable IT', 'Secrétaire Générale'];

        foreach ($tousTiers->values() as $i => $tiers) {
            Contact::query()->firstOrCreate(
                ['filiale_id' => self::FILIALE_ID, 'tiers_id' => $tiers->id, 'nom' => $noms[$i % count($noms)], 'prenom' => $prenoms[$i % count($prenoms)]],
                [
                    'fonction' => $fonctions[$i % count($fonctions)],
                    'actif' => true,
                    'created_by' => self::COMMERCIAL_ID,
                    'updated_by' => self::COMMERCIAL_ID,
                ]
            );
        }
    }

    private function semerAffectationsCompte(\Illuminate\Support\Collection $tousTiers): void
    {
        $priorites = ['haute', 'normale', 'normale', 'basse', 'haute'];
        $objectifs = [
            'Convertir le prospect avant la fin du trimestre',
            'Étendre le contrat existant aux agences régionales',
            'Positionner la nouvelle offre cybersécurité',
            'Sécuriser le renouvellement annuel',
            "Qualifier le besoin et chiffrer une première offre",
        ];

        foreach ($tousTiers->values() as $i => $tiers) {
            $dejaAffecte = AffectationCompte::query()
                ->where('tiers_id', $tiers->id)
                ->whereIn('statut', ['affectee', 'en_prospection', 'piste_ouverte'])
                ->exists();

            if ($dejaAffecte) {
                continue;
            }

            AffectationCompte::query()->create([
                'filiale_id' => self::FILIALE_ID,
                'tiers_id' => $tiers->id,
                'commercial_id' => self::COMMERCIAL_ID,
                'affecte_par' => self::MANAGER_ID,
                'objectif' => $objectifs[$i % count($objectifs)],
                'montant_potentiel' => [8_000_000, 15_000_000, 5_000_000, 20_000_000, 3_500_000][$i % 5],
                'echeance' => Carbon::now()->addDays([15, 30, 45, 60, 20][$i % 5])->toDateString(),
                'priorite' => $priorites[$i % count($priorites)],
                'statut' => $tiers->statut === 'client' ? 'piste_ouverte' : 'affectee',
                'created_by' => self::MANAGER_ID,
                'updated_by' => self::MANAGER_ID,
            ]);
        }
    }

    /**
     * @return \Illuminate\Support\Collection<int, Piste>
     */
    private function semerNouvellesPistes(\Illuminate\Support\Collection $nouveauxTiers, MotifPerte $motifPerte): \Illuminate\Support\Collection
    {
        $definitions = [
            ['intitule' => 'Refonte téléphonie IP siège + agences', 'statut' => 'offre_emise', 'concurrence' => 'oui'],
            ['intitule' => 'Déploiement fibre optique chantiers', 'statut' => 'negociation', 'concurrence' => 'inconnu'],
            ['intitule' => 'Audit sécurité réseau pharmacie', 'statut' => 'qualification', 'concurrence' => 'non'],
        ];

        $pistes = collect();
        foreach ($nouveauxTiers->values() as $i => $tiers) {
            $d = $definitions[$i % count($definitions)];

            $existante = Piste::query()->where('tiers_id', $tiers->id)->where('intitule', $d['intitule'])->first();
            if ($existante !== null) {
                $pistes->push($existante);
                continue;
            }

            $pistes->push(Piste::factory()->create([
                'filiale_id' => self::FILIALE_ID,
                'tiers_id' => $tiers->id,
                'intitule' => $d['intitule'],
                'statut' => $d['statut'],
                'concurrence' => $d['concurrence'],
                'motif_id' => null,
                'porteur_id' => self::COMMERCIAL_ID,
                'archive' => false,
                'created_by' => self::COMMERCIAL_ID,
                'updated_by' => self::COMMERCIAL_ID,
            ]));
        }

        return $pistes;
    }

    private function semerActivites(\Illuminate\Support\Collection $pistes, array $typesActivite): void
    {
        $objets = [
            'Appel de découverte des besoins',
            'Présentation de notre offre',
            'Relance suite à la proposition tarifaire',
            'Point d\'avancement du dossier',
            'Visite des locaux pour cadrage technique',
        ];

        // RG-10 : date_heure ne peut jamais être dans le futur — activités
        // passées (y compris « aujourd'hui, plus tôt ») uniquement, pour
        // peupler le journal ET l'agenda du jour (GET /suivi/planning/semaine).
        $decalagesHeures = [-2, -5, -26, -50, -100];

        foreach ($pistes->values() as $i => $piste) {
            $existante = Activite::query()
                ->where('piste_id', $piste->id)
                ->where('objet', $objets[$i % count($objets)])
                ->first();

            if ($existante !== null) {
                continue;
            }

            Activite::factory()->create([
                'filiale_id' => self::FILIALE_ID,
                'piste_id' => $piste->id,
                'tiers_id' => $piste->tiers_id,
                'type_activite_id' => $typesActivite[$i % count($typesActivite)]->id,
                'date_heure' => Carbon::now()->subHours($decalagesHeures[$i % count($decalagesHeures)] * -1),
                'objet' => $objets[$i % count($objets)],
                'compte_rendu' => "Échange constructif, prochaine étape identifiée.",
                'auteur_id' => self::COMMERCIAL_ID,
                'created_by' => self::COMMERCIAL_ID,
                'updated_by' => self::COMMERCIAL_ID,
            ]);
        }
    }

    private function semerActionsSuivi(\Illuminate\Support\Collection $pistes): void
    {
        if ($pistes->isEmpty()) {
            return;
        }

        $definitions = [
            ['libelle' => "Relancer sur l'offre IPBX envoyée", 'echeance' => Carbon::now()->subDays(6), 'statut' => 'a_faire', 'priorite' => 'haute'],
            ['libelle' => 'Envoyer la proposition tarifaire actualisée', 'echeance' => Carbon::now()->subDays(2), 'statut' => 'en_cours', 'priorite' => 'haute'],
            ['libelle' => 'Planifier la visite technique du site', 'echeance' => Carbon::now()->addDays(4), 'statut' => 'a_faire', 'priorite' => 'normale'],
            ['libelle' => 'Préparer le support de présentation sécurité', 'echeance' => Carbon::now()->addDays(9), 'statut' => 'a_faire', 'priorite' => 'normale'],
            ['libelle' => "Confirmer la signature du bon d'accord", 'echeance' => Carbon::now()->subDays(1), 'statut' => 'realisee', 'priorite' => 'basse'],
        ];

        foreach ($definitions as $i => $d) {
            $piste = $pistes[$i % $pistes->count()];

            $existante = ActionSuivi::query()->where('piste_id', $piste->id)->where('libelle', $d['libelle'])->exists();
            if ($existante) {
                continue;
            }

            ActionSuivi::query()->create([
                'filiale_id' => self::FILIALE_ID,
                'piste_id' => $piste->id,
                'affectation_id' => null,
                'libelle' => $d['libelle'],
                'responsable_id' => self::COMMERCIAL_ID,
                'echeance' => $d['echeance']->toDateString(),
                'priorite' => $d['priorite'],
                'statut' => $d['statut'],
                'nb_reports' => 0,
                'created_by' => self::COMMERCIAL_ID,
                'updated_by' => self::COMMERCIAL_ID,
            ]);
        }
    }

    private function semerDevisSupplementaires(\Illuminate\Support\Collection $nouvellesPistes, array $articles): void
    {
        if ($nouvellesPistes->isEmpty()) {
            return;
        }

        $pisteOffreEmise = $nouvellesPistes->first(fn (Piste $p) => $p->statut === 'offre_emise') ?? $nouvellesPistes->first();
        $pisteNegociation = $nouvellesPistes->first(fn (Piste $p) => $p->statut === 'negociation') ?? $nouvellesPistes->last();

        $this->creerDevisAvecLignes($pisteOffreEmise, 'emis', [$articles[0], $articles[1]]);
        $this->creerDevisAvecLignes($pisteNegociation, 'valide', [$articles[2], $articles[5]]);
    }

    /**
     * @param array<int, Article> $articlesChoisis
     */
    private function creerDevisAvecLignes(Piste $piste, string $statut, array $articlesChoisis): void
    {
        $dejaPresent = Devis::query()->where('piste_id', $piste->id)->exists();
        if ($dejaPresent) {
            return;
        }

        $lignes = [];
        $totalHt = 0;
        foreach ($articlesChoisis as $article) {
            $quantite = $article->recurrent ? 1 : 2;
            $totalLigne = $article->prix_ht * $quantite;
            $lignes[] = ['article' => $article, 'quantite' => $quantite, 'total' => $totalLigne];
            $totalHt += $totalLigne;
        }

        $totalTva = intdiv($totalHt * 18, 100);
        $totalTtc = $totalHt + $totalTva;

        // RG-33 (trigger trg_ligne_devis_immuable) : les lignes ne
        // s'inserent que tant que le devis est en 'brouillon'/'en_validation'
        // — on cree donc en brouillon, on ajoute les lignes, PUIS on bascule
        // le statut final par une simple mise a jour de core_devis.
        $devis = Devis::query()->create([
            'filiale_id' => self::FILIALE_ID,
            'piste_id' => $piste->id,
            'version' => 1,
            'total_ht' => $totalHt,
            'total_tva' => $totalTva,
            'total_ttc' => $totalTtc,
            'total_recurrent_mensuel_ht' => 0,
            'devise' => 'XOF',
            'remise_globale' => 0,
            'statut' => 'brouillon',
            'externe' => false,
            'created_by' => self::COMMERCIAL_ID,
            'updated_by' => self::COMMERCIAL_ID,
        ]);

        foreach ($lignes as $i => $l) {
            LigneDevis::query()->create([
                'filiale_id' => self::FILIALE_ID,
                'devis_id' => $devis->id,
                'article_id' => $l['article']->id,
                'section' => null,
                'designation' => $l['article']->designation,
                'quantite' => number_format($l['quantite'], 2, '.', ''),
                'prix_unitaire_ht' => $l['article']->prix_ht,
                'remise_pct' => '0.00',
                'taux_tva' => '18.00',
                'total_ht' => $l['total'],
                'ordre' => $i,
            ]);
        }

        if ($statut !== 'brouillon') {
            $devis->forceFill([
                'statut' => $statut,
                'date_emission' => Carbon::now()->subDays(3)->toDateString(),
                'date_validite' => Carbon::now()->addDays(27)->toDateString(),
            ])->save();
        }
    }
}

<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Activite;
use Modules\Core\Models\AffectationPiste;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\MotifPerte;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi;
use Modules\Suivi\Models\AffectationCompte;
use Modules\Suivi\Models\Article;
use Modules\Suivi\Models\LigneDevis;

/**
 * Jeu de donnees de presentation (demo collegues) : reconstruit le groupe
 * LD Holdings / filiale Enical depuis zero (base locale video au prealable,
 * php artisan migrate:fresh) et seme un trimestre glissant d'activite
 * commerciale credible pour remplir les tableaux de bord du module Suivi.
 *
 * Decision utilisateur du 2026-12-16 : volume modere (~45-50 pistes/
 * activites), identite LD Holdings/Enical conservee, prepare en LOCAL
 * d'abord — un export SQL separe est fourni pour une eventuelle mise a
 * jour manuelle de la base en ligne.
 */
class PresentationTrimestreSeeder extends Seeder
{
    private const FILIALE_ID = 1;

    private Equipe $equipe;

    /** @var array<string, Utilisateur> */
    private array $commerciaux = [];

    private Utilisateur $respco;

    public function run(): void
    {
        DB::transaction(fn () => $this->semer());
    }

    private function semer(): void
    {
        $this->call(RolesSeeder::class);

        $groupe = $this->semerGroupeEtFiliale();
        $this->semerUtilisateurs($groupe);

        [$telephonie, $reseau, $securite, $cloud] = $this->semerCategoriesSolution();
        $articles = $this->semerArticles($telephonie, $reseau, $securite, $cloud);
        $typesActivite = $this->semerTypesActivite();
        $origines = $this->semerOriginesContact();
        $motifPerte = $this->semerMotifPerte();

        $tiers = $this->semerTiers();
        $this->semerContacts($tiers);
        $this->semerAffectationsCompte($tiers);

        $pistes = $this->semerPistes($tiers, $origines, $motifPerte);
        $this->semerActivites($pistes, $typesActivite);
        $this->semerActionsSuivi($pistes);
        $this->semerDevis($pistes, $articles);
    }

    private function semerGroupeEtFiliale(): Groupe
    {
        $groupe = Groupe::query()->create([
            'raison_sociale' => 'LD Holdings',
            'devise_consolidation' => 'XOF',
            'logo_path' => null,
            'actif' => true,
        ]);

        $filiale = Filiale::query()->create([
            'groupe_id' => $groupe->id,
            'code' => 'ENIACL',
            'raison_sociale' => 'Enical',
            'pays' => 'CI',
            'ville' => 'Abidjan',
            'devise' => 'XOF',
            'adresse' => 'Abidjan, Côte d\'Ivoire',
            'actif' => true,
        ]);

        DB::table('core_module_filiale')->insert([
            'filiale_id' => $filiale->id,
            'module' => 'suivi',
            'actif' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $groupe;
    }

    private function semerUtilisateurs(Groupe $groupe): void
    {
        // JAMAIS Utilisateur::factory()->make() ici : meme sans persister
        // l'utilisateur, la resolution des attributs de la factory cree (et
        // persiste) sa Filiale::factory() et son Groupe::factory() par
        // defaut (BelongsTo resolu via create(), y compris sous make()) -
        // constate en seed : un second groupe/filiale fantome apparaissait.
        $motDePasse = \Illuminate\Support\Facades\Hash::make(\Database\Factories\Core\UtilisateurFactory::motDePasseClair());

        $admin = Utilisateur::query()->create([
            'filiale_id' => null,
            'nom' => 'Koné',
            'prenom' => 'Aboubacar',
            'email' => 'admin.groupe@enical-ci.com',
            'password' => $motDePasse,
            'actif' => true,
        ]);
        $admin->assignRole('admin_groupe');

        $dirigeant = Utilisateur::query()->create([
            'filiale_id' => null,
            'nom' => 'Diabaté',
            'prenom' => 'Fatou',
            'email' => 'dirigeant.groupe@enical-ci.com',
            'password' => $motDePasse,
            'actif' => true,
        ]);
        $dirigeant->assignRole('dirigeant_groupe');

        $dg = Utilisateur::query()->create([
            'filiale_id' => self::FILIALE_ID,
            'nom' => 'Tano',
            'prenom' => 'Yves',
            'email' => 'dg.enical@enical-ci.com',
            'password' => $motDePasse,
            'actif' => true,
        ]);
        $dg->assignRole('dg_filiale');

        $this->respco = Utilisateur::query()->create([
            'filiale_id' => self::FILIALE_ID,
            'nom' => 'Koffi',
            'prenom' => 'Aïcha',
            'email' => 'respco.enical@enical-ci.com',
            'password' => $motDePasse,
            'actif' => true,
        ]);
        $this->respco->assignRole('responsable_commercial');

        $prenomsCommerciaux = ['Jean Bamba', 'Marc Ouattara', 'Fatoumata Gnamien'];
        foreach ($prenomsCommerciaux as $i => $nomComplet) {
            [$prenom, $nom] = explode(' ', $nomComplet, 2);
            $commercial = Utilisateur::query()->create([
                'filiale_id' => self::FILIALE_ID,
                'nom' => $nom,
                'prenom' => $prenom,
                'email' => sprintf('commercial%d.enical@enical-ci.com', $i + 1),
                'password' => $motDePasse,
                'actif' => true,
            ]);
            $commercial->assignRole('commercial');
            $this->commerciaux[sprintf('c%d', $i + 1)] = $commercial;
        }

        $this->equipe = Equipe::query()->create([
            'filiale_id' => self::FILIALE_ID,
            'libelle' => 'Équipe Commerciale Abidjan',
            'responsable_id' => $this->respco->id,
            'actif' => true,
            'created_by' => $this->respco->id,
            'updated_by' => $this->respco->id,
        ]);

        Utilisateur::query()
            ->whereIn('id', array_map(fn (Utilisateur $u): int => $u->id, [$dg, $this->respco, ...$this->commerciaux]))
            ->update(['equipe_id' => $this->equipe->id]);
    }

    /**
     * @return array{0: CategorieSolution, 1: CategorieSolution, 2: CategorieSolution, 3: CategorieSolution}
     */
    private function semerCategoriesSolution(): array
    {
        $libelles = ['Téléphonie IP', 'Connectivité & Réseaux', 'Cybersécurité', 'Cloud & Hébergement'];

        $categories = [];
        foreach ($libelles as $i => $libelle) {
            $categories[] = CategorieSolution::query()->create([
                'filiale_id' => self::FILIALE_ID,
                'libelle' => $libelle,
                'ordre' => $i,
                'actif' => true,
            ]);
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
            ['categorie' => $telephonie, 'reference' => 'TEL-LIC-SIP', 'designation' => 'Licence trunk SIP (par canal)', 'type' => 'licence', 'prix_ht' => 25_000, 'recurrent' => true, 'periodicite' => 'mensuel'],
            ['categorie' => $reseau, 'reference' => 'RES-FO-100M', 'designation' => 'Liaison fibre optique dédiée 100 Mbps', 'type' => 'abonnement', 'prix_ht' => 350_000, 'recurrent' => true, 'periodicite' => 'mensuel'],
            ['categorie' => $reseau, 'reference' => 'RES-INSTALL', 'designation' => 'Installation et câblage réseau site client', 'type' => 'service', 'prix_ht' => 800_000, 'recurrent' => false],
            ['categorie' => $securite, 'reference' => 'SEC-FIREWALL', 'designation' => 'Pare-feu nouvelle génération + supervision', 'type' => 'materiel', 'prix_ht' => 3_200_000, 'recurrent' => false],
            ['categorie' => $securite, 'reference' => 'SEC-SOC-MENS', 'designation' => 'Supervision sécurité (SOC) mensuelle', 'type' => 'abonnement', 'prix_ht' => 450_000, 'recurrent' => true, 'periodicite' => 'mensuel'],
            ['categorie' => $cloud, 'reference' => 'CLD-SRV-VM', 'designation' => 'Serveur virtuel cloud (4 vCPU/8 Go)', 'type' => 'abonnement', 'prix_ht' => 120_000, 'recurrent' => true, 'periodicite' => 'mensuel'],
            ['categorie' => $cloud, 'reference' => 'CLD-BACKUP', 'designation' => 'Sauvegarde externalisée (1 To)', 'type' => 'abonnement', 'prix_ht' => 60_000, 'recurrent' => true, 'periodicite' => 'annuel'],
        ];

        $articles = [];
        foreach ($catalogue as $a) {
            $articles[] = Article::query()->create([
                'filiale_id' => self::FILIALE_ID,
                'categorie_solution_id' => $a['categorie']->id,
                'reference' => $a['reference'],
                'designation' => $a['designation'],
                'type' => $a['type'],
                'unite' => 'unite',
                'prix_ht' => $a['prix_ht'],
                'taux_tva' => '18.00',
                'remise_max' => '15.00',
                'recurrent' => $a['recurrent'],
                'periodicite' => $a['periodicite'] ?? null,
                'duree_engagement_defaut' => $a['recurrent'] ? 12 : null,
                'actif' => true,
                'created_by' => $this->respco->id,
                'updated_by' => $this->respco->id,
            ]);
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
            $types[] = TypeActivite::query()->create([
                'filiale_id' => self::FILIALE_ID,
                'libelle' => $t['libelle'],
                'ordre' => $i,
                'compte_rdv' => $t['compte_rdv'],
                'actif' => true,
            ]);
        }

        return $types;
    }

    /**
     * @return array<int, OrigineContact>
     */
    private function semerOriginesContact(): array
    {
        $libelles = ['Appel entrant', 'Recommandation client', 'Site web', 'Salon professionnel'];

        $origines = [];
        foreach ($libelles as $i => $libelle) {
            $origines[] = OrigineContact::query()->create([
                'filiale_id' => self::FILIALE_ID,
                'libelle' => $libelle,
                'ordre' => $i,
                'actif' => true,
            ]);
        }

        return $origines;
    }

    private function semerMotifPerte(): MotifPerte
    {
        return MotifPerte::query()->create([
            'filiale_id' => self::FILIALE_ID,
            'libelle' => "Choix d'un concurrent",
            'ordre' => 0,
            'actif' => true,
        ]);
    }

    /**
     * @return \Illuminate\Support\Collection<int, Tiers>
     */
    private function semerTiers(): \Illuminate\Support\Collection
    {
        $entreprises = [
            ['raison_sociale' => 'SIVOP Industries', 'activite' => 'Industrie agroalimentaire', 'statut' => 'client'],
            ['raison_sociale' => 'Groupe Atlantique BTP', 'activite' => 'BTP & Construction', 'statut' => 'client'],
            ['raison_sociale' => 'Pharma Ivoire SA', 'activite' => 'Santé & Pharmacie', 'statut' => 'client'],
            ['raison_sociale' => 'Banque Horizon CI', 'activite' => 'Finance & Banque', 'statut' => 'client'],
            ['raison_sociale' => 'Cocoa Trade International', 'activite' => 'Négoce agricole', 'statut' => 'prospect'],
            ['raison_sociale' => 'Transport Express Abidjan', 'activite' => 'Transport & Logistique', 'statut' => 'prospect'],
            ['raison_sociale' => 'Hôtel Lagune Plaza', 'activite' => 'Hôtellerie', 'statut' => 'prospect'],
            ['raison_sociale' => 'Clinique Les Palmiers', 'activite' => 'Santé & Pharmacie', 'statut' => 'prospect'],
            ['raison_sociale' => 'Distribution Alpha CI', 'activite' => 'Grande distribution', 'statut' => 'prospect'],
            ['raison_sociale' => 'Cabinet Juridique Yao & Associés', 'activite' => 'Services juridiques', 'statut' => 'prospect'],
            ['raison_sociale' => 'Usine Textile Ivoirienne', 'activite' => 'Textile', 'statut' => 'prospect'],
            ['raison_sociale' => 'Groupe Scolaire Excellence', 'activite' => 'Éducation', 'statut' => 'prospect'],
            ['raison_sociale' => 'Assurances Fraternité', 'activite' => 'Assurance', 'statut' => 'client'],
            ['raison_sociale' => 'Port Autonome Services', 'activite' => 'Logistique portuaire', 'statut' => 'prospect'],
            ['raison_sociale' => 'Mines & Carrières du Sud', 'activite' => 'Mines & Carrières', 'statut' => 'prospect'],
            ['raison_sociale' => 'Agro Plantations Réunies', 'activite' => 'Agro-industrie', 'statut' => 'prospect'],
            ['raison_sociale' => 'Immobilière des Lagunes', 'activite' => 'Immobilier', 'statut' => 'prospect'],
            ['raison_sociale' => 'Garage Central Motors', 'activite' => 'Automobile', 'statut' => 'prospect'],
        ];

        $commerciauxCycle = array_values($this->commerciaux);
        $tiers = collect();

        foreach ($entreprises as $i => $d) {
            $titulaire = $commerciauxCycle[$i % count($commerciauxCycle)];

            $tiers->push(Tiers::query()->create([
                'filiale_id' => self::FILIALE_ID,
                'raison_sociale' => $d['raison_sociale'],
                'activite' => $d['activite'],
                'ville' => 'Abidjan',
                'statut' => $d['statut'],
                'converti_at' => $d['statut'] === 'client' ? Carbon::now()->subDays(random_int(30, 85))->toDateString() : null,
                'titulaire_id' => $titulaire->id,
                'complete_pct' => random_int(30, 90),
                'created_by' => $titulaire->id,
                'updated_by' => $titulaire->id,
            ]));
        }

        return $tiers;
    }

    private function semerContacts(\Illuminate\Support\Collection $tousTiers): void
    {
        $prenoms = ['Jean', 'Aïcha', 'Marc', 'Fatoumata', 'Yves', 'Nadège', 'Serge', 'Aminata'];
        $noms = ['Koffi', 'Bamba', 'Tano', 'Ouattara', 'Gnamien', 'Kouassi', 'Yao', 'Traoré'];
        $fonctions = ['Directeur Général', 'Responsable Achats', 'Directeur Financier', 'Responsable IT', 'Secrétaire Générale'];

        foreach ($tousTiers->values() as $i => $tiers) {
            Contact::query()->create([
                'filiale_id' => self::FILIALE_ID,
                'tiers_id' => $tiers->id,
                'nom' => $noms[$i % count($noms)],
                'prenom' => $prenoms[$i % count($prenoms)],
                'fonction' => $fonctions[$i % count($fonctions)],
                'actif' => true,
                'created_by' => $tiers->titulaire_id,
                'updated_by' => $tiers->titulaire_id,
            ]);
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
            AffectationCompte::query()->create([
                'filiale_id' => self::FILIALE_ID,
                'tiers_id' => $tiers->id,
                'commercial_id' => $tiers->titulaire_id,
                'affecte_par' => $this->respco->id,
                'objectif' => $objectifs[$i % count($objectifs)],
                'montant_potentiel' => [8_000_000, 15_000_000, 5_000_000, 20_000_000, 3_500_000][$i % 5],
                'echeance' => Carbon::now()->addDays([15, 30, 45, 60, 20][$i % 5])->toDateString(),
                'priorite' => $priorites[$i % count($priorites)],
                'statut' => $tiers->statut === 'client' ? 'piste_ouverte' : 'affectee',
                'created_by' => $this->respco->id,
                'updated_by' => $this->respco->id,
            ]);
        }
    }

    /**
     * @return \Illuminate\Support\Collection<int, Piste>
     */
    private function semerPistes(\Illuminate\Support\Collection $tousTiers, array $origines, MotifPerte $motifPerte): \Illuminate\Support\Collection
    {
        $intitules = [
            'Refonte téléphonie IP siège + agences',
            'Déploiement fibre optique multi-sites',
            'Audit et mise à niveau sécurité réseau',
            'Migration des serveurs vers le cloud',
            "Mise en place d'une supervision SOC",
            'Extension du parc téléphonique',
            "Sauvegarde externalisée des données",
            'Installation pare-feu nouvelle génération',
            'Connexion fibre site secondaire',
            'Renouvellement contrat de supervision',
        ];

        // Repartition pensee pour un entonnoir credible sur un tableau de
        // bord de pipeline : [statut, nb_pistes, fourchette_jours_anciennete].
        $repartition = [
            ['statut' => 'qualification', 'n' => 9, 'jours' => [1, 30]],
            ['statut' => 'en_cours', 'n' => 7, 'jours' => [5, 40]],
            ['statut' => 'offre_emise', 'n' => 7, 'jours' => [10, 55]],
            ['statut' => 'negociation', 'n' => 6, 'jours' => [15, 60]],
            ['statut' => 'gagnee', 'n' => 8, 'jours' => [20, 85]],
            ['statut' => 'perdue', 'n' => 4, 'jours' => [20, 85]],
            ['statut' => 'abandonnee', 'n' => 1, 'jours' => [30, 70]],
            ['statut' => 'veille', 'n' => 2, 'jours' => [1, 20]],
        ];

        $commerciauxCycle = array_values($this->commerciaux);
        $pistes = collect();
        $compteurGlobal = 0;

        foreach ($repartition as $bloc) {
            for ($k = 0; $k < $bloc['n']; $k++) {
                $tiers = $tousTiers[$compteurGlobal % $tousTiers->count()];
                $porteur = $commerciauxCycle[$compteurGlobal % count($commerciauxCycle)];
                $joursAnciennete = random_int($bloc['jours'][0], $bloc['jours'][1]);
                $dateCreation = Carbon::now()->subDays($joursAnciennete);

                $piste = Piste::query()->create([
                    'filiale_id' => self::FILIALE_ID,
                    'tiers_id' => $tiers->id,
                    'intitule' => $intitules[$compteurGlobal % count($intitules)],
                    'budget_alloue' => [5_000_000, 12_000_000, 8_000_000, 25_000_000, 3_000_000][$compteurGlobal % 5],
                    'date_decision_estimee' => Carbon::now()->addDays(random_int(5, 60))->toDateString(),
                    'origine_contact_id' => $origines[$compteurGlobal % count($origines)]->id,
                    'date_premier_contact' => $dateCreation->toDateString(),
                    'statut' => $bloc['statut'],
                    'motif_id' => in_array($bloc['statut'], ['perdue', 'abandonnee'], true) ? $motifPerte->id : null,
                    'concurrence' => ['oui', 'non', 'inconnu'][$compteurGlobal % 3],
                    'porteur_id' => $porteur->id,
                    'archive' => false,
                    'created_by' => $porteur->id,
                    'updated_by' => $porteur->id,
                ]);

                // Horodatage reel etale sur le trimestre (created_at est
                // reecrase par Eloquent a l'insertion ; on le recale juste
                // apres, en restant dans la meme transaction).
                DB::table('core_piste')->where('id', $piste->id)->update([
                    'created_at' => $dateCreation,
                    'updated_at' => $dateCreation->copy()->addDays(random_int(0, max(1, $joursAnciennete - 1))),
                ]);

                $pistes->push($piste);
                $compteurGlobal++;
            }
        }

        return $pistes;
    }

    private function semerActivites(\Illuminate\Support\Collection $pistes, array $typesActivite): void
    {
        $objets = [
            'Appel de découverte des besoins',
            "Présentation de l'offre commerciale",
            'Relance suite à la proposition tarifaire',
            "Point d'avancement du dossier",
            'Visite des locaux pour cadrage technique',
            'Échange sur les conditions contractuelles',
            'Démonstration de la solution proposée',
        ];

        foreach ($pistes->values() as $i => $piste) {
            // Entre 1 et 3 activites par piste, toujours anterieures a
            // aujourd'hui (RG-10) et postees a la creation de la piste.
            $nbActivites = 1 + ($i % 3);
            $ancienneteCreation = Carbon::parse($piste->created_at)->diffInDays(now());

            for ($j = 0; $j < $nbActivites; $j++) {
                $decalage = $ancienneteCreation > 1
                    ? random_int(0, (int) $ancienneteCreation - 1)
                    : 0;
                $dateHeure = Carbon::now()->subDays($decalage)->subHours(random_int(1, 20));

                Activite::query()->create([
                    'filiale_id' => self::FILIALE_ID,
                    'piste_id' => $piste->id,
                    'tiers_id' => $piste->tiers_id,
                    'type_activite_id' => $typesActivite[($i + $j) % count($typesActivite)]->id,
                    'date_heure' => $dateHeure,
                    'objet' => $objets[($i + $j) % count($objets)],
                    'compte_rendu' => 'Échange constructif, prochaine étape identifiée.',
                    'auteur_id' => $piste->porteur_id,
                    'created_by' => $piste->porteur_id,
                    'updated_by' => $piste->porteur_id,
                ]);
            }
        }
    }

    private function semerActionsSuivi(\Illuminate\Support\Collection $pistes): void
    {
        $pistesOuvertes = $pistes->whereNotIn('statut', ['gagnee', 'perdue', 'abandonnee'])->values();

        if ($pistesOuvertes->isEmpty()) {
            return;
        }

        $definitions = [
            ['libelle' => "Relancer sur l'offre envoyée", 'echeanceJours' => -6, 'statut' => 'a_faire', 'priorite' => 'haute'],
            ['libelle' => 'Envoyer la proposition tarifaire actualisée', 'echeanceJours' => -2, 'statut' => 'en_cours', 'priorite' => 'haute'],
            ['libelle' => 'Planifier la visite technique du site', 'echeanceJours' => 4, 'statut' => 'a_faire', 'priorite' => 'normale'],
            ['libelle' => 'Préparer le support de présentation', 'echeanceJours' => 9, 'statut' => 'a_faire', 'priorite' => 'normale'],
            ['libelle' => "Confirmer la signature du bon d'accord", 'echeanceJours' => -1, 'statut' => 'realisee', 'priorite' => 'basse'],
            ['libelle' => 'Qualifier le budget disponible', 'echeanceJours' => 12, 'statut' => 'a_faire', 'priorite' => 'normale'],
            ['libelle' => 'Organiser une démonstration produit', 'echeanceJours' => -3, 'statut' => 'en_cours', 'priorite' => 'haute'],
        ];

        foreach ($pistesOuvertes as $i => $piste) {
            $d = $definitions[$i % count($definitions)];

            ActionSuivi::query()->create([
                'filiale_id' => self::FILIALE_ID,
                'piste_id' => $piste->id,
                'affectation_id' => null,
                'libelle' => $d['libelle'],
                'responsable_id' => $piste->porteur_id,
                'echeance' => Carbon::now()->addDays($d['echeanceJours'])->toDateString(),
                'priorite' => $d['priorite'],
                'statut' => $d['statut'],
                'nb_reports' => 0,
                'created_by' => $piste->porteur_id,
                'updated_by' => $piste->porteur_id,
            ]);
        }
    }

    private function semerDevis(\Illuminate\Support\Collection $pistes, array $articles): void
    {
        // Correspondance statut piste -> statut devis, pour un entonnoir
        // coherent (une piste gagnee a un devis accepte, etc.).
        $correspondance = [
            'offre_emise' => 'emis',
            'negociation' => 'valide',
            'gagnee' => 'accepte',
            'perdue' => 'refuse',
        ];

        $pistesAvecDevis = $pistes->whereIn('statut', array_keys($correspondance));

        foreach ($pistesAvecDevis->values() as $i => $piste) {
            $statutDevis = $correspondance[$piste->statut];
            $lignesChoisies = [$articles[$i % 2], $articles[2 + ($i % 6)]];

            $this->creerDevisAvecLignes($piste, $statutDevis, $lignesChoisies);
        }
    }

    /**
     * @param array<int, Article> $articlesChoisis
     */
    private function creerDevisAvecLignes(Piste $piste, string $statutFinal, array $articlesChoisis): void
    {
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
            'created_by' => $piste->porteur_id,
            'updated_by' => $piste->porteur_id,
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

        if ($statutFinal !== 'brouillon') {
            $devis->forceFill([
                'statut' => $statutFinal,
                'date_emission' => Carbon::parse($piste->created_at)->addDays(random_int(2, 8))->toDateString(),
                'date_validite' => Carbon::parse($piste->created_at)->addDays(random_int(30, 60))->toDateString(),
            ])->save();
        }
    }
}

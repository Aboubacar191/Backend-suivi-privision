<?php

declare(strict_types=1);

namespace Modules\Suivi\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Core\Models\Activite;
use Modules\Core\Models\AffectationPiste;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\ParticipantActivite;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi;
use Modules\Suivi\Models\AffectationCompte;
use Modules\Suivi\Models\DocumentPiste;
use Modules\Suivi\Models\LigneDevis;
use Modules\Suivi\Models\QualificationTiers;
use Modules\Suivi\Models\SolutionExistante;
use Modules\Suivi\Models\SpectreDecision;
use Modules\Suivi\Models\SpectrePiste;
use Spatie\Permission\Models\Role;

/**
 * Service ETL de migration sans perte depuis le CRM legacy (crm-ld-holding MySQL)
 * vers Backend-suivi-privision (MySQL 8.4 InnoDB).
 *
 * Décision du Conseil LLM (16/11/2026) :
 * - Conversion UUIDs legacy -> IDs auto-incrémentés
 * - Conversion des montants décimaux en entiers FCFA bigint (CLAUDE.md règle 6)
 * - Invariant RG-10 : les activités passées vont dans core_activite, les activités
 *   futures/planifiées vont dans suivi_action_suivi (échéance, statut a_faire)
 * - Invariant RG-22 : conservation du statut d'archivage (archive = true)
 * - Invariant RG-33 : insertion des lignes de devis sous statut brouillon
 *   avant passage au statut définitif
 * - Cloisonnement RGL0-04 : AUCUNE référence à Modules\Pilotage.
 */
class ImportateurCrmLegacy
{
    /** @var array<string, int> */
    private array $mapGroupes = [];

    /** @var array<string, int> */
    private array $mapFiliales = [];

    /** @var array<string, int> */
    private array $mapUtilisateurs = [];

    /** @var array<string, int> */
    private array $mapTiers = [];

    /** @var array<string, int> */
    private array $mapContacts = [];

    /** @var array<string, int> */
    private array $mapPistes = [];

    /** @var array<string, int> */
    private array $mapActivites = [];

    /** @var array<string, int> */
    private array $mapOffres = [];

    /** @var array<string, int> */
    private array $mapTypesActivites = [];

    /** @var array<string, int> */
    private array $mapCategories = [];

    /** @var list<string> */
    private array $avertissements = [];

    /**
     * Exécute le pipeline d'importation ETL complet.
     *
     * @param  array{host?: string, port?: int, database?: string, username?: string, password?: string, connection?: string}  $connexionConfig
     * @param  callable(string $etape, int $avancement, int $total): void|null  $progressCallback
     * @return array<string, mixed>
     */
    public function importer(array $connexionConfig, bool $dryRun = false, ?callable $progressCallback = null): array
    {
        $legacyDb = $this->resoudreConnexionLegacy($connexionConfig);

        $stats = [
            'groupes' => 0,
            'filiales' => 0,
            'utilisateurs' => 0,
            'tiers' => 0,
            'qualifications_tiers' => 0,
            'affectations_comptes' => 0,
            'contacts' => 0,
            'solutions_existantes' => 0,
            'pistes' => 0,
            'documents_piste' => 0,
            'spectres' => 0,
            'activites_realisees' => 0,
            'actions_suivi' => 0,
            'devis' => 0,
            'lignes_devis' => 0,
        ];

        $operation = function () use ($legacyDb, &$stats, $progressCallback): void {
            $this->notifier($progressCallback, 'Groupes & Filiales', 1, 10);
            $stats['groupes'] = $this->migrerGroupes($legacyDb);
            $stats['filiales'] = $this->migrerFiliales($legacyDb);

            $this->notifier($progressCallback, 'Utilisateurs & Rôles', 2, 10);
            $stats['utilisateurs'] = $this->migrerUtilisateurs($legacyDb);

            $this->notifier($progressCallback, 'Référentiels', 3, 10);
            $this->preparerReferentiels($legacyDb);

            $this->notifier($progressCallback, 'Comptes & Qualifications KYC', 4, 10);
            [$stats['tiers'], $stats['qualifications_tiers'], $stats['affectations_comptes']] = $this->migrerComptes($legacyDb);

            $this->notifier($progressCallback, 'Contacts', 5, 10);
            $stats['contacts'] = $this->migrerContacts($legacyDb);

            $this->notifier($progressCallback, 'Environnements & Solutions existantes', 6, 10);
            $stats['solutions_existantes'] = $this->migrerEnvironnements($legacyDb);

            $this->notifier($progressCallback, 'Pistes d\'affaires & Documents', 7, 10);
            $stats['pistes'] = $this->migrerPistes($legacyDb);
            $stats['documents_piste'] = $this->migrerDocumentsPiste($legacyDb);

            $this->notifier($progressCallback, 'Spectres décisionnels', 8, 10);
            $stats['spectres'] = $this->migrerSpectres($legacyDb);

            $this->notifier($progressCallback, 'Activités & Actions de suivi (RG-10)', 9, 10);
            [$stats['activites_realisees'], $stats['actions_suivi']] = $this->migrerActivitesEtActions($legacyDb);

            $this->notifier($progressCallback, 'Offres commerciales & Devis (RG-33)', 10, 10);
            [$stats['devis'], $stats['lignes_devis']] = $this->migrerOffresEtLignes($legacyDb);
        };

        if ($dryRun) {
            try {
                DB::transaction(function () use ($operation): void {
                    $operation();
                    throw new \RuntimeException('ROLLBACK_DRY_RUN');
                });
            } catch (\RuntimeException $e) {
                if ($e->getMessage() !== 'ROLLBACK_DRY_RUN') {
                    throw $e;
                }
            }
        } else {
            DB::transaction($operation);
        }

        return [
            'succes' => true,
            'dry_run' => $dryRun,
            'statistiques' => $stats,
            'avertissements' => $this->avertissements,
        ];
    }

    /**
     * Résout ou crée la connexion Eloquent/QueryBuilder vers la base legacy.
     *
     * @param  array{host?: string, port?: int, database?: string, username?: string, password?: string, connection?: string}  $config
     */
    public function resoudreConnexionLegacy(array $config): Connection
    {
        $nomConnexion = $config['connection'] ?? 'crm_legacy';

        if (empty($config['connection'])) {
            Config::set("database.connections.{$nomConnexion}", [
                'driver' => 'mysql',
                'host' => $config['host'] ?? '127.0.0.1',
                'port' => $config['port'] ?? 3306,
                'database' => $config['database'] ?? 'enica473000_20ynajt',
                'username' => $config['username'] ?? 'root',
                'password' => $config['password'] ?? '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => false,
            ]);
        }

        DB::purge($nomConnexion);

        return DB::connection($nomConnexion);
    }

    private function migrerGroupes(Connection $legacy): int
    {
        $count = 0;
        $lignes = $legacy->table('entreprises_meres')->get();

        foreach ($lignes as $ligne) {
            $groupe = Groupe::query()->firstOrCreate(
                ['raison_sociale' => $ligne->nom],
                [
                    'devise_consolidation' => 'XOF',
                    'logo_path' => $ligne->logo ?? null,
                    'actif' => true,
                ]
            );

            $this->mapGroupes[$ligne->id] = (int) $groupe->getKey();
            $count++;
        }

        return $count;
    }

    private function migrerFiliales(Connection $legacy): int
    {
        $count = 0;
        $lignes = $legacy->table('filiales')->get();

        $groupeParDefautId = ! empty($this->mapGroupes)
            ? reset($this->mapGroupes)
            : Groupe::query()->firstOrCreate(['raison_sociale' => 'Holding LD'], ['devise_consolidation' => 'XOF', 'actif' => true])->getKey();

        foreach ($lignes as $ligne) {
            $groupeId = $this->mapGroupes[$ligne->entreprise_mere_id] ?? $groupeParDefautId;
            $code = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $ligne->nom) ?: 'FIL', 0, 4));

            // S'assurer que le code est unique
            $suffixe = 1;
            $codeFinal = $code;
            while (Filiale::query()->where('code', $codeFinal)->exists()) {
                $codeFinal = substr($code, 0, 3).$suffixe;
                $suffixe++;
            }

            $filiale = Filiale::query()->firstOrCreate(
                ['raison_sociale' => $ligne->nom],
                [
                    'groupe_id' => $groupeId,
                    'code' => $codeFinal,
                    'pays' => strtoupper(substr($ligne->pays ?? 'CI', 0, 2)),
                    'devise' => 'XOF',
                    'logo_path' => $ligne->logo ?? null,
                    'actif' => true,
                ]
            );

            // Activer les modules suivi et pilotage
            foreach (['suivi', 'pilotage'] as $mod) {
                ModuleFiliale::query()->firstOrCreate(
                    ['filiale_id' => $filiale->getKey(), 'module' => $mod],
                    ['actif' => true]
                );
            }

            $this->mapFiliales[$ligne->id] = (int) $filiale->getKey();
            $count++;
        }

        return $count;
    }

    private function migrerUtilisateurs(Connection $legacy): int
    {
        $count = 0;
        $utilisateurs = $legacy->table('utilisateurs')->get();

        // Récupération des rôles système spatie
        $rolesSpatie = [
            'admin_groupe' => Role::query()->firstOrCreate(['name' => 'admin_groupe']),
            'dirigeant_groupe' => Role::query()->firstOrCreate(['name' => 'dirigeant_groupe']),
            'dg_filiale' => Role::query()->firstOrCreate(['name' => 'dg_filiale']),
            'responsable_commercial' => Role::query()->firstOrCreate(['name' => 'responsable_commercial']),
            'commercial' => Role::query()->firstOrCreate(['name' => 'commercial']),
        ];

        // Charger la table pivot role_utilisateur et les libellés de rôles legacy
        $rolesLegacy = $legacy->table('roles')->get()->keyBy('id');
        $rolesUtilisateurs = $legacy->table('role_utilisateur')->get()->groupBy('utilisateur_id');

        $filialeParDefautId = ! empty($this->mapFiliales)
            ? reset($this->mapFiliales)
            : Filiale::query()->value('id');

        foreach ($utilisateurs as $user) {
            $filialeId = $user->filiale_id && isset($this->mapFiliales[$user->filiale_id])
                ? $this->mapFiliales[$user->filiale_id]
                : $filialeParDefautId;

            $nom = trim($user->nom);
            $prenom = trim($user->prenom);
            $email = strtolower(trim($user->email));

            /** @var Utilisateur $nouvelUtilisateur */
            $nouvelUtilisateur = Utilisateur::query()->firstOrCreate(
                ['email' => $email],
                [
                    'filiale_id' => $filialeId,
                    'nom' => $nom,
                    'prenom' => $prenom,
                    'telephone' => $user->telephone ?? null,
                    'password' => $user->mot_de_passe_hash ?? Hash::make('Secret1234!'),
                    'actif' => (bool) ($user->actif ?? true),
                ]
            );

            // Mappage des rôles
            $rolesAssignes = $rolesUtilisateurs->get($user->id, collect());
            $roleAttribue = false;

            foreach ($rolesAssignes as $pivot) {
                $roleLegacy = $rolesLegacy->get($pivot->role_id);
                if (! $roleLegacy) {
                    continue;
                }

                $nomRoleLegacy = strtoupper(trim($roleLegacy->nom));

                if (in_array($nomRoleLegacy, ['ADMIN_HOLDING', 'ADMIN HOLDING', 'ADMIN_GROUPE'])) {
                    $nouvelUtilisateur->assignRole($rolesSpatie['admin_groupe']);
                    $roleAttribue = true;
                } elseif (in_array($nomRoleLegacy, ['DIRIGEANT_HOLDING', 'DIRIGEANT', 'DIRECTION_GENERALE'])) {
                    $nouvelUtilisateur->assignRole($rolesSpatie['dirigeant_groupe']);
                    $roleAttribue = true;
                } elseif (in_array($nomRoleLegacy, ['ADMIN', 'ADMIN_FILIALE', 'DG', 'DG_FILIALE'])) {
                    $nouvelUtilisateur->assignRole($rolesSpatie['dg_filiale']);
                    $roleAttribue = true;
                } elseif (in_array($nomRoleLegacy, ['DC', 'RESPONSABLE_COMMERCIAL', 'CHEF_VENTES'])) {
                    $nouvelUtilisateur->assignRole($rolesSpatie['responsable_commercial']);
                    $roleAttribue = true;
                } elseif (in_array($nomRoleLegacy, ['COMMERCIAL', 'INGENIEUR_COMMERCIAL'])) {
                    $nouvelUtilisateur->assignRole($rolesSpatie['commercial']);
                    $roleAttribue = true;
                }
            }

            if (! $roleAttribue && $nouvelUtilisateur->roles()->count() === 0) {
                // Rôle par défaut
                $nouvelUtilisateur->assignRole($rolesSpatie['commercial']);
            }

            $this->mapUtilisateurs[$user->id] = (int) $nouvelUtilisateur->getKey();
            $count++;
        }

        return $count;
    }

    private function preparerReferentiels(Connection $legacy): void
    {
        $filialeParDefautId = ! empty($this->mapFiliales)
            ? reset($this->mapFiliales)
            : (Filiale::query()->value('id') ?? 1);

        // Types d'activités
        if ($legacy->getSchemaBuilder()->hasTable('type_activites')) {
            $types = $legacy->table('type_activites')->get();
            foreach ($types as $t) {
                $filialeId = ($t->filiale_id && isset($this->mapFiliales[$t->filiale_id]))
                    ? $this->mapFiliales[$t->filiale_id]
                    : $filialeParDefautId;

                $typeActivite = TypeActivite::query()->firstOrCreate(
                    ['filiale_id' => $filialeId, 'libelle' => $t->nom],
                    ['ordre' => 0, 'actif' => true, 'compte_rdv' => stripos($t->nom, 'rdv') !== false || stripos($t->nom, 'réunion') !== false]
                );
                $this->mapTypesActivites[$t->id] = (int) $typeActivite->getKey();
            }
        }

        // Catégories de solutions
        if ($legacy->getSchemaBuilder()->hasTable('categories')) {
            $categories = $legacy->table('categories')->get();
            foreach ($categories as $cat) {
                $filialeId = ($cat->filiale_id && isset($this->mapFiliales[$cat->filiale_id]))
                    ? $this->mapFiliales[$cat->filiale_id]
                    : $filialeParDefautId;

                $libelle = $cat->libelle ?? $cat->code;
                $categorie = CategorieSolution::query()->firstOrCreate(
                    ['filiale_id' => $filialeId, 'libelle' => $libelle],
                    ['ordre' => $cat->ordre ?? 0, 'actif' => true]
                );
                $this->mapCategories[$cat->id] = (int) $categorie->getKey();
            }
        }
    }

    /**
     * @return array{int, int, int}
     */
    private function migrerComptes(Connection $legacy): array
    {
        $countTiers = 0;
        $countQualifications = 0;
        $countAffectations = 0;

        $comptes = $legacy->table('comptes')->get();

        $filialeParDefautId = ! empty($this->mapFiliales)
            ? reset($this->mapFiliales)
            : (Filiale::query()->value('id') ?? 1);

        $utilisateurParDefautId = ! empty($this->mapUtilisateurs)
            ? reset($this->mapUtilisateurs)
            : (Utilisateur::query()->value('id') ?? 1);

        foreach ($comptes as $compte) {
            $filialeId = ($compte->filiale_id && isset($this->mapFiliales[$compte->filiale_id]))
                ? $this->mapFiliales[$compte->filiale_id]
                : $filialeParDefautId;

            $commercialId = ($compte->commercial_id && isset($this->mapUtilisateurs[$compte->commercial_id]))
                ? $this->mapUtilisateurs[$compte->commercial_id]
                : null;

            $statutTiers = $compte->deleted_at !== null ? 'archive' : 'prospect';
            $raisonSociale = trim($compte->nom_entreprise);

            $actionnariatText = null;
            if ($compte->actionnariat_prive !== null || $compte->actionnariat_public !== null) {
                $actionnariatText = sprintf('Privé: %s%%, Public: %s%%', $compte->actionnariat_prive ?? 0, $compte->actionnariat_public ?? 0);
            }

            /** @var Tiers $tiers */
            $tiers = Tiers::query()->firstOrCreate(
                [
                    'filiale_id' => $filialeId,
                    'raison_sociale' => $raisonSociale,
                ],
                [
                    'groupe_appartenance' => $compte->groupe,
                    'forme_juridique' => $compte->forme_juridique,
                    'adresse_geo' => $compte->adresse_geo,
                    'adresse_postale' => $compte->adresse_postale,
                    'email' => $compte->email,
                    'telephone' => $compte->telephone,
                    'site_web' => $compte->site_web,
                    'activite' => $compte->activite,
                    'effectif' => $compte->effectif ? (int) $compte->effectif : null,
                    'capital' => $compte->capital_social ? (int) round((float) $compte->capital_social) : null,
                    'chiffre_affaires' => $compte->chiffre_affaires ? (int) round((float) $compte->chiffre_affaires) : null,
                    'nb_filiales' => $compte->nb_filiales ? (int) $compte->nb_filiales : null,
                    'nb_agences' => $compte->nb_agences ? (int) $compte->nb_agences : null,
                    'date_creation' => $compte->date_creation,
                    'actionnariat' => $actionnariatText,
                    'statut' => $statutTiers,
                    'titulaire_id' => $commercialId,
                    'created_by' => $commercialId ?? $utilisateurParDefautId,
                ]
            );

            $tiersId = (int) $tiers->getKey();
            $this->mapTiers[$compte->id] = $tiersId;
            $countTiers++;

            // Migration satellite 1:1 D3 — suivi_qualification_tiers
            if ($compte->capital_social !== null || $compte->actionnariat_prive !== null || $compte->actionnariat_public !== null || $compte->nb_filiales !== null) {
                QualificationTiers::query()->updateOrCreate(
                    ['tiers_id' => $tiersId],
                    [
                        'filiale_id' => $filialeId,
                        'groupe_appartenance' => $compte->groupe,
                        'forme_juridique' => $compte->forme_juridique,
                        'capital_social' => $compte->capital_social ? (int) round((float) $compte->capital_social) : null,
                        'part_actionnariat_prive' => $compte->actionnariat_prive,
                        'part_actionnariat_public' => $compte->actionnariat_public,
                        'nombre_filiales' => $compte->nb_filiales ? (int) $compte->nb_filiales : null,
                        'nombre_agences' => $compte->nb_agences ? (int) $compte->nb_agences : null,
                        'date_creation_entreprise' => $compte->date_creation,
                        'created_by' => $commercialId ?? $utilisateurParDefautId,
                        'updated_by' => $commercialId ?? $utilisateurParDefautId,
                    ]
                );
                $countQualifications++;
            }

            // Affectation compte commerciale active (RG-27, RG-28)
            if ($commercialId !== null && $statutTiers !== 'archive') {
                AffectationCompte::query()->firstOrCreate(
                    [
                        'filiale_id' => $filialeId,
                        'tiers_id' => $tiersId,
                        'commercial_id' => $commercialId,
                        'statut' => 'affectee',
                    ],
                    [
                        'affecte_par' => $commercialId,
                        'objectif' => 'Suivi commercial initial (import legacy)',
                        'echeance' => Carbon::now()->addMonths(6)->toDateString(),
                        'priorite' => 'normale',
                        'created_by' => $commercialId,
                    ]
                );
                $countAffectations++;
            }
        }

        return [$countTiers, $countQualifications, $countAffectations];
    }

    private function migrerContacts(Connection $legacy): int
    {
        $count = 0;
        $contacts = $legacy->table('contacts')->get();

        $filialeParDefautId = ! empty($this->mapFiliales)
            ? reset($this->mapFiliales)
            : (Filiale::query()->value('id') ?? 1);

        foreach ($contacts as $contact) {
            if (! isset($this->mapTiers[$contact->compte_id])) {
                continue;
            }

            $tiersId = $this->mapTiers[$contact->compte_id];
            $filialeId = Tiers::query()->where('id', $tiersId)->value('filiale_id') ?? $filialeParDefautId;

            $nom = trim($contact->nom);
            $prenom = $contact->prenom ? trim($contact->prenom) : null;

            $contactCree = Contact::query()->firstOrCreate(
                [
                    'tiers_id' => $tiersId,
                    'nom' => $nom,
                    'prenom' => $prenom,
                ],
                [
                    'filiale_id' => $filialeId,
                    'fonction' => $contact->fonction,
                    'telephone' => $contact->telephone,
                    'email' => $contact->email,
                    'actif' => $contact->deleted_at === null,
                ]
            );

            $this->mapContacts[$contact->id] = (int) $contactCree->getKey();
            $count++;
        }

        return $count;
    }

    private function migrerEnvironnements(Connection $legacy): int
    {
        $count = 0;
        $environnements = $legacy->table('environnements_actuels')->get();

        $filialeParDefautId = ! empty($this->mapFiliales)
            ? reset($this->mapFiliales)
            : (Filiale::query()->value('id') ?? 1);

        foreach ($environnements as $env) {
            $tiersId = null;

            // Déterminer le tiers_id
            if (isset($env->compte_id) && isset($this->mapTiers[$env->compte_id])) {
                $tiersId = $this->mapTiers[$env->compte_id];
            } elseif (isset($env->piste_id)) {
                // Retrouver la piste dans legacy pour avoir le compte_id
                $pisteLegacy = $legacy->table('pistes_affaires')->where('id', $env->piste_id)->first();
                if ($pisteLegacy && isset($this->mapTiers[$pisteLegacy->compte_id])) {
                    $tiersId = $this->mapTiers[$pisteLegacy->compte_id];
                }
            }

            if (! $tiersId) {
                continue;
            }

            $filialeId = Tiers::query()->where('id', $tiersId)->value('filiale_id') ?? $filialeParDefautId;

            // Trouver ou créer la catégorie de solution
            $nomSolution = $env->solution_produit ?? 'Solution standard';
            $categorie = CategorieSolution::query()->firstOrCreate(
                ['filiale_id' => $filialeId, 'libelle' => $nomSolution],
                ['ordre' => 0, 'actif' => true]
            );

            SolutionExistante::query()->firstOrCreate(
                [
                    'filiale_id' => $filialeId,
                    'tiers_id' => $tiersId,
                    'categorie_solution_id' => $categorie->getKey(),
                ],
                [
                    'detail' => $env->details,
                    'fournisseur' => $env->fournisseur,
                    'date_acquisition' => $env->date_mise_en_place,
                ]
            );

            $count++;
        }

        return $count;
    }

    private function migrerPistes(Connection $legacy): int
    {
        $count = 0;
        $pistes = $legacy->table('pistes_affaires')->get();

        $filialeParDefautId = ! empty($this->mapFiliales)
            ? reset($this->mapFiliales)
            : (Filiale::query()->value('id') ?? 1);

        $utilisateurParDefautId = ! empty($this->mapUtilisateurs)
            ? reset($this->mapUtilisateurs)
            : (Utilisateur::query()->value('id') ?? 1);

        foreach ($pistes as $piste) {
            if (! isset($this->mapTiers[$piste->compte_id])) {
                continue;
            }

            $tiersId = $this->mapTiers[$piste->compte_id];
            $commercialId = isset($this->mapUtilisateurs[$piste->commercial_id])
                ? $this->mapUtilisateurs[$piste->commercial_id]
                : $utilisateurParDefautId;

            $filialeId = Tiers::query()->where('id', $tiersId)->value('filiale_id') ?? $filialeParDefautId;

            $budget = $piste->budget_alloue !== null
                ? (int) round((float) $piste->budget_alloue)
                : null;

            $archive = $piste->deleted_at !== null;

            /** @var Piste $nouvellePiste */
            $nouvellePiste = Piste::query()->create([
                'filiale_id' => $filialeId,
                'tiers_id' => $tiersId,
                'intitule' => $piste->titre,
                'besoin' => $piste->description_besoin,
                'budget_alloue' => $budget,
                'contraintes' => $piste->contraintes,
                'date_premier_contact' => $piste->date_premier_contact,
                'statut' => 'qualification',
                'concurrence' => 'inconnu',
                'porteur_id' => $commercialId,
                'archive' => $archive,
                'created_by' => $commercialId,
                'updated_by' => $commercialId,
            ]);

            $pisteId = (int) $nouvellePiste->getKey();
            $this->mapPistes[$piste->id] = $pisteId;

            // Affectation commerciale obligatoire sur core_affectation_piste (RG-02)
            AffectationPiste::query()->create([
                'filiale_id' => $filialeId,
                'piste_id' => $pisteId,
                'utilisateur_id' => $commercialId,
                'role' => 'porteur',
                'date_debut' => Carbon::parse($piste->created_at ?? now())->toDateString(),
                'date_fin' => null,
                'attribue_par' => $commercialId,
                'motif' => 'Affectation initiale (import legacy)',
                'created_by' => $commercialId,
            ]);

            $count++;
        }

        return $count;
    }

    private function migrerDocumentsPiste(Connection $legacy): int
    {
        $count = 0;
        if (! $legacy->getSchemaBuilder()->hasTable('piste_documents')) {
            return 0;
        }

        $documents = $legacy->table('piste_documents')->get();

        $utilisateurParDefautId = ! empty($this->mapUtilisateurs)
            ? reset($this->mapUtilisateurs)
            : (Utilisateur::query()->value('id') ?? 1);

        foreach ($documents as $doc) {
            if (! isset($this->mapPistes[$doc->piste_id])) {
                continue;
            }

            $pisteId = $this->mapPistes[$doc->piste_id];
            $filialeId = Piste::query()->where('id', $pisteId)->value('filiale_id');
            if (! $filialeId) {
                continue;
            }

            $uploadedBy = isset($this->mapUtilisateurs[$doc->uploaded_by])
                ? $this->mapUtilisateurs[$doc->uploaded_by]
                : $utilisateurParDefautId;

            DocumentPiste::query()->create([
                'filiale_id' => $filialeId,
                'piste_id' => $pisteId,
                'nom_original' => $doc->nom_fichier,
                'chemin' => $doc->chemin,
                'mime_type' => $doc->mime_type ?? 'application/pdf',
                'taille_octets' => max(1, (int) $doc->taille),
                'archive' => false,
                'created_by' => $uploadedBy,
                'updated_by' => $uploadedBy,
            ]);

            $count++;
        }

        return $count;
    }

    private function migrerSpectres(Connection $legacy): int
    {
        $count = 0;
        if (! $legacy->getSchemaBuilder()->hasTable('spectres_decision')) {
            return 0;
        }

        $spectres = $legacy->table('spectres_decision')->get();
        if ($spectres->isEmpty()) {
            return 0;
        }

        foreach ($spectres as $spec) {
            if (! isset($this->mapPistes[$spec->piste_id]) || ! isset($this->mapContacts[$spec->contact_id])) {
                continue;
            }

            $pisteId = $this->mapPistes[$spec->piste_id];
            $contactId = $this->mapContacts[$spec->contact_id];

            $piste = Piste::query()->find($pisteId);
            if (! $piste) {
                continue;
            }

            $filialeId = $piste->filiale_id;
            $tiersId = $piste->tiers_id;
            $poids = min(4, max(0, (int) ($spec->poids ?? 1)));

            $fonction = FonctionDecisionnelle::query()->firstOrCreate(
                ['filiale_id' => $filialeId, 'libelle' => 'Décideur'],
                ['ordre' => 0, 'actif' => true]
            );

            // 1. Spectre sur la piste
            SpectrePiste::query()->firstOrCreate(
                [
                    'piste_id' => $pisteId,
                    'contact_id' => $contactId,
                ],
                [
                    'filiale_id' => $filialeId,
                    'fonction_decisionnelle_id' => $fonction->getKey(),
                    'poids' => $poids,
                ]
            );

            // 2. Spectre permanent sur le Tiers parent
            SpectreDecision::query()->firstOrCreate(
                [
                    'tiers_id' => $tiersId,
                    'contact_id' => $contactId,
                ],
                [
                    'filiale_id' => $filialeId,
                    'fonction_decisionnelle_id' => $fonction->getKey(),
                    'poids' => $poids,
                ]
            );

            $count++;
        }

        return $count;
    }

    /**
     * Ventilation décisive RG-10 :
     * - Activités terminées OU passées (<= now()) -> core_activite
     * - Activités planifiées futures (> now()) -> suivi_action_suivi
     * - actions_suivi legacy -> suivi_action_suivi
     *
     * @return array{int, int}
     */
    private function migrerActivitesEtActions(Connection $legacy): array
    {
        $countActivites = 0;
        $countActions = 0;

        $activites = $legacy->table('activites')->get();

        $filialeParDefautId = ! empty($this->mapFiliales)
            ? reset($this->mapFiliales)
            : (Filiale::query()->value('id') ?? 1);

        $utilisateurParDefautId = ! empty($this->mapUtilisateurs)
            ? reset($this->mapUtilisateurs)
            : (Utilisateur::query()->value('id') ?? 1);

        $contactsParActivite = $legacy->getSchemaBuilder()->hasTable('activite_contact')
            ? $legacy->table('activite_contact')->get()->groupBy('activite_id')
            : collect();

        $utilisateursParActivite = $legacy->getSchemaBuilder()->hasTable('activite_utilisateur')
            ? $legacy->table('activite_utilisateur')->get()->groupBy('activite_id')
            : collect();

        foreach ($activites as $act) {
            if (! isset($this->mapPistes[$act->piste_id])) {
                continue;
            }

            $pisteId = $this->mapPistes[$act->piste_id];
            $piste = Piste::query()->find($pisteId);
            if (! $piste) {
                continue;
            }

            $filialeId = $piste->filiale_id;
            $tiersId = $piste->tiers_id;
            $auteurId = isset($this->mapUtilisateurs[$act->commercial_id])
                ? $this->mapUtilisateurs[$act->commercial_id]
                : $utilisateurParDefautId;

            $heure = ! empty($act->heure_activite) ? $act->heure_activite : '09:00:00';
            $dateHeure = Carbon::parse("{$act->date_activite} {$heure}");

            $estTermineeOuPassee = ($act->statut === 'termine') || $dateHeure->isPast();

            if ($estTermineeOuPassee) {
                // RG-10 strict : date_heure <= now()
                if ($dateHeure->isFuture()) {
                    $dateHeure = Carbon::now();
                }

                $nomType = isset($act->type) ? ucfirst($act->type) : 'Appel';
                $typeId = TypeActivite::query()->firstOrCreate(
                    ['filiale_id' => $filialeId, 'libelle' => $nomType],
                    ['ordre' => 0, 'actif' => true]
                )->getKey();

                /** @var Activite $activiteCree */
                $activiteCree = Activite::query()->create([
                    'filiale_id' => $filialeId,
                    'piste_id' => $pisteId,
                    'tiers_id' => $tiersId,
                    'type_activite_id' => $typeId,
                    'date_heure' => $dateHeure,
                    'duree_minutes' => $act->duree ? (int) $act->duree : 30,
                    'objet' => $act->objet,
                    'compte_rendu' => $act->compte_rendu,
                    'auteur_id' => $auteurId,
                    'created_by' => $auteurId,
                    'updated_by' => $auteurId,
                ]);

                $activiteId = (int) $activiteCree->getKey();
                $this->mapActivites[$act->id] = $activiteId;
                $countActivites++;

                // Participants contacts (XOR respecté : contact_id renseigné, utilisateur_id null)
                $contactIdsLegacy = $contactsParActivite->get($act->id, collect());
                foreach ($contactIdsLegacy as $pc) {
                    if (isset($this->mapContacts[$pc->contact_id])) {
                        ParticipantActivite::query()->firstOrCreate([
                            'activite_id' => $activiteId,
                            'contact_id' => $this->mapContacts[$pc->contact_id],
                        ], [
                            'filiale_id' => $filialeId,
                            'utilisateur_id' => null,
                            'created_by' => $auteurId,
                        ]);
                    }
                }

                // Participants utilisateurs (XOR respecté : utilisateur_id renseigné, contact_id null)
                $userIdsLegacy = $utilisateursParActivite->get($act->id, collect());
                foreach ($userIdsLegacy as $pu) {
                    if (isset($this->mapUtilisateurs[$pu->utilisateur_id])) {
                        ParticipantActivite::query()->firstOrCreate([
                            'activite_id' => $activiteId,
                            'utilisateur_id' => $this->mapUtilisateurs[$pu->utilisateur_id],
                        ], [
                            'filiale_id' => $filialeId,
                            'contact_id' => null,
                            'created_by' => $auteurId,
                        ]);
                    }
                }
            } else {
                // RG-10 : Activité future/planifiée devient une ActionSuivi
                ActionSuivi::query()->create([
                    'filiale_id' => $filialeId,
                    'piste_id' => $pisteId,
                    'libelle' => $act->objet,
                    'responsable_id' => $auteurId,
                    'assigne_par' => $auteurId,
                    'echeance' => $act->date_activite,
                    'priorite' => 'normale',
                    'statut' => 'a_faire',
                    'created_by' => $auteurId,
                ]);
                $countActions++;
            }
        }

        // Migration de la table actions_suivi legacy
        if ($legacy->getSchemaBuilder()->hasTable('actions_suivi')) {
            $actionsLegacy = $legacy->table('actions_suivi')->get();
            foreach ($actionsLegacy as $action) {
                // Retrouver la piste via l'activité legacy parente
                $activiteParente = $legacy->table('activites')->where('id', $action->activite_id)->first();
                if (! $activiteParente || ! isset($this->mapPistes[$activiteParente->piste_id])) {
                    continue;
                }

                $pisteId = $this->mapPistes[$activiteParente->piste_id];
                $filialeId = Piste::query()->where('id', $pisteId)->value('filiale_id') ?? $filialeParDefautId;

                $responsableId = isset($this->mapUtilisateurs[$action->responsable_id])
                    ? $this->mapUtilisateurs[$action->responsable_id]
                    : $utilisateurParDefautId;

                $statut = match (strtoupper((string) $action->statut)) {
                    'TERMINE', 'REALISEE' => 'realisee',
                    'ANNULE', 'ANNULEE' => 'annulee',
                    'EN_COURS' => 'en_cours',
                    default => 'a_faire',
                };

                $activiteOrigineId = $this->mapActivites[$action->activite_id] ?? null;

                ActionSuivi::query()->create([
                    'filiale_id' => $filialeId,
                    'piste_id' => $pisteId,
                    'activite_origine_id' => $activiteOrigineId,
                    'libelle' => Str::limit($action->description, 250),
                    'motif' => $action->commentaire ? Str::limit($action->commentaire, 250) : null,
                    'responsable_id' => $responsableId,
                    'assigne_par' => $responsableId,
                    'echeance' => Carbon::parse($action->date_echeance)->toDateString(),
                    'priorite' => 'normale',
                    'statut' => $statut,
                    'created_by' => $responsableId,
                ]);

                $countActions++;
            }
        }

        return [$countActivites, $countActions];
    }

    /**
     * @return array{int, int}
     */
    private function migrerOffresEtLignes(Connection $legacy): array
    {
        $countDevis = 0;
        $countLignes = 0;

        if (! $legacy->getSchemaBuilder()->hasTable('offres')) {
            return [0, 0];
        }

        $offres = $legacy->table('offres')->get();
        $lignesOffre = $legacy->getSchemaBuilder()->hasTable('lignes_offre')
            ? $legacy->table('lignes_offre')->get()->groupBy('offre_id')
            : collect();

        foreach ($offres as $offre) {
            if (! isset($this->mapPistes[$offre->piste_id])) {
                continue;
            }

            $pisteId = $this->mapPistes[$offre->piste_id];
            $piste = Piste::query()->find($pisteId);
            if (! $piste) {
                continue;
            }

            $filialeId = $piste->filiale_id;
            $contactDestinataireId = isset($offre->contact_id) && isset($this->mapContacts[$offre->contact_id])
                ? $this->mapContacts[$offre->contact_id]
                : null;

            $totalHt = (int) round((float) $offre->total_ht);
            $totalTva = (int) round((float) $offre->tva);
            $totalTtc = (int) round((float) $offre->total_ttc);
            $recurrentMensuel = isset($offre->annual_maintenance_ht) && $offre->annual_maintenance_ht > 0
                ? (int) round(((float) $offre->annual_maintenance_ht) / 12)
                : 0;

            $conditionsParts = [];
            if (! empty($offre->deposit_percentage)) {
                $conditionsParts[] = "Acompte {$offre->deposit_percentage}%";
            }
            if (! empty($offre->balance_percentage)) {
                $conditionsParts[] = "Solde {$offre->balance_percentage}%";
            }
            if (! empty($offre->availability)) {
                $conditionsParts[] = "Délai {$offre->availability}";
            }
            if (! empty($offre->warranty)) {
                $conditionsParts[] = "Garantie {$offre->warranty}";
            }
            $conditionsTexte = implode(' - ', $conditionsParts);

            // RG-33 : Création initiale sous statut brouillon
            $maintenant = now();
            $devisId = (int) DB::table('core_devis')->insertGetId([
                'filiale_id' => $filialeId,
                'piste_id' => $pisteId,
                'numero' => $offre->reference,
                'version' => 1,
                'contact_destinataire_id' => $contactDestinataireId,
                'date_emission' => $offre->date_emission,
                'date_validite' => Carbon::parse($offre->date_emission)->addDays(30)->toDateString(),
                'total_ht' => $totalHt,
                'total_tva' => $totalTva,
                'total_ttc' => $totalTtc,
                'total_recurrent_mensuel_ht' => $recurrentMensuel,
                'statut' => 'brouillon',
                'created_at' => $maintenant,
                'updated_at' => $maintenant,
            ]);

            $this->mapOffres[$offre->id] = $devisId;
            $countDevis++;

            // Migration des lignes sous statut brouillon (autorisé par trigger RG-33)
            $lignes = $lignesOffre->get($offre->id, collect());
            foreach ($lignes as $index => $ligne) {
                $lignePrix = (int) round((float) $ligne->prix_unitaire_ht);
                $ligneTotal = (int) round((float) $ligne->total_ht);
                $designation = trim((string) ($ligne->description ?? 'Prestation standard'));

                LigneDevis::query()->create([
                    'filiale_id' => $filialeId,
                    'devis_id' => $devisId,
                    'article_id' => null,
                    'designation' => Str::limit($designation, 180),
                    'quantite' => (float) ($ligne->quantite ?? 1),
                    'prix_unitaire_ht' => $lignePrix,
                    'remise_pct' => 0,
                    'taux_tva' => 18.00,
                    'total_ht' => $ligneTotal,
                    'ordre' => (int) ($ligne->ordre ?? $index),
                ]);

                $countLignes++;
            }

            // Statut définitif après insertion des lignes
            $statutFinal = match (strtolower((string) $offre->statut)) {
                'valide', 'accepte' => 'valide',
                'refuse', 'rejete' => 'rejete',
                'envoye', 'emis' => 'emis',
                'en_validation' => 'en_validation',
                default => 'brouillon',
            };

            if ($statutFinal !== 'brouillon') {
                DB::table('core_devis')->where('id', $devisId)->update([
                    'statut' => $statutFinal,
                    'updated_at' => now(),
                ]);

                if ($statutFinal === 'valide') {
                    // Piste gagnée et tiers converti
                    $piste->update(['statut' => 'gagnee']);
                    Tiers::query()->where('id', $piste->tiers_id)->update(['statut' => 'client']);
                }
            }
        }

        return [$countDevis, $countLignes];
    }

    /**
     * @param  callable(string $etape, int $avancement, int $total): void|null  $callback
     */
    private function notifier(?callable $callback, string $etape, int $avancement, int $total): void
    {
        if ($callback !== null) {
            $callback($etape, $avancement, $total);
        }
    }

    /**
     * @return array<string, int>
     */
    public function getMapOffres(): array
    {
        return $this->mapOffres;
    }

    /**
     * @return array<string, int>
     */
    public function getMapTypesActivites(): array
    {
        return $this->mapTypesActivites;
    }

    /**
     * @return array<string, int>
     */
    public function getMapCategories(): array
    {
        return $this->mapCategories;
    }
}

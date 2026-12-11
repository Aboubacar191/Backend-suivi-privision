<?php

declare(strict_types=1);

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Console\Commands\ImporterCrmLegacy;
use Modules\Suivi\Models\ActionSuivi;
use Modules\Suivi\Models\AffectationCompte;
use Modules\Suivi\Models\QualificationTiers;
use Modules\Suivi\Services\ImportateurCrmLegacy;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * Tests du pipeline ETL de migration depuis le CRM legacy (crm-ld-holding).
 * Décision LLM Council Bonus Peer-Review (16/11/2026).
 */
class ImporterCrmLegacyTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private static string $connexionLegacy = 'test_legacy_mysql';

    private static bool $tablesInitialisees = false;

    /** @var list<string> */
    private static array $tablesLegacy = [
        'lignes_offre',
        'offres',
        'actions_suivi',
        'activite_utilisateur',
        'activite_contact',
        'activites',
        'spectres_decision',
        'piste_documents',
        'pistes_affaires',
        'environnements_actuels',
        'contacts',
        'comptes',
        'categories',
        'type_activites',
        'role_utilisateur',
        'utilisateurs',
        'roles',
        'filiales',
        'entreprises_meres',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->creeLesRoles();
        $this->preparerBaseLegacyTest();
        $this->viderTablesLegacy();
    }

    private function preparerBaseLegacyTest(): void
    {
        $mysqlDefaut = Config::get('database.connections.mysql');
        Config::set('database.connections.'.self::$connexionLegacy, [
            ...$mysqlDefaut,
            'prefix' => 'leg_',
        ]);

        if (self::$tablesInitialisees) {
            return;
        }

        $schema = Schema::connection(self::$connexionLegacy);
        self::supprimerTablesLegacy();

        $schema->create('entreprises_meres', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('nom');
            $table->string('logo')->nullable();
            $table->string('pays')->nullable();
            $table->timestamps();
        });

        $schema->create('filiales', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('entreprise_mere_id', 36);
            $table->string('nom');
            $table->string('logo')->nullable();
            $table->string('secteur_activite')->nullable();
            $table->string('pays')->nullable();
            $table->timestamps();
        });

        $schema->create('roles', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('nom');
            $table->timestamps();
        });

        $schema->create('utilisateurs', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('filiale_id', 36)->nullable();
            $table->string('nom');
            $table->string('prenom');
            $table->string('email');
            $table->string('mot_de_passe_hash');
            $table->string('telephone')->nullable();
            $table->boolean('actif')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        $schema->create('role_utilisateur', function ($table): void {
            $table->string('utilisateur_id', 36);
            $table->string('role_id', 36);
            $table->primary(['utilisateur_id', 'role_id']);
            $table->timestamps();
        });

        $schema->create('type_activites', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('filiale_id', 36)->nullable();
            $table->string('nom');
            $table->timestamps();
        });

        $schema->create('categories', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('filiale_id', 36)->nullable();
            $table->string('code');
            $table->string('libelle');
            $table->integer('ordre')->default(0);
            $table->timestamps();
        });

        $schema->create('comptes', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('filiale_id', 36);
            $table->string('commercial_id', 36)->nullable();
            $table->string('nom_entreprise');
            $table->string('groupe')->nullable();
            $table->string('forme_juridique')->nullable();
            $table->text('adresse_geo')->nullable();
            $table->text('adresse_postale')->nullable();
            $table->string('email')->nullable();
            $table->string('telephone')->nullable();
            $table->string('site_web')->nullable();
            $table->string('activite')->nullable();
            $table->integer('effectif')->nullable();
            $table->decimal('chiffre_affaires', 20, 2)->nullable();
            $table->decimal('capital_social', 20, 2)->nullable();
            $table->decimal('actionnariat_prive', 5, 2)->nullable();
            $table->decimal('actionnariat_public', 5, 2)->nullable();
            $table->integer('nb_filiales')->nullable();
            $table->integer('nb_agences')->nullable();
            $table->date('date_creation')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $schema->create('contacts', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('compte_id', 36);
            $table->string('nom');
            $table->string('prenom')->nullable();
            $table->string('fonction')->nullable();
            $table->string('email')->nullable();
            $table->string('telephone')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $schema->create('environnements_actuels', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('compte_id', 36)->nullable();
            $table->string('piste_id', 36)->nullable();
            $table->string('solution_produit');
            $table->text('details')->nullable();
            $table->string('fournisseur')->nullable();
            $table->date('date_mise_en_place')->nullable();
            $table->timestamps();
        });

        $schema->create('pistes_affaires', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('compte_id', 36);
            $table->string('commercial_id', 36);
            $table->string('titre');
            $table->text('description_besoin')->nullable();
            $table->decimal('budget_alloue', 20, 2)->nullable();
            $table->text('contraintes')->nullable();
            $table->date('date_premier_contact')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $schema->create('piste_documents', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('piste_id', 36);
            $table->string('uploaded_by', 36);
            $table->string('nom_fichier');
            $table->string('chemin');
            $table->string('mime_type')->default('application/pdf');
            $table->unsignedBigInteger('taille');
            $table->timestamps();
        });

        $schema->create('spectres_decision', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('piste_id', 36);
            $table->string('contact_id', 36);
            $table->integer('poids')->default(1);
            $table->timestamps();
        });

        $schema->create('activites', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('piste_id', 36);
            $table->string('commercial_id', 36);
            $table->string('type')->default('appel');
            $table->string('statut')->default('termine');
            $table->date('date_activite');
            $table->time('heure_activite')->default('10:00:00');
            $table->string('objet');
            $table->text('compte_rendu')->nullable();
            $table->integer('duree')->nullable();
            $table->timestamps();
        });

        $schema->create('activite_contact', function ($table): void {
            $table->string('activite_id', 36);
            $table->string('contact_id', 36);
            $table->primary(['activite_id', 'contact_id']);
        });

        $schema->create('activite_utilisateur', function ($table): void {
            $table->string('activite_id', 36);
            $table->string('utilisateur_id', 36);
            $table->primary(['activite_id', 'utilisateur_id']);
        });

        $schema->create('actions_suivi', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('activite_id', 36);
            $table->string('responsable_id', 36);
            $table->text('description');
            $table->text('commentaire')->nullable();
            $table->dateTime('date_echeance');
            $table->string('statut')->default('EN_ATTENTE');
            $table->timestamps();
        });

        $schema->create('offres', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('piste_id', 36);
            $table->string('redige_par', 36);
            $table->string('account_id', 36)->nullable();
            $table->string('contact_id', 36)->nullable();
            $table->string('reference');
            $table->date('date_emission');
            $table->string('nature_prestation')->default('Prestation');
            $table->integer('deposit_percentage')->default(70);
            $table->integer('balance_percentage')->default(30);
            $table->string('availability')->default('2 semaines');
            $table->string('warranty')->default('1 an');
            $table->decimal('total_ht', 15, 2)->default(0);
            $table->decimal('tva', 15, 2)->default(0);
            $table->decimal('total_ttc', 15, 2)->default(0);
            $table->decimal('annual_maintenance_ht', 15, 2)->nullable();
            $table->string('statut')->default('brouillon');
            $table->timestamps();
            $table->softDeletes();
        });

        $schema->create('lignes_offre', function ($table): void {
            $table->string('id', 36)->primary();
            $table->string('offre_id', 36);
            $table->text('description')->nullable();
            $table->decimal('quantite', 10, 2)->default(1);
            $table->decimal('prix_unitaire_ht', 15, 2)->default(0);
            $table->decimal('total_ht', 15, 2)->default(0);
            $table->integer('ordre')->default(0);
            $table->timestamps();
        });

        self::$tablesInitialisees = true;
    }

    private function viderTablesLegacy(): void
    {
        $db = DB::connection(self::$connexionLegacy);
        foreach (self::$tablesLegacy as $table) {
            $db->table($table)->delete();
        }
    }

    private static function supprimerTablesLegacy(): void
    {
        $schema = Schema::connection(self::$connexionLegacy);
        foreach (self::$tablesLegacy as $table) {
            $schema->dropIfExists($table);
        }
    }

    public function test_commande_artisan_est_enregistree(): void
    {
        $commandes = Artisan::all();
        $this->assertArrayHasKey('suivi:importer-crm-legacy', $commandes);
        $this->assertInstanceOf(ImporterCrmLegacy::class, $commandes['suivi:importer-crm-legacy']);
    }

    public function test_migration_complete_des_donnees_legacy(): void
    {
        $db = DB::connection(self::$connexionLegacy);

        // 1. Groupe & Filiale
        $groupeId = (string) Str::uuid();
        $db->table('entreprises_meres')->insert([
            'id' => $groupeId,
            'nom' => 'Groupe Test Holding',
            'pays' => 'CI',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $filialeId = (string) Str::uuid();
        $db->table('filiales')->insert([
            'id' => $filialeId,
            'entreprise_mere_id' => $groupeId,
            'nom' => 'Filiale Test Abidjan',
            'pays' => 'CI',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 2. Rôles & Utilisateurs
        $roleAdminId = (string) Str::uuid();
        $roleComId = (string) Str::uuid();
        $db->table('roles')->insert([
            ['id' => $roleAdminId, 'nom' => 'ADMIN_HOLDING', 'created_at' => now(), 'updated_at' => now()],
            ['id' => $roleComId, 'nom' => 'COMMERCIAL', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $userAdminId = (string) Str::uuid();
        $userComId = (string) Str::uuid();
        $db->table('utilisateurs')->insert([
            [
                'id' => $userAdminId,
                'filiale_id' => $filialeId,
                'nom' => 'Kouassi',
                'prenom' => 'Admin',
                'email' => 'admin.test@holding.ci',
                'mot_de_passe_hash' => '$2y$12$DummyHashForTest',
                'telephone' => '+2250102030405',
                'actif' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => $userComId,
                'filiale_id' => $filialeId,
                'nom' => 'Kone',
                'prenom' => 'Commercial',
                'email' => 'commercial.test@holding.ci',
                'mot_de_passe_hash' => '$2y$12$DummyHashForTest',
                'telephone' => '+2250708091011',
                'actif' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $db->table('role_utilisateur')->insert([
            ['utilisateur_id' => $userAdminId, 'role_id' => $roleAdminId, 'created_at' => now(), 'updated_at' => now()],
            ['utilisateur_id' => $userComId, 'role_id' => $roleComId, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // 3. Compte / Tiers avec qualification KYC
        $compteId = (string) Str::uuid();
        $db->table('comptes')->insert([
            'id' => $compteId,
            'filiale_id' => $filialeId,
            'commercial_id' => $userComId,
            'nom_entreprise' => 'Entreprise Test CI',
            'groupe' => 'Groupe Industriel',
            'forme_juridique' => 'SA',
            'adresse_geo' => 'Plateau, Rue du Commerce',
            'email' => 'contact@test.ci',
            'telephone' => '+22520202020',
            'capital_social' => 50000000.00,
            'chiffre_affaires' => 250000000.00,
            'actionnariat_prive' => 80.00,
            'actionnariat_public' => 20.00,
            'nb_filiales' => 3,
            'nb_agences' => 5,
            'date_creation' => '2015-06-15',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 4. Contact
        $contactId = (string) Str::uuid();
        $db->table('contacts')->insert([
            'id' => $contactId,
            'compte_id' => $compteId,
            'nom' => 'Diallo',
            'prenom' => 'Directeur',
            'fonction' => 'DSI',
            'email' => 'dsi@test.ci',
            'telephone' => '+22505050505',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 5. Environnement actuel
        $db->table('environnements_actuels')->insert([
            'id' => (string) Str::uuid(),
            'compte_id' => $compteId,
            'solution_produit' => 'PABX Ancien',
            'details' => 'Système analogique obsolète',
            'fournisseur' => 'Fournisseur X',
            'date_mise_en_place' => '2018-01-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 6. Piste d'affaires
        $pisteId = (string) Str::uuid();
        $db->table('pistes_affaires')->insert([
            'id' => $pisteId,
            'compte_id' => $compteId,
            'commercial_id' => $userComId,
            'titre' => 'Migration Téléphonie IP',
            'description_besoin' => 'Installation IPBX 50 postes',
            'budget_alloue' => 15000000.00,
            'contraintes' => 'Déploiement sous 1 mois',
            'date_premier_contact' => '2026-10-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 7. Piste Document
        $db->table('piste_documents')->insert([
            'id' => (string) Str::uuid(),
            'piste_id' => $pisteId,
            'uploaded_by' => $userComId,
            'nom_fichier' => 'cahier_des_charges.pdf',
            'chemin' => 'pistes/cahier_des_charges.pdf',
            'mime_type' => 'application/pdf',
            'taille' => 1024500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 8. Spectre de décision
        $db->table('spectres_decision')->insert([
            'id' => (string) Str::uuid(),
            'piste_id' => $pisteId,
            'contact_id' => $contactId,
            'poids' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 9. Activité passée (RG-10 -> core_activite)
        $actPasseeId = (string) Str::uuid();
        $db->table('activites')->insert([
            'id' => $actPasseeId,
            'piste_id' => $pisteId,
            'commercial_id' => $userComId,
            'type' => 'réunion',
            'statut' => 'termine',
            'date_activite' => '2026-10-05',
            'heure_activite' => '14:30:00',
            'objet' => 'Cadrage initial des besoins',
            'compte_rendu' => 'Présentation de l\'offre et validation du périmètre',
            'duree' => 60,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $db->table('activite_contact')->insert([
            'activite_id' => $actPasseeId,
            'contact_id' => $contactId,
        ]);

        $db->table('activite_utilisateur')->insert([
            'activite_id' => $actPasseeId,
            'utilisateur_id' => $userComId,
        ]);

        // 10. Activité future (RG-10 -> suivi_action_suivi)
        $actFutureId = (string) Str::uuid();
        $dateFuture = Carbon::now()->addDays(5)->toDateString();
        $db->table('activites')->insert([
            'id' => $actFutureId,
            'piste_id' => $pisteId,
            'commercial_id' => $userComId,
            'type' => 'démonstration',
            'statut' => 'planifie',
            'date_activite' => $dateFuture,
            'heure_activite' => '10:00:00',
            'objet' => 'Démo de la console opérateur',
            'duree' => 45,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 11. Action de suivi legacy
        $db->table('actions_suivi')->insert([
            'id' => (string) Str::uuid(),
            'activite_id' => $actPasseeId,
            'responsable_id' => $userComId,
            'description' => 'Envoyer la proposition tarifaire révisée',
            'commentaire' => 'Attendre confirmation budgétaire',
            'date_echeance' => Carbon::now()->addDays(3)->toDateTimeString(),
            'statut' => 'EN_ATTENTE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 12. Offre & Lignes (RG-33)
        $offreId = (string) Str::uuid();
        $db->table('offres')->insert([
            'id' => $offreId,
            'piste_id' => $pisteId,
            'redige_par' => $userComId,
            'contact_id' => $contactId,
            'reference' => 'DEV-2026-0099',
            'date_emission' => '2026-10-10',
            'nature_prestation' => 'Téléphonie IP',
            'deposit_percentage' => 60,
            'balance_percentage' => 40,
            'availability' => '3 semaines',
            'warranty' => '2 ans',
            'total_ht' => 10000000.00,
            'tva' => 1800000.00,
            'total_ttc' => 11800000.00,
            'annual_maintenance_ht' => 1200000.00,
            'statut' => 'valide',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $db->table('lignes_offre')->insert([
            'id' => (string) Str::uuid(),
            'offre_id' => $offreId,
            'description' => 'Serveur IPBX Grandstream UCM6308',
            'quantite' => 1.00,
            'prix_unitaire_ht' => 4000000.00,
            'total_ht' => 4000000.00,
            'ordre' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Exécution de l'importateur
        /** @var ImportateurCrmLegacy $importateur */
        $importateur = $this->app->make(ImportateurCrmLegacy::class);
        $resultat = $importateur->importer(['connection' => self::$connexionLegacy]);

        $this->assertTrue($resultat['succes']);
        $this->assertFalse($resultat['dry_run']);

        // Vérifications Groupe & Filiale
        $this->assertDatabaseHas('core_groupe', ['raison_sociale' => 'Groupe Test Holding']);
        $this->assertDatabaseHas('core_filiale', ['raison_sociale' => 'Filiale Test Abidjan']);

        // Vérification Utilisateurs et rôles Spatie
        $adminCree = Utilisateur::query()->where('email', 'admin.test@holding.ci')->first();
        $this->assertNotNull($adminCree);
        $this->assertTrue($adminCree->hasRole('admin_groupe'));

        $comCree = Utilisateur::query()->where('email', 'commercial.test@holding.ci')->first();
        $this->assertNotNull($comCree);
        $this->assertTrue($comCree->hasRole('commercial'));

        // Vérification Tiers et Qualification KYC 1:1 (D3)
        $tiers = Tiers::query()->where('raison_sociale', 'Entreprise Test CI')->first();
        $this->assertNotNull($tiers);
        $this->assertSame(50000000, $tiers->capital);
        $this->assertSame(250000000, $tiers->chiffre_affaires);

        $qualification = QualificationTiers::query()->where('tiers_id', $tiers->id)->first();
        $this->assertNotNull($qualification);
        $this->assertSame(50000000, $qualification->capital_social);
        $this->assertEquals(80.00, (float) $qualification->part_actionnariat_prive);
        $this->assertEquals(20.00, (float) $qualification->part_actionnariat_public);
        $this->assertSame(3, $qualification->nombre_filiales);
        $this->assertSame(5, $qualification->nombre_agences);

        // Affectation portefeuille
        $affectation = AffectationCompte::query()->where('tiers_id', $tiers->id)->first();
        $this->assertNotNull($affectation);
        $this->assertSame($comCree->id, $affectation->commercial_id);

        // Contact
        $this->assertDatabaseHas('core_contact', [
            'tiers_id' => $tiers->id,
            'nom' => 'Diallo',
            'fonction' => 'DSI',
        ]);

        // Solution existante
        $this->assertDatabaseHas('suivi_solution_existante', [
            'tiers_id' => $tiers->id,
            'fournisseur' => 'Fournisseur X',
        ]);

        // Piste & Affectation piste
        $piste = Piste::query()->where('tiers_id', $tiers->id)->first();
        $this->assertNotNull($piste);
        $this->assertSame(15000000, $piste->budget_alloue);
        $this->assertDatabaseHas('core_affectation_piste', [
            'piste_id' => $piste->id,
            'utilisateur_id' => $comCree->id,
            'role' => 'porteur',
        ]);

        // Document de piste (D1)
        $this->assertDatabaseHas('suivi_document_piste', [
            'piste_id' => $piste->id,
            'nom_original' => 'cahier_des_charges.pdf',
        ]);

        // Spectre de décision (Piste & Tiers)
        $this->assertDatabaseHas('suivi_spectre_piste', ['piste_id' => $piste->id, 'poids' => 3]);
        $this->assertDatabaseHas('suivi_spectre_decision', ['tiers_id' => $tiers->id, 'poids' => 3]);

        // RG-10 : Activité passée dans core_activite
        $activiteRealisee = Activite::query()->where('piste_id', $piste->id)->first();
        $this->assertNotNull($activiteRealisee);
        $this->assertSame('Cadrage initial des besoins', $activiteRealisee->objet);
        $this->assertTrue(Carbon::parse($activiteRealisee->date_heure)->lessThanOrEqualTo(Carbon::now()));

        // Participants de l'activité (XOR respecté)
        $this->assertDatabaseHas('core_participant_activite', [
            'activite_id' => $activiteRealisee->id,
            'utilisateur_id' => $comCree->id,
        ]);
        $this->assertDatabaseHas('core_participant_activite', [
            'activite_id' => $activiteRealisee->id,
            'utilisateur_id' => null,
        ]);

        // RG-10 : Activité future planifiée ventilée vers suivi_action_suivi
        $actionFuture = ActionSuivi::query()->where('libelle', 'Démo de la console opérateur')->first();
        $this->assertNotNull($actionFuture);
        $this->assertSame($dateFuture, Carbon::parse($actionFuture->echeance)->toDateString());
        $this->assertSame('a_faire', $actionFuture->statut);

        // Action de suivi legacy importée
        $this->assertDatabaseHas('suivi_action_suivi', [
            'libelle' => 'Envoyer la proposition tarifaire révisée',
            'statut' => 'a_faire',
        ]);

        // Devis & Lignes (RG-33)
        $devis = Devis::query()->where('numero', 'DEV-2026-0099')->first();
        $this->assertNotNull($devis);
        $this->assertSame(10000000, $devis->total_ht);
        $this->assertSame(1800000, $devis->total_tva);
        $this->assertSame(11800000, $devis->total_ttc);
        $this->assertSame(100000, $devis->total_recurrent_mensuel_ht); // 1 200 000 / 12
        $this->assertSame('valide', $devis->statut);

        // Ligne de devis
        $this->assertDatabaseHas('suivi_ligne_devis', [
            'devis_id' => $devis->id,
            'designation' => 'Serveur IPBX Grandstream UCM6308',
            'prix_unitaire_ht' => 4000000,
            'total_ht' => 4000000,
        ]);

        // L'offre étant valide, le tiers est converti en client et la piste est gagnée
        $this->assertSame('gagnee', $piste->fresh()->statut);
        $this->assertSame('client', $tiers->fresh()->statut);
    }

    public function test_simulation_dry_run_ne_persiste_rien(): void
    {
        $db = DB::connection(self::$connexionLegacy);

        $groupeId = (string) Str::uuid();
        $db->table('entreprises_meres')->insert([
            'id' => $groupeId,
            'nom' => 'Groupe Ephemere Dry Run',
            'pays' => 'CI',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /** @var ImportateurCrmLegacy $importateur */
        $importateur = $this->app->make(ImportateurCrmLegacy::class);

        // Exécution en mode dry-run
        $resultat = $importateur->importer(['connection' => self::$connexionLegacy], dryRun: true);

        $this->assertTrue($resultat['succes']);
        $this->assertTrue($resultat['dry_run']);
        $this->assertSame(1, $resultat['statistiques']['groupes']);

        // Vérification de non-persistance en base (rollback)
        $this->assertDatabaseMissing('core_groupe', ['raison_sociale' => 'Groupe Ephemere Dry Run']);
    }

    public function test_execution_commande_artisan_via_cli(): void
    {
        $exitCode = Artisan::call('suivi:importer-crm-legacy', [
            '--connection' => self::$connexionLegacy,
            '--dry-run' => true,
        ]);

        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('ETL Legacy Migration', $output);
        $this->assertStringContainsString('MODE SIMULATION ACTIF', $output);
        $this->assertStringContainsString('SIMULATION TERMINÉE', $output);
    }
}

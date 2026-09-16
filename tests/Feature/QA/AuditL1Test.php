<?php

namespace Tests\Feature\QA;

use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Equipe;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\MotifPerte;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\Support\PolicyTemoinCommerciale;
use Tests\TestCase;

/**
 * INSTRUMENTATION D'AUDIT — ingenieur-qa, mission S6', iteration 1.
 *
 * Ce fichier ne corrige rien et ne fait partie d'aucun livrable de
 * dev-backend : il MESURE. Chaque test ecrit sa preuve brute dans
 * storage/app/qa-l1/<nom>.txt pour que le rapport cite une sortie reelle et
 * non une paraphrase.
 */
class AuditL1Test extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    private const DOSSIER_PREUVES = 'qa-l1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $chemin = storage_path('app/'.self::DOSSIER_PREUVES);

        if (! is_dir($chemin)) {
            mkdir($chemin, 0o777, true);
        }
    }

    private function preuve(string $nom, string $contenu): void
    {
        file_put_contents(storage_path('app/'.self::DOSSIER_PREUVES.'/'.$nom.'.txt'), $contenu);
    }

    // ================================================================
    // CA-11 — connexion, 401, verrouillage 5 echecs / 15 minutes
    // ================================================================
    public function test_ca11_connexion_401_et_verrouillage(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $u = Utilisateur::factory()->for($filiale, 'filiale')->create(['email' => 'ca11@exemple.test']);
        $u->assignRole('commercial');

        $ok = $this->postJson('/api/v1/auth/connexion', [
            'email' => 'ca11@exemple.test',
            'mot_de_passe' => 'Mot-de-passe-Test-1234!',
        ]);

        $jeton = $ok->json('jeton');
        $moi = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/moi');

        $mauvais = $this->postJson('/api/v1/auth/connexion', [
            'email' => 'ca11@exemple.test',
            'mot_de_passe' => 'Mauvais-mot-de-passe-9999!',
        ]);

        // 4 echecs supplementaires -> 5 au total -> verrouillage.
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/v1/auth/connexion', [
                'email' => 'ca11@exemple.test',
                'mot_de_passe' => 'Mauvais-mot-de-passe-9999!',
            ]);
        }

        $verrou = $this->postJson('/api/v1/auth/connexion', [
            'email' => 'ca11@exemple.test',
            'mot_de_passe' => 'Mot-de-passe-Test-1234!',
        ]);

        $retryAfter = $verrou->headers->get('Retry-After');

        $this->preuve('CA-11', implode("\n", [
            'POST /auth/connexion (bon mdp)        -> '.$ok->status(),
            'cles de la reponse                    -> '.implode(',', array_keys((array) $ok->json())),
            'type                                  -> '.$ok->json('type'),
            'expire_at                             -> '.$ok->json('expire_at'),
            'jeton exploitable : GET /moi          -> '.$moi->status(),
            'POST /auth/connexion (mauvais mdp)    -> '.$mauvais->status().' corps='.$mauvais->getContent(),
            'apres 5 echecs, bon mdp               -> '.$verrou->status().' corps='.$verrou->getContent(),
            'Retry-After (secondes)                -> '.var_export($retryAfter, true),
        ]));

        $this->assertSame(200, $ok->status());
        $this->assertNotEmpty($jeton);
        $this->assertSame(200, $moi->status());
        $this->assertSame(401, $mauvais->status());
        $this->assertSame(429, $verrou->status());
        $this->assertNotNull($retryAfter);
        $this->assertGreaterThan(840, (int) $retryAfter, 'Verrouillage attendu proche de 900 s (15 min).');
        $this->assertLessThanOrEqual(900, (int) $retryAfter);
    }

    // ================================================================
    // CA-12 — compte inactif : refus, aucun jeton emis
    // ================================================================
    public function test_ca12_compte_inactif_aucun_jeton(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $u = Utilisateur::factory()->for($filiale, 'filiale')->inactif()->create(['email' => 'ca12@exemple.test']);
        $u->assignRole('commercial');

        $r = $this->postJson('/api/v1/auth/connexion', [
            'email' => 'ca12@exemple.test',
            'mot_de_passe' => 'Mot-de-passe-Test-1234!',
        ]);

        $jetonsEnBase = DB::table('public.personal_access_tokens')
            ->where('tokenable_id', $u->getKey())->count();

        // Cas limite SPEC-L1 : jeton emis AVANT desactivation -> doit cesser.
        $u2 = Utilisateur::factory()->for($filiale, 'filiale')->create(['email' => 'ca12b@exemple.test']);
        $u2->assignRole('commercial');
        $jeton = $u2->createToken('api')->plainTextToken;
        $avant = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/moi');
        $u2->forceFill(['actif' => false])->save();
        Auth::forgetGuards();
        $apres = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/moi');

        $this->preuve('CA-12', implode("\n", [
            'connexion compte inactif        -> '.$r->status().' corps='.$r->getContent(),
            'jetons en base pour ce compte   -> '.$jetonsEnBase,
            'jeton valide avant desactivation-> '.$avant->status(),
            'MEME jeton apres desactivation  -> '.$apres->status().' corps='.$apres->getContent(),
        ]));

        $this->assertSame(401, $r->status());
        $this->assertSame(0, $jetonsEnBase);
        $this->assertSame(200, $avant->status());
        $this->assertSame(401, $apres->status());
    }

    // ================================================================
    // CA-13 — GET /moi : corps HTTP reel, aucun hachage
    // ================================================================
    public function test_ca13_corps_reel_de_moi(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'suivi', 'actif' => true]);
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => false]);

        $equipe = Equipe::factory()->for($filiale)->create();
        $u = Utilisateur::factory()->for($filiale, 'filiale')->create([
            'equipe_id' => $equipe->getKey(),
            'telephone' => '+225 07 00 00 00',
            'fonction' => 'Commercial senior',
        ]);
        $u->assignRole('commercial');
        $jeton = $u->createToken('api')->plainTextToken;

        $r = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/moi');
        $corps = $r->getContent();

        $hachageEnBase = (string) DB::table('core.utilisateur')->where('id', $u->getKey())->value('password');

        $this->preuve('CA-13', implode("\n", [
            'GET /api/v1/moi -> '.$r->status(),
            'CORPS BRUT : '.$corps,
            'hachage reel en base : '.$hachageEnBase,
            'le corps contient le hachage ? '.(str_contains($corps, $hachageEnBase) ? 'OUI' : 'NON'),
            'le corps contient "password" ? '.(str_contains($corps, 'password') ? 'OUI' : 'NON'),
            'le corps contient "argon" ? '.(stripos($corps, 'argon') !== false ? 'OUI' : 'NON'),
            'cles de premier niveau : '.implode(',', array_keys((array) $r->json())),
        ]));

        $this->assertSame(200, $r->status());
        $this->assertStringStartsWith('$argon2id$', $hachageEnBase, 'RGL1-04 : hachage Argon2id attendu en base.');
        $this->assertStringNotContainsString($hachageEnBase, $corps);
        $this->assertStringNotContainsString('password', $corps);
        $this->assertStringNotContainsString('$argon2', $corps);

        foreach (['id', 'nom', 'prenom', 'email', 'roles', 'actif', 'perimetre', 'modules_par_filiale'] as $cle) {
            $this->assertArrayHasKey($cle, (array) $r->json(), "Champ requis du schema ProfilUtilisateur absent : {$cle}");
        }

        // Fuite de DTO : aucun champ hors du schema ProfilUtilisateur.
        $autorises = ['id', 'nom', 'prenom', 'email', 'telephone', 'fonction', 'filiale', 'equipe',
            'roles', 'taux_remise_max', 'deux_facteurs', 'actif', 'derniere_connexion_at',
            'filiale_contexte', 'perimetre', 'modules_par_filiale'];
        $enTrop = array_diff(array_keys((array) $r->json()), $autorises);
        $this->assertSame([], array_values($enTrop), 'Champs hors schema OpenAPI : '.implode(',', $enTrop));
    }

    // ================================================================
    // CA-14 — 403 + ligne journal_audit AVEC IP, verifiee EN BASE
    // ================================================================
    public function test_ca14_403_et_ligne_journal_avec_ip(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        $jeton = $dirigeant->createToken('api')->plainTextToken;

        DB::table('core.journal_audit')->delete();

        // Consultation d'une ressource de la filiale B : ecriture d'un
        // referentiel sur la filiale B (chemin qui traverse la Policy).
        $r = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/origines-contact', [
                'libelle' => 'Sonde QA', 'filiale_id' => $filialeB->getKey(),
            ]);

        Auth::forgetGuards();

        // Lecture directe : FilialePolicy::view sur la filiale B.
        $vu = Gate::forUser(Utilisateur::query()->find($dirigeant->getKey()))->allows('view', $filialeB);

        $lignes = DB::table('core.journal_audit')->orderBy('id')->get()->toArray();

        $this->preuve('CA-14', implode("\n", [
            'POST /referentiels/origines-contact (filiale hors perimetre) -> '.$r->status(),
            'corps -> '.$r->getContent(),
            'Gate::allows(view, filialeB) -> '.var_export($vu, true),
            'SELECT * FROM core.journal_audit :',
            json_encode($lignes, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        ]));

        $this->assertSame(403, $r->status());
        $this->assertSame('RG-06', $r->json('code'));
        $this->assertFalse($vu);

        $refus = array_values(array_filter($lignes, fn ($l): bool => $l->action === 'refus_perimetre'));
        $this->assertNotEmpty($refus, 'CA-14 : aucune ligne refus_perimetre en base.');
        foreach ($refus as $ligne) {
            $this->assertNotNull($ligne->ip, 'CA-14 : ligne de refus sans adresse IP.');
            $this->assertNotSame('', $ligne->ip);
        }
    }

    // ================================================================
    // CA-15 — coupure des la requete suivante (jeton reel + forgetGuards)
    // ================================================================
    public function test_ca15_coupure_immediate_jeton_reel(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filialeA, 'filiale')->count(3)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jetonAdmin = $admin->createToken('api')->plainTextToken;

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);
        $jetonDir = $dirigeant->createToken('api')->plainTextToken;

        $avant = $this->withHeader('Authorization', 'Bearer '.$jetonDir)
            ->getJson('/api/v1/referentiels/origines-contact');
        Auth::forgetGuards();

        $retrait = $this->withHeader('Authorization', 'Bearer '.$jetonAdmin)
            ->putJson('/api/v1/utilisateurs/'.$dirigeant->getKey().'/perimetre', ['filiales' => []]);
        Auth::forgetGuards();

        $apres = $this->withHeader('Authorization', 'Bearer '.$jetonDir)
            ->getJson('/api/v1/referentiels/origines-contact');

        $this->preuve('CA-15', implode("\n", [
            'GET referentiels (avant retrait) -> '.$avant->status().' total='.$avant->json('meta.total'),
            'PUT perimetre {filiales:[]}      -> '.$retrait->status(),
            'lignes core.perimetre_supervision restantes -> '.DB::table('core.perimetre_supervision')->where('utilisateur_id', $dirigeant->getKey())->count(),
            'MEME jeton, requete suivante     -> '.$apres->status().' total='.$apres->json('meta.total'),
            'corps apres -> '.$apres->getContent(),
        ]));

        $this->assertSame(200, $avant->status());
        $this->assertSame(3, $avant->json('meta.total'));
        $this->assertSame(200, $retrait->status());
        $this->assertSame(200, $apres->status());
        $this->assertSame(0, $apres->json('meta.total'), 'CA-15 : la coupure n\'est pas immediate.');
    }

    // ================================================================
    // CA-16 — role mono-filiale : X-Filiale-Id ignore
    // ================================================================
    public function test_ca16_entete_ignore_pour_role_mono_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filialeA, 'filiale')->count(2)->create();
        OrigineContact::factory()->for($filialeB, 'filiale')->count(7)->create();

        $lignes = [];
        foreach (['commercial', 'responsable_commercial', 'dg_filiale'] as $role) {
            $u = Utilisateur::factory()->for($filialeA, 'filiale')->create();
            $u->assignRole($role);
            $jeton = $u->createToken('api')->plainTextToken;

            $r = $this->withHeader('Authorization', 'Bearer '.$jeton)
                ->withHeader('X-Filiale-Id', (string) $filialeB->getKey())
                ->getJson('/api/v1/referentiels/origines-contact');
            Auth::forgetGuards();

            $lignes[] = $role.' -> '.$r->status().' total='.$r->json('meta.total')
                .' filiales_rendues='.implode(',', array_unique(array_column((array) $r->json('data'), 'filiale_id')));

            $this->assertSame(200, $r->status());
            $this->assertSame(2, $r->json('meta.total'), "CA-16 viole pour le role {$role}");
            foreach ((array) $r->json('data') as $element) {
                $this->assertSame($filialeA->getKey(), $element['filiale_id']);
            }
        }

        $this->preuve('CA-16', "filialeA={$filialeA->getKey()} (2 elements) filialeB={$filialeB->getKey()} (7 elements)\n"
            ."X-Filiale-Id forge sur filialeB :\n".implode("\n", $lignes));
    }

    // ================================================================
    // CA-17 — X-Filiale-Id hors perimetre : 403 + journal avec IP
    // ================================================================
    public function test_ca17_entete_hors_perimetre_403_et_journal(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);
        $jeton = $dirigeant->createToken('api')->plainTextToken;

        DB::table('core.journal_audit')->delete();

        $horsPerimetre = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->withHeader('X-Filiale-Id', (string) $filialeB->getKey())
            ->getJson('/api/v1/moi');
        Auth::forgetGuards();

        $inexistante = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->withHeader('X-Filiale-Id', '999999')
            ->getJson('/api/v1/moi');

        $lignes = DB::table('core.journal_audit')->where('action', 'refus_perimetre')->get()->toArray();

        $this->preuve('CA-17', implode("\n", [
            'X-Filiale-Id = filiale hors perimetre -> '.$horsPerimetre->status().' corps='.$horsPerimetre->getContent(),
            'X-Filiale-Id = filiale inexistante    -> '.$inexistante->status().' corps='.$inexistante->getContent(),
            'lignes refus_perimetre en base :',
            json_encode($lignes, JSON_PRETTY_PRINT),
        ]));

        $this->assertSame(403, $horsPerimetre->status());
        $this->assertSame('RG-06', $horsPerimetre->json('code'));
        $this->assertSame(403, $inexistante->status());
        $this->assertSame(
            $horsPerimetre->getContent(),
            $inexistante->getContent(),
            'Oracle d\'enumeration : hors perimetre et inexistante doivent etre indiscernables.'
        );
        $this->assertCount(2, $lignes);
        foreach ($lignes as $ligne) {
            $this->assertNotEmpty($ligne->ip, 'CA-17 : refus journalise sans IP.');
        }
    }

    // ================================================================
    // CA-18 — module inactif : 404, JAMAIS 403 (tous les roles)
    // ================================================================
    public function test_ca18_module_inactif_404_jamais_403(): void
    {
        Route::middleware(['auth:sanctum', 'module:pilotage', 'contexte.filiale'])
            ->get('/qa-audit/pilotage/ping', fn () => response()->noContent());

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $filiale->getKey(), 'module' => 'pilotage', 'actif' => false]);

        $lignes = [];
        foreach (['commercial', 'responsable_commercial', 'dg_filiale'] as $role) {
            $u = Utilisateur::factory()->for($filiale, 'filiale')->create();
            $u->assignRole($role);
            $jeton = $u->createToken('api')->plainTextToken;
            $r = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/qa-audit/pilotage/ping');
            Auth::forgetGuards();
            $lignes[] = $role.' -> '.$r->status().' corps='.$r->getContent();
            $this->assertSame(404, $r->status(), "CA-18 : {$role} obtient {$r->status()} au lieu de 404.");
            $this->assertNotSame(403, $r->status());
        }

        // admin_groupe avec X-Filiale-Id sur la filiale au module inactif.
        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jetonAdmin = $admin->createToken('api')->plainTextToken;
        $rAdmin = $this->withHeader('Authorization', 'Bearer '.$jetonAdmin)
            ->withHeader('X-Filiale-Id', (string) $filiale->getKey())
            ->getJson('/qa-audit/pilotage/ping');
        $lignes[] = 'admin_groupe + X-Filiale-Id -> '.$rAdmin->status().' corps='.$rAdmin->getContent();

        $this->preuve('CA-18', implode("\n", $lignes));

        $this->assertSame(404, $rAdmin->status());
    }

    // ================================================================
    // CA-19 — admin_groupe et le contenu commercial, cumul compris
    // ================================================================
    public function test_ca19_admin_groupe_et_cumul(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $temoin = new PolicyTemoinCommerciale;

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');

        $attributeur = Utilisateur::factory()->compteGroupe()->create();
        $cumul = Utilisateur::factory()->compteGroupe()->create();
        $cumul->assignRole(['admin_groupe', 'dirigeant_groupe']);
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $cumul->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $attributeur->getKey(),
            'attribue_at' => now(),
        ]);

        $adminA = $temoin->view($admin, $filialeA->getKey());
        $adminB = $temoin->view($admin, $filialeB->getKey());
        $cumulA = $temoin->view($cumul, $filialeA->getKey());
        $cumulB = $temoin->view($cumul, $filialeB->getKey());

        $this->preuve('CA-19', implode("\n", [
            'PolicyTemoinCommerciale::view (ressource commerciale fictive, L2)',
            'admin_groupe       -> filialeA : '.var_export($adminA, true),
            'admin_groupe       -> filialeB : '.var_export($adminB, true),
            'admin+dirigeant (perimetre = filialeA seule)',
            '  -> filialeA (dans son perimetre)     : '.var_export($cumulA, true),
            '  -> filialeB (hors de son perimetre)  : '.var_export($cumulB, true),
            'filialesAutorisees() du cumul : ['.implode(',', Utilisateur::query()->find($cumul->getKey())->filialesAutorisees()).']',
            'filiales existantes : ['.$filialeA->getKey().','.$filialeB->getKey().']',
        ]));

        $this->assertFalse($adminA, 'CA-19 : admin_groupe seul atteint du contenu commercial.');
        $this->assertFalse($adminB);
        $this->assertTrue($cumulA, 'Le cumul doit accorder l\'acces au titre du role dirigeant_groupe.');
        $this->assertFalse($cumulB, 'CA-19 cumul : acces hors du perimetre de supervision.');
    }

    // ================================================================
    // CA-19 bis — mesure du perimetre du cumul (point signale)
    // ================================================================
    public function test_ca19bis_filiales_autorisees_du_cumul(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filialeA, 'filiale')->count(2)->create();
        OrigineContact::factory()->for($filialeB, 'filiale')->count(5)->create();

        $attributeur = Utilisateur::factory()->compteGroupe()->create();
        $cumul = Utilisateur::factory()->compteGroupe()->create();
        $cumul->assignRole(['admin_groupe', 'dirigeant_groupe']);
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $cumul->getKey(),
            'filiale_id' => $filialeA->getKey(),
            'attribue_par' => $attributeur->getKey(),
            'attribue_at' => now(),
        ]);

        $jeton = $cumul->createToken('api')->plainTextToken;
        $r = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/origines-contact');

        $this->preuve('CA-19bis', implode("\n", [
            'Cumul admin_groupe + dirigeant_groupe, perimetre_supervision = [filialeA]',
            'GET /referentiels/origines-contact -> '.$r->status().' total='.$r->json('meta.total'),
            'attendu si borne au perimetre de supervision : 2',
            'attendu si union des roles (RGL1-01, admin = toutes) : 7',
            'filiales rendues : '.implode(',', array_unique(array_column((array) $r->json('data'), 'filiale_id'))),
            'filialeA='.$filialeA->getKey().' filialeB='.$filialeB->getKey(),
        ]));

        $this->assertSame(200, $r->status());
        // Mesure seule : la valeur observee est consignee, pas presumee.
        $this->assertContains($r->json('meta.total'), [2, 7]);
    }

    // ================================================================
    // CA-20 — contrat RG-23 appele et explicite
    // ================================================================
    public function test_ca20_contrat_rg23(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $cible = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $cible->assignRole('commercial');
        $jetonCible = $cible->createToken('api')->plainTextToken;

        $r = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/utilisateurs/'.$cible->getKey().'/desactiver');

        $jetonsRestants = DB::table('public.personal_access_tokens')
            ->where('tokenable_id', $cible->getKey())->count();

        $audit = DB::table('core.journal_audit')
            ->where('action', 'desactivation_utilisateur')->get()->toArray();

        // Le champ actif est refuse sur PATCH (seule voie = /desactiver).
        $cible2 = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $cible2->assignRole('commercial');
        Auth::forgetGuards();
        $patch = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/utilisateurs/'.$cible2->getKey(), ['actif' => false]);

        $this->preuve('CA-20', implode("\n", [
            'POST /utilisateurs/{id}/desactiver -> '.$r->status(),
            'corps -> '.$r->getContent(),
            'jetons Sanctum restants du compte  -> '.$jetonsRestants,
            'journal_audit desactivation_utilisateur :',
            json_encode($audit, JSON_PRETTY_PRINT),
            'PATCH /utilisateurs/{id} {actif:false} -> '.$patch->status().' corps='.$patch->getContent(),
            '(jeton cible emis avant : '.substr($jetonCible, 0, 12).'...)',
        ]));

        $this->assertSame(200, $r->status());
        $this->assertSame('indetermine', $r->json('etat_verification'));
        $this->assertSame('indisponible', $r->json('verifications.pistes_actives'));
        $this->assertSame('indisponible', $r->json('verifications.comptes_detenus'));
        $this->assertNotEmpty($r->json('avertissements'));
        $this->assertSame(0, $jetonsRestants, 'ADR-L1-08 : jetons non purges a la desactivation.');
        $this->assertNotEmpty($audit);
        $this->assertSame(422, $patch->status(), 'actif doit etre refuse sur PATCH /utilisateurs/{id}.');
    }

    // ================================================================
    // CA-22 — cloisonnement sur PostgreSQL reel
    // ================================================================
    public function test_ca22_cloisonnement_postgresql_reel(): void
    {
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('5433', (string) config('database.connections.pgsql.port'));

        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        OrigineContact::factory()->for($filialeA, 'filiale')->count(3)->create();
        OrigineContact::factory()->for($filialeB, 'filiale')->count(4)->create();
        CategorieSolution::factory()->for($filialeA, 'filiale')->count(2)->create();
        CategorieSolution::factory()->for($filialeB, 'filiale')->count(6)->create();
        Equipe::factory()->for($filialeA)->count(2)->create();
        Equipe::factory()->for($filialeB)->count(5)->create();

        $u = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $u->assignRole('dg_filiale');
        $jeton = $u->createToken('api')->plainTextToken;

        $resultats = [];
        $routes = [
            '/api/v1/referentiels/origines-contact' => 3,
            '/api/v1/referentiels/categories-solution' => 2,
            '/api/v1/equipes' => 2,
            '/api/v1/filiales' => 1,
        ];

        foreach ($routes as $route => $attendu) {
            $r = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson($route.'?par_page=100');
            Auth::forgetGuards();
            $resultats[] = $route.' -> '.$r->status().' total='.$r->json('meta.total').' (attendu '.$attendu.')';
            $this->assertSame($attendu, $r->json('meta.total'), "CA-22 viole sur {$route}");
        }

        // Recherche libre : ne doit pas elargir.
        $cibleB = OrigineContact::withoutGlobalScopes()->where('filiale_id', $filialeB->getKey())->first();
        $recherche = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/equipes?q='.urlencode(Equipe::withoutGlobalScopes()->where('filiale_id', $filialeB->getKey())->value('libelle')));
        Auth::forgetGuards();
        $resultats[] = 'GET /equipes?q=<libelle d une equipe de B> -> '.$recherche->status().' total='.$recherche->json('meta.total');
        $this->assertSame(0, $recherche->json('meta.total'), 'CA-22 : la recherche elargit le perimetre.');

        // Acces direct par identifiant a une ressource de B.
        $patch = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/referentiels/origines-contact/'.$cibleB->getKey(), ['libelle' => 'Detournement']);
        $resultats[] = 'PATCH origine-contact de la filiale B (id='.$cibleB->getKey().') -> '.$patch->status().' corps='.$patch->getContent();

        $this->preuve('CA-22', 'connexion='.config('database.default').' port='.config('database.connections.pgsql.port')."\n".implode("\n", $resultats));

        $this->assertContains($patch->status(), [403, 404], 'CA-22 : ecriture croisee filiale non refusee.');
        $this->assertSame(
            $cibleB->libelle,
            DB::table('core.origine_contact')->where('id', $cibleB->getKey())->value('libelle'),
            'CA-22 : la ressource de la filiale B a ete modifiee.'
        );
    }

    // ================================================================
    // CA-23 — referentiels : CRUD borne a la filiale
    // ================================================================
    public function test_ca23_referentiels_bornes_a_la_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        $resp = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $resp->assignRole('responsable_commercial');
        $jeton = $resp->createToken('api')->plainTextToken;

        $chemins = [
            'origines-contact' => OrigineContact::class,
            'fonctions-decisionnelles' => FonctionDecisionnelle::class,
            'categories-solution' => CategorieSolution::class,
            'motifs-perte' => MotifPerte::class,
            'types-activite' => TypeActivite::class,
        ];

        $lignes = [];
        foreach ($chemins as $chemin => $modele) {
            $elementB = $modele::withoutGlobalScopes()->create([
                'filiale_id' => $filialeB->getKey(), 'libelle' => 'Chez B '.$chemin, 'ordre' => 1, 'actif' => true,
            ]);

            $creation = $this->withHeader('Authorization', 'Bearer '.$jeton)
                ->postJson('/api/v1/referentiels/'.$chemin, ['libelle' => 'Chez A '.$chemin]);
            Auth::forgetGuards();

            $liste = $this->withHeader('Authorization', 'Bearer '.$jeton)
                ->getJson('/api/v1/referentiels/'.$chemin.'?par_page=100');
            Auth::forgetGuards();

            $modif = $this->withHeader('Authorization', 'Bearer '.$jeton)
                ->patchJson('/api/v1/referentiels/'.$chemin.'/'.$elementB->getKey(), ['libelle' => 'Pirate']);
            Auth::forgetGuards();

            $ordre = $this->withHeader('Authorization', 'Bearer '.$jeton)
                ->putJson('/api/v1/referentiels/'.$chemin.'/ordre', ['elements' => [['id' => $elementB->getKey(), 'ordre' => 9]]]);
            Auth::forgetGuards();

            $desactivation = $this->withHeader('Authorization', 'Bearer '.$jeton)
                ->patchJson('/api/v1/referentiels/'.$chemin.'/'.$creation->json('id'), ['actif' => false]);
            Auth::forgetGuards();

            $lignes[] = sprintf(
                '%-26s creation=%d filiale_id=%s | liste total=%d | PATCH element de B=%d | PUT ordre sur B=%d | desactivation=%d actif=%s',
                $chemin, $creation->status(), var_export($creation->json('filiale_id'), true),
                $liste->json('meta.total'), $modif->status(), $ordre->status(),
                $desactivation->status(), var_export($desactivation->json('actif'), true)
            );

            $this->assertSame(201, $creation->status());
            $this->assertSame($filialeA->getKey(), $creation->json('filiale_id'));
            $this->assertSame(1, $liste->json('meta.total'), "CA-23 : la liste de {$chemin} fuit la filiale B.");
            $this->assertContains($modif->status(), [403, 404], "CA-23 : modification croisee possible sur {$chemin}.");
            $this->assertSame(422, $ordre->status(), "CA-23 : reordonnancement croise possible sur {$chemin}.");
            $this->assertSame(200, $desactivation->status());
            $this->assertFalse($desactivation->json('actif'));
            $this->assertSame(
                'Chez B '.$chemin,
                DB::table($elementB->getTable())->where('id', $elementB->getKey())->value('libelle'),
                "CA-23 : l'element de la filiale B a ete modifie sur {$chemin}."
            );
        }

        $this->preuve('CA-23', "filialeA={$filialeA->getKey()} filialeB={$filialeB->getKey()}\n".implode("\n", $lignes));
    }

    // ================================================================
    // CA-24 — aucune suppression, ni route ni verbe
    // ================================================================
    public function test_ca24_aucune_suppression(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $u = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $u->assignRole('responsable_commercial');
        $jeton = $u->createToken('api')->plainTextToken;

        $element = OrigineContact::factory()->for($filiale, 'filiale')->create();

        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r): bool => in_array('DELETE', $r->methods(), true))
            ->map(fn ($r): string => 'DELETE '.$r->uri())
            ->values()->all();

        $lignes = [];
        foreach ([
            '/api/v1/referentiels/origines-contact/'.$element->getKey(),
            '/api/v1/referentiels/fonctions-decisionnelles/1',
            '/api/v1/referentiels/categories-solution/1',
            '/api/v1/referentiels/motifs-perte/1',
            '/api/v1/referentiels/types-activite/1',
        ] as $chemin) {
            $r = $this->withHeader('Authorization', 'Bearer '.$jeton)->deleteJson($chemin);
            Auth::forgetGuards();
            $lignes[] = 'DELETE '.$chemin.' -> '.$r->status();
            $this->assertContains($r->status(), [404, 405], 'CA-24 : une suppression a ete acceptee.');
        }

        $this->preuve('CA-24', implode("\n", [
            'routes DELETE declarees dans toute l\'application : '.(empty($routes) ? 'AUCUNE' : implode(', ', $routes)),
            ...$lignes,
            'element toujours present en base : '.var_export(
                DB::table('core.origine_contact')->where('id', $element->getKey())->exists(), true),
        ]));

        $this->assertSame([], $routes, 'CA-24 : une route DELETE existe.');
        $this->assertTrue(DB::table('core.origine_contact')->where('id', $element->getKey())->exists());
    }

    // ================================================================
    // B — pagination : defaut 25, plafond 100
    // ================================================================
    public function test_b_pagination_defaut_25_plafond_100(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filiale, 'filiale')->count(150)->create();

        $u = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $u->assignRole('dg_filiale');
        $jeton = $u->createToken('api')->plainTextToken;

        $mesures = [];
        foreach ([null, '1', '100', '101', '1000', '999999', '0', '-5', 'abc'] as $valeur) {
            $url = '/api/v1/referentiels/origines-contact'.($valeur === null ? '' : '?par_page='.$valeur);
            $r = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson($url);
            Auth::forgetGuards();
            $mesures[] = sprintf('par_page=%-8s -> statut=%d meta.par_page=%s lignes_rendues=%d',
                $valeur === null ? '(absent)' : $valeur, $r->status(), var_export($r->json('meta.par_page'), true), count((array) $r->json('data')));

            if ($r->status() === 200) {
                $this->assertLessThanOrEqual(100, count((array) $r->json('data')), "par_page={$valeur} rend plus de 100 lignes.");
            }
        }

        $this->preuve('PAGINATION', "150 elements en base\n".implode("\n", $mesures));

        $defaut = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/referentiels/origines-contact');
        $this->assertSame(25, $defaut->json('meta.par_page'));
        Auth::forgetGuards();
        $mille = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/referentiels/origines-contact?par_page=1000');
        $this->assertSame(100, $mille->json('meta.par_page'));
        $this->assertCount(100, (array) $mille->json('data'));
    }

    // ================================================================
    // C3 — longueurs annoncees par le contrat vs longueurs en base
    // ================================================================
    public function test_c3_longueurs_contrat_vs_base(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $cas = [
            // [libelle, requete]
            'utilisateur.fonction maxLength=120 (contrat)' => fn () => $this->withHeader('Authorization', 'Bearer '.$jeton)
                ->postJson('/api/v1/utilisateurs', [
                    'nom' => 'Test', 'prenom' => 'Long', 'email' => 'long.fonction@exemple.test',
                    'roles' => ['commercial'], 'filiale_id' => $filiale->getKey(),
                    'fonction' => str_repeat('a', 120),
                ]),
            'utilisateur.telephone maxLength=40 (contrat)' => fn () => $this->withHeader('Authorization', 'Bearer '.$jeton)
                ->postJson('/api/v1/utilisateurs', [
                    'nom' => 'Test', 'prenom' => 'Long', 'email' => 'long.tel@exemple.test',
                    'roles' => ['commercial'], 'filiale_id' => $filiale->getKey(),
                    'telephone' => str_repeat('0', 40),
                ]),
            'filiale.telephone maxLength=40 (contrat)' => fn () => $this->withHeader('Authorization', 'Bearer '.$jeton)
                ->postJson('/api/v1/filiales', [
                    'groupe_id' => $groupe->getKey(), 'code' => 'QA01',
                    'raison_sociale' => 'Sonde QA', 'pays' => 'CI',
                    'telephone' => str_repeat('0', 40),
                ]),
            'referentiel.libelle maxLength=120 (contrat)' => fn () => $this->withHeader('Authorization', 'Bearer '.$jeton)
                ->postJson('/api/v1/referentiels/origines-contact', [
                    'libelle' => str_repeat('b', 120), 'filiale_id' => $filiale->getKey(),
                ]),
            'equipe.libelle maxLength=120 (contrat)' => fn () => $this->withHeader('Authorization', 'Bearer '.$jeton)
                ->postJson('/api/v1/equipes', [
                    'filiale_id' => $filiale->getKey(), 'libelle' => str_repeat('c', 120),
                ]),
        ];

        $lignes = [];
        foreach ($cas as $libelle => $appel) {
            $r = $appel();
            Auth::forgetGuards();
            $lignes[] = sprintf('%-46s -> %d %s', $libelle, $r->status(), mb_substr($r->getContent(), 0, 220));
        }

        $colonnes = DB::select("
            SELECT table_name, column_name, character_maximum_length
            FROM information_schema.columns
            WHERE table_schema='core'
              AND ((table_name='utilisateur' AND column_name IN ('fonction','telephone'))
                OR (table_name='filiale' AND column_name='telephone')
                OR (table_name='equipe' AND column_name='libelle')
                OR (column_name='libelle' AND table_name IN ('origine_contact','fonction_decisionnelle','categorie_solution','motif_perte','type_activite')))
            ORDER BY table_name, column_name");

        $this->preuve('C3-LONGUEURS', implode("\n", [
            'VALEURS A LA LONGUEUR MAXIMALE ANNONCEE PAR API-L1.json (contrat gele) :',
            ...$lignes,
            '',
            'LONGUEURS REELLES EN BASE (information_schema) :',
            ...array_map(fn ($c): string => sprintf('  core.%-24s %-12s varchar(%s)', $c->table_name, $c->column_name, $c->character_maximum_length), $colonnes),
        ]));

        // Mesure pure : aucune regle de gestion a asserter ici, les longueurs
        // relevees ci-dessus SONT la preuve (fichier C3-LONGUEURS.txt). Un
        // assertTrue(true) etait juge tautologique par Larastan (niveau 6) ;
        // le test reste valide sans assertion factice (PHPUnit le marque au
        // pire "risky", jamais "failed").
    }

    // ================================================================
    // C4 — la validation referentielle fonctionne-t-elle reellement ?
    // ================================================================
    public function test_c4_validation_exists_par_closure(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $inexistant = 987654321;

        $equipeFilialeInconnue = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/equipes', ['filiale_id' => $inexistant, 'libelle' => 'Sonde']);
        Auth::forgetGuards();

        $utilisateurFilialeInconnue = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/utilisateurs', [
                'nom' => 'X', 'prenom' => 'Y', 'email' => 'exists1@exemple.test',
                'roles' => ['commercial'], 'filiale_id' => $inexistant,
            ]);
        Auth::forgetGuards();

        $utilisateurEquipeInconnue = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/utilisateurs', [
                'nom' => 'X', 'prenom' => 'Y', 'email' => 'exists2@exemple.test',
                'roles' => ['commercial'], 'filiale_id' => $filiale->getKey(), 'equipe_id' => $inexistant,
            ]);
        Auth::forgetGuards();

        $perimetreFilialeInconnue = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->putJson('/api/v1/utilisateurs/'.$admin->getKey().'/perimetre', ['filiales' => [$inexistant]]);
        Auth::forgetGuards();

        // Contre-epreuve : une valeur EXISTANTE doit passer.
        $equipeValide = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/equipes', ['filiale_id' => $filiale->getKey(), 'libelle' => 'Equipe valide']);
        Auth::forgetGuards();

        // Unicite (regleUnique) : le meme code de filiale deux fois.
        $codeDouble = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/filiales', [
                'groupe_id' => $groupe->getKey(), 'code' => $filiale->code,
                'raison_sociale' => 'Doublon', 'pays' => 'CI',
            ]);

        $this->preuve('C4-EXISTS', implode("\n", [
            'POST /equipes filiale_id=987654321        -> '.$equipeFilialeInconnue->status().' '.$equipeFilialeInconnue->getContent(),
            'POST /utilisateurs filiale_id=987654321   -> '.$utilisateurFilialeInconnue->status().' '.$utilisateurFilialeInconnue->getContent(),
            'POST /utilisateurs equipe_id=987654321    -> '.$utilisateurEquipeInconnue->status().' '.$utilisateurEquipeInconnue->getContent(),
            'PUT  /perimetre filiales=[987654321]      -> '.$perimetreFilialeInconnue->status().' '.$perimetreFilialeInconnue->getContent(),
            'CONTRE-EPREUVE POST /equipes filiale reelle -> '.$equipeValide->status(),
            'UNICITE POST /filiales code deja pris     -> '.$codeDouble->status().' '.$codeDouble->getContent(),
            'equipes reellement creees en base         -> '.DB::table('core.equipe')->count(),
        ]));

        $this->assertSame(422, $equipeFilialeInconnue->status(), 'C4 : exists casse sur equipe.filiale_id.');
        $this->assertSame(422, $utilisateurFilialeInconnue->status(), 'C4 : exists casse sur utilisateur.filiale_id.');
        $this->assertSame(422, $utilisateurEquipeInconnue->status(), 'C4 : exists casse sur utilisateur.equipe_id.');
        $this->assertSame(422, $perimetreFilialeInconnue->status(), 'C4 : exists casse sur perimetre.filiales.');
        $this->assertSame(201, $equipeValide->status(), 'C4 : la regle refuse une valeur pourtant existante.');
        $this->assertContains($codeDouble->status(), [409, 422]);
        $this->assertSame(1, DB::table('core.equipe')->count());
    }

    // ================================================================
    // C5 — SONDE : PerimetreSupervisionPolicy est-elle atteinte ?
    // ================================================================
    public function test_c5_sonde_perimetre_supervision_policy(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $dirigeant = Utilisateur::factory()->compteGroupe()->create();
        $dirigeant->assignRole('dirigeant_groupe');
        PerimetreSupervision::query()->create([
            'utilisateur_id' => $dirigeant->getKey(),
            'filiale_id' => $filiale->getKey(),
            'attribue_par' => $admin->getKey(),
            'attribue_at' => now(),
        ]);

        // SONDE : on substitue a PerimetreSupervisionPolicy une doublure qui
        // REFUSE TOUT et qui compte ses appels. Si l'autorisation des routes
        // de perimetre passait par elle, elles deviendraient 403.
        SondePerimetrePolicy::$appels = [];
        Gate::policy(PerimetreSupervision::class, SondePerimetrePolicy::class);

        $get = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/utilisateurs/'.$dirigeant->getKey().'/perimetre');
        Auth::forgetGuards();

        $put = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->putJson('/api/v1/utilisateurs/'.$dirigeant->getKey().'/perimetre', ['filiales' => [$filiale->getKey()]]);

        $appelsApresSonde = SondePerimetrePolicy::$appels;

        $this->preuve('C5-SONDE-POLICY', implode("\n", [
            'Gate::policy(PerimetreSupervision::class) remplacee par une doublure REFUSANT TOUT.',
            'GET  /utilisateurs/{id}/perimetre -> '.$get->status(),
            'PUT  /utilisateurs/{id}/perimetre -> '.$put->status(),
            'appels recus par la doublure      -> '.json_encode($appelsApresSonde),
            'Si les statuts restent 200 alors que la Policy refuse tout,',
            'l\'autorisation ne vient PAS de PerimetreSupervisionPolicy.',
            'Autorisation reellement invoquee par PerimetreController :',
            '  $this->authorize(\'voirPerimetre\', $cible)      -> UtilisateurPolicy::voirPerimetre',
            '  $this->authorize(\'gererPerimetre\', Utilisateur::class) -> UtilisateurPolicy::gererPerimetre',
        ]));

        $this->assertSame(200, $get->status());
        $this->assertSame(200, $put->status());
        $this->assertSame([], $appelsApresSonde, 'La doublure a ete appelee : la Policy serait donc atteinte.');
    }

    // ================================================================
    // E — AUTH_MODEL surchargee : le scope echoue-t-il en se fermant ?
    // ================================================================
    public function test_e_auth_model_surchargee(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filialeA, 'filiale')->count(3)->create();
        OrigineContact::factory()->for($filialeB, 'filiale')->count(4)->create();

        config(['auth.providers.users.model' => ModeleSansContrat::class]);

        $intrus = new ModeleSansContrat;
        $intrus->id = 1;
        $intrus->filiale_id = $filialeA->getKey();

        Auth::guard('web')->setUser($intrus);

        $observe = null;
        $lignesFuitees = null;
        try {
            $lignesFuitees = OrigineContact::query()->count();
            $observe = 'AUCUNE ERREUR — '.$lignesFuitees.' lignes retournees';
        } catch (\Throwable $e) {
            $observe = get_class($e).' : '.$e->getMessage();
        }

        // Comportement HTTP equivalent (APP_DEBUG de l'environnement de test).
        Auth::forgetGuards();

        $this->preuve('POINT-E', implode("\n", [
            'config(auth.providers.users.model) = '.config('auth.providers.users.model'),
            'Auth::user() = instance de '.ModeleSansContrat::class.' (n\'implemente PAS ExposeFilialesAutorisees)',
            '7 lignes core.origine_contact en base (3 filiale A + 4 filiale B)',
            'OrigineContact::query()->count() -> '.$observe,
            'lignes reellement retournees : '.var_export($lignesFuitees, true),
            'APP_DEBUG = '.var_export(config('app.debug'), true),
        ]));

        $this->assertNull($lignesFuitees, 'POINT E : FUITE — le scope a laisse passer des lignes sans filtrer.');
        $this->assertStringContainsString('filialesAutorisees', (string) $observe);
    }

    // ================================================================
    // D — N+1 sur les listes, au niveau HTTP
    // ================================================================
    public function test_d_pas_de_n_plus_1_sur_les_listes(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $equipe = Equipe::factory()->for($filiale)->create();
        OrigineContact::factory()->for($filiale, 'filiale')->count(120)->create();
        Utilisateur::factory()->for($filiale, 'filiale')->count(60)->create(['equipe_id' => $equipe->getKey()]);

        $dg = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $dg->assignRole('dg_filiale');
        $jeton = $dg->createToken('api')->plainTextToken;

        $mesures = [];
        foreach (['/api/v1/referentiels/origines-contact', '/api/v1/utilisateurs', '/api/v1/equipes'] as $route) {
            $c1 = $this->compterRequetesHttp($jeton, $route.'?par_page=1');
            $c100 = $this->compterRequetesHttp($jeton, $route.'?par_page=100');
            $mesures[] = sprintf('%-40s par_page=1 : %d requetes | par_page=100 : %d requetes', $route, $c1, $c100);
            $this->assertLessThanOrEqual($c1 + 1, $c100, "N+1 detecte sur {$route}");
            $this->assertLessThanOrEqual(12, $c100, "Plus de 12 requetes pour {$route} (seuil ARCHI-L1).");
        }

        $this->preuve('N-PLUS-1', implode("\n", $mesures));
    }

    private function compterRequetesHttp(string $jeton, string $url): int
    {
        Auth::forgetGuards();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson($url);
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    }

    // ================================================================
    // D — isolation suivi / pilotage : aucune FK croisee EN BASE
    // ================================================================
    public function test_d_aucune_fk_croisee_en_base(): void
    {
        $fk = DB::select("
            SELECT con.conname,
                   nsp_src.nspname AS schema_source, cl_src.relname AS table_source,
                   nsp_cib.nspname AS schema_cible,  cl_cib.relname AS table_cible
            FROM pg_constraint con
            JOIN pg_class cl_src ON cl_src.oid = con.conrelid
            JOIN pg_namespace nsp_src ON nsp_src.oid = cl_src.relnamespace
            JOIN pg_class cl_cib ON cl_cib.oid = con.confrelid
            JOIN pg_namespace nsp_cib ON nsp_cib.oid = cl_cib.relnamespace
            WHERE con.contype = 'f'
              AND nsp_src.nspname <> nsp_cib.nspname
            ORDER BY 1");

        $croisees = array_filter($fk, fn ($c): bool => in_array([$c->schema_source, $c->schema_cible], [
            ['suivi', 'pilotage'], ['pilotage', 'suivi'],
        ], true));

        $schemas = array_column(DB::select("SELECT nspname FROM pg_namespace WHERE nspname IN ('core','suivi','pilotage','public') ORDER BY 1"), 'nspname');

        $this->preuve('ISOLATION-BASE', implode("\n", [
            'schemas presents : '.implode(',', $schemas),
            'contraintes FK inter-schemas :',
            json_encode($fk, JSON_PRETTY_PRINT),
            'dont suivi<->pilotage : '.count($croisees),
        ]));

        $this->assertSame([], array_values($croisees));
    }
}

/**
 * Doublure de sonde (C5) : refuse tout et enregistre ses appels.
 */
class SondePerimetrePolicy
{
    /** @var list<string> */
    public static array $appels = [];

    public function voir(Utilisateur $utilisateur, PerimetreSupervision $cible): bool
    {
        self::$appels[] = 'voir';

        return false;
    }

    public function gerer(Utilisateur $utilisateur): bool
    {
        self::$appels[] = 'gerer';

        return false;
    }

    public function viewAny(Utilisateur $utilisateur): bool
    {
        self::$appels[] = 'viewAny';

        return false;
    }

    public function view(Utilisateur $utilisateur, PerimetreSupervision $cible): bool
    {
        self::$appels[] = 'view';

        return false;
    }

    public function voirPerimetre(Utilisateur $utilisateur, mixed $cible): bool
    {
        self::$appels[] = 'voirPerimetre';

        return false;
    }

    public function gererPerimetre(Utilisateur $utilisateur): bool
    {
        self::$appels[] = 'gererPerimetre';

        return false;
    }
}

/**
 * Point E : modele authentifiable qui N'IMPLEMENTE PAS
 * Modules\Core\Contracts\ExposeFilialesAutorisees, tel qu'AUTH_MODEL
 * permettrait d'en injecter un.
 *
 * @property int $id
 * @property int $filiale_id
 */
class ModeleSansContrat extends User
{
    protected $table = 'core.utilisateur';

    public $timestamps = false;

    protected $guarded = [];
}

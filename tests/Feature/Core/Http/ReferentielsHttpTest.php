<?php

namespace Tests\Feature\Core\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\Activite;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\MotifPerte;
use Modules\Core\Models\OrigineContact;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * API-L1 tag Referentiels (les cinq referentiels de filiale, ADR-L1-06) —
 * CA-22, CA-23, CA-24, pagination, N+1. Un seul referentiel (origines de
 * contact) est teste en profondeur : les quatre autres partagent le MEME
 * controleur abstrait et la MEME Resource (ADR-L1-06), un doublon complet
 * n'apporterait rien de plus que la preuve deja faite.
 */
class ReferentielsHttpTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();
    }

    // CA-23 : responsable_commercial cree, modifie et reordonne un element
    // de referentiel de SA filiale.
    public function test_ca23_responsable_commercial_gere_le_referentiel_de_sa_filiale(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $creation = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/origines-contact', ['libelle' => 'Salon professionnel']);
        $creation->assertStatus(201);
        $creation->assertJsonPath('filiale_id', $filiale->getKey());
        // BUG-L1-03 (QA-L1) : create() ne relit pas les DEFAULT PostgreSQL —
        // sans refresh() dans ServiceReferentiel::creer(), ces deux champs
        // requis par API-L1 sortaient a null dans le 201.
        $creation->assertJsonPath('actif', true);
        $creation->assertJsonPath('ordre', 0);
        $id = $creation->json('id');

        $modification = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/referentiels/origines-contact/'.$id, ['libelle' => 'Salon professionnel 2026']);
        $modification->assertOk();
        $modification->assertJsonPath('libelle', 'Salon professionnel 2026');

        $reordonnancement = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->putJson('/api/v1/referentiels/origines-contact/ordre', [
                'elements' => [['id' => $id, 'ordre' => 5]],
            ]);
        $reordonnancement->assertNoContent();
        $this->assertSame(5, OrigineContact::query()->findOrFail($id)->ordre);

        // RG-18, CA-24 : desactivation, jamais suppression.
        $desactivation = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/referentiels/origines-contact/'.$id, ['actif' => false]);
        $desactivation->assertOk();
        $desactivation->assertJsonPath('actif', false);
        $this->assertDatabaseHas('core_origine_contact', ['id' => $id, 'actif' => false]);
    }

    // CA-22, CA-23 : les referentiels d'une filiale B restent invisibles et
    // intouchables pour un utilisateur de la filiale A.
    public function test_ca22_une_filiale_ne_voit_ni_ne_modifie_le_referentiel_dune_autre(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();

        OrigineContact::factory()->for($filialeA, 'filiale')->create(['libelle' => 'Origine A']);
        $origineB = OrigineContact::factory()->for($filialeB, 'filiale')->create(['libelle' => 'Origine B']);

        $responsableA = Utilisateur::factory()->for($filialeA, 'filiale')->create();
        $responsableA->assignRole('responsable_commercial');
        $jeton = $responsableA->createToken('api')->plainTextToken;

        // Invisible en liste.
        $liste = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/referentiels/origines-contact');
        $liste->assertOk();
        $libelles = collect((array) $liste->json('data'))->pluck('libelle')->all();
        $this->assertContains('Origine A', $libelles);
        $this->assertNotContains('Origine B', $libelles);

        // Intouchable en modification : 404 (cloisonnee par le Global Scope,
        // API-L1 § Err404 « inexistante OU hors perimetre »).
        $modification = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/referentiels/origines-contact/'.$origineB->getKey(), ['libelle' => 'Piratee']);
        $modification->assertStatus(404);

        $this->assertDatabaseHas('core_origine_contact', ['id' => $origineB->getKey(), 'libelle' => 'Origine B']);
    }

    // Commercial (role commercial) lit mais ne peut rien creer.
    public function test_commercial_lit_mais_ne_cree_pas_de_referentiel(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filiale, 'filiale')->create();

        $commercial = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $commercial->assignRole('commercial');
        $jeton = $commercial->createToken('api')->plainTextToken;

        $liste = $this->withHeader('Authorization', 'Bearer '.$jeton)->getJson('/api/v1/referentiels/origines-contact');
        $liste->assertOk();

        $creation = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/origines-contact', ['libelle' => 'Interdit']);
        $creation->assertStatus(403);
    }

    // Libelle deja utilise dans la filiale -> 409 (pas 422), code EF-2.3.
    public function test_libelle_deja_utilise_dans_la_filiale_renvoie_409(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filiale, 'filiale')->create(['libelle' => 'Salon']);

        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/origines-contact', ['libelle' => 'Salon']);

        $reponse->assertStatus(409);
        $reponse->assertJson(['code' => 'EF-2.3']);
    }

    // CA-24 : aucune route DELETE n'est exposee sur LES CINQ REFERENTIELS
    // DE CORE (origines-contact, fonctions-decisionnelles,
    // categories-solution, motifs-perte, types-activite — RG-18, aucune
    // suppression physique).
    //
    // PERIMETRE RESTREINT AU GROUPE CORE UNGATED (prefixe exact
    // 'api/v1/referentiels/') depuis la mission dev-backend (ecran 96
    // « Textes types ») : le simple str_contains(..., 'referentiels')
    // capturait AUSSI /api/v1/suivi/referentiels/textes-types/{id}, qui
    // N'EST PAS vise par RG-18/CA-24 — suivi_texte_type n'est ni une piste,
    // ni une activite, ni un devis, ni une evaluation (CLAUDE.md § 4), et sa
    // suppression physique est une decision assumee et documentee
    // (Modules\Suivi\Http\Controllers\TexteTypeController::destroy). Le
    // critere se resserre donc au chemin EXACT des cinq referentiels
    // historiques, sans affaiblir la garantie qu'il verifie pour eux.
    public function test_ca24_aucune_route_delete_nest_exposee(): void
    {
        $routesDelete = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (in_array('DELETE', $route->methods(), true) && str_starts_with($route->uri(), 'api/v1/referentiels/')) {
                $routesDelete[] = $route->uri();
            }
        }

        $this->assertCount(0, $routesDelete, 'RG-18, CA-24 : aucune route DELETE ne doit exister sur les cinq referentiels de core.');

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $origine = OrigineContact::factory()->for($filiale, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $suppression = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->deleteJson('/api/v1/referentiels/origines-contact/'.$origine->getKey());

        $this->assertContains($suppression->status(), [404, 405]);
        $this->assertDatabaseHas('core_origine_contact', ['id' => $origine->getKey()]);
    }

    // Pagination : defaut 25, un par_page=1000 est plafonne a 100.
    public function test_pagination_est_plafonnee_a_cent_sur_les_referentiels(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filiale, 'filiale')->count(150)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/origines-contact?par_page=1000');

        $reponse->assertOk();
        $reponse->assertJsonPath('meta.par_page', 100);
        $this->assertCount(100, $reponse->json('data'));
        $this->assertSame(150, $reponse->json('meta.total'));
    }

    // Aucune requete N+1 sur la liste des referentiels (docs/tests.md §5).
    public function test_aucune_requete_n_plus_un_sur_la_liste_des_referentiels(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filiale, 'filiale')->count(40)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        DB::enableQueryLog();
        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/origines-contact?par_page=40');
        $nombreRequetes = count(DB::getQueryLog());
        DB::disableQueryLog();

        $reponse->assertOk();
        $this->assertLessThan(10, $nombreRequetes, 'La liste des referentiels ne doit pas generer de N+1.');
    }

    // type_activite : seul referentiel a porter compte_rdv (RG-P12), et son
    // propre controleur/FormRequest (EcritureTypeActiviteRequest), preuve
    // que la factorisation ADR-L1-06 n'ecrase pas l'exception.
    public function test_type_activite_porte_compte_rdv(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/types-activite', ['libelle' => 'Rendez-vous', 'compte_rdv' => true]);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('compte_rdv', true);

        $filtre = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/types-activite?compte_rdv=true');
        $filtre->assertOk();
        $this->assertCount(1, $filtre->json('data'));
    }

    // BUG-L1-03 (QA-L1) : compte_rdv absent du corps -> DEFAULT PostgreSQL
    // (false) doit etre relu et rendu, pas null.
    public function test_creation_type_activite_sans_compte_rdv_rend_le_defaut_false(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/types-activite', ['libelle' => 'Appel de qualification']);

        $reponse->assertStatus(201);
        $reponse->assertJsonPath('compte_rdv', false);
        $reponse->assertJsonPath('actif', true);
        $reponse->assertJsonPath('ordre', 0);
    }

    // Ecran 90 « Parametrage de la filiale › Types d'activite », colonne
    // « Utilisations » : COMPTE DERIVE (core_activite.type_activite_id),
    // jamais une colonne de core_type_activite.
    //
    // Acteur : responsable_commercial (et non admin_groupe) — core_activite
    // est de nature Commerciale (Modules\Core\Models\Activite::
    // natureCloisonnement()) et admin_groupe a VOLONTAIREMENT un
    // perimetreCommercial() vide (Modules\Core\Models\Utilisateur::
    // perimetreCommercial(), « ABSENCE D'OCTROI volontaire ») : withCount()
    // consomme le Global Scope de core_activite et rendrait 0 partout sous
    // ce role, ce qui ne teste rien. La maquette de l'ecran 90 n'inclut
    // d'ailleurs que commercial/responsable/dg, jamais admin_groupe.
    public function test_type_activite_rend_le_nombre_d_activites_derive(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $tiers = Tiers::factory()->for($filiale, 'filiale')->create();

        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');

        $typeUtilise = TypeActivite::factory()->for($filiale, 'filiale')->create(['libelle' => 'Appel']);
        Activite::factory()
            ->for($filiale, 'filiale')
            ->for($tiers, 'tiers')
            ->for($typeUtilise, 'typeActivite')
            ->for($responsable, 'auteur')
            ->count(3)
            ->create();

        $typeInutilise = TypeActivite::factory()->for($filiale, 'filiale')->create(['libelle' => 'Visite']);

        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/types-activite');

        $reponse->assertOk();
        $parLibelle = collect((array) $reponse->json('data'))->keyBy('libelle');
        $this->assertSame(3, $parLibelle->get('Appel')['nb_activites']);
        $this->assertSame(0, $parLibelle->get('Visite')['nb_activites']);
    }

    // Aucune requete N+1 introduite par nb_activites : un seul withCount
    // agregat, pas une requete par ligne (meme convention de mesure que
    // Tests\Feature\Core\ResolutionPerimetreRequeteCountTest, chauffe puis
    // mesure). Tiers/auteur/filiale partages entre toutes les activites
    // creees : seul type_activite_id varie, pour ne pas epuiser les
    // generateurs faker->unique() des factories imbriquees (code filiale,
    // matricule) sur 40 lignes.
    public function test_aucune_requete_n_plus_un_sur_la_liste_des_types_activite(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $tiers = Tiers::factory()->for($filiale, 'filiale')->create();

        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');

        $types = TypeActivite::factory()->for($filiale, 'filiale')->count(20)->create();
        foreach ($types as $type) {
            Activite::factory()
                ->for($filiale, 'filiale')
                ->for($tiers, 'tiers')
                ->for($type, 'typeActivite')
                ->for($responsable, 'auteur')
                ->count(2)
                ->create();
        }

        $jeton = $responsable->createToken('api')->plainTextToken;

        // Appel de chauffe (warm-up), hors mesure.
        $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/types-activite?par_page=20');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/types-activite?par_page=20');
        $nombreRequetes = count(DB::getQueryLog());
        DB::disableQueryLog();

        $reponse->assertOk();
        $this->assertCount(20, $reponse->json('data'));
        $this->assertLessThan(10, $nombreRequetes, 'La liste des types d\'activite ne doit pas generer de N+1 avec nb_activites.');
    }

    // Les quatre autres referentiels n'ont pas de notion « d'utilisations » :
    // nb_activites doit rester ABSENT de leur reponse (pas juste a 0).
    public function test_les_autres_referentiels_ne_portent_pas_nb_activites(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        OrigineContact::factory()->for($filiale, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/origines-contact');

        $reponse->assertOk();
        $element = collect((array) $reponse->json('data'))->first();
        $this->assertArrayNotHasKey('nb_activites', $element);
    }

    // Ecran 91 « Parametrage de la filiale › Fonctions decisionnelles »,
    // colonne « Utilisations » : COMPTE DERIVE (core_contact.
    // fonction_decisionnelle_id), jamais suivi_spectre_decision/
    // spectre_piste (frontiere de module, CLAUDE.md § 1).
    //
    // Acteur : responsable_commercial (et non admin_groupe), meme raison que
    // test_type_activite_rend_le_nombre_d_activites_derive : core_contact
    // est de nature Commerciale (Modules\Core\Models\Contact::
    // natureCloisonnement()) et admin_groupe a volontairement un
    // perimetreCommercial() vide.
    public function test_fonction_decisionnelle_rend_le_nombre_de_contacts_derive(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $tiers = Tiers::factory()->for($filiale, 'filiale')->create();

        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');

        $fonctionUtilisee = FonctionDecisionnelle::factory()->for($filiale, 'filiale')->create(['libelle' => 'DG']);
        Contact::factory()
            ->for($filiale, 'filiale')
            ->for($tiers, 'tiers')
            ->count(3)
            ->create(['fonction_decisionnelle_id' => $fonctionUtilisee->getKey()]);

        $fonctionInutilisee = FonctionDecisionnelle::factory()->for($filiale, 'filiale')->create(['libelle' => 'DSI']);

        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/fonctions-decisionnelles');

        $reponse->assertOk();
        $parLibelle = collect((array) $reponse->json('data'))->keyBy('libelle');
        $this->assertSame(3, $parLibelle->get('DG')['nb_contacts']);
        $this->assertSame(0, $parLibelle->get('DSI')['nb_contacts']);
    }

    // Aucune requete N+1 introduite par nb_contacts : un seul withCount
    // agregat, pas une requete par ligne (meme convention de mesure que
    // test_aucune_requete_n_plus_un_sur_la_liste_des_types_activite).
    public function test_aucune_requete_n_plus_un_sur_la_liste_des_fonctions_decisionnelles(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $tiers = Tiers::factory()->for($filiale, 'filiale')->create();

        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');

        $fonctions = FonctionDecisionnelle::factory()->for($filiale, 'filiale')->count(20)->create();
        foreach ($fonctions as $fonction) {
            Contact::factory()
                ->for($filiale, 'filiale')
                ->for($tiers, 'tiers')
                ->count(2)
                ->create(['fonction_decisionnelle_id' => $fonction->getKey()]);
        }

        $jeton = $responsable->createToken('api')->plainTextToken;

        // Appel de chauffe (warm-up), hors mesure.
        $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/fonctions-decisionnelles?par_page=20');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/fonctions-decisionnelles?par_page=20');
        $nombreRequetes = count(DB::getQueryLog());
        DB::disableQueryLog();

        $reponse->assertOk();
        $this->assertCount(20, $reponse->json('data'));
        $this->assertLessThan(10, $nombreRequetes, 'La liste des fonctions decisionnelles ne doit pas generer de N+1 avec nb_contacts.');
    }

    // Les quatre autres referentiels (types-activite inclus : nb_activites
    // et nb_contacts sont deux champs distincts, l'un n'implique pas
    // l'autre) ne portent PAS de champ nb_contacts.
    public function test_les_autres_referentiels_ne_portent_pas_nb_contacts(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        foreach (['origines-contact', 'types-activite', 'categories-solution', 'motifs-perte'] as $chemin) {
            $this->seedUnElementPour($chemin, $filiale);

            $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
                ->getJson('/api/v1/referentiels/'.$chemin);

            $reponse->assertOk();
            $element = collect((array) $reponse->json('data'))->first();
            $this->assertArrayNotHasKey('nb_contacts', $element, 'referentiel : '.$chemin);
        }
    }

    // Non-regression : nb_activites reste reserve a type_activite, absent de
    // fonction_decisionnelle (qui porte desormais nb_contacts, un champ
    // distinct).
    public function test_nb_activites_absent_de_la_fonction_decisionnelle(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        FonctionDecisionnelle::factory()->for($filiale, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/fonctions-decisionnelles');

        $reponse->assertOk();
        $element = collect((array) $reponse->json('data'))->first();
        $this->assertArrayNotHasKey('nb_activites', $element);
        $this->assertArrayHasKey('nb_contacts', $element);
    }

    // Ecran 92 « Parametrage de la filiale › Origines de contact », colonne
    // « Utilisations » : COMPTE DERIVE (core_piste.origine_contact_id),
    // JAMAIS core_contact malgre le nom de la table (EF-2.3 : « origine de
    // contact » decrit comment le PROSPECT a ete approche la premiere fois,
    // c'est la piste qui porte cette colonne).
    public function test_origine_contact_rend_le_nombre_de_pistes_derive(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $tiers = Tiers::factory()->for($filiale, 'filiale')->create();

        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');

        $origineUtilisee = OrigineContact::factory()->for($filiale, 'filiale')->create(['libelle' => 'Salon']);
        Piste::factory()
            ->for($filiale, 'filiale')
            ->for($tiers, 'tiers')
            ->for($responsable, 'porteur')
            ->count(3)
            ->create(['origine_contact_id' => $origineUtilisee->getKey()]);

        $origineInutilisee = OrigineContact::factory()->for($filiale, 'filiale')->create(['libelle' => 'Site web']);

        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/origines-contact');

        $reponse->assertOk();
        $parLibelle = collect((array) $reponse->json('data'))->keyBy('libelle');
        $this->assertSame(3, $parLibelle->get('Salon')['nb_pistes']);
        $this->assertSame(0, $parLibelle->get('Site web')['nb_pistes']);
    }

    // Aucune requete N+1 introduite par nb_pistes : un seul withCount
    // agregat, pas une requete par ligne (meme convention de mesure que
    // test_aucune_requete_n_plus_un_sur_la_liste_des_fonctions_decisionnelles).
    public function test_aucune_requete_n_plus_un_sur_la_liste_des_origines_contact_avec_nb_pistes(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $tiers = Tiers::factory()->for($filiale, 'filiale')->create();

        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');

        $origines = OrigineContact::factory()->for($filiale, 'filiale')->count(20)->create();
        foreach ($origines as $origine) {
            Piste::factory()
                ->for($filiale, 'filiale')
                ->for($tiers, 'tiers')
                ->for($responsable, 'porteur')
                ->count(2)
                ->create(['origine_contact_id' => $origine->getKey()]);
        }

        $jeton = $responsable->createToken('api')->plainTextToken;

        // Appel de chauffe (warm-up), hors mesure.
        $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/origines-contact?par_page=20');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/origines-contact?par_page=20');
        $nombreRequetes = count(DB::getQueryLog());
        DB::disableQueryLog();

        $reponse->assertOk();
        $this->assertCount(20, $reponse->json('data'));
        $this->assertLessThan(10, $nombreRequetes, 'La liste des origines de contact ne doit pas generer de N+1 avec nb_pistes.');
    }

    // Les quatre autres referentiels n'ont pas de notion de pistes :
    // nb_pistes doit rester ABSENT de leur reponse (pas juste a 0).
    public function test_les_autres_referentiels_ne_portent_pas_nb_pistes(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        foreach (['types-activite', 'fonctions-decisionnelles', 'categories-solution', 'motifs-perte'] as $chemin) {
            $this->seedUnElementPour($chemin, $filiale);

            $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
                ->getJson('/api/v1/referentiels/'.$chemin);

            $reponse->assertOk();
            $element = collect((array) $reponse->json('data'))->first();
            $this->assertArrayNotHasKey('nb_pistes', $element, 'referentiel : '.$chemin);
        }
    }

    // Non-regression et etancheite croisee : nb_pistes reste reserve a
    // origine_contact, absent de type_activite (nb_activites) et de
    // fonction_decisionnelle (nb_contacts) ; et reciproquement,
    // origine_contact ne porte ni nb_activites ni nb_contacts. Trois champs
    // distincts, mutuellement exclusifs.
    public function test_etancheite_croisee_des_trois_champs_nb_activites_nb_contacts_nb_pistes(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        TypeActivite::factory()->for($filiale, 'filiale')->create();
        FonctionDecisionnelle::factory()->for($filiale, 'filiale')->create();
        OrigineContact::factory()->for($filiale, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponseTypeActivite = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/types-activite');
        $reponseTypeActivite->assertOk();
        $elementTypeActivite = collect((array) $reponseTypeActivite->json('data'))->first();
        $this->assertArrayHasKey('nb_activites', $elementTypeActivite);
        $this->assertArrayNotHasKey('nb_contacts', $elementTypeActivite);
        $this->assertArrayNotHasKey('nb_pistes', $elementTypeActivite);

        $reponseFonctionDecisionnelle = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/fonctions-decisionnelles');
        $reponseFonctionDecisionnelle->assertOk();
        $elementFonctionDecisionnelle = collect((array) $reponseFonctionDecisionnelle->json('data'))->first();
        $this->assertArrayHasKey('nb_contacts', $elementFonctionDecisionnelle);
        $this->assertArrayNotHasKey('nb_activites', $elementFonctionDecisionnelle);
        $this->assertArrayNotHasKey('nb_pistes', $elementFonctionDecisionnelle);

        $reponseOrigineContact = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/origines-contact');
        $reponseOrigineContact->assertOk();
        $elementOrigineContact = collect((array) $reponseOrigineContact->json('data'))->first();
        $this->assertArrayHasKey('nb_pistes', $elementOrigineContact);
        $this->assertArrayNotHasKey('nb_activites', $elementOrigineContact);
        $this->assertArrayNotHasKey('nb_contacts', $elementOrigineContact);
    }

    // Demande directe (hors maquette), ecran 91 colonne « Code » : creation
    // avec un code, modification du code, lecture apres coup. Mirror du
    // test_type_activite_porte_compte_rdv pour le second des cinq
    // referentiels a porter une colonne propre.
    public function test_fonction_decisionnelle_porte_un_code(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $creation = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/fonctions-decisionnelles', ['libelle' => 'Directeur general', 'code' => 'DG']);
        $creation->assertStatus(201);
        $creation->assertJsonPath('code', 'DG');
        $id = $creation->json('id');

        $modification = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->patchJson('/api/v1/referentiels/fonctions-decisionnelles/'.$id, ['code' => 'DGA']);
        $modification->assertOk();
        $modification->assertJsonPath('code', 'DGA');

        $this->assertDatabaseHas('core_fonction_decisionnelle', ['id' => $id, 'code' => 'DGA']);
    }

    // NULLABLE SANS BACKFILL (migration 2026_10_09_000055) : une creation
    // sans code reste valide et rend null, pas une chaine vide ni une
    // erreur de validation.
    public function test_fonction_decisionnelle_sans_code_rend_null(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $creation = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/fonctions-decisionnelles', ['libelle' => 'Directeur technique']);

        $creation->assertStatus(201);
        $creation->assertJsonPath('code', null);
    }

    // Doublon de code dans la meme filiale -> 409 (meme convention HTTP que
    // le doublon de libelle, test_libelle_deja_utilise_dans_la_filiale_renvoie_409),
    // AVEC UN MESSAGE DISTINCT : la contrainte uq_fonction_decisionnelle_
    // filiale_code n'est pas uq_fonction_decisionnelle_filiale_libelle, le
    // message ne doit pas parler de libelle alors que lui n'est pour rien
    // dans ce conflit.
    public function test_code_deja_utilise_dans_la_filiale_renvoie_409_avec_message_distinct(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        FonctionDecisionnelle::factory()->for($filiale, 'filiale')->create(['libelle' => 'Directeur general', 'code' => 'DG']);

        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/fonctions-decisionnelles', ['libelle' => 'Directeur general adjoint', 'code' => 'DG']);

        $reponse->assertStatus(409);
        $reponse->assertJson(['code' => 'EF-2.2']);
        $reponse->assertJsonPath('message', 'Ce code est deja utilise dans cette filiale.');
    }

    // Insensibilite a la casse (lower(code), meme convention que
    // lower(libelle)) : 'dg' et 'DG' sont le MEME code pour la contrainte.
    public function test_code_deja_utilise_est_insensible_a_la_casse(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        FonctionDecisionnelle::factory()->for($filiale, 'filiale')->create(['libelle' => 'Directeur general', 'code' => 'DG']);

        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/fonctions-decisionnelles', ['libelle' => 'Doublon', 'code' => 'dg']);

        $reponse->assertStatus(409);
        $reponse->assertJsonPath('message', 'Ce code est deja utilise dans cette filiale.');
    }

    // Deux fonctions decisionnelles de FILIALES DIFFERENTES peuvent porter
    // le meme code : la contrainte est (filiale_id, code), pas code seul.
    public function test_le_meme_code_est_autorise_dans_deux_filiales_differentes(): void
    {
        $groupe = Groupe::factory()->create();
        $filialeA = Filiale::factory()->for($groupe)->create();
        $filialeB = Filiale::factory()->for($groupe)->create();
        FonctionDecisionnelle::factory()->for($filialeA, 'filiale')->create(['code' => 'DG']);

        $responsableB = Utilisateur::factory()->for($filialeB, 'filiale')->create();
        $responsableB->assignRole('responsable_commercial');
        $jeton = $responsableB->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/fonctions-decisionnelles', ['libelle' => 'Directeur general', 'code' => 'DG']);

        $reponse->assertStatus(201);
    }

    // Plusieurs fonctions decisionnelles d'une meme filiale peuvent rester
    // SIMULTANEMENT sans code (NULL n'entre jamais en conflit avec lui-meme
    // dans un index unique PostgreSQL, meme partiel).
    public function test_plusieurs_fonctions_decisionnelles_sans_code_coexistent(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $responsable = Utilisateur::factory()->for($filiale, 'filiale')->create();
        $responsable->assignRole('responsable_commercial');
        $jeton = $responsable->createToken('api')->plainTextToken;

        $premiere = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/fonctions-decisionnelles', ['libelle' => 'Sans code 1']);
        $premiere->assertStatus(201);

        $seconde = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->postJson('/api/v1/referentiels/fonctions-decisionnelles', ['libelle' => 'Sans code 2']);
        $seconde->assertStatus(201);
    }

    // Non-regression / etancheite : categorie_solution (via
    // ReferentielResumeResource, Modules\Core\Http\Resources\
    // ReferentielResumeResource) ne porte TOUJOURS PAS de champ code — seule
    // la projection DEDIEE du spectre de decision (LigneSpectreResource) en
    // porte un (voir tests/Feature/Suivi).
    public function test_categorie_solution_ne_porte_pas_de_champ_code(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        CategorieSolution::factory()->for($filiale, 'filiale')->create();

        $admin = Utilisateur::factory()->compteGroupe()->create();
        $admin->assignRole('admin_groupe');
        $jeton = $admin->createToken('api')->plainTextToken;

        $reponse = $this->withHeader('Authorization', 'Bearer '.$jeton)
            ->getJson('/api/v1/referentiels/categories-solution');

        $reponse->assertOk();
        $element = collect((array) $reponse->json('data'))->first();
        $this->assertArrayNotHasKey('code', $element);
    }

    private function seedUnElementPour(string $chemin, Filiale $filiale): void
    {
        match ($chemin) {
            'origines-contact' => OrigineContact::factory()->for($filiale, 'filiale')->create(),
            'types-activite' => TypeActivite::factory()->for($filiale, 'filiale')->create(),
            'fonctions-decisionnelles' => FonctionDecisionnelle::factory()->for($filiale, 'filiale')->create(),
            'categories-solution' => CategorieSolution::factory()->for($filiale, 'filiale')->create(),
            'motifs-perte' => MotifPerte::factory()->for($filiale, 'filiale')->create(),
            default => throw new \RuntimeException('Chemin de referentiel inconnu : '.$chemin),
        };
    }
}

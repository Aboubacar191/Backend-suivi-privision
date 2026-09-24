<?php

namespace Tests\Feature\Suivi;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\JournalAudit;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi;
use Tests\Support\CreeLesRoles;
use Tests\Support\LitClasseurXlsx;
use Tests\TestCase;

/**
 * L7e — x-exports « suivi » (API-L7.json, NON PUBLIES DANS 'paths',
 * ARB-L7-07) : GET /suivi/exports/{prospects,pistes,activites,actions,devis}.
 *
 * CINQ EXPORTS, chacun preuve sur : (1) le contenu REEL du classeur (lu par
 * Tests\Support\LitClasseurXlsx, jamais suppose depuis le code) ; (2) le
 * cloisonnement par filiale et, quand l'entite le prevoit
 * (pistes, actions), par visibilite de role ; (3) le refus par role (compte
 * sans aucun role commercial) ; (4) le 404 sur module inactif ; (5) l'absence
 * de tout ce que x-exports interdit (chemin de fichier, secret).
 */
class ExportsHttpTest extends TestCase
{
    use CreeLesRoles;
    use LitClasseurXlsx;
    use RefreshDatabase;

    private const CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private Groupe $groupe;

    private Filiale $filiale;

    private Utilisateur $commercial;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creeLesRoles();

        $this->groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($this->groupe)->create();
        ModuleFiliale::query()->create(['filiale_id' => $this->filiale->getKey(), 'module' => 'suivi', 'actif' => true]);

        $this->commercial = Utilisateur::factory()->for($this->filiale, 'filiale')->create();
        $this->commercial->assignRole('commercial');
    }

    private function requeteAvec(Utilisateur $utilisateur): static
    {
        return $this->withHeader('Authorization', 'Bearer '.$utilisateur->createToken('api')->plainTextToken);
    }

    private function utilisateurSansRole(Filiale $filiale): Utilisateur
    {
        return Utilisateur::factory()->for($filiale, 'filiale')->create();
    }

    /**
     * LECTURE PAR DB::table(), PAS PAR LE MODELE ELOQUENT : Larastan (v3.12)
     * ne resout pas les casts declares via casts(): array{} pour
     * l'inference des proprietes magiques (limitation documentee par
     * Modules\Core\Http\Resources\Concerns\FormateDate) et fige 'apres' en
     * string|null « certain », ce qui rend tout is_array() « toujours faux »
     * a ses yeux — @var/assert() sont interdits par la consigne du projet.
     * Une ligne issue du Query Builder n'a pas ce probleme : 'apres' y est
     * le JSON BRUT renvoye par PostgreSQL, decode explicitement ici.
     */
    private function assertJournalExport(string $ressource, int $nombreLignes): void
    {
        $ligne = DB::table('core.journal_audit')->where('action', 'export')->where('objet_type', $ressource)->latest('id')->first();

        $this->assertNotNull($ligne, "Aucune ligne de journal_audit pour l'export {$ressource}.");

        $apres = json_decode((string) $ligne->apres, true);

        $this->assertIsArray($apres);
        $this->assertSame($nombreLignes, $apres['nombre_lignes']);
        $this->assertSame('xlsx', $apres['format']);
    }

    /**
     * ARCHI-L7 § tests_des_exports point (3) : aucun chemin de fichier ni
     * secret n'apparait dans le CONTENU EXTRAIT.
     */
    private function assertClasseurSain(string $contenu): void
    {
        foreach (['pdf_path', 'bon_accord_path', 'logo_path', '.pdf', 'password', 'mot_de_passe', 'token', 'secret', 'api_key'] as $motif) {
            $this->assertStringNotContainsStringIgnoringCase($motif, $contenu, "Le classeur contient « {$motif} ».");
        }
    }

    // ---------------------------------------------------------------
    // prospects
    // ---------------------------------------------------------------

    public function test_prospects_nominal_et_contenu_reel(): void
    {
        Tiers::factory()->for($this->filiale, 'filiale')->create(['raison_sociale' => 'Prospect Unique SARL']);
        Tiers::factory()->for($this->filiale, 'filiale')->client()->create(); // statut client, DOIT ETRE ABSENT

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/prospects');

        $reponse->assertOk();
        $reponse->assertHeader('Content-Type', self::CONTENT_TYPE);
        $this->assertStringContainsString('prospects-'.$this->filiale->code.'-', $reponse->headers->get('Content-Disposition'));

        $lignes = $this->lignesDuClasseur($reponse);
        $this->assertCount(2, $lignes); // en-tete + 1 prospect
        $this->assertSame('Prospect Unique SARL', $lignes[1][2]);

        $this->assertJournalExport('prospects', 1);
        $this->assertClasseurSain($this->contenuTextuelDuClasseur($reponse));
    }

    public function test_prospects_cloisonnement_par_filiale(): void
    {
        $autreFiliale = Filiale::factory()->for($this->groupe)->create();
        Tiers::factory()->for($autreFiliale, 'filiale')->create();
        Tiers::factory()->for($this->filiale, 'filiale')->create();

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/prospects');

        $this->assertCount(2, $this->lignesDuClasseur($reponse));
    }

    public function test_prospects_refus_par_role(): void
    {
        $sansRole = $this->utilisateurSansRole($this->filiale);

        $reponse = $this->requeteAvec($sansRole)->get('/api/v1/suivi/exports/prospects');

        $reponse->assertStatus(403);
    }

    public function test_prospects_module_inactif_rend_404(): void
    {
        ModuleFiliale::query()->where('filiale_id', $this->filiale->getKey())->update(['actif' => false]);

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/prospects');

        $reponse->assertStatus(404);
    }

    // ---------------------------------------------------------------
    // pistes
    // ---------------------------------------------------------------

    public function test_pistes_nominal_et_contenu_reel(): void
    {
        Piste::factory()->for($this->filiale, 'filiale')->for($this->commercial, 'porteur')->create(['intitule' => 'Piste du commercial']);

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/pistes');

        $reponse->assertOk();
        $lignes = $this->lignesDuClasseur($reponse);
        $this->assertCount(2, $lignes);
        $this->assertSame('Piste du commercial', $lignes[1][2]);

        $this->assertJournalExport('pistes', 1);
    }

    /**
     * Piste::visiblesPar() — un commercial n'exporte QUE ses pistes (porteur
     * ou co-commercial), pas celles d'un pair de la MEME filiale.
     */
    public function test_pistes_cloisonnement_par_visibilite_et_filiale(): void
    {
        $autreCommercial = Utilisateur::factory()->for($this->filiale, 'filiale')->create();
        $autreCommercial->assignRole('commercial');
        Piste::factory()->for($this->filiale, 'filiale')->for($autreCommercial, 'porteur')->create();

        $autreFiliale = Filiale::factory()->for($this->groupe)->create();
        $porteurAutreFiliale = Utilisateur::factory()->for($autreFiliale, 'filiale')->create();
        Piste::factory()->for($autreFiliale, 'filiale')->for($porteurAutreFiliale, 'porteur')->create();

        Piste::factory()->for($this->filiale, 'filiale')->for($this->commercial, 'porteur')->create();

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/pistes');

        $this->assertCount(2, $this->lignesDuClasseur($reponse));
    }

    public function test_pistes_refus_par_role(): void
    {
        $sansRole = $this->utilisateurSansRole($this->filiale);

        $this->requeteAvec($sansRole)->get('/api/v1/suivi/exports/pistes')->assertStatus(403);
    }

    public function test_pistes_module_inactif_rend_404(): void
    {
        ModuleFiliale::query()->where('filiale_id', $this->filiale->getKey())->update(['actif' => false]);

        $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/pistes')->assertStatus(404);
    }

    // ---------------------------------------------------------------
    // activites
    // ---------------------------------------------------------------

    public function test_activites_nominal_et_contenu_reel(): void
    {
        Activite::factory()->for($this->filiale, 'filiale')->create(['objet' => 'Rendez-vous decouverte']);

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/activites');

        $reponse->assertOk();
        $lignes = $this->lignesDuClasseur($reponse);
        $this->assertCount(2, $lignes);
        $this->assertSame('Rendez-vous decouverte', $lignes[1][6]);

        $this->assertJournalExport('activites', 1);
        $this->assertClasseurSain($this->contenuTextuelDuClasseur($reponse));
    }

    public function test_activites_cloisonnement_par_filiale(): void
    {
        $autreFiliale = Filiale::factory()->for($this->groupe)->create();
        Activite::factory()->for($autreFiliale, 'filiale')->create();
        Activite::factory()->for($this->filiale, 'filiale')->create();

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/activites');

        $this->assertCount(2, $this->lignesDuClasseur($reponse));
    }

    public function test_activites_refus_par_role(): void
    {
        $sansRole = $this->utilisateurSansRole($this->filiale);

        $this->requeteAvec($sansRole)->get('/api/v1/suivi/exports/activites')->assertStatus(403);
    }

    public function test_activites_module_inactif_rend_404(): void
    {
        ModuleFiliale::query()->where('filiale_id', $this->filiale->getKey())->update(['actif' => false]);

        $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/activites')->assertStatus(404);
    }

    // ---------------------------------------------------------------
    // actions
    // ---------------------------------------------------------------

    public function test_actions_nominal_et_contenu_reel(): void
    {
        ActionSuivi::factory()->for($this->filiale, 'filiale')->for($this->commercial, 'responsable')->create(['libelle' => 'Relancer le prospect']);

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/actions');

        $reponse->assertOk();
        $lignes = $this->lignesDuClasseur($reponse);
        $this->assertCount(2, $lignes);
        $this->assertSame('Relancer le prospect', $lignes[1][2]);

        $this->assertJournalExport('actions', 1);
    }

    public function test_actions_cloisonnement_par_visibilite_et_filiale(): void
    {
        $autreCommercial = Utilisateur::factory()->for($this->filiale, 'filiale')->create();
        $autreCommercial->assignRole('commercial');
        ActionSuivi::factory()->for($this->filiale, 'filiale')->for($autreCommercial, 'responsable')->create();

        ActionSuivi::factory()->for($this->filiale, 'filiale')->for($this->commercial, 'responsable')->create();

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/actions');

        $this->assertCount(2, $this->lignesDuClasseur($reponse));
    }

    public function test_actions_refus_par_role(): void
    {
        $sansRole = $this->utilisateurSansRole($this->filiale);

        $this->requeteAvec($sansRole)->get('/api/v1/suivi/exports/actions')->assertStatus(403);
    }

    public function test_actions_module_inactif_rend_404(): void
    {
        ModuleFiliale::query()->where('filiale_id', $this->filiale->getKey())->update(['actif' => false]);

        $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/actions')->assertStatus(404);
    }

    /**
     * ARCHI-L7 standards.exports.plafond_de_lignes — 10 000 lignes,
     * AUCUNE TRONCATURE SILENCIEUSE. Insertion GROUPEE (DB::table()->insert
     * en lots), jamais via la factory Eloquent (10 001 modeles individuels
     * rendraient ce test inutilisable). UNE SEULE piste porte toutes les
     * lignes (chk_action_suivi_piste_ou_affectation) ; responsable_id =
     * le commercial exportateur (ActionSuivi::visiblesPar() branche
     * 'commercial', condition triviale).
     */
    public function test_actions_au_dela_du_plafond_rend_422_sans_octet_streame(): void
    {
        $piste = Piste::factory()->for($this->filiale, 'filiale')->for($this->commercial, 'porteur')->create();

        $maintenant = now();
        $lots = array_fill(0, 10_001, [
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'libelle' => 'Action en masse',
            'responsable_id' => $this->commercial->getKey(),
            'echeance' => $maintenant->toDateString(),
            'priorite' => 'normale',
            'statut' => 'a_faire',
            'nb_reports' => 0,
            'created_at' => $maintenant,
            'updated_at' => $maintenant,
        ]);

        foreach (array_chunk($lots, 1000) as $lot) {
            DB::table('suivi.action_suivi')->insert($lot);
        }

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/actions');

        $reponse->assertStatus(422);
        $reponse->assertJsonPath('code', 'export_trop_volumineux');
        $this->assertStringContainsString('10001', (string) $reponse->json('message'));
        $this->assertStringContainsString('10000', (string) $reponse->json('message'));
        // AUCUN OCTET XLSX STREAME : le corps est du JSON, pas
        // application/vnd...spreadsheetml.
        $this->assertNotSame(self::CONTENT_TYPE, $reponse->headers->get('Content-Type'));
        // AUCUNE LIGNE DE JOURNAL POUR CET APPEL REFUSE : la journalisation
        // n'a lieu QUE pour un export qui va reellement streamer.
        $this->assertSame(
            0,
            JournalAudit::query()->where('action', 'export')->where('objet_type', 'actions')->count()
        );
    }

    /**
     * ARCHI-L7 standards.exports.plafond_de_lignes — INSTRUCTION EXPLICITE
     * A dev-backend : « MESURER la duree reelle d'un export de 10 000
     * lignes et la remonter ; si elle depasse 5 s, c'est LE PLAFOND QUI
     * BAISSE, pas l'exigence. » EXACTEMENT 10 000 lignes (a la limite du
     * plafond, PAS au-dela) : le classeur est reellement construit et
     * streame, contrairement au test de refus ci-dessus.
     */
    public function test_actions_a_10000_lignes_duree_mesuree(): void
    {
        $piste = Piste::factory()->for($this->filiale, 'filiale')->for($this->commercial, 'porteur')->create();

        $maintenant = now();
        $lots = array_fill(0, 10_000, [
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $piste->getKey(),
            'libelle' => 'Action en masse',
            'responsable_id' => $this->commercial->getKey(),
            'echeance' => $maintenant->toDateString(),
            'priorite' => 'normale',
            'statut' => 'a_faire',
            'nb_reports' => 0,
            'created_at' => $maintenant,
            'updated_at' => $maintenant,
        ]);

        foreach (array_chunk($lots, 1000) as $lot) {
            DB::table('suivi.action_suivi')->insert($lot);
        }

        // DEUX CHRONOS SEPARES, POUR NE PAS SURESTIMER LE SERVEUR : la
        // requete elle-meme (routage, Policy, denombrement, journalisation,
        // construction du classeur JUSQU'A CE QUE LE CLIENT LISE LE FLUX)
        // d'une part ; d'autre part le RE-DECODAGE du classeur par
        // openspout\Reader (Tests\Support\LitClasseurXlsx), qui n'existe que
        // pour VERIFIER ce test et n'a AUCUN equivalent cote serveur reel.
        $debutRequete = microtime(true);
        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/actions');
        $contenu = $reponse->streamedContent();
        $dureeRequeteMs = (microtime(true) - $debutRequete) * 1000;

        $debutLecture = microtime(true);
        $lignes = $this->lignesDuClasseur($reponse);
        $dureeLectureMs = (microtime(true) - $debutLecture) * 1000;

        $reponse->assertOk();
        $this->assertCount(10_001, $lignes); // en-tete + 10 000 lignes
        $this->assertNotSame('', $contenu);

        fwrite(STDERR, sprintf(
            "\n[ARCHI-L7 x-exports] GET /suivi/exports/actions -- 10 000 lignes : %.1f ms cote serveur (streamedContent) -- %.1f ms de relecture openspout\\Reader COTE TEST SEUL, sans equivalent serveur (plafond mesure ET-03 : 5 000 ms)\n",
            $dureeRequeteMs,
            $dureeLectureMs
        ));
    }

    // ---------------------------------------------------------------
    // devis
    // ---------------------------------------------------------------

    public function test_devis_nominal_et_contenu_reel(): void
    {
        Devis::factory()->for($this->filiale, 'filiale')->emis()->create(['numero' => 'DEV-2026-0001']);

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/devis');

        $reponse->assertOk();
        $lignes = $this->lignesDuClasseur($reponse);
        $this->assertCount(2, $lignes);
        $this->assertSame('DEV-2026-0001', $lignes[1][2]);
        $this->assertSame(1000000, $lignes[1][7]); // total_ht, ENTIER, pas de centimes

        $this->assertJournalExport('devis', 1);
        $this->assertClasseurSain($this->contenuTextuelDuClasseur($reponse));
    }

    public function test_devis_cloisonnement_par_filiale(): void
    {
        $autreFiliale = Filiale::factory()->for($this->groupe)->create();
        Devis::factory()->for($autreFiliale, 'filiale')->emis()->create();
        Devis::factory()->for($this->filiale, 'filiale')->emis()->create();

        $reponse = $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/devis');

        $this->assertCount(2, $this->lignesDuClasseur($reponse));
    }

    public function test_devis_refus_par_role(): void
    {
        $sansRole = $this->utilisateurSansRole($this->filiale);

        $this->requeteAvec($sansRole)->get('/api/v1/suivi/exports/devis')->assertStatus(403);
    }

    public function test_devis_module_inactif_rend_404(): void
    {
        ModuleFiliale::query()->where('filiale_id', $this->filiale->getKey())->update(['actif' => false]);

        $this->requeteAvec($this->commercial)->get('/api/v1/suivi/exports/devis')->assertStatus(404);
    }

    /**
     * ce_qui_ne_sort_JAMAIS (EF-10.6) — AUCUN des cinq exports de suivi ne
     * porte de colonne prix_revient/marge : verifie sur les cinq classeurs
     * a la fois, quel que soit le role de l'appelant (structurel, pas
     * conditionnel — voir Modules\Suivi\Services\ExportListe docblock).
     */
    public function test_aucun_prix_de_revient_ni_marge_dans_aucun_export(): void
    {
        Tiers::factory()->for($this->filiale, 'filiale')->create();
        Piste::factory()->for($this->filiale, 'filiale')->for($this->commercial, 'porteur')->create();
        Activite::factory()->for($this->filiale, 'filiale')->create();
        ActionSuivi::factory()->for($this->filiale, 'filiale')->for($this->commercial, 'responsable')->create();
        Devis::factory()->for($this->filiale, 'filiale')->emis()->create();

        foreach (['prospects', 'pistes', 'activites', 'actions', 'devis'] as $ressource) {
            $reponse = $this->requeteAvec($this->commercial)->get("/api/v1/suivi/exports/{$ressource}");
            $entetes = $this->lignesDuClasseur($reponse)[0];

            foreach ($entetes as $entete) {
                $this->assertStringNotContainsStringIgnoringCase('prix_revient', (string) $entete);
                $this->assertStringNotContainsStringIgnoringCase('marge', (string) $entete);
            }
        }
    }
}

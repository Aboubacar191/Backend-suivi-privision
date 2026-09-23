<?php

namespace Tests\Feature\Architecture;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Services\CalculDevis;
use Modules\Suivi\Services\LigneDevis;
use Modules\Suivi\Services\ParametreFiliale;
use Modules\Suivi\SondesDeTest\EcrivainDeliberementHorsListe;
use PHPUnit\Framework\AssertionFailedError;
use Tests\TestCase;

/**
 * ARCHI-L4-ADDENDUM § seuils_qualite.ecritures_de_suivi_sur_core_devis_hors_liste_fermee
 * — CTRL-L4-B. Exerce la garde enregistree dans tests/TestCase.php::setUp().
 *
 * DEUX CAS, ET LES DEUX SONT NECESSAIRES : (1) la garde doit MORDRE sur une
 * ecriture de suivi hors de la liste fermee ; (2) elle ne doit produire AUCUN
 * FAUX POSITIF sur une ecriture LEGITIME de suivi —
 * Modules\Suivi\Services\LigneDevis, qui ne touche que les colonnes de la
 * liste fermee (les quatre totaux, remise_globale) plus updated_by /
 * updated_at.
 *
 * POURQUOI LA VIOLATION DU CAS (1) EST PRODUITE PAR CE FICHIER ET NON PAR LE
 * CODE DE PRODUCTION. La premiere version de ce test adossait la preuve au
 * defaut reel de Modules\Suivi\Services\VersionDevis (ADR-L4-09, dix colonnes
 * hors liste). Ce defaut a ete corrige — l'en-tete est desormais ecrit par
 * Modules\Core\Services\ServiceDevis — et le test est devenu rouge SANS
 * qu'aucune regression n'ait eu lieu : son hypothese de depart etait devenue
 * fausse, definitivement. C'etait une erreur de conception de test, pas un
 * defaut de code : on avait adosse la preuve d'une garde PERMANENTE a un bug
 * TEMPORAIRE, que le projet avait justement vocation a faire disparaitre.
 *
 * La violation est donc DELIBEREE et PERENNE : la sonde
 * Modules\Suivi\SondesDeTest\EcrivainDeliberementHorsListe (fin de ce fichier)
 * vit sous un espace de noms 'Modules\Suivi\' — c'est la SEULE chose que la
 * garde regarde pour attribuer l'ecriture — et ecrit sciemment quatre
 * colonnes que ARCHI-L4 nomme explicitement comme interdites a suivi. Elle
 * n'existe que pour ce test, aucun correctif de production ne peut la faire
 * disparaitre, et la preuve reste donc vraie pour toujours.
 *
 * MISE A L'EPREUVE DE CE TEST LUI-MEME (lecon de BUG-L1-15 : deux gardes
 * livrees vertes etaient structurellement incapables d'echouer sur ce qu'elles
 * visaient). Le 23/09/2026, la garde de tests/TestCase.php a ete neutralisee
 * temporairement (enregistrement Devis::saving commente) : ce test est passe
 * au ROUGE sur test_la_garde_mord_sur_une_ecriture_hors_liste_de_suivi, avec
 * le message « CTRL-L4-B n'a pas intercepte... ». La garde restauree, il est
 * repasse au VERT. Un test de garde-fou qu'on n'a pas vu echouer garde absente
 * ne prouve rien.
 */
class EcrituresDeSuiviSurCoreDevisTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Utilisateur $auteur;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $this->auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
    }

    private function piste(): Piste
    {
        return Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'porteur_id' => $this->auteur->getKey(),
        ]);
    }

    /**
     * PREUVE QUE LA GARDE MESURE REELLEMENT CE QU'ELLE VISE. La sonde ecrit
     * sur core.devis piste_id, externe, date_emission et bon_accord_path :
     * quatre colonnes que ARCHI-L4 conventions.ce_que_suivi_n_a_pas_le_droit
     * _d_ecrire point (3) enumere nommement comme appartenant aux services de
     * core et « jamais touchee[s] par suivi ». Elle ecrit AUSSI updated_by,
     * qui ACCOMPAGNE une ecriture autorisee sans la constituer
     * (ARCHI-L4-ADDENDUM standards.qui_ecrit_dans_une_table_de_core
     * .colonnes_d_audit) : le message d'echec ne doit donc PAS la nommer, et
     * c'est verifie ici — une garde qui signalerait updated_by serait un
     * faux positif qui condamnerait la convention de CLAUDE.md.
     *
     * TROIS PROPRIETES VERIFIEES, PAS UNE : la garde echoue ; son message
     * NOMME le service fautif et CHACUNE des colonnes fautives (sans quoi le
     * prochain lecteur devra rouvrir le debat depuis zero) ; et l'ecriture
     * n'a PAS atteint la base — la ligne core.devis est inchangee.
     */
    public function test_la_garde_mord_sur_une_ecriture_hors_liste_de_suivi(): void
    {
        $pisteOrigine = $this->piste();
        $autrePiste = $this->piste();

        $devis = Devis::factory()->for($pisteOrigine)->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'valide',
            'numero' => 'ABJ-DEV-2026-0001',
            'externe' => false,
            'date_emission' => null,
            'bon_accord_path' => null,
            'created_by' => $this->auteur->getKey(),
        ]);

        $rejet = null;

        try {
            (new EcrivainDeliberementHorsListe)->ecrireHorsListeFermee(
                $devis,
                $autrePiste->getKey(),
                $this->auteur,
            );
        } catch (AssertionFailedError $echec) {
            $rejet = $echec;
        }

        // LE REJET EST CAPTURE, PAS ASSERTE DANS LE `try` : si la garde est
        // absente, c'est CE message-ci qui s'affiche, et non l'echec d'une
        // assertion de colonne portant par accident sur le texte d'un
        // self::fail() interne. Le diagnostic doit nommer la cause.
        if ($rejet === null) {
            self::fail(
                "CTRL-L4-B n'a pas intercepte l'ecriture de ".EcrivainDeliberementHorsListe::class.' : '.
                'la garde enregistree dans tests/TestCase.php::setUp() est absente, desactivee, '.
                "ou n'attribue plus cette ecriture a l'espace de noms Modules\\Suivi\\. ".
                'Les quatre colonnes ecrites (piste_id, externe, date_emission, bon_accord_path) '.
                'ont donc atteint core.devis sans etre signalees.'
            );
        }

        $message = $rejet->getMessage();

        self::assertStringContainsString('CTRL-L4-B', $message);
        self::assertStringContainsString(EcrivainDeliberementHorsListe::class, $message);

        foreach (['piste_id', 'externe', 'date_emission', 'bon_accord_path'] as $colonneFautive) {
            self::assertStringContainsString(
                $colonneFautive,
                $message,
                "Le message de CTRL-L4-B doit NOMMER la colonne fautive '{$colonneFautive}' : ".
                'un rejet qui ne dit pas quelle colonne est en cause oblige a rouvrir le debat.'
            );
        }

        self::assertStringNotContainsString(
            'updated_by',
            $message,
            'updated_by ACCOMPAGNE une ecriture autorisee, elle n\'en constitue pas une '.
            '(ARCHI-L4-ADDENDUM standards.qui_ecrit_dans_une_table_de_core.colonnes_d_audit).'
        );

        $enBase = Devis::query()->findOrFail($devis->getKey());

        self::assertSame($pisteOrigine->getKey(), $enBase->piste_id);
        self::assertFalse($enBase->externe);
        self::assertNull($enBase->date_emission);
        self::assertNull($enBase->bon_accord_path);
    }

    /**
     * ABSENCE DE FAUX POSITIF : le recalcul des totaux par
     * Modules\Suivi\Services\LigneDevis::remplacer() (RG-34) est une
     * ecriture LEGITIME de suivi sur core.devis — elle ne touche que
     * total_ht, total_tva, total_ttc, total_recurrent_mensuel_ht,
     * remise_globale et updated_by. La garde ne doit rien signaler.
     */
    public function test_la_garde_laisse_passer_le_recalcul_legitime_des_totaux(): void
    {
        $devis = Devis::factory()->for($this->piste())->create([
            'filiale_id' => $this->filiale->getKey(),
            'statut' => 'brouillon',
            'created_by' => $this->auteur->getKey(),
        ]);

        $lignes = app(LigneDevis::class, [
            'calculDevis' => app(CalculDevis::class),
            'parametreFiliale' => app(ParametreFiliale::class),
        ])->remplacer($devis, [
            [
                'designation' => 'Prestation de conseil',
                'quantite' => '1.00',
                'prix_unitaire_ht' => 100_000,
                'taux_tva' => '18.00',
                'remise_pct' => '0.00',
            ],
        ], '10.00', $this->auteur);

        self::assertCount(1, $lignes);

        $devis->refresh();
        self::assertSame(90_000, $devis->total_ht);
    }
}

namespace Modules\Suivi\SondesDeTest;

use Illuminate\Support\Carbon;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Utilisateur;

/**
 * SONDE DE TEST — VIOLATION DELIBEREE DE LA LISTE FERMEE D'ARCHI-L4.
 *
 * CE QUE CETTE CLASSE N'EST PAS : du code de production. Elle ne vit pas dans
 * app/Modules/Suivi/ (elle est declaree dans le fichier de test qui l'utilise,
 * et nulle part ailleurs), aucune route, aucun controleur, aucun service ne
 * l'appelle, et le controle statique CTRL-L4-A — qui ne parcourt que app/ —
 * ne la voit pas. Elle n'insere aucune ligne de core.devis : elle MET A JOUR
 * une ligne existante, donc le seuil points_d_insertion_de_core_devis = 1
 * reste vrai.
 *
 * POURQUOI ELLE EXISTE : CTRL-L4-B attribue une ecriture au module qui TIENT
 * LA PLUME, c'est-a-dire a la premiere frame de la pile d'appel dont la classe
 * commence par 'Modules\'. Cet espace de noms 'Modules\Suivi\SondesDeTest' est
 * donc le seul moyen de presenter a la garde une ecriture de suivi hors liste
 * fermee SANS dependre d'un defaut du code de production — defaut qui, par
 * construction, finit toujours par etre corrige (c'est exactement ce qui est
 * arrive a la premiere version de ce test, ADR-L4-09).
 *
 * A NE PAS « CORRIGER » : les quatre colonnes ecrites ci-dessous SONT la
 * violation. Les retirer, ou deplacer cette classe hors de 'Modules\Suivi\',
 * rendrait CTRL-L4-B non prouve — un garde-fou vert et vide, exactement le
 * defaut BUG-L1-15 que ce projet a deja paye deux fois.
 */
class EcrivainDeliberementHorsListe
{
    /**
     * QUATRE COLONNES CHOISIES DANS L'ENUMERATION EXPLICITE D'ARCHI-L4
     * (« piste_id, date_emission, date_acceptation, contact_destinataire_id,
     * externe, bon_accord_path appartiennent aux services de core et ne sont
     * jamais touchees par suivi ») : leur interdiction ne depend d'aucune
     * lecture personnelle du contrat.
     *
     * TOUTES LES VALEURS SONT VALIDES EN BASE — $autrePisteId est une piste
     * reellement existante — pour que la seule raison possible d'un echec
     * d'ecriture soit la garde elle-meme, jamais une contrainte PostgreSQL.
     *
     * updated_by est ecrite EXPRES : elle est autorisee (colonne d'audit) et
     * ne doit donc PAS figurer dans le message de rejet. Le test le verifie.
     */
    public function ecrireHorsListeFermee(Devis $devis, int $autrePisteId, Utilisateur $auteur): void
    {
        $devis->piste_id = $autrePisteId;
        $devis->externe = true;
        $devis->date_emission = Carbon::parse('2026-01-15');
        $devis->bon_accord_path = 'devis/sonde-ctrl-l4-b.pdf';
        $devis->updated_by = $auteur->getKey();

        $devis->save();
    }
}

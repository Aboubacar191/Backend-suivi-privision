<?php

namespace Tests\Feature\Suivi\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\ParticipantActivite;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\TypeActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\SpectrePiste;
use Modules\Suivi\Services\CouvertureDecisionnelle;
use Tests\TestCase;

/**
 * ARCHI-L3 § ADR-L3-03, docs/calculs.md § 8 — RG-09.
 */
class CouvertureDecisionnelleTest extends TestCase
{
    use RefreshDatabase;

    private Filiale $filiale;

    private Piste $piste;

    protected function setUp(): void
    {
        parent::setUp();

        $groupe = Groupe::factory()->create();
        $this->filiale = Filiale::factory()->for($groupe)->create();
        $tiers = Tiers::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $porteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);
        $this->piste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $tiers->getKey(),
            'porteur_id' => $porteur->getKey(),
        ]);
    }

    /**
     * Cas limite OBLIGATOIRE — spectre vide : le denominateur est nul, la
     * couverture est INDEFINIE. Jamais 0, jamais une exception.
     */
    public function test_spectre_vide_rend_null(): void
    {
        $this->assertNull(app(CouvertureDecisionnelle::class)->pourPiste($this->piste->getKey()));
    }

    /**
     * Cas limite OBLIGATOIRE — spectre entierement de poids 0 : somme nulle,
     * meme consequence qu'un spectre vide (ADR-L3-03).
     */
    public function test_spectre_entierement_de_poids_zero_rend_null(): void
    {
        $fonction = FonctionDecisionnelle::factory()->for($this->filiale, 'filiale')->create();

        SpectrePiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'contact_id' => null,
            'poids' => 0,
        ]);

        $this->assertNull(app(CouvertureDecisionnelle::class)->pourPiste($this->piste->getKey()));
    }

    /**
     * Une ligne SANS contact_id compte au denominateur, jamais au
     * numerateur : on ne rencontre pas une fonction, on rencontre une
     * personne.
     */
    public function test_decideur_sans_contact_compte_au_denominateur_jamais_au_numerateur(): void
    {
        $fonction = FonctionDecisionnelle::factory()->for($this->filiale, 'filiale')->create();

        SpectrePiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'contact_id' => null,
            'poids' => 4,
        ]);

        $couverture = app(CouvertureDecisionnelle::class)->pourPiste($this->piste->getKey());

        $this->assertSame('0.0000', $couverture);
    }

    /**
     * Bornes EXACTES fermees par ADR-L3-03 : 0.2499 / 0.2500 / 0.4999 /
     * 0.5000 / 0.7500 / 0.7501 — verifiees sur la VALEUR rendue (la
     * correspondance vers le critere de scoring est hors perimetre de
     * suivi, elle vit en pilotage L5, mais la valeur qui l'alimente doit
     * etre exacte a la quatrieme decimale).
     */
    public function test_un_seul_decideur_rencontre_sur_deux_rend_cinquante_pourcent(): void
    {
        [$fonctionA, $contactA] = $this->creerDecideur(poids: 2);
        [$fonctionB, $contactB] = $this->creerDecideur(poids: 2);

        SpectrePiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'fonction_decisionnelle_id' => $fonctionA->getKey(),
            'contact_id' => $contactA->getKey(),
            'poids' => 2,
        ]);
        SpectrePiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'fonction_decisionnelle_id' => $fonctionB->getKey(),
            'contact_id' => $contactB->getKey(),
            'poids' => 2,
        ]);

        $this->faireParticiper($contactA);

        $this->assertSame('0.5000', app(CouvertureDecisionnelle::class)->pourPiste($this->piste->getKey()));
    }

    /**
     * UN decideur present dans CINQ activites de la piste compte UNE fois
     * (EXISTS, pas JOIN) : sans cette protection le numerateur depasserait
     * le denominateur et la couverture serait superieure a 1.
     */
    public function test_un_decideur_vu_dans_cinq_activites_compte_une_seule_fois(): void
    {
        [$fonction, $contact] = $this->creerDecideur(poids: 4);

        SpectrePiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'contact_id' => $contact->getKey(),
            'poids' => 4,
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->faireParticiper($contact);
        }

        $this->assertSame('1.0000', app(CouvertureDecisionnelle::class)->pourPiste($this->piste->getKey()));
    }

    /**
     * ADR-L3-03 — methode plurielle : une seule requete d'agregation pour N
     * pistes, et les pistes a couverture INDEFINIE sont simplement absentes
     * du tableau (jamais une cle a null explicite, jamais 0).
     */
    public function test_methode_plurielle_agrege_plusieurs_pistes_en_un_seul_appel(): void
    {
        [$fonction, $contact] = $this->creerDecideur(poids: 4);

        SpectrePiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'contact_id' => $contact->getKey(),
            'poids' => 4,
        ]);
        $this->faireParticiper($contact);

        $autrePiste = Piste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->piste->tiers_id,
            'porteur_id' => $this->piste->porteur_id,
        ]);

        $resultats = app(CouvertureDecisionnelle::class)->pourPistes([$this->piste->getKey(), $autrePiste->getKey()]);

        $this->assertSame('1.0000', $resultats[$this->piste->getKey()]);
        $this->assertArrayNotHasKey($autrePiste->getKey(), $resultats, 'Spectre vide -> absente du tableau, jamais 0.');
    }

    /**
     * ADDENDUM (mission BI commercial, 14/10/2026) — $dateLimiteActivite,
     * second parametre optionnel : restreint le NUMERATEUR et decideurs_vus
     * aux seules rencontres anterieures ou egales a la date fournie, JAMAIS
     * le DENOMINATEUR (le spectre lui-meme n'a pas de date).
     */
    public function test_pourpistes_avec_date_limite_activite_exclut_les_rencontres_posterieures(): void
    {
        [$fonctionA, $contactA] = $this->creerDecideur(poids: 2);
        [$fonctionB, $contactB] = $this->creerDecideur(poids: 2);

        SpectrePiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'fonction_decisionnelle_id' => $fonctionA->getKey(),
            'contact_id' => $contactA->getKey(),
            'poids' => 2,
        ]);
        SpectrePiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'fonction_decisionnelle_id' => $fonctionB->getKey(),
            'contact_id' => $contactB->getKey(),
            'poids' => 2,
        ]);

        // Rencontre ANCIENNE (avant la coupure) : contactA.
        $this->faireParticiper($contactA, '2026-01-10 10:00:00');
        // Rencontre RECENTE (apres la coupure) : contactB, NE DOIT PAS
        // compter avec une coupure fixee avant cette date.
        $this->faireParticiper($contactB, '2026-01-20 10:00:00');

        $coupure = Carbon::parse('2026-01-15 00:00:00');

        $resultats = app(CouvertureDecisionnelle::class)->pourPistes([$this->piste->getKey()], $coupure);

        // SEUL contactA (avant la coupure) compte : 2/4 = 0.5000, PAS 1.0000.
        $this->assertSame('0.5000', $resultats[$this->piste->getKey()]);

        // SANS coupure (comportement par defaut, INCHANGE) : LES DEUX
        // rencontres comptent -> 1.0000.
        $sansCoupure = app(CouvertureDecisionnelle::class)->pourPistes([$this->piste->getKey()]);
        $this->assertSame('1.0000', $sansCoupure[$this->piste->getKey()]);
    }

    /**
     * ARB-L3-04 — INVARIANT OPPOSABLE : spectre vide -> poids_total = 0 ET
     * couverture = null, decideurs_vus = 0 (defaut de mesure, pas une
     * mesure a zero).
     */
    public function test_detail_pour_piste_rend_null_et_poids_total_zero_quand_le_spectre_est_vide(): void
    {
        $detail = app(CouvertureDecisionnelle::class)->detailPourPiste($this->piste->getKey());

        $this->assertNull($detail['couverture']);
        $this->assertSame(0, $detail['poids_total']);
        $this->assertSame(0, $detail['decideurs_vus']);
    }

    /**
     * ARB-L3-04 — meme invariant quand le spectre existe mais est
     * entierement de poids 0 : denominateur nul, couverture null.
     */
    public function test_detail_pour_piste_rend_null_quand_le_spectre_est_entierement_de_poids_zero(): void
    {
        $fonction = FonctionDecisionnelle::factory()->for($this->filiale, 'filiale')->create();

        SpectrePiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'contact_id' => null,
            'poids' => 0,
        ]);

        $detail = app(CouvertureDecisionnelle::class)->detailPourPiste($this->piste->getKey());

        $this->assertNull($detail['couverture']);
        $this->assertSame(0, $detail['poids_total']);
        $this->assertSame(0, $detail['decideurs_vus']);
    }

    /**
     * ARB-L3-04 — spectre RENSEIGNE mais AUCUN decideur rencontre : la
     * couverture est MESUREE A ZERO ('0.0000'), jamais null. poids_total > 0
     * atteste que la mesure existe.
     */
    public function test_detail_pour_piste_distingue_mesure_a_zero_et_indisponible(): void
    {
        $fonction = FonctionDecisionnelle::factory()->for($this->filiale, 'filiale')->create();

        SpectrePiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'fonction_decisionnelle_id' => $fonction->getKey(),
            'contact_id' => null,
            'poids' => 4,
        ]);

        $detail = app(CouvertureDecisionnelle::class)->detailPourPiste($this->piste->getKey());

        $this->assertSame('0.0000', $detail['couverture']);
        $this->assertSame(4, $detail['poids_total']);
        $this->assertSame(0, $detail['decideurs_vus']);
    }

    /**
     * ARB-L3-04 — decideurs_vus compte les PERSONNES DISTINCTES (pas les
     * rencontres) et partage EXACTEMENT le numerateur/denominateur de
     * pourPiste() : les deux methodes ne doivent jamais diverger.
     */
    public function test_detail_pour_piste_partage_le_meme_calcul_que_pourpiste(): void
    {
        [$fonctionA, $contactA] = $this->creerDecideur(poids: 2);
        [$fonctionB, $contactB] = $this->creerDecideur(poids: 2);

        SpectrePiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'fonction_decisionnelle_id' => $fonctionA->getKey(),
            'contact_id' => $contactA->getKey(),
            'poids' => 2,
        ]);
        SpectrePiste::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'fonction_decisionnelle_id' => $fonctionB->getKey(),
            'contact_id' => $contactB->getKey(),
            'poids' => 2,
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->faireParticiper($contactA);
        }

        $service = app(CouvertureDecisionnelle::class);
        $detail = $service->detailPourPiste($this->piste->getKey());

        $this->assertSame('0.5000', $detail['couverture']);
        $this->assertSame($service->pourPiste($this->piste->getKey()), $detail['couverture']);
        $this->assertSame(4, $detail['poids_total']);
        $this->assertSame(1, $detail['decideurs_vus'], 'Un decideur vu dans cinq activites compte UNE fois.');
    }

    /**
     * @return array{0: FonctionDecisionnelle, 1: Contact}
     */
    private function creerDecideur(int $poids): array
    {
        $fonction = FonctionDecisionnelle::factory()->for($this->filiale, 'filiale')->create();
        $contact = Contact::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'tiers_id' => $this->piste->tiers_id,
            'fonction_decisionnelle_id' => $fonction->getKey(),
        ]);

        return [$fonction, $contact];
    }

    private function faireParticiper(Contact $contact, ?string $dateHeure = null): void
    {
        $type = TypeActivite::factory()->for($this->filiale, 'filiale')->create();
        $auteur = Utilisateur::factory()->create(['filiale_id' => $this->filiale->getKey()]);

        $activite = Activite::factory()->create([
            'filiale_id' => $this->filiale->getKey(),
            'piste_id' => $this->piste->getKey(),
            'tiers_id' => $this->piste->tiers_id,
            'type_activite_id' => $type->getKey(),
            'auteur_id' => $auteur->getKey(),
            'date_heure' => $dateHeure ?? now(),
        ]);

        ParticipantActivite::query()->create([
            'filiale_id' => $this->filiale->getKey(),
            'activite_id' => $activite->getKey(),
            'contact_id' => $contact->getKey(),
            'utilisateur_id' => null,
            'created_by' => $auteur->getKey(),
            'updated_by' => $auteur->getKey(),
        ]);
    }
}

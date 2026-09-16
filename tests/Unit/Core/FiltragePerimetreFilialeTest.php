<?php

namespace Tests\Unit\Core;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Mockery;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Exceptions\ModeleAuthentifiableNonConforme;
use Modules\Core\Models\Scopes\FiltragePerimetreFiliale;
use Tests\Support\UtilisateurAvecFiliales;
use Tests\Support\UtilisateurFictif;
use Tests\TestCase;

/**
 * CA-04, RGL0-05 — Global Scope de cloisonnement par filiale.
 * Cas limite impose par SPEC-L0 (cas_limites) : auth() vaut null en contexte
 * console (commandes artisan, seeders, jobs de file).
 *
 * Ces tests n'ouvrent AUCUNE connexion base de donnees : Builder est un
 * double Mockery, le modele de test n'est jamais interroge ni sauvegarde.
 */
class FiltragePerimetreFilialeTest extends TestCase
{
    protected function tearDown(): void
    {
        Auth::logout();
        Mockery::close();

        parent::tearDown();
    }

    public function test_aucun_filtre_nest_applique_sans_utilisateur_authentifie(): void
    {
        // Pas de login : Auth::user() vaut null, ce qui simule le contexte
        // console (cas_limite SPEC-L0). Le builder ne doit recevoir AUCUN
        // whereIn : filtrer sur null masquerait silencieusement toutes les
        // donnees, ce que la mission interdit explicitement.
        $builder = Mockery::mock(Builder::class);
        $builder->shouldNotReceive('whereIn');

        (new FiltragePerimetreFiliale)->apply($builder, $this->modeleDeTest());

        $this->addToAssertionCount(1);
    }

    // ARCHI-L1-ADDENDUM, ADR-L1-13 — le garde retire en L1 (au motif d'une
    // impossibilite qu'ADR-L1-01 affirmait a tort structurelle) est
    // RESTAURE : un utilisateur authentifie qui n'implemente pas
    // ExposeFilialesAutorisees ferme le systeme (exception dediee), il ne
    // fait plus « comme si de rien n'etait ».
    public function test_leve_une_exception_si_lutilisateur_authentifie_nimplemente_pas_le_contrat(): void
    {
        Auth::login(new UtilisateurFictif);

        $builder = Mockery::mock(Builder::class);
        $builder->shouldNotReceive('whereIn');

        $this->expectException(ModeleAuthentifiableNonConforme::class);

        (new FiltragePerimetreFiliale)->apply($builder, $this->modeleDeTest());
    }

    public function test_filtre_sur_les_filiales_autorisees_de_lutilisateur_authentifie(): void
    {
        Auth::login(new UtilisateurAvecFiliales([3, 7]));

        $builder = Mockery::mock(Builder::class);
        $builder->shouldReceive('whereIn')
            ->once()
            ->with('core.piste_test.filiale_id', [3, 7])
            ->andReturnSelf();

        (new FiltragePerimetreFiliale)->apply($builder, $this->modeleDeTest());

        // L'expectation Mockery ci-dessus est verifiee par Mockery::close()
        // dans tearDown(), pas par une assertion PHPUnit : sans ce compteur
        // explicite, PHPUnit marque le test "risky" (aucune assertion),
        // alors que le comportement est bien controle.
        $this->addToAssertionCount(1);
    }

    public function test_naucune_ligne_dune_autre_filiale_nest_visible_si_lutilisateur_ne_lautorise_pas(): void
    {
        // CA-04 : « aucune ligne d'une filiale B n'est retournee ». Verifie
        // ici au niveau du contrat SQL genere : la filiale 99 (B) n'apparait
        // jamais dans les valeurs passees a whereIn quand l'utilisateur n'a
        // acces qu'aux filiales 3 et 7 (A).
        Auth::login(new UtilisateurAvecFiliales([3, 7]));

        $builder = Mockery::mock(Builder::class);
        $builder->shouldReceive('whereIn')
            ->once()
            ->withArgs(fn (string $colonne, array $filiales) => ! in_array(99, $filiales, true))
            ->andReturnSelf();

        (new FiltragePerimetreFiliale)->apply($builder, $this->modeleDeTest());

        // Cf. commentaire ci-dessus : evite le faux "risky" sur expectation Mockery.
        $this->addToAssertionCount(1);
    }

    // ARCHI-L1-ADDENDUM, ADR-L1-11 point (6) — un modele de nature
    // Commerciale fait consulter perimetreCommercial(), jamais
    // filialesAutorisees() : c'est le mecanisme meme qui tient CA-19 au
    // niveau du Global Scope (pas seulement au niveau d'une Policy).
    public function test_un_modele_de_nature_commerciale_consulte_perimetre_commercial(): void
    {
        Auth::login(new UtilisateurAvecFiliales([3, 7], perimetreCommercial: [3]));

        $builder = Mockery::mock(Builder::class);
        $builder->shouldReceive('whereIn')
            ->once()
            ->with('core.piste_test.filiale_id', [3])
            ->andReturnSelf();

        (new FiltragePerimetreFiliale)->apply($builder, $this->modeleDeTest(NatureCloisonnement::Commerciale));

        $this->addToAssertionCount(1);
    }

    private function modeleDeTest(NatureCloisonnement $nature = NatureCloisonnement::Structure): Model
    {
        return new class($nature) extends Model
        {
            protected $table = 'core.piste_test';

            public $timestamps = false;

            public function __construct(private readonly NatureCloisonnement $nature = NatureCloisonnement::Structure)
            {
                parent::__construct();
            }

            public function natureCloisonnement(): NatureCloisonnement
            {
                return $this->nature;
            }
        };
    }
}

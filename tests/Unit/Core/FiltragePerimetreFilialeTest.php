<?php

namespace Tests\Unit\Core;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Mockery;
use Modules\Core\Models\Scopes\FiltragePerimetreFiliale;
use Tests\Support\UtilisateurAvecFiliales;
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

    // Le test « leve une exception si l'utilisateur authentifie n'implemente
    // pas le contrat » de L0 est retire : ADR-L1-01 (contrat gele ARCHI-L1)
    // rend ce cas IMPOSSIBLE plutot que seulement interdit a l'execution.
    // Modules\Core\Models\Utilisateur est desormais le SEUL modele
    // authentifiable de l'application et implemente
    // ExposeFilialesAutorisees directement (config/auth.php) ; App\Models\User
    // est supprime. Le garde defensif correspondant a ete retire de
    // FiltragePerimetreFiliale pour la meme raison (voir son commentaire).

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

    private function modeleDeTest(): Model
    {
        return new class extends Model
        {
            protected $table = 'core.piste_test';

            public $timestamps = false;
        };
    }
}

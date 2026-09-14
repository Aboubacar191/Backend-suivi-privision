<?php

namespace Tests\Unit\Core;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Scopes\FiltragePerimetreFiliale;
use Tests\Support\UtilisateurAvecFiliales;
use Tests\Support\UtilisateurFictif;
use Tests\TestCase;

/**
 * CA-04, RGL0-05 — trait de cloisonnement par filiale.
 *
 * Ces tests n'ouvrent AUCUNE connexion base de donnees : instancier un
 * modele Eloquent (new $model) declenche Model::boot() (enregistrement des
 * Global Scopes) sans jamais resoudre de connexion — celle-ci n'est requise
 * qu'au moment d'executer une requete, jamais ici.
 */
class AppartientAFilialeTest extends TestCase
{
    protected function tearDown(): void
    {
        Auth::logout();

        parent::tearDown();
    }

    public function test_le_global_scope_est_enregistre_automatiquement_a_linstanciation(): void
    {
        $modeleClasse = $this->classeDeTest();

        $model = new $modeleClasse;

        // Pas de $modeleClasse::hasGlobalScope() ici : cette methode fait
        // Arr::get(static::$globalScopes, static::class.'.'.$scope), et
        // static::class d'une classe anonyme contient toujours un '.' issu
        // de l'extension '.php' du fichier de declaration (ex.
        // 'Model@anonymous .../AppartientAFilialeTest.php:90$1'). Arr::get
        // explose alors la cle sur CE point-la, casse la resolution en deux
        // niveaux, et renvoie systematiquement null — faux negatif reproduit
        // et confirme hors suite de tests, independant de tout global scope
        // reellement enregistre ou non. getGlobalScopes() (methode
        // d'instance, un seul niveau, cle exacte) n'a pas ce defaut.
        $this->assertArrayHasKey(FiltragePerimetreFiliale::class, $model->getGlobalScopes());
    }

    public function test_filiale_id_deja_renseigne_nest_jamais_ecrase(): void
    {
        Auth::login(new UtilisateurAvecFiliales([9]));

        $model = new ($this->classeDeTest());
        $model->setAttribute('filiale_id', 3);

        $this->invoquerRenseignerFilialeParDefaut($model);

        $this->assertSame(3, $model->getAttribute('filiale_id'));
    }

    public function test_filiale_id_reste_absent_sans_utilisateur_authentifie(): void
    {
        // Cas limite SPEC-L0 : contexte console, Auth::user() === null. Le
        // trait ne devine rien ; c'est a l'appelant systeme (seeder,
        // commande) de renseigner filiale_id explicitement.
        $model = new ($this->classeDeTest());

        $this->invoquerRenseignerFilialeParDefaut($model);

        $this->assertNull($model->getAttribute('filiale_id'));
    }

    public function test_filiale_id_reste_absent_si_lutilisateur_nimplemente_pas_le_contrat(): void
    {
        Auth::login(new UtilisateurFictif);

        $model = new ($this->classeDeTest());

        $this->invoquerRenseignerFilialeParDefaut($model);

        $this->assertNull($model->getAttribute('filiale_id'));
    }

    public function test_filiale_id_recoit_la_filiale_de_lutilisateur_authentifie(): void
    {
        Auth::login(new UtilisateurAvecFiliales([5, 6]));

        $model = new ($this->classeDeTest());

        $this->invoquerRenseignerFilialeParDefaut($model);

        $this->assertSame(5, $model->getAttribute('filiale_id'));
    }

    /**
     * @return class-string<Model>
     */
    private function classeDeTest(): string
    {
        return get_class(new class extends Model
        {
            use AppartientAFiliale;

            protected $table = 'core.piste_test';

            public $timestamps = false;

            protected $guarded = [];
        });
    }

    private function invoquerRenseignerFilialeParDefaut(Model $model): void
    {
        $methode = new \ReflectionMethod($model, 'renseignerFilialeParDefaut');
        $methode->setAccessible(true);
        $methode->invoke(null, $model);
    }
}

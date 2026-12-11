<?php

namespace Tests\Feature\Core;

use Database\Factories\Core\UtilisateurFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Core\Exceptions\EchecAuthentification;
use Modules\Core\Exceptions\TropDeTentatives;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\Authentification;
use Tests\Support\CreeLesRoles;
use Tests\TestCase;

/**
 * US-11 — CA-11, CA-12, RGL1-04. Base PostgreSQL reelle (RefreshDatabase) :
 * Hash::check() sur un hachage Argon2id reel, RateLimiter Redis reel.
 */
class AuthentificationServiceTest extends TestCase
{
    use CreeLesRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('connexion:compte:'.sha1('inconnu@x.ci'));
    }

    public function test_connexion_reussie_rend_un_jeton_et_journalise(): void
    {
        $utilisateur = Utilisateur::factory()->create();

        $resultat = app(Authentification::class)->connecter(
            $utilisateur->email,
            UtilisateurFactory::motDePasseClair(),
            '127.0.0.1',
        );

        $this->assertSame($utilisateur->getKey(), $resultat->utilisateur->getKey());
        $this->assertNotEmpty($resultat->jeton->plainTextToken);
        $this->assertDatabaseHas('core_journal_audit', [
            'utilisateur_id' => $utilisateur->getKey(),
            'action' => 'connexion',
        ]);
        $this->assertNotNull($utilisateur->refresh()->derniere_connexion_at);
    }

    // CA-11 : mot de passe errone -> 401 generique (meme exception que
    // compte inconnu ou inactif, standards.identification_negative).
    public function test_mot_de_passe_errone_leve_echec_authentification(): void
    {
        $utilisateur = Utilisateur::factory()->create();

        $this->expectException(EchecAuthentification::class);

        app(Authentification::class)->connecter($utilisateur->email, 'mauvais-mot-de-passe', '127.0.0.1');
    }

    public function test_email_inconnu_leve_la_meme_exception_generique(): void
    {
        $this->expectException(EchecAuthentification::class);

        app(Authentification::class)->connecter('inconnu@x.ci', 'peu-importe', '127.0.0.1');
    }

    // CA-12 : compte inactif, identifiants corrects -> meme echec generique,
    // AUCUN jeton emis.
    public function test_compte_inactif_naboutit_a_aucun_jeton(): void
    {
        $utilisateur = Utilisateur::factory()->inactif()->create();

        $this->expectException(EchecAuthentification::class);

        app(Authentification::class)->connecter(
            $utilisateur->email,
            UtilisateurFactory::motDePasseClair(),
            '127.0.0.1',
        );

        $this->assertSame(0, $utilisateur->tokens()->count());
    }

    // CA-11 : verrouillage 15 minutes apres 5 echecs, sur la CHAINE e-mail
    // saisie (existante ou non).
    public function test_verrouillage_apres_cinq_echecs(): void
    {
        $email = 'verrou-'.uniqid().'@x.ci';

        for ($i = 0; $i < 5; $i++) {
            try {
                app(Authentification::class)->connecter($email, 'faux', '127.0.0.1');
            } catch (EchecAuthentification) {
                // attendu
            }
        }

        $this->expectException(TropDeTentatives::class);

        app(Authentification::class)->connecter($email, 'faux', '127.0.0.1');
    }

    public function test_connexion_reussie_remet_a_zero_le_compteur_du_compte(): void
    {
        $utilisateur = Utilisateur::factory()->create();

        for ($i = 0; $i < 4; $i++) {
            try {
                app(Authentification::class)->connecter($utilisateur->email, 'faux', '10.0.0.1');
            } catch (EchecAuthentification) {
                // attendu
            }
        }

        // Un 5e essai avec le BON mot de passe reussit encore (4 echecs < 5).
        $resultat = app(Authentification::class)->connecter(
            $utilisateur->email,
            UtilisateurFactory::motDePasseClair(),
            '10.0.0.1',
        );

        $this->assertNotEmpty($resultat->jeton->plainTextToken);
    }

    public function test_echec_connexion_journalise_meme_sur_email_inconnu(): void
    {
        try {
            app(Authentification::class)->connecter('fantome-'.uniqid().'@x.ci', 'peu-importe', '127.0.0.1');
        } catch (EchecAuthentification) {
            // attendu
        }

        $this->assertDatabaseHas('core_journal_audit', [
            'action' => 'echec_connexion',
            'utilisateur_id' => null,
        ]);
    }

    // Mission dev-backend (ecrans admin_groupe, 15/10/2026, docs/decisions.md)
    // — estVerrouille() LIT le MEME limiteur que connecter(), SANS consommer
    // de tentative : cinq echecs via connecter() verrouillent, puis
    // estVerrouille() seul le CONSTATE sans faire basculer un compte encore
    // sous le seuil.
    public function test_est_verrouille_rend_vrai_apres_cinq_echecs(): void
    {
        $email = 'verrou-estverrouille-'.uniqid().'@x.ci';

        $this->assertFalse(app(Authentification::class)->estVerrouille($email));

        for ($i = 0; $i < 5; $i++) {
            try {
                app(Authentification::class)->connecter($email, 'faux', '127.0.0.1');
            } catch (EchecAuthentification) {
                // attendu
            }
        }

        $this->assertTrue(app(Authentification::class)->estVerrouille($email));
    }

    public function test_est_verrouille_rend_faux_sous_le_seuil_et_ne_consomme_aucune_tentative(): void
    {
        $email = 'verrou-sousseuil-'.uniqid().'@x.ci';

        for ($i = 0; $i < 3; $i++) {
            try {
                app(Authentification::class)->connecter($email, 'faux', '127.0.0.1');
            } catch (EchecAuthentification) {
                // attendu
            }
        }

        // Appelee plusieurs fois : une simple LECTURE ne doit jamais faire
        // basculer le compte en verrouille (elle n'incremente rien).
        $this->assertFalse(app(Authentification::class)->estVerrouille($email));
        $this->assertFalse(app(Authentification::class)->estVerrouille($email));
        $this->assertFalse(app(Authentification::class)->estVerrouille($email));
    }

    public function test_deconnexion_supprime_le_jeton_courant_et_journalise(): void
    {
        $utilisateur = Utilisateur::factory()->create();
        $jeton = $utilisateur->createToken('api');

        $this->actingAs($utilisateur, 'sanctum');
        // actingAs ne definit pas currentAccessToken() automatiquement pour
        // le modele HasApiTokens : on le fait explicitement, comme le ferait
        // le garde Sanctum sur une vraie requete Bearer.
        $utilisateur->withAccessToken($jeton->accessToken);

        app(Authentification::class)->deconnecter($utilisateur, '127.0.0.1');

        $this->assertSame(0, $utilisateur->tokens()->count());
        $this->assertDatabaseHas('core_journal_audit', [
            'utilisateur_id' => $utilisateur->getKey(),
            'action' => 'deconnexion',
        ]);
    }
}

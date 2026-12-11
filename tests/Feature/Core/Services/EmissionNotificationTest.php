<?php

namespace Tests\Feature\Core\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Modules\Core\Jobs\EnvoyerNotificationEmail;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Groupe;
use Modules\Core\Models\Notification;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Services\DemandeNotification;
use Modules\Core\Services\EmissionNotification;
use ReflectionMethod;
use Tests\TestCase;

/**
 * ARCHI-L7 § ADR-L7-01, ADR-L7-02, ADR-L7-08 — Modules\Core\Services\
 * EmissionNotification est L'UNIQUE ecrivain de core_notification.
 *
 * PARTICULARITE DE TEST, DOCUMENTEE : emettre() enveloppe son corps dans
 * DB::afterCommit(), et Illuminate\Foundation\Testing\RefreshDatabase
 * garde la transaction de test TOUJOURS OUVERTE (elle n'est jamais commit,
 * seulement rollback en fin de test) — un callback DB::afterCommit()
 * enregistre pendant un test RefreshDatabase NE S'EXECUTE DONC JAMAIS DANS
 * CE TEST (verifie sur le code source de Laravel,
 * Illuminate\Database\DatabaseTransactionsManager::addCallback() attache
 * TOUJOURS le callback a la transaction de test encore PENDANTE). C'est un
 * fait du framework, pas un defaut de ce service.
 *
 * LA LOGIQUE D'INSERTION (Modules\Core\Services\EmissionNotification::inserer(),
 * privee) est donc testee ICI en l'appelant DIRECTEMENT par reflexion,
 * hors du wrapper afterCommit -- ce qui prouve la construction reelle des
 * lignes contre PostgreSQL. LE WRAPPER LUI-MEME (afterCommit + catch
 * Throwable + Log::error, ADR-L7-08) est prouve STRUCTURELLEMENT par
 * EmissionNotificationEnveloppeTest, sur le code source, faute de pouvoir
 * observer son execution sous RefreshDatabase.
 */
class EmissionNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function appelerInserer(DemandeNotification $demande): void
    {
        $service = new EmissionNotification;
        $methode = new ReflectionMethod(EmissionNotification::class, 'inserer');
        $methode->invoke($service, $demande);
    }

    private function destinataire(Filiale $filiale): Utilisateur
    {
        return Utilisateur::factory()->for($filiale, 'filiale')->create();
    }

    public function test_un_type_a_deux_canaux_produit_une_ligne_par_couple_destinataire_canal(): void
    {
        Queue::fake();

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $destinataireA = $this->destinataire($filiale);
        $destinataireB = $this->destinataire($filiale);

        $this->appelerInserer(new DemandeNotification(
            type: 'affectation_piste',
            filialeId: $filiale->getKey(),
            destinataires: [$destinataireA->getKey(), $destinataireB->getKey()],
            titre: 'Piste affectee',
            message: 'Une piste vous a ete affectee.',
        ));

        // EF-13.1 : deux destinataires x deux canaux (application, email) = quatre lignes.
        $this->assertSame(4, Notification::query()->count());
        $this->assertSame(2, Notification::query()->where('destinataire_id', $destinataireA->getKey())->count());
        $this->assertSame(2, Notification::query()->where('canal', 'application')->count());
        $this->assertSame(2, Notification::query()->where('canal', 'email')->count());
    }

    public function test_un_type_a_un_seul_canal_ne_produit_quune_ligne_par_destinataire(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $destinataire = $this->destinataire($filiale);

        $this->appelerInserer(new DemandeNotification(
            type: 'piste_dormante',
            filialeId: $filiale->getKey(),
            destinataires: [$destinataire->getKey()],
            titre: 'Piste dormante',
            message: 'Cette piste est dormante.',
        ));

        $this->assertSame(1, Notification::query()->count());
        $this->assertSame('application', Notification::query()->first()->canal);
    }

    /**
     * L7b -- Queue::fake() EST NECESSAIRE ICI, ET C'EST UNE PREUVE, PAS UNE
     * PRECAUTION DE CONFORT : QUEUE_CONNECTION=sync en test
     * (phpunit.xml) execute Core\Jobs\EnvoyerNotificationEmail DANS LE MEME
     * APPEL que appelerInserer() ci-dessous, ce qui ferait basculer la ligne
     * de canal 'email' a 'envoyee' avant les assertions -- exactement la
     * preuve que le job EST desormais reellement dispatche (L7b) la ou il
     * ne l'etait pas avant (L7a). Queue::fake() isole donc l'ETAT
     * D'INSERTION (l'objet de CE test) du COMPORTEMENT DU JOB (couvert par
     * tests/Feature/Core/Jobs/EnvoyerNotificationEmailTest.php).
     */
    public function test_le_canal_application_nait_deja_envoyee_et_le_canal_email_nait_en_attente(): void
    {
        Queue::fake();

        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $destinataire = $this->destinataire($filiale);

        $this->appelerInserer(new DemandeNotification(
            type: 'devis_a_valider',
            filialeId: $filiale->getKey(),
            destinataires: [$destinataire->getKey()],
            titre: 'Devis a valider',
            message: 'Un devis attend votre validation.',
        ));

        $application = Notification::query()->where('canal', 'application')->firstOrFail();
        $email = Notification::query()->where('canal', 'email')->firstOrFail();

        $this->assertSame('envoyee', $application->statut_envoi);
        $this->assertNotNull($application->envoye_at);
        $this->assertNull($application->lu_at);

        $this->assertSame('en_attente', $email->statut_envoi);
        $this->assertNull($email->envoye_at);
        $this->assertNull($email->lu_at);

        // L7b -- la ligne 'email' a bien declenche le dispatch du job qui la
        // fera sortir de 'en_attente' (preuve de cablage, portee par
        // EmissionNotificationTest plutot que dupliquee dans un fichier a
        // part, puisque c'est EXACTEMENT le comportement que ce test verifie
        // deja par ailleurs).
        Queue::assertPushed(EnvoyerNotificationEmail::class, fn (EnvoyerNotificationEmail $job): bool => $job->notificationId === $email->getKey());
        Queue::assertPushed(EnvoyerNotificationEmail::class, 1);
    }

    public function test_les_destinataires_sont_dedupliques(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $destinataire = $this->destinataire($filiale);

        $this->appelerInserer(new DemandeNotification(
            type: 'piste_dormante',
            filialeId: $filiale->getKey(),
            destinataires: [$destinataire->getKey(), $destinataire->getKey()],
            titre: 'Piste dormante',
            message: 'Cette piste est dormante.',
        ));

        $this->assertSame(1, Notification::query()->count());
    }

    public function test_objet_type_et_objet_id_sont_transmis_tels_quels_sans_resolution(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $destinataire = $this->destinataire($filiale);

        $this->appelerInserer(new DemandeNotification(
            type: 'piste_dormante',
            filialeId: $filiale->getKey(),
            destinataires: [$destinataire->getKey()],
            titre: 'Piste dormante',
            message: 'Cette piste est dormante.',
            objetType: 'piste',
            objetId: 42,
        ));

        $notification = Notification::query()->firstOrFail();

        $this->assertSame('piste', $notification->objet_type);
        $this->assertSame(42, $notification->objet_id);
    }

    public function test_un_type_inconnu_leve_une_exception(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();
        $destinataire = $this->destinataire($filiale);

        $this->expectException(InvalidArgumentException::class);

        $this->appelerInserer(new DemandeNotification(
            type: 'type_qui_nexiste_pas',
            filialeId: $filiale->getKey(),
            destinataires: [$destinataire->getKey()],
            titre: 'Titre',
            message: 'Message',
        ));
    }

    public function test_une_liste_de_destinataires_vide_ninsere_aucune_ligne(): void
    {
        $groupe = Groupe::factory()->create();
        $filiale = Filiale::factory()->for($groupe)->create();

        $this->appelerInserer(new DemandeNotification(
            type: 'piste_dormante',
            filialeId: $filiale->getKey(),
            destinataires: [],
            titre: 'Titre',
            message: 'Message',
        ));

        $this->assertSame(0, Notification::query()->count());
    }
}

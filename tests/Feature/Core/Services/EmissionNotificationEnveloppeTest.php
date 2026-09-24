<?php

namespace Tests\Feature\Core\Services;

use Modules\Core\Contracts\EmetteurNotification;
use Modules\Core\Services\EmissionNotification;
use ReflectionClass;
use Tests\TestCase;

/**
 * ARCHI-L7 § ADR-L7-08, seuils_qualite.appels_a_DB_afterCommit_hors_
 * EmissionNotification, .catch_sans_journalisation_dans_les_services_de_L7
 * — preuve STRUCTURELLE que le mecanisme de non-blocage est bien en place :
 * DB::afterCommit(), catch (Throwable ...), Log::error(...). Une
 * verification bout-en-bout n'est pas possible sous
 * Illuminate\Foundation\Testing\RefreshDatabase (voir le commentaire de
 * classe d'EmissionNotificationTest) -- cette classe complete donc la
 * preuve comportementale par une lecture du code source, exactement comme
 * les seuils_qualite de ce contrat sont eux-memes verifies par grep.
 */
class EmissionNotificationEnveloppeTest extends TestCase
{
    public function test_emission_notification_est_liee_a_linterface_emetteur_notification(): void
    {
        $this->assertInstanceOf(EmetteurNotification::class, new EmissionNotification);
        $this->assertSame(EmissionNotification::class, get_class(app(EmetteurNotification::class)));
    }

    public function test_le_corps_de_emettre_est_enveloppe_dans_exactement_un_db_aftercommit(): void
    {
        $source = $this->sourceDeEmissionNotification();

        $this->assertSame(
            1,
            substr_count($source, 'DB::afterCommit('),
            'Modules\Core\Services\EmissionNotification doit envelopper son corps dans EXACTEMENT un DB::afterCommit (ADR-L7-08).'
        );
    }

    public function test_le_catch_est_suivi_dune_journalisation_log_error(): void
    {
        $source = $this->sourceDeEmissionNotification();

        $this->assertMatchesRegularExpression(
            '/catch \(Throwable \$exception\) \{\s*Log::error\(/',
            $source,
            'Le catch de Modules\Core\Services\EmissionNotification doit journaliser en Log::error, jamais avaler en silence (BUG-L4-08).'
        );
    }

    private function sourceDeEmissionNotification(): string
    {
        $reflexion = new ReflectionClass(EmissionNotification::class);
        $chemin = $reflexion->getFileName();

        $this->assertNotFalse($chemin);

        return (string) file_get_contents($chemin);
    }
}

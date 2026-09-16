<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * ARCHI-L2 § ADR-L2-01 point (5), seuils_qualite.
 * appels_directs_a_event_ou_dispatch_hors_PublicationEvenement — « zero
 * occurrence, en dehors de Core\Services\PublicationEvenement. Un service
 * qui emet directement contourne le try/catch qui garantit le non-blocage
 * (RGL2-01) : l'action metier reussirait et l'appelant recevrait un 500. »
 */
class AucunAppelDirectEvenementTest extends TestCase
{
    private const FICHIER_EXCEPTE = 'app/Modules/Core/Services/PublicationEvenement.php';

    public function test_aucun_service_napelle_event_ou_event_dispatch_hors_publicationevenement(): void
    {
        $racine = dirname(__DIR__, 3);
        $violations = [];

        $iterateur = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($racine.'/app/Modules', RecursiveDirectoryIterator::SKIP_DOTS)
        );

        /** @var SplFileInfo $fichier */
        foreach ($iterateur as $fichier) {
            if ($fichier->getExtension() !== 'php') {
                continue;
            }

            $cheminRelatif = str_replace('\\', '/', substr($fichier->getPathname(), strlen($racine) + 1));

            if ($cheminRelatif === self::FICHIER_EXCEPTE) {
                continue;
            }

            $contenu = file_get_contents($fichier->getPathname());

            if ($contenu === false) {
                continue;
            }

            if (preg_match('/(^|[^a-zA-Z])event\s*\(/', $contenu) === 1
                || str_contains($contenu, 'Event::dispatch(')) {
                $violations[] = $cheminRelatif;
            }
        }

        $this->assertSame(
            [],
            $violations,
            "Appel direct a event()/Event::dispatch() hors PublicationEvenement :\n".implode("\n", $violations)
        );
    }
}

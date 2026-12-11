<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Garde issue de l'audit RBAC du 25/10/2026 (retour commercial sur l'IHM
 * Pilocom, ecran « Objectifs par commercial ») — bootstrap/app.php §
 * ->withExceptions(), renderer de AccessDeniedHttpException (BUG-L1-02)
 * propage VERBATIM tout message porte par une AuthorizationException qui ne
 * serait pas le message anglais par defaut de Laravel. L'audit a confirme
 * qu'aucune Policy ni controleur n'exploite ce canal aujourd'hui : les 145
 * methodes de Policy du projet sont toutes typees `: bool` strict (aucun
 * `Illuminate\Auth\Access\Response::deny()`), et les 4 `throw new
 * AuthorizationException` existants (TableauDeBordController Suivi/Pilotage)
 * sont tous leves SANS argument.
 *
 * Ce test fige cette garantie plutot que de la laisser reposer sur une
 * convention tacite : si une Policy ou un controleur attachait un jour un
 * message personnalise a un refus d'autorisation (ex. "TableauDeBordPolicy::
 * voirEquipe()", "GET /pilotage/tableaux-de-bord/responsable"), ce message
 * transiterait tel quel jusqu'au client, hors de toute revue — exactement la
 * fuite technique que le retour utilisateur a signalee sur cet ecran (la
 * chaine affichee n'a pas ete produite par ce backend : elle a ete tracee
 * jusqu'a TableauDeBordController::responsable(), qui autorise AVANT de
 * construire quoi que ce soit et ne porte aucun message personnalise ; elle
 * a donc ete ecrite directement cote frontend).
 */
class AucuneFuiteTechniqueDansLe403Test extends TestCase
{
    public function test_aucune_policy_n_attache_un_message_personnalise_a_un_refus(): void
    {
        $racine = dirname(__DIR__, 3);
        $violations = [];

        foreach ($this->fichiersPhpSous($racine.'/app/Modules', 'Policies') as $fichier) {
            $code = $this->codeSansCommentaires((string) file_get_contents($fichier->getPathname()));

            if (str_contains($code, 'Response::deny(')) {
                $violations[] = $this->cheminRelatif($racine, $fichier);
            }
        }

        $this->assertSame(
            [],
            $violations,
            "Response::deny( trouve dans une Policy (message de refus personnalise, propage verbatim par bootstrap/app.php) :\n".implode("\n", $violations)
        );
    }

    public function test_aucune_authorizationexception_n_est_levee_avec_un_argument(): void
    {
        $racine = dirname(__DIR__, 3);
        $violations = [];

        foreach ($this->fichiersPhpSous($racine.'/app/Modules') as $fichier) {
            $code = $this->codeSansCommentaires((string) file_get_contents($fichier->getPathname()));

            if (preg_match('/AuthorizationException\s*\(\s*[^)\s]/', $code) === 1) {
                $violations[] = $this->cheminRelatif($racine, $fichier);
            }
        }

        $this->assertSame(
            [],
            $violations,
            "AuthorizationException levee avec un argument (le message serait propage verbatim au client par bootstrap/app.php) :\n".implode("\n", $violations)
        );
    }

    /**
     * @return list<SplFileInfo>
     */
    private function fichiersPhpSous(string $racineModules, ?string $sousDossier = null): array
    {
        $fichiers = [];

        foreach (glob($racineModules.'/*', GLOB_ONLYDIR) ?: [] as $module) {
            $dossier = $sousDossier !== null ? $module.'/'.$sousDossier : $module;

            if (! is_dir($dossier)) {
                continue;
            }

            $iterateur = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dossier, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            foreach ($iterateur as $fichier) {
                /** @var SplFileInfo $fichier */
                if ($fichier->getExtension() === 'php') {
                    $fichiers[] = $fichier;
                }
            }
        }

        return $fichiers;
    }

    private function cheminRelatif(string $racine, SplFileInfo $fichier): string
    {
        return str_replace('\\', '/', substr($fichier->getPathname(), strlen($racine) + 1));
    }

    /**
     * Le CODE seul est examine, jamais les commentaires/docblocs : plusieurs
     * Policies citent leur propre nom ou AuthorizationException en PHPDoc
     * (ex. TableauDeBordPolicy::voirEquipe(), ChargePortefeuillePolicy sur
     * « AuthorizationException levee a la main »), ce qui serait sinon un
     * faux positif (meme demarche que FormeDesPoliciesCommercialesTest).
     */
    private function codeSansCommentaires(string $contenu): string
    {
        $code = '';

        foreach (token_get_all($contenu) as $jeton) {
            if (is_array($jeton)) {
                if ($jeton[0] === T_COMMENT || $jeton[0] === T_DOC_COMMENT) {
                    continue;
                }

                $code .= $jeton[1];

                continue;
            }

            $code .= $jeton;
        }

        return $code;
    }
}

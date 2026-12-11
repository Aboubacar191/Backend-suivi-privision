<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * CA-06, RGL0-04 — « Aucune dependance directe entre suivi et pilotage. »
 * (CLAUDE.md). Ce test est la garantie automatisee, machine, de cette regle
 * non negociable. Egalement RGL0-04 : aucune cle etrangere ne traverse les
 * schemas suivi et pilotage (verifie sur les migrations presentes).
 *
 * Pur PHPUnit (aucune dependance au framework) : ce test tourne meme si
 * l'application ne boote pas.
 *
 * -------------------------------------------------------------------------
 * RENFORCEMENT ingenieur-qa, mission S6 iteration 1 — mesure a l'appui.
 *
 * La version precedente comparait le contenu BRUT du fichier a la chaine
 * 'Modules\Suivi'. Quatre sondes ont ete executees contre elle :
 *
 *   P1  use Modules\Suivi\SuiviServiceProvider;        -> detecte   (correct)
 *   P2  mention dans un simple commentaire de doc      -> detecte   (FAUX POSITIF)
 *   P3  app("Modules\\Suivi\\SuiviServiceProvider")    -> NON detecte (FAUX NEGATIF)
 *       class_exists('Modules'.'\\'.'Suivi\\...')      -> NON detecte (FAUX NEGATIF)
 *   P4  DB::statement('... REFERENCES suivi.action')   -> NON detecte (FAUX NEGATIF)
 *
 * P2 a un cout reel : il a conduit a SUPPRIMER de la documentation qui
 * enoncait l'interdiction, sans retirer le moindre couplage. P3 et P4 sont
 * des couplages parfaitement fonctionnels a l'execution que la porte laissait
 * passer au vert.
 *
 * La detection porte donc desormais sur le CODE et non sur le texte :
 *   - le fichier est tokenise (token_get_all) ; commentaires et docblocs sont
 *     ecartes, ce qui supprime P2 ;
 *   - les litteraux de chaine sont DECODES (l'antislash echappe redevient un
 *     antislash) et les concatenations de litteraux sont recomposees, ce qui
 *     rattrape P3 ;
 *   - toute reference a une table de l'autre schema ('suivi.xxx' /
 *     'pilotage.xxx') est refusee, quelle que soit la forme employee :
 *     constrained(), REFERENCES en SQL brut, requete croisee. Ce qui
 *     rattrape P4 et couvre « aucune requete croisee » (ARCHI-L0
 *     standards.isolation_modules).
 * -------------------------------------------------------------------------
 */
class IsolationSuiviPilotageTest extends TestCase
{
    private string $racine;

    protected function setUp(): void
    {
        $this->racine = dirname(__DIR__, 3);
    }

    public function test_aucun_fichier_de_pilotage_ne_reference_le_module_suivi(): void
    {
        $violations = $this->violationsCroisees($this->racine.'/app/Modules/Pilotage', 'Suivi');

        $this->assertSame([], $violations, "Couplage pilotage -> suivi detecte :\n".implode("\n", $violations));
    }

    public function test_aucun_fichier_de_suivi_ne_reference_le_module_pilotage(): void
    {
        $violations = $this->violationsCroisees($this->racine.'/app/Modules/Suivi', 'Pilotage');

        $this->assertSame([], $violations, "Couplage suivi -> pilotage detecte :\n".implode("\n", $violations));
    }

    public function test_aucune_cle_etrangere_de_migration_ne_traverse_suivi_et_pilotage(): void
    {
        $suiviVersPilotage = $this->violationsCroisees($this->racine.'/database/migrations/suivi', 'Pilotage');
        $pilotageVersSuivi = $this->violationsCroisees($this->racine.'/database/migrations/pilotage', 'Suivi');

        $this->assertSame([], $suiviVersPilotage, "FK ou requete de suivi vers pilotage :\n".implode("\n", $suiviVersPilotage));
        $this->assertSame([], $pilotageVersSuivi, "FK ou requete de pilotage vers suivi :\n".implode("\n", $pilotageVersSuivi));
    }

    /**
     * Le test doit echouer sur un couplage reel, et seulement sur un couplage
     * reel. On le prouve ici sur des extraits de code, sans ecrire de fichier :
     * une porte qualite qui ne sait pas se justifier elle-meme n'est pas une
     * porte. Les six cas ci-dessous sont les quatre sondes de la mission S6,
     * plus les deux formes documentaires qu'il ne faut PAS refuser.
     */
    public function test_la_detection_est_elle_meme_verifiee_sur_des_cas_temoins(): void
    {
        $couplagesReels = [
            'P1 use' => '<?php use Modules\Suivi\SuiviServiceProvider;',
            'P1 nom pleinement qualifie' => '<?php $x = \Modules\Suivi\Services\Action::class;',
            'P3 litteral echappe' => '<?php $x = app("Modules\\\\Suivi\\\\SuiviServiceProvider");',
            'P3 concatenation' => "<?php \$x = class_exists('Modules'.'\\\\'.'Suivi\\\\Foo');",
            'P4 FK en SQL brut' => "<?php DB::statement('ALTER TABLE pilotage.e ADD FOREIGN KEY (a) REFERENCES suivi.action (id)');",
            'P4 requete croisee' => "<?php \$x = DB::table('suivi.action')->get();",
        ];

        foreach ($couplagesReels as $libelle => $extrait) {
            $this->assertNotSame(
                [],
                $this->violationsDuCode($extrait, 'Suivi'),
                "Couplage reel non detecte : {$libelle}"
            );
        }

        $nonCouplages = [
            'P2 commentaire de ligne' => '<?php // Ce module ne reference jamais Modules\Suivi (RGL0-04).',
            'P2 docbloc' => '<?php /** Interdiction RGL0-04 : jamais de FK vers suivi.action. */',
            'mot suivi en francais courant' => '<?php $x = "suivi des actions commerciales";',
        ];

        foreach ($nonCouplages as $libelle => $extrait) {
            $this->assertSame(
                [],
                $this->violationsDuCode($extrait, 'Suivi'),
                "Faux positif : {$libelle}"
            );
        }
    }

    /**
     * @return list<string> descriptions « fichier : forme detectee »
     */
    private function violationsCroisees(string $dossier, string $moduleInterdit): array
    {
        if (! is_dir($dossier)) {
            return [];
        }

        $violations = [];

        $iterateur = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dossier, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        /** @var SplFileInfo $fichier */
        foreach ($iterateur as $fichier) {
            if ($fichier->getExtension() !== 'php') {
                continue;
            }

            $contenu = file_get_contents($fichier->getPathname());

            if ($contenu === false) {
                continue;
            }

            foreach ($this->violationsDuCode($contenu, $moduleInterdit) as $forme) {
                $violations[] = $fichier->getPathname().' : '.$forme;
            }
        }

        sort($violations);

        return $violations;
    }

    /**
     * Analyse le code PHP hors commentaires et rend les formes interdites
     * rencontrees.
     *
     * @return list<string>
     */
    private function violationsDuCode(string $code, string $moduleInterdit): array
    {
        $espaceDeNoms = 'Modules\\'.$moduleInterdit;
        $schema = strtolower($moduleInterdit);

        $violations = [];

        foreach ($this->valeursDeCode($code) as $valeur) {
            if (str_contains($valeur, $espaceDeNoms)) {
                $violations[] = 'espace de noms '.$espaceDeNoms.' ('.$this->extrait($valeur).')';

                continue;
            }

            if (preg_match('/(?<![\w\\\\.])(?!suivi_periode\b)'.$schema.'[._][a-z_][a-z0-9_]*/i', $valeur) === 1) {
                $violations[] = 'reference a une table du schema '.$schema.' ('.$this->extrait($valeur).')';
            }
        }

        return array_values(array_unique($violations));
    }

    /**
     * Valeurs porteuses de sens hors commentaires : identifiants qualifies et
     * litteraux de chaine decodes, les concatenations de litteraux etant
     * recomposees en une seule valeur.
     *
     * @return list<string>
     */
    private function valeursDeCode(string $code): array
    {
        $valeurs = [];
        $tampon = '';

        foreach (token_get_all($code) as $jeton) {
            if (is_string($jeton)) {
                // Seul le point poursuit une concatenation de litteraux.
                if ($jeton !== '.') {
                    if ($tampon !== '') {
                        $valeurs[] = $tampon;
                        $tampon = '';
                    }
                }

                continue;
            }

            [$type, $texte] = [$jeton[0], $jeton[1]];

            if ($type === T_COMMENT || $type === T_DOC_COMMENT || $type === T_INLINE_HTML) {
                continue;
            }

            if ($type === T_WHITESPACE) {
                continue;
            }

            if ($type === T_CONSTANT_ENCAPSED_STRING) {
                $tampon .= $this->decoderLitteral($texte);

                continue;
            }

            if ($tampon !== '') {
                $valeurs[] = $tampon;
                $tampon = '';
            }

            if ($type === T_ENCAPSED_AND_WHITESPACE) {
                $valeurs[] = $texte;

                continue;
            }

            if (in_array($type, $this->typesDIdentifiant(), true)) {
                $valeurs[] = $texte;
            }
        }

        if ($tampon !== '') {
            $valeurs[] = $tampon;
        }

        return $valeurs;
    }

    /**
     * @return list<int>
     */
    private function typesDIdentifiant(): array
    {
        return [
            T_STRING,
            T_NAME_QUALIFIED,
            T_NAME_FULLY_QUALIFIED,
            T_NAME_RELATIVE,
            T_NS_SEPARATOR,
        ];
    }

    /**
     * Un litteral 'a\\b' ou "a\\b" vaut a\b une fois PHP passe : c'est cette
     * valeur-la qu'il faut comparer, pas le texte source.
     */
    private function decoderLitteral(string $texte): string
    {
        $guillemet = $texte[0];
        $interieur = substr($texte, 1, -1);

        if ($guillemet === "'") {
            return str_replace(['\\\\', "\\'"], ['\\', "'"], $interieur);
        }

        if ($guillemet === '"') {
            return str_replace(['\\\\', '\\"'], ['\\', '"'], $interieur);
        }

        return $texte;
    }

    private function extrait(string $valeur): string
    {
        $valeur = trim(preg_replace('/\s+/', ' ', $valeur) ?? $valeur);

        return mb_strlen($valeur) > 80 ? mb_substr($valeur, 0, 77).'...' : $valeur;
    }
}

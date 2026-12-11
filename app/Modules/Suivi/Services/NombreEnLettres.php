<?php

namespace Modules\Suivi\Services;

/**
 * Conversion d'un entier en toutes lettres francaises (ex. « trente-quatre
 * millions sept cent trente-neuf mille deux cents »), pour la mention legale
 * du PDF de devis : « Arrete le present devis a la somme de ... francs CFA
 * TTC. ». PURE MISE EN FORME TEXTUELLE d'un entier DEJA CALCULE par le
 * serveur (core_devis.total_ttc, RG-34) : aucune arithmetique metier n'est
 * refaite ici, au sens de CLAUDE.md regle 6 (montants entiers FCFA).
 *
 * PORTAGE FIDELE de Frontend-crm/src/app/shared/utils/nombre-en-lettres.util.ts
 * (meme algorithme, memes regles de pluriel pour « quatre-vingts » et
 * « cents ») : AUCUN package de conversion nombre->lettres installe, CLAUDE.md
 * interdisant une dependance hors pile sans validation.
 */
class NombreEnLettres
{
    /** @var list<string> */
    private const UNITES = ['zéro', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf'];

    /** @var list<string> */
    private const DIX_A_SEIZE = ['dix', 'onze', 'douze', 'treize', 'quatorze', 'quinze', 'seize'];

    /** @var array<int, string> */
    private const DIZAINES = [
        2 => 'vingt',
        3 => 'trente',
        4 => 'quarante',
        5 => 'cinquante',
        6 => 'soixante',
        8 => 'quatre-vingt',
    ];

    /**
     * Entier (positif ou negatif, la partie entiere de sa valeur absolue est
     * convertie) -> toutes lettres francaises. 0 -> « zéro ». Methode
     * STATIQUE : meme forme que la fonction exportee cote TypeScript
     * (nombreEnLettres()), fonction pure sans etat ni dependance.
     */
    public static function nombreEnLettres(int $montant): string
    {
        $n = abs($montant);

        if ($n === 0) {
            return 'zéro';
        }

        $milliards = intdiv($n, 1_000_000_000);
        $millions = intdiv($n % 1_000_000_000, 1_000_000);
        $milliers = intdiv($n % 1_000_000, 1_000);
        $unites = $n % 1000;

        $parties = [];

        if ($milliards > 0) {
            $parties[] = self::centaineEnLettres($milliards, false).' '.($milliards === 1 ? 'milliard' : 'milliards');
        }

        if ($millions > 0) {
            $parties[] = self::centaineEnLettres($millions, false).' '.($millions === 1 ? 'million' : 'millions');
        }

        if ($milliers > 0) {
            $parties[] = $milliers === 1 ? 'mille' : self::centaineEnLettres($milliers, false).' mille';
        }

        if ($unites > 0) {
            $parties[] = self::centaineEnLettres($unites, true);
        }

        return implode(' ', $parties);
    }

    /**
     * 10 a 19 -> « dix »...« seize », puis « dix-sept »...« dix-neuf ».
     */
    private static function motDixAVingt(int $valeur): string
    {
        if ($valeur < 17) {
            return self::DIX_A_SEIZE[$valeur - 10];
        }

        return 'dix-'.self::UNITES[$valeur - 10];
    }

    /**
     * 0-99. $dernier : VRAI quand ce mot est le tout dernier de l'ensemble du
     * nombre (rien apres, ni dans ce groupe de trois chiffres, ni dans un
     * groupe de rang inferieur) — seule condition sous laquelle
     * « quatre-vingts » prend un s. 70-79 et 90-99 n'ont JAMAIS de forme
     * plurielle propre : seule la racine « quatre-vingt » (exactement 80)
     * peut prendre le s.
     */
    private static function dizaineEnLettres(int $n, bool $dernier): string
    {
        if ($n === 0) {
            return '';
        }

        if ($n < 10) {
            return self::UNITES[$n];
        }

        if ($n < 17) {
            return self::DIX_A_SEIZE[$n - 10];
        }

        if ($n < 20) {
            return 'dix-'.self::UNITES[$n - 10];
        }

        $d = intdiv($n, 10);
        $u = $n % 10;

        if ($d === 7 || $d === 9) {
            $racine = $d === 7 ? 'soixante' : 'quatre-vingt';

            if ($u === 0) {
                return $d === 7 ? 'soixante-dix' : 'quatre-vingt-dix';
            }

            if ($u === 1 && $d === 7) {
                return 'soixante et onze';
            }

            return $racine.'-'.self::motDixAVingt(10 + $u);
        }

        $base = self::DIZAINES[$d];

        if ($u === 0) {
            return $d === 8 && $dernier ? $base.'s' : $base;
        }

        if ($u === 1 && $d !== 8) {
            return $base.' et un';
        }

        return $base.'-'.self::UNITES[$u];
    }

    /**
     * 0-999. Voir dizaineEnLettres() pour la regle du s final (« cents » /
     * « quatre-vingts »).
     */
    private static function centaineEnLettres(int $n, bool $dernier): string
    {
        if ($n === 0) {
            return '';
        }

        $centaines = intdiv($n, 100);
        $reste = $n % 100;
        $motsReste = self::dizaineEnLettres($reste, $dernier);

        if ($centaines === 0) {
            return $motsReste;
        }

        $prefixeCent = $centaines === 1 ? 'cent' : self::UNITES[$centaines].' cent';

        if ($reste === 0) {
            return $centaines > 1 && $dernier ? $prefixeCent.'s' : $prefixeCent;
        }

        return $prefixeCent.' '.$motsReste;
    }
}

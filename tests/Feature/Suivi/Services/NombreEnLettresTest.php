<?php

namespace Tests\Feature\Suivi\Services;

use Modules\Suivi\Services\NombreEnLettres;
use Tests\TestCase;

/**
 * Port fidele de nombre-en-lettres.util.ts (ecran 81, mention legale
 * « Arrete le present devis a la somme de … ») — ces cas sont ceux deja
 * corriges et verrouilles cote TypeScript ; ils doivent se comporter de
 * maniere identique cote PHP, caractere pour caractere.
 */
class NombreEnLettresTest extends TestCase
{
    public function test_zero(): void
    {
        $this->assertSame('zéro', NombreEnLettres::nombreEnLettres(0));
    }

    public function test_unites_et_dizaines_simples(): void
    {
        $this->assertSame('un', NombreEnLettres::nombreEnLettres(1));
        $this->assertSame('neuf', NombreEnLettres::nombreEnLettres(9));
        $this->assertSame('dix', NombreEnLettres::nombreEnLettres(10));
        $this->assertSame('seize', NombreEnLettres::nombreEnLettres(16));
        $this->assertSame('dix-sept', NombreEnLettres::nombreEnLettres(17));
        $this->assertSame('vingt', NombreEnLettres::nombreEnLettres(20));
        $this->assertSame('vingt et un', NombreEnLettres::nombreEnLettres(21));
        $this->assertSame('vingt-deux', NombreEnLettres::nombreEnLettres(22));
    }

    // 71 -> « soixante et onze » (et non « soixante-onze »).
    public function test_soixante_et_onze(): void
    {
        $this->assertSame('soixante et onze', NombreEnLettres::nombreEnLettres(71));
    }

    // 72 -> « soixante-douze » (pas de « et » au-dela de 71 dans la tranche 70-79).
    public function test_soixante_douze(): void
    {
        $this->assertSame('soixante-douze', NombreEnLettres::nombreEnLettres(72));
    }

    public function test_soixante_dix(): void
    {
        $this->assertSame('soixante-dix', NombreEnLettres::nombreEnLettres(70));
    }

    // 80 en position finale -> « quatre-vingts » (s de pluriel propre a la racine
    // "quatre-vingt" exacte, et seulement quand rien ne suit).
    public function test_quatre_vingts_avec_s_en_position_finale(): void
    {
        $this->assertSame('quatre-vingts', NombreEnLettres::nombreEnLettres(80));
    }

    // 91 -> « quatre-vingt-onze » (jamais de « et » sur la tranche 90-99).
    public function test_quatre_vingt_onze(): void
    {
        $this->assertSame('quatre-vingt-onze', NombreEnLettres::nombreEnLettres(91));
    }

    public function test_quatre_vingt_dix(): void
    {
        $this->assertSame('quatre-vingt-dix', NombreEnLettres::nombreEnLettres(90));
    }

    public function test_quatre_vingt_dix_neuf(): void
    {
        $this->assertSame('quatre-vingt-dix-neuf', NombreEnLettres::nombreEnLettres(99));
    }

    // 80 non final (suivi d'un reste dans le meme groupe de trois chiffres) ->
    // jamais de s : seule la forme exactement "quatre-vingts" en position
    // finale prend le pluriel.
    public function test_quatre_vingt_sans_s_quand_suivi_dunites(): void
    {
        $this->assertSame('quatre-vingt-un', NombreEnLettres::nombreEnLettres(81));
    }

    public function test_cent_sans_s_au_singulier(): void
    {
        $this->assertSame('cent', NombreEnLettres::nombreEnLettres(100));
    }

    // 200 en position finale -> « deux cents » (s de pluriel sur "cent" quand
    // multiplie et final).
    public function test_deux_cents_avec_s_en_position_finale(): void
    {
        $this->assertSame('deux cents', NombreEnLettres::nombreEnLettres(200));
    }

    // 201 -> « deux cent un » : pas de s des que quelque chose suit "cent".
    public function test_deux_cent_un_sans_s(): void
    {
        $this->assertSame('deux cent un', NombreEnLettres::nombreEnLettres(201));
    }

    public function test_cent_un_sans_et(): void
    {
        // Le "et" de liaison n'existe qu'a 21, 31, ... 71 et 81 n'en a pas :
        // 101 n'en a pas non plus (regle du d !== 8 dans dizaineEnLettres ne
        // s'applique qu'a la tranche des dizaines, pas a celle des centaines).
        $this->assertSame('cent un', NombreEnLettres::nombreEnLettres(101));
    }

    public function test_mille_seul_sans_un(): void
    {
        // 1000 -> « mille », jamais « un mille ».
        $this->assertSame('mille', NombreEnLettres::nombreEnLettres(1000));
    }

    public function test_deux_mille(): void
    {
        $this->assertSame('deux mille', NombreEnLettres::nombreEnLettres(2000));
    }

    // Cent mille suivi de rien d'autre dans le groupe des milliers, mais le
    // groupe des milliers n'est jamais "dernier" au sens de dizaineEnLettres
    // (seul le groupe des unites peut l'etre) : donc jamais de s sur "cent"
    // ici, meme à cent mille pile.
    public function test_cent_mille_sans_s_sur_cent(): void
    {
        $this->assertSame('cent mille', NombreEnLettres::nombreEnLettres(100_000));
    }

    // 2 500 000 -> « deux millions cinq cent mille » : le "cent" du groupe des
    // milliers ne prend jamais le s, puisqu'il est toujours suivi de "mille"
    // et n'est donc jamais le dernier mot du nombre.
    public function test_deux_millions_cinq_cent_mille_sans_s_sur_cent(): void
    {
        $this->assertSame('deux millions cinq cent mille', NombreEnLettres::nombreEnLettres(2_500_000));
    }

    public function test_un_million_singulier(): void
    {
        $this->assertSame('un million', NombreEnLettres::nombreEnLettres(1_000_000));
    }

    public function test_deux_millions_pluriel(): void
    {
        $this->assertSame('deux millions', NombreEnLettres::nombreEnLettres(2_000_000));
    }

    public function test_un_milliard_singulier(): void
    {
        $this->assertSame('un milliard', NombreEnLettres::nombreEnLettres(1_000_000_000));
    }

    // Cas de reference compose, verrouille cote TypeScript : 34 739 200 ->
    // « trente-quatre millions sept cent trente-neuf mille deux cents ».
    // Le dernier "cents" (unites = 200) porte le s car il est bien le dernier
    // mot du nombre entier.
    public function test_trente_quatre_millions_sept_cent_trente_neuf_mille_deux_cents(): void
    {
        $this->assertSame(
            'trente-quatre millions sept cent trente-neuf mille deux cents',
            NombreEnLettres::nombreEnLettres(34_739_200)
        );
    }

    public function test_valeur_absolue_sur_montant_negatif(): void
    {
        $this->assertSame(
            NombreEnLettres::nombreEnLettres(71),
            NombreEnLettres::nombreEnLettres(-71)
        );
    }

    public function test_montant_compose_milliard_million_millier_et_unites(): void
    {
        // 1 234 567 891 -> un milliard deux cent trente-quatre millions cinq
        // cent soixante-sept mille huit cent quatre-vingt-onze.
        $this->assertSame(
            'un milliard deux cent trente-quatre millions cinq cent soixante-sept mille huit cent quatre-vingt-onze',
            NombreEnLettres::nombreEnLettres(1_234_567_891)
        );
    }
}

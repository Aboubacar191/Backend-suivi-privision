<?php

use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Bascule Pest (dev-backend, itr 2). Les tests de tests/Feature et
| tests/Unit ecrits en classes PHPUnit classiques (extends Tests\TestCase
| ou extends PHPUnit\Framework\TestCase) continuent de s'executer sans
| modification : Pest les decouvre nativement. Cette liaison ne concerne
| que les futurs tests ecrits avec la syntaxe fonctionnelle test()/it().
|
*/

pest()->extend(TestCase::class)->in('Feature');

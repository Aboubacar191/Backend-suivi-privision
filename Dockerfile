# Image de production de l'API Laravel (CRM Groupe + Pilocom).
#
# DEVOPS-L8-DOCKER : ARCHI-L8 (ADR-L8-*) documentait depuis L0 « PAS de Docker
# pour l'application PHP », precisement pour que la conteneurisation n'arrive
# pas APRES la recette et ne l'invalide pas. L'utilisateur a demande cette
# image quand meme ; la decision transmise est que ce fichier arrive AVANT la
# recette, pour que la recette s'execute sur l'environnement reellement
# livre. Ce Dockerfile est donc l'environnement de reference desormais, et
# tout ecart avec le poste de developpement doit etre nomme (voir le rapport
# de mission, pas ce fichier).
#
# Construction en plusieurs etapes : composer (les outils de construction)
# ne franchit jamais la frontiere de l'image finale. Aucune dependance de
# developpement (--no-dev). Versions epinglees, image de base comprise :
# jamais "latest".

# ── Etape 1 : dependances PHP (sans dev), autoload optimise ──────────────────
# MESURE PENDANT LA CONSTRUCTION (25/09/2026) : composer:2.8.12 embarque PHP
# 8.4.14 SANS pdo_pgsql. Composer verifie que le systeme qui installe satisfait
# les extensions PHP requises par composer.json ("require": ext-pdo_pgsql) --
# avec ce builder, la verification echoue AVANT d'avoir rien installe :
#   "Root composer.json requires PHP extension ext-pdo_pgsql * but it is
#    missing from your system."
# Deux issues : ignorer la verification (--ignore-platform-reqs, ce que ce
# projet refuse -- masquer un ecart d'environnement est exactement BUG-16 et
# BUG-L7-05, la meme famille), ou faire tourner Composer sous le MEME PHP et
# les MEMES extensions que la production. On choisit la seconde : le builder
# part de la meme image php:8.5.10-fpm-alpine3.24 que l'etape 2, reçoit les
# memes extensions (pdo_pgsql, zip), et seul le binaire "composer" est
# emprunte a l'image officielle composer:2.8.12. La verification de
# plateforme devient alors REELLE et non contournee.
FROM php:8.5.10-fpm-alpine3.24@sha256:ce1dcc234879feab0f309100e55e89e7cf21b9085e76de2a03a8240cec02751e AS vendor
# MESURE (25/09/2026, echec reproductible) : installer postgresql16-dev et
# libzip-dev UNIQUEMENT dans le groupe virtuel .build-deps supprime aussi
# leurs BIBLIOTHEQUES D'EXECUTION (libpq.so.5, libzip.so.5) au moment du
# "apk del", puisque rien d'autre ne les retient installees. Resultat exact
# observe : docker-php-ext-install reussit (les .ini sont ecrits), puis
# composer install echoue avec "Unable to load dynamic library ... libpq.so.5:
# No such file or directory". Correctif : installer les paquets RUNTIME
# (libpq, libzip) HORS du groupe virtuel, comme des paquets ordinaires -- apk
# ne les retire alors jamais lors du "apk del .build-deps", exactement comme
# pour l'image finale (etape 2, section suivante).
RUN apk add --no-cache libpq libzip \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS postgresql16-dev libzip-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql zip \
 && apk del .build-deps
COPY --from=composer:2.8.12 /usr/bin/composer /usr/bin/composer
WORKDIR /app

# Copier d'abord les seuls fichiers de dependances : le cache de couches
# Docker reste valide tant qu'ils ne changent pas, meme si le code applicatif
# change.
COPY composer.json composer.lock ./
RUN composer install \
      --no-dev \
      --no-scripts \
      --no-autoloader \
      --prefer-dist \
      --no-interaction

COPY . .

# --classmap-authoritative : autoload par classmap statique uniquement, sans
# recherche PSR-4 a l'execution -- coherent avec une image immuable dont le
# code ne change jamais entre le build et l'execution.
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev

# ── Etape 2 : image finale, PHP-FPM ───────────────────────────────────────────
# PHP 8.5.10, alpine 3.24 (docker.io/library/php, verifie le 25/09/2026,
# digest epingle en plus du tag). ECART NOMME : le poste de developpement
# mesure PHP 8.5.9 (registre.json, ARCHI-L8) ; Docker Hub ne publie que le
# DERNIER correctif de chaque couple (mineure, base) et ne conserve pas
# 8.5.9-fpm-alpine. 8.5.10 est donc un correctif PLUS RECENT que le poste,
# jamais plus ancien -- aucune regression de securite induite par ce choix.
# A verifier avant mise en production si l'ecart doit etre resorbe (aligner
# le poste sur 8.5.10, ou figer un miroir prive sur 8.5.9 exact).
FROM php:8.5.10-fpm-alpine3.24@sha256:ce1dcc234879feab0f309100e55e89e7cf21b9085e76de2a03a8240cec02751e AS production

# Extensions REELLEMENT requises, mesurees dans composer.lock (grep -n
# '"ext-' composer.lock), pas devinees :
#   - pdo_pgsql : composer.json "require" (root), seule extension explicitee
#     par le projet lui-meme.
#   - zip       : openspout/openspout 5.11.3 "require" (export XLSX, ET-03) --
#     PAS "suggest", une vraie dependance d'execution.
# ext-gd DELIBEREMENT ABSENTE, comme sur le poste (mesure : `php -m` du poste
# ne la liste pas). dompdf/dompdf ne la porte qu'en "require-dev" et
# "suggest" (composer.lock), jamais en "require" : c'est ADR-L4-06, deja
# tranche -- le logo du PDF est omis si gd manque, et
# app/Modules/Suivi/Services/GenerationPdfDevis.php le journalise. L'inclure
# ici changerait le comportement entre le poste et l'image ; on ne le fait
# pas.
# ext-redis (phpredis) VOLONTAIREMENT ABSENTE : REDIS_CLIENT=predis dans
# .env.example ET .env.testing, et predis/predis est une dependance
# composer.json "require" (client 100% PHP, sans extension). C'est le seul
# client Redis que ce projet exerce reellement ; ajouter l'extension serait
# une dependance qui ne sert a rien dans cette image ("n'expose que ce qui
# sert").
# pcov ABSENTE : outil de couverture de tests, jamais necessaire pour
# executer l'application -- ce serait une dependance de developpement dans
# une image de production, exactement ce que la regle interdit.
RUN apk add --no-cache libpq libzip \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS postgresql16-dev libzip-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql zip \
 && apk del .build-deps

# OPcache : sans validate_timestamps=0 en production, PHP verifie la date de
# chaque fichier a chaque requete. L'image etant immuable, cette verification
# ne peut rien detecter -- elle ne fait que couter.
RUN { \
      echo 'opcache.enable=1'; \
      echo 'opcache.validate_timestamps=0'; \
      echo 'opcache.max_accelerated_files=20000'; \
      echo 'opcache.memory_consumption=192'; \
    } > /usr/local/etc/php/conf.d/opcache.ini

WORKDIR /var/www/html
COPY --from=vendor --chown=www-data:www-data /app .

# Ecriture limitee aux deux repertoires qui en ont besoin. storage/app/private
# (PDF de devis, ET-09) reste sous ce chown : il n'est JAMAIS servi par un
# serveur web (voir docker/nginx/default.conf, qui ne connait qu'index.php).
RUN chown -R www-data:www-data storage bootstrap/cache

# Un conteneur qui tourne en root donne root a qui s'en echappe.
USER www-data

EXPOSE 9000

# Sonde de sante : sans elle, l'orchestrateur croit le conteneur vivant tant
# que le processus existe, meme s'il ne repond plus.
HEALTHCHECK --interval=30s --timeout=3s --start-period=20s --retries=3 \
  CMD php -r 'exit(@fsockopen("127.0.0.1", 9000) ? 0 : 1);'

CMD ["php-fpm"]

# ── A NE PAS FAIRE ────────────────────────────────────────────────────────────
# COPY .env .env                     -> la configuration entre par variables
#                                        d'environnement au demarrage. Une
#                                        image qui embarque un .env est un
#                                        secret distribuable, lisible par
#                                        "docker history".
# RUN php artisan config:cache pendant la construction
#                                     -> figerait les variables du MOMENT DE
#                                        LA CONSTRUCTION. Le meme artefact
#                                        doit pouvoir servir en recette et en
#                                        production avec des valeurs
#                                        differentes (APP_ENV, DB_*, ...) : le
#                                        cache de configuration se fait au
#                                        demarrage du conteneur, jamais ici.

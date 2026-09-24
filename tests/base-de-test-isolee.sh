#!/usr/bin/env bash
#
# BUG-L3-01 (QA-L3, verifications du 17/09/2026) : isole CHAQUE execution de
# la suite de tests dans sa propre base PostgreSQL. Avant ce script, toute
# la suite tournait sur l'unique base crm_pilocom_test (phpunit.xml /
# .env.testing). Deux executions simultanees de RefreshDatabase (deux
# "php artisan test" en parallele, ou une execution locale pendant un run
# CI) s'y marchaient dessus : la table "migrations" disparaissait en cours
# de route, "duplicate table", "unique violation
# pg_class_relname_nsp_index". Ce n'etaient pas des regressions de code :
# deux "migrate:fresh" se disputaient la meme base.
#
# Meme famille que BUG-L1-10 (la suite tournait alors sur la base de
# DEVELOPPEMENT crm_pilocom) : on l'en avait isolee, pas des executions
# concurrentes entre elles. C'est ce second manque que ce script comble.
#
# MECANISME RETENU : le "parallel testing" NATIF de Laravel (documente,
# premiere partie du framework : voir vendor/laravel/framework/src/Illuminate
# /Testing/Concerns/TestDatabases.php et TestViews.php), normalement reserve
# a ParaTest, n'est en realite declenche que par deux variables
# d'environnement : LARAVEL_PARALLEL_TESTING=1 et TEST_TOKEN=<valeur unique>.
# Quand elles sont presentes, CHAQUE test utilisant RefreshDatabase (ou
# DatabaseMigrations/DatabaseTruncation) travaille automatiquement sur une
# base nommee "<DB_DATABASE>_test_<TEST_TOKEN>" -- creee et migree a la
# volee au premier test qui en a besoin -- et Storage::fake() namespace de
# la meme facon son repertoire (storage/framework/testing/disks/<disque>_test
# _<TEST_TOKEN> au lieu d'un repertoire unique partage). Verifie
# empiriquement (voir commit) : ce seul export cree crm_pilocom_test_test_
# <jeton> sans toucher crm_pilocom_test (qui ne sert plus que de connexion
# "vehicule" pour emettre le CREATE DATABASE, comme l'exige PostgreSQL).
#
# Ce script ne fait donc plus que : generer un jeton unique par processus,
# l'exporter, lancer la commande, puis detruire la base resultante --
# ParaTest ferait ce dernier menage automatiquement (callback
# tearDownProcess), mais ce depot ne l'utilise pas ; ce script en tient
# lieu.
#
# ARBITRAGE (ingenieur-devops, BUG-L3-01) : jeton DERIVE DU PROCESSUS
# (PID + horodatage + alea), PAS un verrou d'exclusion. Un verrou aurait ete
# plus simple (une file d'attente, une seule suite a la fois) mais aurait
# supprime le parallelisme -- exactement ce que le lot L4 doit pouvoir
# tester sans craindre un faux signal infra (RG-32, 50 validations
# concurrentes). Le jeton derive isole vraiment ET autorise le
# parallelisme.
#
# COUT du choix retenu :
#   - chaque execution repasse par un migrate:fresh complet (pas de base
#     "chaude" reutilisee) : quelques secondes de plus par lancement ;
#   - une base PEUT rester orpheline si le processus est tue au niveau du
#     noyau (kill -9), signal qu'aucun script ne peut intercepter -- voir
#     purger_orphelines() ci-dessous, qui neutralise ce residu au demarrage
#     suivant : PID encode dans le jeton disparu (cas normal, y compris
#     quelques secondes apres le kill) ou, a defaut, base <base>_test_*
#     inactive et vieille de >20 min (filet pour un jeton dont le format
#     n'est pas reconnu).
#
# GARDE-FOU : ce script ne detruit/ne purge jamais que des bases dont le nom
# est "<DB_DATABASE de reference>_test_<quelque chose>". Il ne touche JAMAIS
# crm_pilocom (developpement) ni le nom exact de la base de reference
# (crm_pilocom_test), qui reste la connexion "vehicule" -- jamais celle sur
# laquelle les tests s'executent reellement des lors que ce script est
# utilise.
#
# Usage :
#   tests/base-de-test-isolee.sh executer [-- commande...]  (par defaut : php artisan test)
#
# Transport vers PostgreSQL (pour la destruction en fin d'execution) : psql
# natif si present sur le PATH (coureur d'integration), sinon "docker exec"
# dans le conteneur qui publie le port DB_PORT (poste local sans client
# psql installe -- cas de ce depot).
set -euo pipefail

racine="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

lire_env_testing() {
    local cle="$1" fichier="$racine/.env.testing"
    [ -f "$fichier" ] || return 0
    grep -E "^${cle}=" "$fichier" 2>/dev/null | tail -n1 | cut -d'=' -f2-
}

: "${DB_HOST:=$(lire_env_testing DB_HOST)}"
: "${DB_PORT:=$(lire_env_testing DB_PORT)}"
: "${DB_USERNAME:=$(lire_env_testing DB_USERNAME)}"
: "${DB_PASSWORD:=$(lire_env_testing DB_PASSWORD)}"
: "${DB_DATABASE:=$(lire_env_testing DB_DATABASE)}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-5433}"
DB_USERNAME="${DB_USERNAME:-crm_pilocom}"
DB_PASSWORD="${DB_PASSWORD:-}"
DB_DATABASE="${DB_DATABASE:-crm_pilocom_test}"

conteneur_db=""
detecter_conteneur_db() {
    [ -n "$conteneur_db" ] && return 0
    command -v docker >/dev/null 2>&1 || return 1
    conteneur_db="$(docker ps --filter "publish=${DB_PORT}" --format '{{.Names}}' 2>/dev/null | head -n1)"
    [ -n "$conteneur_db" ]
}

# Execute une requete sur la base "vehicule" (celle de reference,
# DB_DATABASE) : jamais sur la base isolee elle-meme (on ne peut de toute
# facon pas DROP une base a laquelle on est connecte).
psql_vehicule() {
    if command -v psql >/dev/null 2>&1; then
        PGPASSWORD="$DB_PASSWORD" psql -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" -d "$DB_DATABASE" \
            -v ON_ERROR_STOP=1 -qAt "$@"
    elif detecter_conteneur_db; then
        docker exec -e PGPASSWORD="$DB_PASSWORD" "$conteneur_db" \
            psql -h 127.0.0.1 -p 5432 -U "$DB_USERNAME" -d "$DB_DATABASE" -v ON_ERROR_STOP=1 -qAt "$@"
    else
        echo "base-de-test-isolee: psql introuvable (PATH) et aucun conteneur ne publie le port ${DB_PORT}" >&2
        return 1
    fi
}

PREFIXE="${DB_DATABASE}_test_"

nom_valide() {
    case "$1" in
        "${PREFIXE}"*) return 0 ;;
        *) return 1 ;;
    esac
}

detruire() {
    local nom="$1" tentative sortie
    if ! nom_valide "$nom"; then
        echo "base-de-test-isolee: refus de detruire '${nom}' (hors du prefixe ${PREFIXE})" >&2
        return 1
    fi
    # DROP DATABASE ... WITH (FORCE) (PostgreSQL 13+, ici PG16) est ATOMIQUE :
    # il deconnecte et supprime en une seule instruction. CONSTATE
    # EMPIRIQUEMENT (preuves BUG-L3-01) : l'ancienne sequence en deux temps
    # (pg_terminate_backend puis DROP DATABASE separe) laissait une fenetre
    # de course -- le port-forward Docker (hote 5433 -> conteneur 5432)
    # retarde de quelques secondes la detection cote serveur qu'un client
    # s'est deconnecte. Le DROP echouait alors sur "database is being
    # accessed by other users", et l'erreur etait avalee par "|| true" :
    # base orpheline silencieuse, alors meme que le processus s'etait
    # termine normalement (pas seulement en cas de kill -9). FORCE supprime
    # cette fenetre ; la boucle ci-dessous n'est qu'une marge supplementaire
    # (ex. verrou momentane du catalogue), et l'echec final n'est plus
    # avale : il est signale avec la sortie psql exacte.
    for tentative in 1 2 3 4 5; do
        if sortie="$(psql_vehicule -c "DROP DATABASE IF EXISTS \"${nom}\" WITH (FORCE);" 2>&1)"; then
            return 0
        fi
        sleep 1
    done
    echo "base-de-test-isolee: echec de la suppression de '${nom}' apres 5 tentatives -- ${sortie}" >&2
    return 1
}

# Extrait le PID encode dans le jeton d'un nom de base (voir generer_jeton :
# "<contexte>_<pid>_<epoch>_<alea>"). Imprime le PID et rend 0 si le motif
# est reconnu, rend 1 sinon (jeton tronque -- voir generer_jeton, troncature
# a 32 caracteres -- ou format inattendu). Sans effet de bord sur STDOUT en
# cas d'echec.
processus_pid_de_base() {
    local nom="$1" jeton
    jeton="${nom#${PREFIXE}}"
    if [[ "$jeton" =~ ^(local|ci[0-9]+a[0-9]+)_([0-9]+)_[0-9]{10}_[0-9a-f]+$ ]]; then
        printf '%s' "${BASH_REMATCH[2]}"
        return 0
    fi
    return 1
}

# "kill -0" : n'envoie aucun signal, teste seulement l'existence du PID.
# Verifie empiriquement dans cet environnement (MSYS/Git Bash, meme famille
# que le runner local) : fiable des lors qu'on laisse au systeme le temps de
# reclaimer le PID apres un kill -9 (le trap EXIT/INT/TERM/HUP ne s'execute
# jamais sur KILL -- c'est justement le cas que ceci couvre, jamais l'appel
# qui suit immediatement le kill dans le MEME script).
processus_vivant() {
    kill -0 "$1" 2>/dev/null
}

# Supprime les bases <ref>_test_* laissees par un processus interrompu.
# Deux criteres, dans cet ordre :
#   1) le PID encode dans le jeton n'existe plus (kill -0 en echec) --
#      detecte des le prochain demarrage du script, y compris quelques
#      secondes apres un "kill -9" (aucun trap ne s'execute sur ce signal :
#      c'est le cas vise par BUG-L3-01, preuve 3 -- interruption brutale).
#   2) a defaut de PID exploitable dans le jeton (jeton CI tronque par la
#      limite de 32 caracteres de generer_jeton, ou format non reconnu) :
#      repli sur l'age (> 20 minutes, marge tres large : aucune suite de ce
#      depot ne dure aussi longtemps) -- le comportement d'origine, conserve
#      comme filet pour les cas non couverts par (1).
# Dans les deux cas, marge de securite avant toute suppression : aucune
# session active sur la base (pg_stat_activity) -- protection contre une
# reutilisation du PID par un processus sans rapport.
# Best-effort : une erreur ici ne doit jamais faire echouer la suite de tests.
purger_orphelines() {
    local maintenant nom epoch age actives pid raison
    maintenant="$(date +%s)"
    while IFS= read -r nom; do
        [ -z "$nom" ] && continue
        nom_valide "$nom" || continue
        raison=""
        if pid="$(processus_pid_de_base "$nom")"; then
            processus_vivant "$pid" || raison="processus ${pid} disparu"
        fi
        if [ -z "$raison" ]; then
            epoch="$(printf '%s' "$nom" | grep -oE '_[0-9]{10}_[0-9a-f]+$' | grep -oE '[0-9]{10}' || true)"
            [ -z "$epoch" ] && continue
            age=$(( maintenant - epoch ))
            [ "$age" -lt 1200 ] && continue
            raison="age ${age}s"
        fi
        # Meme quand le PID est confirme disparu, on NE dispense PAS de cette
        # verification : constate empiriquement (preuves BUG-L3-01,
        # interruption kill -9 sur ce poste MSYS/Git Bash) qu'un "kill -9"
        # envoye a un script bash peut faire disparaitre l'entree MSYS du
        # PID (donc "kill -0" le donne pour mort) plusieurs dizaines de
        # secondes AVANT que le processus natif Windows qu'il a lance
        # (php.exe) ne soit reellement arrete et ait ferme sa connexion --
        # pendant cette fenetre le processus continue reellement d'utiliser
        # la base. pg_stat_activity reste donc la SEULE source de verite sur
        # l'usage reel ; le critere PID/age ne sert qu'a decider QUAND
        # regarder (immediatement si PID mort, apres 20 min sinon), jamais a
        # dispenser de regarder.
        actives="$(psql_vehicule -c "SELECT count(*) FROM pg_stat_activity WHERE datname = '${nom}';" 2>/dev/null || echo 1)"
        if [ "${actives:-1}" = "0" ]; then
            echo "base-de-test-isolee: purge orpheline ${nom} (${raison}, aucune session active)" >&2
            detruire "$nom"
        fi
    done < <(psql_vehicule -c "SELECT datname FROM pg_database WHERE datname LIKE '${PREFIXE}%';" 2>/dev/null || true)
}

generer_jeton() {
    local contexte alea
    if [ -n "${GITHUB_RUN_ID:-}" ]; then
        contexte="ci${GITHUB_RUN_ID}a${GITHUB_RUN_ATTEMPT:-0}"
    else
        contexte="local"
    fi
    alea="$(od -An -tx1 -N3 /dev/urandom 2>/dev/null | tr -d ' \n')"
    [ -z "$alea" ] && alea="$RANDOM"
    local jeton="${contexte}_$$_$(date +%s)_${alea}"
    jeton="$(printf '%s' "$jeton" | tr -c 'a-zA-Z0-9_' '_')"
    printf '%s' "${jeton:0:32}"
}

commande="${1:-executer}"
[ $# -gt 0 ] && shift

case "$commande" in
    executer)
        [ "${1:-}" = "--" ] && shift
        purger_orphelines >&2
        jeton="$(generer_jeton)"
        nom="${PREFIXE}${jeton}"
        echo "base-de-test-isolee: jeton=${jeton} -> base isolee = ${nom}" >&2
        nettoyer() {
            local c=$?
            trap - EXIT INT TERM HUP
            detruire "$nom" || echo "base-de-test-isolee: echec du nettoyage de ${nom} -- a purger manuellement (voir docker exec ... DROP DATABASE)" >&2
            exit "$c"
        }
        trap nettoyer EXIT INT TERM HUP
        export DB_CONNECTION=pgsql
        export DB_HOST DB_PORT DB_USERNAME DB_PASSWORD DB_DATABASE
        export APP_ENV=testing
        export LARAVEL_PARALLEL_TESTING=1
        export TEST_TOKEN="$jeton"
        # BUG-L7-05 (docs/dette-bugs.md) : "php artisan test" delegue
        # l'execution reelle a un DEUXIEME processus PHP tout neuf
        # (NunoMaduro\Collision\...\TestCommand::binary(), via
        # Symfony\Component\Process -> vendor/pestphp/pest/bin/pest), qui
        # repart du php.ini par defaut -- un "-d memory_limit=..." pose sur
        # cette commande ne lui parvient jamais (verifie : plante encore a
        # 134217728 octets, soit 128 Mo, avec "-d memory_limit=256M"). Seul
        # un fichier ini SUPPLEMENTAIRE herite par les deux processus via
        # PHP_INI_SCAN_DIR fonctionne. Le separateur ("php -r
        # 'echo PATH_SEPARATOR;'", ";" sous Windows, ":" ailleurs) est suivi
        # d'un caractere final : il fait AJOUTER notre repertoire au
        # repertoire de scan par defaut au lieu de le REMPLACER -- sans lui,
        # un runner CI qui charge ses extensions (pdo_pgsql, redis, pcov)
        # depuis un repertoire de scan les perdrait silencieusement.
        # Valeur et mesure complete (encadrement 128M echoue / 136M passe) :
        # docker/php/memoire-tests.ini.
        # dir_ini_memoire : PHP natif Windows ne resout pas le chemin MSYS
        # "/c/..." rendu par $racine -- "cygpath -w" le convertit en
        # "C:\..." (present sur Git Bash/MSYS, donc sur ce poste ; absent en
        # CI Linux, ou $racine POSIX est deja la forme attendue par le PHP
        # natif du runner).
        dir_ini_memoire="${racine}/docker/php"
        if command -v cygpath >/dev/null 2>&1; then
            dir_ini_memoire="$(cygpath -w "$dir_ini_memoire")"
        fi
        export PHP_INI_SCAN_DIR="${dir_ini_memoire}$(php -r 'echo PATH_SEPARATOR;')"
        if [ "$#" -eq 0 ]; then
            set -- php artisan test
        fi
        "$@"
        ;;
    *)
        echo "Usage: $0 executer [-- commande...]" >&2
        exit 2
        ;;
esac

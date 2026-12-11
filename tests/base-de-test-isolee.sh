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
DB_PORT="${DB_PORT:-3306}"
DB_USERNAME="${DB_USERNAME:-root}"
DB_PASSWORD="${DB_PASSWORD:-}"
DB_DATABASE="${DB_DATABASE:-crm_pilocom_test}"

# Execute une requete MySQL sur la base "vehicule" via PHP PDO (aucune
# dependance a un binaire client externe).
mysql_vehicule() {
    local sql="$1"
    DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" DB_USERNAME="$DB_USERNAME" DB_PASSWORD="$DB_PASSWORD" DB_DATABASE="$DB_DATABASE" \
    php -r '
        $dsn = sprintf("mysql:host=%s;port=%s;charset=utf8mb4", getenv("DB_HOST"), getenv("DB_PORT"));
        $pdo = new PDO($dsn, getenv("DB_USERNAME"), getenv("DB_PASSWORD"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $stmt = $pdo->query($argv[1]);
        if ($stmt && $stmt->columnCount() > 0) {
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN, 0) as $val) {
                echo $val . PHP_EOL;
            }
        }
    ' "$sql"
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
    for tentative in 1 2 3 4 5; do
        if sortie="$(DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" DB_USERNAME="$DB_USERNAME" DB_PASSWORD="$DB_PASSWORD" \
            php -r '
                $dsn = sprintf("mysql:host=%s;port=%s;charset=utf8mb4", getenv("DB_HOST"), getenv("DB_PORT"));
                $pdo = new PDO($dsn, getenv("DB_USERNAME"), getenv("DB_PASSWORD"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $db = $argv[1];
                $stmt = $pdo->prepare("SELECT ID FROM information_schema.PROCESSLIST WHERE DB = ? AND ID <> CONNECTION_ID()");
                $stmt->execute([$db]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN, 0) as $id) {
                    try { $pdo->exec("KILL " . (int) $id); } catch (Throwable $e) {}
                }
                $pdo->exec("DROP DATABASE IF EXISTS `" . str_replace("`", "``", $db) . "`");
            ' "$nom" 2>&1)"; then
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
processus_vivant() {
    kill -0 "$1" 2>/dev/null
}

# Supprime les bases <ref>_test_* laissees par un processus interrompu.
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
        actives="$(mysql_vehicule "SELECT count(*) FROM information_schema.PROCESSLIST WHERE DB = '${nom}';" 2>/dev/null || echo 1)"
        if [ "${actives:-1}" = "0" ]; then
            echo "base-de-test-isolee: purge orpheline ${nom} (${raison}, aucune session active)" >&2
            detruire "$nom"
        fi
    done < <(mysql_vehicule "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE '${PREFIXE}%';" 2>/dev/null || true)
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
            detruire "$nom" || echo "base-de-test-isolee: echec du nettoyage de ${nom} -- a purger manuellement (DROP DATABASE)" >&2
            exit "$c"
        }
        trap nettoyer EXIT INT TERM HUP
        export DB_CONNECTION=mysql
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

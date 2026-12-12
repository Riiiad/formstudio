#!/usr/bin/env bash

# ----------------------------------------------------------------------------------------------------------------------
# rzt/formstudio test runner based on docker/podman.
# Adapted from TYPO3 Core Development and the fgtclb/academic-extensions test runner,
# trimmed to what a single extension needs: composer dependency setup, unit tests,
# functional tests (against sqlite or mariadb), and the container image cache pull.
# ----------------------------------------------------------------------------------------------------------------------
if [ "${CI}" != "true" ]; then
    trap 'echo "runTests.sh SIGINT signal emitted";cleanUp;exit 2' SIGINT
fi

printSummary() {
    cleanUp

    echo "" >&2
    echo "###########################################################################" >&2
    echo "Result of ${TEST_SUITE}" >&2
    echo "Container runtime: ${CONTAINER_BIN}" >&2
    echo "PHP: ${PHP_VERSION}" >&2
    echo "TYPO3: ${CORE_VERSION}" >&2
    if [[ ${TEST_SUITE} == "functional" ]]; then
        case "${DBMS}" in
            mariadb)
                echo "DBMS: ${DBMS} version ${DBMS_VERSION}" >&2
                ;;
            sqlite)
                echo "DBMS: ${DBMS}" >&2
                ;;
        esac
    fi
    if [[ ${SUITE_EXIT_CODE} -eq 0 ]]; then
        echo "SUCCESS" >&2
    else
        echo "FAILURE" >&2
    fi
    echo "###########################################################################" >&2
    echo "" >&2

    exit "$SUITE_EXIT_CODE"
}

# Make sure an image is available locally, retrying a failed pull.
ensureImage() {
    local IMAGE=${1}
    local MAX_ATTEMPTS=3
    local ATTEMPT=1
    if ${CONTAINER_BIN} image inspect "${IMAGE}" >/dev/null 2>&1; then
        return 0
    fi
    while [ ${ATTEMPT} -le ${MAX_ATTEMPTS} ]; do
        if ${CONTAINER_BIN} pull "${IMAGE}"; then
            return 0
        fi
        if [ ${ATTEMPT} -lt ${MAX_ATTEMPTS} ]; then
            echo "Pulling ${IMAGE} failed (attempt ${ATTEMPT} of ${MAX_ATTEMPTS}), retrying in $((ATTEMPT * 5))s." >&2
            sleep $((ATTEMPT * 5))
        fi
        ATTEMPT=$((ATTEMPT + 1))
    done
    echo "Could not pull ${IMAGE} after ${MAX_ATTEMPTS} attempts. Aborting." >&2
    return 1
}

waitFor() {
    local HOST=${1}
    local PORT=${2}
    local TESTCOMMAND="
        COUNT=0;
        while ! nc -z ${HOST} ${PORT}; do
            if [ \"\${COUNT}\" -gt 60 ]; then
              echo \"Can not connect to ${HOST} port ${PORT}. Aborting.\";
              exit 1;
            fi;
            sleep 1;
            COUNT=\$((COUNT + 1));
        done;
    "
    ensureImage "${IMAGE_ALPINE}" || { cleanUp; exit 1; }
    ${CONTAINER_BIN} run ${CONTAINER_COMMON_PARAMS} --name wait-for-${SUFFIX} ${IMAGE_ALPINE} /bin/sh -c "${TESTCOMMAND}"
    if [[ $? -gt 0 ]]; then
        cleanUp
        exit 1
    fi
}

cleanUp() {
    ATTACHED_CONTAINERS=$(${CONTAINER_BIN} ps --filter network=${NETWORK} --format='{{.Names}}')
    for ATTACHED_CONTAINER in ${ATTACHED_CONTAINERS}; do
        ${CONTAINER_BIN} rm -f ${ATTACHED_CONTAINER} >/dev/null
    done
    ${CONTAINER_BIN} network rm -f ${NETWORK} >/dev/null
}

loadHelp() {
    read -r -d '' HELP <<EOF
FormKit TYPO3 extension test runner. Executes unit and functional tests, and
takes care of the necessary composer dependency setup for the given TYPO3
core version, in Docker or Podman containers so nothing has to be installed
on the host beyond a container runtime.

Usage: $0 [options]

Options:
    -s <...>
        Specifies which test suite to run
            - composerUpdate: install composer dependencies for -t / -p
            - composer: run a composer command, arguments after "--"
            - unit: PHP unit tests
            - functional: PHP functional tests
            - cgl: php-cs-fixer over Classes, Configuration, Tests, Build/Scripts
              and the root ext_*.php files; dry-run unless -f is given
            - phpstan: static analysis with Build/phpstan.neon (level 8)
            - lint: php -l over all PHP files of the extension
            - update: pull the typo3/core-testing-* images this repository uses

    -t <13|14>
        TYPO3 core version to test against. Only used by composerUpdate to
        temporarily pin composer.json to that major, so testing both is a
        matter of running composerUpdate twice. Default: ${CORE_VERSION}

    -p <8.3|8.4|8.5>
        PHP version to use. Default: ${PHP_VERSION}

    -d <sqlite|mariadb>
        DBMS to run functional tests against. Default: ${DBMS}

    -i <version>
        DBMS version, only evaluated for mariadb. Default depends on -d.

    -b <docker|podman>
        Container runtime. Default: podman if available, else docker.

    -f
        With -s cgl, apply the php-cs-fixer fixes to the files instead of the
        default dry-run that only reports them (with diff).

    -x
        Enable xdebug for the executed step.

    -n
        Do not remove the "Test instances of this run kept for inspection"
        of a failing functional run before starting a new one - has no
        effect by itself, kept for parity with the composerUpdate reset.

    -h
        Show this help.

Examples:
    # Install dependencies for TYPO3 13, then run the suites against it.
    ./Build/Scripts/runTests.sh -s composerUpdate -t 13
    ./Build/Scripts/runTests.sh -s unit
    ./Build/Scripts/runTests.sh -s functional -d sqlite
    ./Build/Scripts/runTests.sh -s functional -d mariadb

    # Same for TYPO3 14.
    ./Build/Scripts/runTests.sh -s composerUpdate -t 14
    ./Build/Scripts/runTests.sh -s functional -d sqlite

    # Code style check (dry-run), apply the fixes with -f.
    ./Build/Scripts/runTests.sh -s cgl
    ./Build/Scripts/runTests.sh -s cgl -f

    # Static analysis and syntax check.
    ./Build/Scripts/runTests.sh -s phpstan
    ./Build/Scripts/runTests.sh -s lint

    # Escape hatch, mirrors "composer ...":
    ./Build/Scripts/runTests.sh -s composer -- require --dev friendsofphp/php-cs-fixer

    # A single test file or directory can be given as trailing argument:
    ./Build/Scripts/runTests.sh -s unit Tests/Unit/BasicTest.php
EOF
}

TEST_SUITE="help"
CGL_FIX=0
CORE_VERSION="13"
DBMS="sqlite"
PHP_VERSION="8.3"
PHP_XDEBUG_ON=0
PHP_XDEBUG_PORT=9003
DBMS_VERSION=""
CONTAINER_BIN=""
CONTAINER_HOST="host.docker.internal"

OPTIND=1
INVALID_OPTIONS=()
while getopts "b:d:i:p:s:t:xy:nfh" OPT; do
    case ${OPT} in
        s)
            TEST_SUITE=${OPTARG}
            ;;
        b)
            if ! [[ ${OPTARG} =~ ^(docker|podman)$ ]]; then
                INVALID_OPTIONS+=("${OPTARG}")
            fi
            CONTAINER_BIN=${OPTARG}
            ;;
        d)
            DBMS=${OPTARG}
            if ! [[ ${DBMS} =~ ^(sqlite|mariadb)$ ]]; then
                INVALID_OPTIONS+=("d ${OPTARG}")
            fi
            ;;
        i)
            DBMS_VERSION=${OPTARG}
            ;;
        p)
            PHP_VERSION=${OPTARG}
            if ! [[ ${PHP_VERSION} =~ ^(8.3|8.4|8.5)$ ]]; then
                INVALID_OPTIONS+=("p ${OPTARG}")
            fi
            ;;
        t)
            CORE_VERSION=${OPTARG}
            if ! [[ ${CORE_VERSION} =~ ^(13|14)$ ]]; then
                INVALID_OPTIONS+=("t ${OPTARG}")
            fi
            ;;
        x)
            PHP_XDEBUG_ON=1
            ;;
        y)
            PHP_XDEBUG_PORT=${OPTARG}
            ;;
        n)
            # Kept as a no-op flag for parity with other TYPO3 runTests.sh scripts.
            ;;
        f)
            CGL_FIX=1
            ;;
        h)
            loadHelp
            echo "${HELP}" >&2
            exit 0
            ;;
        \? | :)
            INVALID_OPTIONS+=("${OPTARG}")
            ;;
    esac
done

if [ ${#INVALID_OPTIONS[@]} -ne 0 ]; then
    echo "Invalid option(s):" >&2
    for I in "${INVALID_OPTIONS[@]}"; do
        echo "-${I}" >&2
    done
    echo >&2
    echo "call \"Build/Scripts/runTests.sh -h\" to display help and valid options"
    exit 1
fi

[ -z "${DBMS_VERSION}" ] && [ "${DBMS}" == "mariadb" ] && DBMS_VERSION="10.11"

CONTAINER_INTERACTIVE="-it --init"
# Additional container parameters, provided by the environment - CI injects its own flags this way.
CI_PARAMS="${CI_PARAMS:-}"

# Composer authentication, forwarded into the container it runs in - an unauthenticated
# composer install is rate limited to 60 requests/hour per source IP against github.com
# and easily runs into that pulling the full TYPO3 core dependency tree.
COMPOSER_AUTH_ENV=""
if [ -n "${COMPOSER_AUTH:-}" ]; then
    COMPOSER_AUTH_ENV="-e COMPOSER_AUTH"
fi
USERSET=""
if [ "$(uname)" != "Darwin" ]; then
    USERSET="--user $(id -u)"
fi

# Go to the directory this script is located, so everything else is relative
# to this dir, no matter from where this script is called, then go up two dirs.
THIS_SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" >/dev/null && pwd)"
cd "$THIS_SCRIPT_DIR" || exit 1
cd ../../ || exit 1
ROOT_DIR="${PWD}"

mkdir -p .cache/composer
mkdir -p .Build/Web/typo3temp/var/tests

IS_CORE_CI=0
if [ "${CI}" == "true" ]; then
    IS_CORE_CI=1
    CONTAINER_INTERACTIVE=""
elif [ ! -t 0 ] || [ ! -t 1 ]; then
    CONTAINER_INTERACTIVE="--init"
fi

if [[ -z "${CONTAINER_BIN}" ]]; then
    if type "podman" >/dev/null 2>&1; then
        CONTAINER_BIN="podman"
    elif type "docker" >/dev/null 2>&1; then
        CONTAINER_BIN="docker"
    fi
fi

IMAGE_PHP="ghcr.io/typo3/core-testing-$(echo "php${PHP_VERSION}" | sed -e 's/\.//'):latest"
IMAGE_ALPINE="docker.io/alpine:3.8"
IMAGE_MARIADB="docker.io/mariadb:${DBMS_VERSION}"

SUFFIX=$(echo $RANDOM)
NETWORK="typo3-formkit-${SUFFIX}"
${CONTAINER_BIN} network create ${NETWORK} >/dev/null

CONTAINER_MOUNT_SUFFIX=""
if [ "${CONTAINER_BIN}" == "docker" ]; then
    CONTAINER_COMMON_PARAMS="${CONTAINER_INTERACTIVE} --rm --network ${NETWORK} --add-host ${CONTAINER_HOST}:host-gateway ${USERSET} -v ${ROOT_DIR}:${ROOT_DIR} -w ${ROOT_DIR}"
    CONTAINER_SIMPLE_PARAMS="${CONTAINER_INTERACTIVE} --rm --network ${NETWORK} --add-host ${CONTAINER_HOST}:host-gateway ${USERSET} -v ${ROOT_DIR}:${ROOT_DIR} -w ${ROOT_DIR}"
    TMPFS_MOUNT_OPTIONS="rw,noexec,nosuid,uid=$(id -u),gid=$(id -g),mode=1777"
else
    CONTAINER_HOST="host.containers.internal"
    TMPFS_MOUNT_OPTIONS="rw,noexec,nosuid,mode=1777"
    if [ "$(uname)" = "Linux" ]; then
        CONTAINER_MOUNT_SUFFIX=":Z"
        CONTAINER_COMMON_PARAMS="${CONTAINER_INTERACTIVE} ${CI_PARAMS} --rm --network ${NETWORK} -v ${ROOT_DIR}:${ROOT_DIR}:Z -w ${ROOT_DIR}"
        CONTAINER_SIMPLE_PARAMS="${CONTAINER_INTERACTIVE} ${CI_PARAMS} --rm -v ${ROOT_DIR}:${ROOT_DIR}:Z -w ${ROOT_DIR}"
    else
        CONTAINER_COMMON_PARAMS="${CONTAINER_INTERACTIVE} ${CI_PARAMS} --rm --network ${NETWORK} -v ${ROOT_DIR}:${ROOT_DIR} -w ${ROOT_DIR}"
        CONTAINER_SIMPLE_PARAMS="${CONTAINER_INTERACTIVE} ${CI_PARAMS} --rm -v ${ROOT_DIR}:${ROOT_DIR} -w ${ROOT_DIR}"
    fi
fi

if [ ${PHP_XDEBUG_ON} -eq 0 ]; then
    XDEBUG_MODE="-e XDEBUG_MODE=off"
    XDEBUG_CONFIG=" "
else
    XDEBUG_MODE="-e XDEBUG_MODE=debug -e XDEBUG_TRIGGER=foo"
    XDEBUG_CONFIG="client_port=${PHP_XDEBUG_PORT} client_host=${CONTAINER_HOST}"
fi

shift $((OPTIND - 1))

case ${TEST_SUITE} in
    composer)
        COMMAND=(composer "$@")
        ${CONTAINER_BIN} run ${CONTAINER_SIMPLE_PARAMS} --name composer-command-${SUFFIX} -e COMPOSER_CACHE_DIR=.cache/composer ${COMPOSER_AUTH_ENV} ${IMAGE_PHP} "${COMMAND[@]}"
        SUITE_EXIT_CODE=$?
        ;;
    composerUpdate)
        # Pin composer.json to the requested core version for this install only, then
        # revert it: the file also serves as the extension's own package manifest, so
        # committing a lock or a permanent version constraint here is not an option.
        rm -rf .Build composer.lock composer.json.orig
        \cp -f composer.json composer.json.orig
        ${CONTAINER_BIN} run ${CONTAINER_SIMPLE_PARAMS} --name composer-command-${SUFFIX} -e COMPOSER_CACHE_DIR=.cache/composer ${COMPOSER_AUTH_ENV} ${IMAGE_PHP} composer require --dev --no-update "typo3/minimal":"^${CORE_VERSION}"
        SUITE_EXIT_CODE=$?
        if [[ "${SUITE_EXIT_CODE}" -eq 0 ]]; then
            ${CONTAINER_BIN} run ${CONTAINER_SIMPLE_PARAMS} --name composer-command-${SUFFIX} -e COMPOSER_CACHE_DIR=.cache/composer ${COMPOSER_AUTH_ENV} ${IMAGE_PHP} composer install
            SUITE_EXIT_CODE=$?
        fi
        [[ -f composer.json.orig ]] && \cp -f composer.json.orig composer.json
        rm -f composer.json.orig
        ;;
    cgl)
        # Dry-run by default, so a CI or local check never rewrites files unless asked to with -f.
        COMMAND=(.Build/bin/php-cs-fixer fix -v --config Build/php-cs-fixer.php "$@")
        if [ ${CGL_FIX} -eq 0 ]; then
            COMMAND+=(--dry-run --diff)
        fi
        ${CONTAINER_BIN} run ${CONTAINER_COMMON_PARAMS} --name cgl-${SUFFIX} -e COMPOSER_CACHE_DIR=.cache/composer ${IMAGE_PHP} "${COMMAND[@]}"
        SUITE_EXIT_CODE=$?
        ;;
    phpstan)
        COMMAND=(.Build/bin/phpstan analyse -c Build/phpstan.neon --no-progress "$@")
        ${CONTAINER_BIN} run ${CONTAINER_COMMON_PARAMS} --name phpstan-${SUFFIX} ${IMAGE_PHP} "${COMMAND[@]}"
        SUITE_EXIT_CODE=$?
        ;;
    lint)
        # php -l per file; php prints one "No syntax errors" line per file, which is filtered out.
        # pipefail keeps the exit code of xargs, so any file with a syntax error fails the suite.
        COMMAND=(bash -c "set -o pipefail; find Classes Configuration Tests Build/Scripts Build/phpunit Build/php-cs-fixer.php ext_*.php -name '*.php' -print0 2>/dev/null | xargs -0 -n 1 php -l | { grep -v '^No syntax errors detected' || true; }")
        ${CONTAINER_BIN} run ${CONTAINER_COMMON_PARAMS} --name lint-${SUFFIX} ${IMAGE_PHP} "${COMMAND[@]}"
        SUITE_EXIT_CODE=$?
        ;;
    unit)
        PHPUNIT_CONFIG_FILE="Build/phpunit/UnitTests.xml"
        COMMAND=(.Build/bin/phpunit -c ${PHPUNIT_CONFIG_FILE} "$@")
        ${CONTAINER_BIN} run ${CONTAINER_COMMON_PARAMS} --name unit-${SUFFIX} ${XDEBUG_MODE} -e XDEBUG_CONFIG="${XDEBUG_CONFIG}" ${IMAGE_PHP} "${COMMAND[@]}"
        SUITE_EXIT_CODE=$?
        ;;
    functional)
        PHPUNIT_CONFIG_FILE="Build/phpunit/FunctionalTests.xml"
        COMMAND=(.Build/bin/phpunit -c ${PHPUNIT_CONFIG_FILE} "$@")
        FUNCTIONAL_INSTANCE_DIR="${ROOT_DIR}/.Build/Web/typo3temp/var/tests-${SUFFIX}"
        mkdir -p "${FUNCTIONAL_INSTANCE_DIR}"
        CONTAINER_COMMON_PARAMS="${CONTAINER_COMMON_PARAMS} -v ${FUNCTIONAL_INSTANCE_DIR}:${ROOT_DIR}/.Build/Web/typo3temp/var/tests${CONTAINER_MOUNT_SUFFIX}"
        case ${DBMS} in
            mariadb)
                ensureImage "${IMAGE_MARIADB}"
                SUITE_EXIT_CODE=$? && [[ "${SUITE_EXIT_CODE}" -ne 0 ]] && printSummary
                ${CONTAINER_BIN} run --name mariadb-func-${SUFFIX} --network ${NETWORK} -d -e MYSQL_ROOT_PASSWORD=funcp --tmpfs /var/lib/mysql/:rw,noexec,nosuid ${IMAGE_MARIADB} >/dev/null
                SUITE_EXIT_CODE=$? && [[ "${SUITE_EXIT_CODE}" -ne 0 ]] && printSummary
                waitFor mariadb-func-${SUFFIX} 3306
                CONTAINERPARAMS="-e typo3DatabaseDriver=pdo_mysql -e typo3DatabaseName=func_test -e typo3DatabaseUsername=root -e typo3DatabaseHost=mariadb-func-${SUFFIX} -e typo3DatabasePassword=funcp"
                ${CONTAINER_BIN} run ${CONTAINER_COMMON_PARAMS} --name functional-${SUFFIX} ${XDEBUG_MODE} -e XDEBUG_CONFIG="${XDEBUG_CONFIG}" ${CONTAINERPARAMS} ${IMAGE_PHP} "${COMMAND[@]}"
                SUITE_EXIT_CODE=$?
                ;;
            sqlite)
                mkdir -p "${FUNCTIONAL_INSTANCE_DIR}/functional-sqlite-dbs"
                SUITE_EXIT_CODE=$? && [[ "${SUITE_EXIT_CODE}" -ne 0 ]] && printSummary
                CONTAINERPARAMS="-e typo3DatabaseDriver=pdo_sqlite --tmpfs ${ROOT_DIR}/.Build/Web/typo3temp/var/tests/functional-sqlite-dbs/:${TMPFS_MOUNT_OPTIONS}"
                ${CONTAINER_BIN} run ${CONTAINER_COMMON_PARAMS} --name functional-${SUFFIX} ${XDEBUG_MODE} -e XDEBUG_CONFIG="${XDEBUG_CONFIG}" ${CONTAINERPARAMS} ${IMAGE_PHP} "${COMMAND[@]}"
                SUITE_EXIT_CODE=$?
                ;;
        esac
        if [[ ${SUITE_EXIT_CODE} -eq 0 ]]; then
            rm -rf "${FUNCTIONAL_INSTANCE_DIR}"
        else
            echo "Test instance of this run kept for inspection: ${FUNCTIONAL_INSTANCE_DIR}"
        fi
        ;;
    update)
        echo "> pull ghcr.io/typo3/core-testing-* versions of those ones that exist locally"
        ${CONTAINER_BIN} images "ghcr.io/typo3/core-testing-*" --format "{{.Repository}}:{{.Tag}}" | xargs -I {} ${CONTAINER_BIN} pull {}
        echo ""
        echo "> remove \"dangling\" ghcr.io/typo3/core-testing-* images (those tagged as <none>)"
        ${CONTAINER_BIN} images --filter "reference=ghcr.io/typo3/core-testing-*" --filter "dangling=true" --format "{{.ID}}" | xargs -I {} ${CONTAINER_BIN} rmi -f {}
        echo ""
        ;;
    help)
        loadHelp
        echo "${HELP}" >&2
        exit 0
        ;;
    *)
        loadHelp
        echo "Invalid -s option argument ${TEST_SUITE}" >&2
        echo >&2
        echo "${HELP}" >&2
        exit 1
        ;;
esac

printSummary

#!/usr/bin/env bash
set -euo pipefail

PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$PROJECT_ROOT"

if [[ "${APP_ENV:-}" != "prod" ]]; then
    printf '%s\n' "Refusing deployment: APP_ENV must be prod." >&2
    exit 1
fi

export APP_ENV=prod
export APP_DEBUG=0

step() {
    printf '\n==> %s\n' "$1"
}

step "Install production Composer dependencies"
composer install --no-dev --optimize-autoloader --no-interaction

step "Clear production cache"
php bin/console cache:clear --env=prod --no-debug

step "Warm production cache"
php bin/console cache:warmup --env=prod --no-debug

step "Verify database platform before migrations"
php bin/console transito:ops:check --database-platform-only --env=prod --no-debug

step "Apply pending migrations"
php bin/console doctrine:migrations:migrate --no-interaction --env=prod --no-debug

step "Validate database schema"
php bin/console doctrine:schema:validate --env=prod --no-debug

step "Set writable runtime directories"
chmod -R u+rwX var

step "Check production readiness"
php bin/console transito:ops:check --env=prod --no-debug

printf '\n%s\n' "Deployment steps completed."

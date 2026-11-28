#!/bin/bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="$ROOT/build"
STAGE="$OUT/stage"
RELEASE="$OUT/release"

# The paths that the site reads at runtime, with vendor and an empty storage tree. Nothing else goes into the zip.
# HelpController serves the four docs below; seeders and factories never run in production.
RELEASE_PATHS=(
  app bootstrap config database/migrations public resources/views routes
  docs/CONFIGURATION.md docs/DEPLOYMENT.md docs/DELIVERY_RECOVERY.md docs/IMPORT_RECOVERY.md
  artisan composer.json composer.lock deploy/cpanel-deploy.sh
)
STORAGE_DIRS=(app/public app/private framework/cache/data framework/sessions framework/views logs)

# The paths that cpanel-deploy.sh prunes. Keep this list the same as PRUNE_PATHS there.
PRUNE_PATHS=(app config database/migrations docs public/build resources/views routes)

cd "$ROOT"
TAG="${1:-$(date +%Y%m%d-%H%M)-$(git rev-parse --short HEAD)}"
TAG="$(printf '%s' "$TAG" | tr -cd 'A-Za-z0-9._-')"
[ -n "$TAG" ] || { echo "The release tag has no usable characters."; exit 1; }

if [ -n "$(git status --porcelain)" ]; then
  echo "Warning: the working tree has uncommitted changes. The zip includes them."
fi

echo "==> Copy the project into $STAGE"
rm -rf "$STAGE" "$RELEASE"
mkdir -p "$STAGE"
git ls-files -z --cached --others --exclude-standard \
  | rsync -a --from0 --files-from=- --ignore-missing-args ./ "$STAGE/"

cd "$STAGE"

# The build never reads a real .env or opens a database. APP_ENV=production would run
# the production guard in AppServiceProvider, which needs the server's secrets.
export APP_ENV=local APP_DEBUG=false

echo "==> Install the PHP packages without the dev packages"
composer install --no-dev --no-interaction --prefer-dist --no-progress --no-scripts

echo "==> Remove the parts of vendor that do not run"
find vendor -mindepth 3 -maxdepth 3 -type d \( -name docs -o -name doc -o -name .github \) -prune -exec rm -rf {} +
find vendor -type f \( \( -iname '*.md' ! -iname 'license*' \) -o -name '.gitattributes' -o -name '.gitignore' \
  -o -name '.editorconfig' -o -name 'phpunit.xml*' -o -name 'phpstan.neon*' -o -name 'psalm.xml*' \
  -o -name '.php-cs-fixer*' -o -name '.travis.yml' \) -delete
composer dump-autoload --no-dev --classmap-authoritative --no-interaction --no-scripts
php artisan package:discover --ansi

echo "==> Build the front-end assets"
npm ci --no-audit --no-fund
npm run build

echo "==> Collect the runtime files into $RELEASE"
mkdir -p "$RELEASE"
rsync -a --relative \
  --exclude='.gitignore' --exclude='/bootstrap/cache/*.php' \
  --exclude='/public/hot' --exclude='/public/storage' \
  "${RELEASE_PATHS[@]}" "$RELEASE/"
rsync -a vendor "$RELEASE/"
for dir in "${STORAGE_DIRS[@]}"; do
  mkdir -p "$RELEASE/storage/$dir"
done
mkdir -p "$RELEASE/bootstrap/cache"
(cd "$RELEASE" && find "${PRUNE_PATHS[@]}" -type f | LC_ALL=C sort > release.manifest)

if find "$RELEASE" -path "$RELEASE/vendor" -prune -o \
  \( -name '.env*' -o -name '*.sqlite*' -o -name '*.key' -o -name '*.pem' \) -print | grep -q .; then
  echo "The release contains an environment, database or key file. Stop."
  exit 1
fi

echo "==> Make the zip"
rm -f "$OUT/release.zip" "$OUT/deploy.ready"
(cd "$RELEASE" && zip -qr "$OUT/release.zip" .)
printf '%s\n' "$TAG" > "$OUT/deploy.ready"
cd "$ROOT"
rm -rf "$STAGE" "$RELEASE"

echo
echo "Release $TAG"
echo "  $OUT/release.zip ($(du -h "$OUT/release.zip" | cut -f1))"
echo "  $OUT/deploy.ready"
echo "Upload release.zip into the site directory on the server. Then upload deploy.ready into the same directory."

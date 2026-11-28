#!/usr/bin/env bash
# Build and optimize on the server after code is synced.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

hash_file() {
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "$1" | awk 'NR==1 { print $1 }'
  else
    shasum -a 256 "$1" | awk 'NR==1 { print $1 }'
  fi
}

stamp_matches() {
  [ -f "$1" ] && [ -f "$2" ] && [ "$(hash_file "$2")" = "$(cat "$1")" ]
}

echo "→ Enabling maintenance page"
php artisan down --render="errors::503" --retry=60

mkdir -p storage/framework

if stamp_matches storage/framework/deploy-composer.sha composer.lock && [ -f vendor/autoload.php ]; then
  echo "→ PHP dependencies unchanged"
  composer dump-autoload -o --no-dev --no-interaction --no-scripts
else
  echo "→ Installing PHP dependencies"
  composer install --no-dev --optimize-autoloader --no-interaction
  if [ -f composer.lock ]; then
    hash_file composer.lock > storage/framework/deploy-composer.sha
  fi
fi

# Always include devDependencies for the Vite build, even when NODE_ENV=production.
if [ -d node_modules ] && stamp_matches storage/framework/deploy-npm.sha package-lock.json; then
  echo "→ JS dependencies unchanged"
else
  echo "→ Installing JS dependencies"
  if [ -d node_modules ]; then
    npm install --include=dev --no-audit --no-fund
  else
    npm ci --include=dev
  fi
  if [ -f package-lock.json ]; then
    hash_file package-lock.json > storage/framework/deploy-npm.sha
  fi
fi

echo "→ Building assets"
npm run build

ensure_pillow() {
  if python3 -c "from PIL import Image" >/dev/null 2>&1; then
    return 0
  fi

  echo "→ Ensuring Pillow"

  if command -v apt-get >/dev/null 2>&1; then
    apt-get update -qq
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq python3-pil python3-pip
  fi

  if ! python3 -c "from PIL import Image" >/dev/null 2>&1; then
    if python3 -m pip --version >/dev/null 2>&1 || python3 -m ensurepip --upgrade >/dev/null 2>&1; then
      python3 -m pip install -q -r scripts/requirements.txt
    fi
  fi

  if ! python3 -c "from PIL import Image" >/dev/null 2>&1; then
    echo "error: Pillow is required for OG and WebP generation" >&2
    exit 1
  fi
}

ensure_og_fonts() {
  if [ -f "$ROOT/scripts/fonts/DejaVuSans.ttf" ]; then
    return 0
  fi

  if [ -f /usr/share/fonts/truetype/dejavu/DejaVuSans.ttf ]; then
    return 0
  fi

  echo "→ Ensuring OG card fonts"

  if command -v apt-get >/dev/null 2>&1; then
    apt-get update -qq
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq fonts-dejavu-core
  fi

  if [ ! -f "$ROOT/scripts/fonts/DejaVuSans.ttf" ] && [ ! -f /usr/share/fonts/truetype/dejavu/DejaVuSans.ttf ]; then
    echo "error: DejaVu fonts are required for OG image generation" >&2
    exit 1
  fi
}

generate_images=1
if [ -d resources/posts ] || [ -d resources/work ] || [ -d config/site ]; then
  image_hash="$(find resources/posts resources/work config/site -type f -print0 2>/dev/null | sort -z | xargs -0 sha256sum | sha256sum | awk '{print $1}')"
  image_stamp="storage/framework/deploy-images.sha"
  if [ -f "$image_stamp" ] && [ "$(cat "$image_stamp")" = "$image_hash" ]; then
    echo "→ Images unchanged"
    generate_images=0
  elif [ ! -f "$image_stamp" ] && [ -d public/img/og ]; then
    echo "→ Keeping existing images"
    printf '%s\n' "$image_hash" > "$image_stamp"
    generate_images=0
  else
    printf '%s\n' "$image_hash" > "$image_stamp"
  fi
fi

if [ "$generate_images" -eq 1 ]; then
  ensure_pillow
  ensure_og_fonts

  echo "→ Generating OG images and WebP variants"
  php artisan og:generate --quiet
  php artisan assets:webp --quiet
fi

echo "→ Optimizing Laravel"
php artisan cache:clear
php artisan optimize

echo "→ Fixing runtime permissions"
chown -R www-data:www-data storage bootstrap/cache
chmod -R ug+rwx storage bootstrap/cache

echo "→ Reopening site"
php artisan up

echo "✓ Deploy complete"

#!/usr/bin/env bash
#
# Claude Code のクラウドセッションなど、使い捨ての Ubuntu コンテナで Portal を動かす。
#
#   bash scripts/setup-cloud.sh         環境を用意する（何度実行してもよい）
#   bash scripts/setup-cloud.sh serve   MySQL とアプリを起動する（Ctrl+C で終了）
#
# 既定の URL は http://127.0.0.1:8000。ポートは初回だけ APP_PORT で変えられる（以後は .env の APP_URL に従う）。
# ログイン用アカウントは database/README.md の VerificationSeeder の節を参照。
# apt と MySQL の設定を書き換えるため、普段使いの PC では実行しない。

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

readonly MIN_PHP_VERSION_ID=80300
readonly NODE_VERSION=24.15.0
readonly NODE_PREFIX=/opt/simutrans-portal-node

log() { printf '\n==> %s\n' "$*"; }
die() { printf 'エラー: %s\n' "$*" >&2; exit 1; }

as_root() {
  if [ "$(id -u)" -eq 0 ]; then "$@"; else sudo "$@"; fi
}

# --- 必要なコマンド ---------------------------------------------------------

apt_updated=false
apt_install() {
  if [ "$apt_updated" = false ]; then
    # 使わないリポジトリが 1 つ取れないだけで止まらないよう、失敗は install の側で判定する
    as_root apt-get update -qq || true
    apt_updated=true
  fi
  as_root env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends "$@" >/dev/null
}

install_base_tools() {
  local packages=()
  command -v curl >/dev/null || packages+=(curl)
  command -v git >/dev/null || packages+=(git)
  command -v unzip >/dev/null || packages+=(unzip)
  command -v xz >/dev/null || packages+=(xz-utils)
  [ -e /etc/ssl/certs/ca-certificates.crt ] || packages+=(ca-certificates)
  [ ${#packages[@]} -eq 0 ] || apt_install "${packages[@]}"
}

missing_php_extensions() {
  php -r '
    $required = ["bcmath", "curl", "dom", "exif", "fileinfo", "gd", "intl", "mbstring", "pdo_mysql", "simplexml", "xml", "zip"];
    echo implode(" ", array_filter($required, fn ($name) => ! extension_loaded($name)));
  '
}

install_php() {
  if ! command -v php >/dev/null; then
    apt_install php-cli
  fi
  php -r "exit(PHP_VERSION_ID >= ${MIN_PHP_VERSION_ID} ? 0 : 1);" ||
    die "PHP 8.3 以上が必要です（現在: $(php -r 'echo PHP_VERSION;')）。Ubuntu 24.04 以降を使ってください。"

  if [ -n "$(missing_php_extensions)" ]; then
    local php_version
    php_version=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
    apt_install "php${php_version}-"{bcmath,curl,gd,intl,mbstring,mysql,xml,zip}
  fi
  [ -z "$(missing_php_extensions)" ] || die "PHP の拡張が足りません: $(missing_php_extensions)"

  if ! command -v composer >/dev/null; then
    apt_install composer
  fi
}

node_is_supported() {
  command -v node >/dev/null && command -v npm >/dev/null && node -e '
    const [major, minor] = process.versions.node.split(".").map(Number);
    process.exit(major >= 24 || (major === 22 && minor >= 22) ? 0 : 1);
  '
}

install_node() {
  if [ -x "$NODE_PREFIX/bin/node" ]; then
    PATH="$NODE_PREFIX/bin:$PATH"
  fi
  if node_is_supported; then
    return
  fi

  local arch archive work_dir
  case "$(uname -m)" in
    x86_64) arch=x64 ;;
    aarch64 | arm64) arch=arm64 ;;
    *) die "Node.js の配布物が無い CPU です: $(uname -m)" ;;
  esac
  archive="node-v${NODE_VERSION}-linux-${arch}.tar.xz"
  work_dir=$(mktemp -d)
  curl -fsSL --retry 3 -o "$work_dir/$archive" "https://nodejs.org/dist/v${NODE_VERSION}/$archive"
  curl -fsSL --retry 3 -o "$work_dir/SHASUMS256.txt" "https://nodejs.org/dist/v${NODE_VERSION}/SHASUMS256.txt"
  (cd "$work_dir" && grep " $archive\$" SHASUMS256.txt | sha256sum -c - >/dev/null) || die 'Node.js のチェックサムが合いません。'
  as_root mkdir -p "$NODE_PREFIX"
  as_root tar -xJf "$work_dir/$archive" -C "$NODE_PREFIX" --strip-components=1
  rm -rf "$work_dir"
  PATH="$NODE_PREFIX/bin:$PATH"
}

# --- .env -------------------------------------------------------------------

set_env() {
  local key=$1 value=$2
  if grep -q "^${key}=" .env; then
    sed -i "s|^${key}=.*|${key}=${value}|" .env
  else
    printf '%s=%s\n' "$key" "$value" >>.env
  fi
}

get_env() {
  sed -n "s/^$1=//p" .env | tail -n 1 | tr -d "\"'\r"
}

create_env() {
  if [ -e .env ]; then
    echo '.env は既にあるため変更しません。'
    return
  fi
  cp .env.example .env
  printf '\n# scripts/setup-cloud.sh が追加\n' >>.env
  set_env APP_ENV local
  set_env APP_URL "http://127.0.0.1:${APP_PORT:-8000}"
  set_env DB_HOST 127.0.0.1
  set_env CACHE_DRIVER database
  set_env MAIL_MAILER log
  # 画面下端の帯がアプリの表示に重なり、スクリーンショットと操作の邪魔になるため
  set_env DEBUGBAR_ENABLED false
  # http で起動するため。既定の true だと curl などがログイン状態を保てない
  set_env SESSION_SECURE_COOKIE false
}

# 既存の .env が本番や共有 DB を指しているときに、migrate とシードを走らせない
assert_local_env() {
  [ -f .env ] || die '.env がありません。先に bash scripts/setup-cloud.sh を実行してください。'
  [ "$(get_env APP_ENV)" = local ] || die '.env の APP_ENV が local ではありません。'
  [ "$(get_env DB_HOST)" = 127.0.0.1 ] || die '.env の DB_HOST が 127.0.0.1 ではありません。'
}

# --- MySQL ------------------------------------------------------------------

db_query() {
  MYSQL_PWD=$(get_env DB_PASSWORD) mysql --protocol=tcp -h 127.0.0.1 -P "$(get_env DB_PORT)" -u "$(get_env DB_USERNAME)" -N -B -e "$1"
}

install_mysql() {
  if ! command -v mysqld >/dev/null && ! db_query 'select 1' >/dev/null 2>&1; then
    apt_install mysql-server-8.0
  elif ! command -v mysql >/dev/null; then
    apt_install mysql-client-8.0
  fi
}

start_mysql() {
  if db_query 'select 1' >/dev/null 2>&1; then
    return
  fi

  if ! as_root mysqladmin ping >/dev/null 2>&1; then
    as_root install -d -o mysql -g mysql /var/run/mysqld
    as_root bash -c 'nohup setsid mysqld --user=mysql >/var/log/mysql/setup-cloud.log 2>&1 </dev/null &'
    for _ in $(seq 1 60); do
      as_root mysqladmin ping >/dev/null 2>&1 && break
      sleep 1
    done
  fi

  # apt の MySQL の root はソケット認証。アプリは TCP で繋ぐため、.env のパスワードを設定する
  if ! db_query 'select 1' >/dev/null 2>&1; then
    [ "$(get_env DB_USERNAME)" = root ] || die 'MySQL に接続できません。.env の DB_USERNAME と DB_PASSWORD を確認してください。'
    as_root mysql -e "ALTER USER 'root'@'localhost' IDENTIFIED WITH caching_sha2_password BY '$(get_env DB_PASSWORD)';" ||
      die 'MySQL の root のパスワードを設定できません。/var/log/mysql を確認してください。'
  fi
  db_query 'select 1' >/dev/null || die 'MySQL に接続できません。.env の DB_* を確認してください。'
}

create_databases() {
  local name
  for name in "$(get_env DB_DATABASE)" "$(get_env TEST_DB_DATABASE)"; do
    [ -z "$name" ] || db_query "CREATE DATABASE IF NOT EXISTS \`$name\`;"
  done
}

# --- アプリ -----------------------------------------------------------------

# Composer が配布物を保存するキャッシュのパス、git の URL、コミットを 1 行ずつ出す
list_github_packages() {
  php -r '
    $lock = json_decode((string) file_get_contents("composer.lock"), true);
    foreach (array_merge($lock["packages"], $lock["packages-dev"]) as $package) {
      $dist = $package["dist"];
      if (preg_match("#^https://api\.github\.com/repos/([^/]+/[^/]+)/zipball/#", $dist["url"], $matches)) {
        echo $package["name"], "/", sha1($dist["url"]), ".zip\t",
          "https://github.com/", $matches[1], ".git\t", $dist["reference"], "\t", $dist["url"], "\n";
      }
    }
  '
}

cache_github_package() {
  local archive=$1 repository=$2 commit=$3 work_dir
  [ ! -s "$archive" ] || return 0
  work_dir=$(mktemp -d)
  if git init -q --bare "$work_dir" &&
    git -C "$work_dir" fetch -q --depth 1 "$repository" "$commit" &&
    git -C "$work_dir" archive --format=zip --prefix=package/ -o package.zip FETCH_HEAD; then
    mkdir -p "$(dirname "$archive")"
    mv "$work_dir/package.zip" "$archive"
  else
    echo "取得できませんでした（composer install に任せます）: $repository" >&2
  fi
  rm -rf "$work_dir"
}

# クラウドセッションは、セッションに無いリポジトリの配布物（api.github.com の zipball）を拒否するが、
# 公開リポジトリの git の読み取りは許可している。Composer に任せると全履歴の clone で 10 分以上かかり、
# git の情報を持たない phpstan/phpstan で失敗するため、必要なコミットだけを取ってキャッシュに置く
prefetch_packages_if_dist_is_refused() {
  local packages cache_dir
  packages=$(list_github_packages)
  # 必ず入れるパッケージの 1 つで、配布物が取れるかを確かめる
  if curl -fsSL -o /dev/null --max-time 60 "$(awk -F '\t' '$1 ~ /^psr\/log\// { print $4 }' <<<"$packages")" 2>/dev/null; then
    return
  fi
  echo '配布物を取得できないため、git で取得します。'
  cache_dir=$(composer config --global cache-files-dir 2>/dev/null)
  export -f cache_github_package
  awk -F '\t' -v dir="$cache_dir" '{ print dir "/" $1, $2, $3 }' <<<"$packages" |
    xargs -P 6 -L 1 bash -c 'cache_github_package "$@"' _
}

install_composer_packages() {
  local options=(--no-interaction --no-progress --prefer-dist)
  # CI と同じ回避。理由は .github/workflows/main.yml の phpunit ジョブを参照
  if php -r 'exit(PHP_VERSION_ID >= 80600 ? 0 : 1);'; then
    options+=(--ignore-platform-req=ext-zip)
  fi
  export COMPOSER_ALLOW_SUPERUSER=1
  if ! composer install "${options[@]}" --dry-run 2>&1 | grep -q 'Nothing to install'; then
    prefetch_packages_if_dist_is_refused
  fi
  composer install "${options[@]}"
}

install_npm_packages() {
  local stamp=node_modules/.setup-cloud-lock
  if [ -f "$stamp" ] && sha256sum --status -c "$stamp"; then
    echo 'package-lock.json に変更が無いため npm ci を飛ばします。'
    return
  fi
  # docs-lint は git+ssh で固定されている。SSH 鍵の無いコンテナでも取れるよう https に読み替える
  GIT_CONFIG_COUNT=2 \
    GIT_CONFIG_KEY_0=url.https://github.com/.insteadOf GIT_CONFIG_VALUE_0=ssh://git@github.com/ \
    GIT_CONFIG_KEY_1=url.https://github.com/.insteadOf GIT_CONFIG_VALUE_1=git@github.com: \
    npm ci --no-audit --no-fund
  sha256sum package-lock.json >"$stamp"
}

seed_database() {
  if [ "$(db_query "SELECT EXISTS (SELECT 1 FROM \`$(get_env DB_DATABASE)\`.users);")" = 1 ]; then
    echo 'ユーザーが登録済みのため、シードを飛ばします。'
    return
  fi
  php artisan db:seed --class=VerificationSeeder --no-interaction
}

setup() {
  log 'PHP・Node.js・MySQL'
  install_base_tools
  install_php
  install_node
  create_env
  assert_local_env
  install_mysql
  start_mysql
  create_databases
  echo "PHP $(php -r 'echo PHP_VERSION;') / Node.js $(node -v) / MySQL $(db_query 'select version()')"

  log 'composer install'
  install_composer_packages
  [ -n "$(get_env APP_KEY)" ] || php artisan key:generate --no-interaction

  log 'npm ci'
  install_npm_packages

  log 'データベース'
  php artisan migrate --no-interaction
  [ -L public/storage ] || php artisan storage:link --no-interaction
  seed_database

  log 'npm run build'
  npm run build

  log '完了'
  echo '起動: bash scripts/setup-cloud.sh serve'
  echo "URL:  $(get_env APP_URL)"
}

serve() {
  assert_local_env
  start_mysql

  local port ini_dir
  port=$(get_env APP_URL | sed -nE 's|^https?://[^/:]+:([0-9]+).*|\1|p')

  # PHP の既定（2MB）のままだとアドオンの ZIP をアップロードできない
  ini_dir=$(mktemp -d)
  printf 'upload_max_filesize = 100M\npost_max_size = 100M\n' >"$ini_dir/upload.ini"

  # --no-reload を付けないと PHP_CLI_SERVER_WORKERS が無視され、同時に 1 リクエストしか捌けない
  PHP_INI_SCAN_DIR=":$ini_dir" PHP_CLI_SERVER_WORKERS=4 \
    exec php artisan serve --host=127.0.0.1 --port="${port:-80}" --no-reload
}

case "${1:-setup}" in
  setup) setup ;;
  serve) serve ;;
  *) die "使い方: bash scripts/setup-cloud.sh [setup|serve]" ;;
esac

#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-only
# Run in a disposable official MediaWiki image with the unpacked release mounted at /package.
set -eu

cp -R /package/DiscordLogin extensions/
ext=extensions/DiscordLogin
find "$ext" -name '*.php' -print0 | xargs -0 -n1 php -l
php -r 'foreach (array_slice($argv, 1) as $file) {
    json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
}' "$ext/extension.json" "$ext"/i18n/*.json

mkdir /tmp/wiki-db
php maintenance/run.php install --dbtype sqlite --dbname my_wiki --dbpath /tmp/wiki-db \
    --server http://127.0.0.1:8080 --scriptpath "" --pass "$(openssl rand -hex 24)" \
    "Wiki$(openssl rand -hex 6)" "Admin$(openssl rand -hex 6)"
echo "wfLoadExtension( 'DiscordLogin' );" >> LocalSettings.php
php maintenance/run.php update --quick
php maintenance/run.php update --quick
php -r '$db = new SQLite3("/tmp/wiki-db/my_wiki.sqlite", SQLITE3_OPEN_READONLY);
if (!$db->query("SELECT dl_verified_at FROM discordlogin_link LIMIT 1")) exit(1);'

php -S 127.0.0.1:8080 >/tmp/wiki-server.log 2>&1 &
server=$!
trap 'kill "$server"' EXIT
curl -fsS --retry 5 --retry-connrefused --retry-delay 1 \
    'http://127.0.0.1:8080/index.php?title=Special:UserLogin' -o /tmp/login.html
grep -q 'class="discordlogin-button"[^>]*>Log in with Discord</a>' /tmp/login.html
grep -q 'name="wpPassword"' /tmp/login.html
grep -q 'id="pt-createaccount' /tmp/login.html

cp -R /checks "$ext/tests"
php "$ext/tests/DiscordClientTest.php"

#!/usr/bin/env bash
# Tests in a temporary WordPress: bash tests/wordpress.sh (needs Docker). Everything is removed afterwards.
set -euo pipefail
cd "$(dirname "$0")/.."

id="shortsmith-test-$$"
cleanup() {
	docker rm -fv "$id-wp" "$id-db" >/dev/null 2>&1 || true
	docker network rm "$id" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker network create "$id" >/dev/null
docker run -d --name "$id-db" --network "$id" -e MARIADB_ROOT_PASSWORD=x -e MARIADB_DATABASE=wp mariadb:11 >/dev/null
docker run -d --name "$id-wp" --network "$id" -e WORDPRESS_DB_HOST="$id-db" -e WORDPRESS_DB_USER=root -e WORDPRESS_DB_PASSWORD=x -e WORDPRESS_DB_NAME=wp \
	-e WORDPRESS_AUTH_KEY=old -e WORDPRESS_AUTH_SALT=old wordpress:php8.3-apache >/dev/null

ready=
for _ in $(seq 60); do
	if docker exec "$id-db" mariadb -uroot -px wp -e 'SELECT 1' >/dev/null 2>&1 && docker exec "$id-wp" test -f /var/www/html/wp-config.php; then
		ready=1
		break
	fi
	sleep 2
done
[ -n "$ready" ] || { echo 'WordPress did not start.'; docker logs "$id-wp"; exit 1; }

plugin=/var/www/html/wp-content/plugins/shortsmith
docker exec "$id-wp" mkdir -p "$plugin"
for path in assets includes migrations shortsmith.php uninstall.php CHANGELOG.md; do
	docker cp "$path" "$id-wp:$plugin/" >/dev/null
done
docker cp tests/wordpress.php "$id-wp:/tmp/wordpress.php" >/dev/null

# Every step is its own PHP process, like separate requests.
for step in install activate legacy migrated; do
	docker exec "$id-wp" php /tmp/wordpress.php "$step"
done
for step in new-salt uploads unseen rate-limit language-retry ajax-wait hreflang keywords auto-links indexnow network dry-run-fails temperature edits edited-faq reuse search-console cleanup lock full-slots emails migration-lock list-failed tracker; do
	docker exec -e WORDPRESS_AUTH_KEY=new -e WORDPRESS_AUTH_SALT=new "$id-wp" php /tmp/wordpress.php "$step"
done
for step in fatal-job fatal-memory; do
	docker exec "$id-wp" php /tmp/wordpress.php "$step" >/dev/null 2>&1 || true # PHP dies here on purpose.
	docker exec "$id-wp" php /tmp/wordpress.php "$step-check"
done
docker exec "$id-wp" php /tmp/wordpress.php deactivate
echo 'WordPress tests passed.'

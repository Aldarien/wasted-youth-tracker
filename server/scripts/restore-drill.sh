#!/usr/bin/env bash
# Restore drill against a disposable MySQL container on a private network.
# Never touches any existing database. Run from the repository root. See docs/operations.md.
set -e
S=$$
NET=wytdrill-net-$S; DB=wytdrill-db-$S; CL=wytdrill-cli-$S
trap 'docker rm -f $DB >/dev/null 2>&1; docker network rm $NET >/dev/null 2>&1' EXIT
export MSYS_NO_PATHCONV=1
SRC="$(pwd -W)/server"
docker network create $NET >/dev/null
docker run -d --name $DB --network $NET -e MYSQL_ROOT_PASSWORD=drillpw -e MYSQL_DATABASE=wyt_drill mysql:8.0 >/dev/null
for i in $(seq 1 60); do docker exec $DB mysql -uroot -pdrillpw -h127.0.0.1 -e 'select 1' >/dev/null 2>&1 && break; sleep 2; done
run() { docker run --rm --network $NET -v "$SRC:/app" -v wytdrill-bk-$S:/bk -e DB_HOST=$DB -e DB_NAME=wyt_drill -e DB_USER=root -e DB_PASS=drillpw -w /app mysql:8.0 bash -c "$1"; }
run 'MYSQL_PWD=$DB_PASS mysql -h$DB_HOST -uroot -e "CREATE TABLE devices(id INT PRIMARY KEY, name VARCHAR(50)); CREATE TABLE activity(id INT AUTO_INCREMENT PRIMARY KEY, device_id INT, note TEXT); INSERT INTO devices VALUES (1,\"pc-a\"),(2,\"pc-b\"); INSERT INTO activity(device_id,note) VALUES (1,\"x\"),(1,\"y\"),(2,\"z\");" wyt_drill'
count='MYSQL_PWD=$DB_PASS mysql -h$DB_HOST -uroot -N -e "SELECT (SELECT COUNT(*) FROM devices),(SELECT COUNT(*) FROM activity)" wyt_drill'
echo "before:"; run "$count"
run 'bash bin/backup.sh /bk'
echo "dropping tables"; run 'MYSQL_PWD=$DB_PASS mysql -h$DB_HOST -uroot -e "DROP TABLE devices, activity" wyt_drill'
run "$count" || echo "(tables gone, as expected)"
run 'bash bin/restore.sh /bk/$(ls /bk | head -n1) --yes'
echo "after:"; run "$count"
docker volume rm wytdrill-bk-$S >/dev/null

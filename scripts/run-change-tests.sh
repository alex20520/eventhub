#!/usr/bin/env bash
# Приёмка изменения extend-bitrix-event-content на изолированном стенде.
# Проект eventhub-ecr-test: своя сеть и свои тома, порты на хост не публикуются —
# работающий стенд eventhub-doubles не затрагивается. Коммитов и слияний нет.
set -uo pipefail
cd "$(dirname "$0")/.." || exit

project=${EVENTHUB_TEST_PROJECT:-eventhub-ecr-test}
export EVENTHUB_TEST_NETWORK=${EVENTHUB_TEST_NETWORK:-$project}
export EVENTHUB_INGRESS_SECRET="${EVENTHUB_INGRESS_SECRET:-$(openssl rand -hex 32)}"

# Полный лог прогона по однозначному пути. Секретов в выводе нет: значения
# паролей и токенов в команды не печатаются, а ошибки синка санируются.
LOG_DIR="$(pwd)/var/acceptance"
mkdir -p "$LOG_DIR"
LOG="$LOG_DIR/$project.log"
: > "$LOG"
exec > >(tee -a "$LOG") 2>&1
echo "Лог прогона: $LOG"

COMPOSE=(docker compose -p "$project" -f docker-compose.test.yml)

cleanup() {
    local status=$? cleanup_status
    trap - EXIT
    # При вложенном запуске стенд нужен внешнему сценарию; он отвечает за down.
    if [[ ${EVENTHUB_TEST_EXTERNAL_CLEANUP:-0} != 1 ]]; then
        if "${COMPOSE[@]}" --profile '*' down --remove-orphans; then
            :
        else
            cleanup_status=$?
            printf 'FAIL: cleanup of %s (exit %s)\n' "$project" "$cleanup_status" >&2
            if (( status == 0 )); then
                status=$cleanup_status
            fi
        fi
    fi
    exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

PASS=0
FAIL=0

check() { # $1 = имя проверки, $2 = код возврата (0 успех)
    if [ "$2" -eq 0 ]; then
        echo "PASS: $1"
        PASS=$((PASS + 1))
    else
        echo "FAIL: $1"
        FAIL=$((FAIL + 1))
    fi
}

step() {
    echo
    echo "== $1 =="
}

step 'Запуск изолированного стенда'
if "${COMPOSE[@]}" up -d --wait; then
    check 'стенд поднялся (postgres, bitrix-db, bitrix, api)' 0
else
    status=$?
    check 'стенд поднялся (postgres, bitrix-db, bitrix, api)' "$status"
    exit "$status"
fi

step 'Подготовка ядра Битрикса'
if ! "${COMPOSE[@]}" exec -T bitrix test -f /var/www/html/bitrix/modules/main/install/wizard/wizard.php; then
    # Reuse the same pinned archive as the programme acceptance when available.
    if [[ -f .cache/bitrix-standard.tar.gz ]]; then
        "${COMPOSE[@]}" cp .cache/bitrix-standard.tar.gz bitrix:/tmp/eventhub-bitrix-standard.tar.gz || exit
    fi
    if ! "${COMPOSE[@]}" exec -T bitrix sh /opt/eventhub/prepare.sh; then
        echo 'Не удалось подготовить дистрибутив Битрикса на тестовом стенде' >&2
        exit 1
    fi
fi
check 'ядро Битрикса на месте' "$("${COMPOSE[@]}" exec -T bitrix test -f /var/www/html/bitrix/modules/main/install/wizard/wizard.php; echo $?)"

USER_COUNT=$("${COMPOSE[@]}" exec -T bitrix-db mysql -ubitrix -pbitrix_local bitrix -N -e 'SELECT COUNT(*) FROM b_user' 2>/dev/null || echo 0)
if [ "${USER_COUNT:-0}" -eq 0 ]; then
    echo 'Свежая база: устанавливаю Битрикс через install.php...'
    "${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/install.php
fi
check 'Битрикс установлен (есть администратор в b_user)' "$([ "$("${COMPOSE[@]}" exec -T bitrix-db mysql -ubitrix -pbitrix_local bitrix -N -e 'SELECT COUNT(*) FROM b_user' 2>/dev/null || echo 0)" -gt 0 ]; echo $?)"

step 'Миграции и seed Битрикса'
bx_sql() {
    "${COMPOSE[@]}" exec -T bitrix-db mysql -ubitrix -pbitrix_local bitrix -N -e "$1" 2>/dev/null
}
# Ожидаемый набор версий из имён файлов (без расширения), отсортирован
EXPECTED_MIGRATIONS=$(ls bitrix/local/migrations/Version*.php 2>/dev/null | xargs -n1 basename | sed 's/\.php$//' | sort)
MIGRATE_OUT=$("${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/migrate.php up 2>&1)
MIGRATE_RC=$?
echo "$MIGRATE_OUT" | tail -3
JOURNAL_MIGRATIONS=$(bx_sql 'SELECT VERSION FROM b_eventhub_migration ORDER BY VERSION')
[ "$MIGRATE_RC" -eq 0 ] && [ "$EXPECTED_MIGRATIONS" = "$JOURNAL_MIGRATIONS" ]
CHECK_RC=$?
check "миграции Битрикса применены ($(echo "$EXPECTED_MIGRATIONS" | wc -l)/$(echo "$EXPECTED_MIGRATIONS" | wc -l))" "$CHECK_RC"
"${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/migrate.php up >/dev/null 2>&1
MIGRATE_RC2=$?
JOURNAL_MIGRATIONS_2=$(bx_sql 'SELECT VERSION FROM b_eventhub_migration ORDER BY VERSION')
[ "$MIGRATE_RC2" -eq 0 ] && [ "$EXPECTED_MIGRATIONS" = "$JOURNAL_MIGRATIONS_2" ]
CHECK_RC=$?
check "повтор миграций идемпотентен (набор $(echo "$EXPECTED_MIGRATIONS" | wc -l) версий неизменён)" "$CHECK_RC"
SEED_OUT=$("${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/seed.php 2>&1)
SEED_RC=$?
echo "$SEED_OUT" | tail -2
check 'seed Битрикса завершился без ошибок' "$SEED_RC"
check 'seed Битрикса выполнен (7 объектов)' "$([ "$(bx_sql 'SELECT COUNT(*) FROM b_iblock_element')" -ge 7 ]; echo $?)"

step 'Обработчики уведомлений: успешные и отклонённые сохранения'
for script in bitrix/scripts/acceptance/*notification*check.php; do
    "${COMPOSE[@]}" exec -T bitrix php "/opt/eventhub/acceptance/$(basename "$script")"
    check "$(basename "$script")" $?
done

step 'Защищённый экспорт: структура и стабильность версий'
"${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/acceptance/export-check.php initial
check 'экспорт без секрета отклонён, структура снимков корректна' $?
"${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/acceptance/export-check.php stable
check 'повторный экспорт байт-в-байт стабилен' $?

step 'Сценарий AC-F08-RELATED-CONTENT-01: общий объект и редакторская правка'
RELATED_OUT=$("${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/acceptance/related-content-check.php 2>&1)
RELATED_RC=$?
echo "$RELATED_OUT" | tail -5
check 'правки общего спикера/площадки ревизуют только связанные события без потери свойств' "$RELATED_RC"

step 'Повтор seed сохраняет редакторские правки'
# Снапшот после правок: повторный seed должен сохранить ровно это состояние.
"${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/acceptance/export-check.php initial
check 'снимок перед повторным seed корректен' $?
"${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/seed.php
check 'повторный seed завершился успешно' $?
"${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/acceptance/export-check.php compare
check 'повторный seed не дублирует объекты и сохраняет правки' $?

step 'Миграции Symfony'
cp -n backend/.env.example backend/.env
"${COMPOSE[@]}" run --rm --no-deps api sh -c 'test -d vendor || composer install --no-interaction' >/dev/null
check 'зависимости backend установлены' $?
"${COMPOSE[@]}" exec -T api php bin/console cache:clear >/dev/null
"${COMPOSE[@]}" exec -T api php bin/console doctrine:migrations:migrate --no-interaction
check 'миграции PostgreSQL применены (включая реляционную проекцию)' $?
"${COMPOSE[@]}" exec -T api php bin/console doctrine:schema:validate
check 'doctrine:schema:validate согласован с маппингом' $?

step 'Импорт в Symfony'
SYNC1=$("${COMPOSE[@]}" exec -T api php bin/console app:events:sync)
echo "$SYNC1"
case "$SYNC1" in
    *"Imported events: 3 (applied: 3, stale: 0, invalid: 0)"*) check 'первый импорт применил три события' 0 ;;
    *) check 'первый импорт применил три события' 1 ;;
esac
SYNC2=$("${COMPOSE[@]}" exec -T api php bin/console app:events:sync)
echo "$SYNC2"
case "$SYNC2" in
    *"Imported events: 3 (applied: 0, stale: 3, invalid: 0)"*) check 'повторный импорт без дублей (все версии stale)' 0 ;;
    *) check 'повторный импорт без дублей (все версии stale)' 1 ;;
esac

api_get() {
    "${COMPOSE[@]}" exec -T api php -r 'echo file_get_contents("http://127.0.0.1:8000/".$argv[1], false, stream_context_create(["http"=>["ignore_errors"=>true]])) ?: "";' "$1"
}
pg_query() {
    # DATABASE_URL is a URL for Doctrine; PDO needs a classic DSN.
    "${COMPOSE[@]}" exec -T api php -r 'echo (string) (new PDO("pgsql:host=postgres;port=5432;dbname=eventhub", "eventhub", "ecr_test_local"))->query($argv[1])->fetchColumn();' "$1"
}

step 'Права организатора: доступ к веб-админке без группы администраторов'
# Гейт админки — файловая задача R на /bitrix/admin (fm_view_file), которую
# Version20261121000400 выдаёт группе организаторов; сама правка остаётся за
# правами W на инфоблоках. Группа 1 не используется.
PERM_OUT=$("${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/acceptance/ui-admin-check.php access 2>&1)
echo "$PERM_OUT" | tail -5
check 'организатор не входит в группу администраторов (факт из БД)' \
    "$(echo "$PERM_OUT" | grep -q 'admin_group=absent'; echo $?)"
check 'организатор открывает панель и штатную форму правки' \
    "$(echo "$PERM_OUT" | grep -q 'UI-ACCESS-ORGANIZER OK'; echo $?)"
check 'доступ ограничен группой организаторов (посторонний отклонён)' \
    "$(echo "$PERM_OUT" | grep -q 'UI-ACCESS-SCOPE OK'; echo $?)"
check 'отзыв файловой задачи R приводит к отказу (отрицательный контроль)' \
    "$(echo "$PERM_OUT" | grep -q 'UI-ACCESS-NEGATIVE OK'; echo $?)"
check 'управление пользователями недоступно организатору' \
    "$(echo "$PERM_OUT" | grep -q 'UI-ACCESS-USER-MANAGEMENT OK'; echo $?)"
ADMIN_GROUP_ROWS=$(bx_sql "SELECT COUNT(*) FROM b_user_group ug JOIN b_user u ON u.ID = ug.USER_ID WHERE u.LOGIN = 'organizer' AND ug.GROUP_ID = 1")
echo "organizer_group1_rows=${ADMIN_GROUP_ROWS}"
[ "${ADMIN_GROUP_ROWS:-1}" -eq 0 ]
check 'в b_user_group нет строки organizer + группа 1' $?
ACCESS_FILE=$("${COMPOSE[@]}" exec -T bitrix cat /var/www/html/bitrix/.access.php)
echo "$ACCESS_FILE" | grep -Eq '\$PERM\["admin"\]\["[0-9]+"\]="R"'
check 'в .access.php есть файловая задача R для группы организаторов' $?

step 'Сценарий организатора: веб-админка, два отдельных сохранения'
# CLI-вызов CIBlockElement::Update не подтверждает доступ к UI, поэтому оба
# действия выполняются через стандартные формы панели под учёткой организатора.
UI_LOGIN=$("${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/acceptance/ui-admin-check.php login 2>&1)
echo "$UI_LOGIN" | tail -2
check 'организатор вошёл в веб-админку по форме под своей учёткой' "$(echo "$UI_LOGIN" | grep -q 'UI-LOGIN OK'; echo $?)"
DEMO_ID=$(bx_sql "SELECT e.ID FROM b_iblock_element e JOIN b_iblock b ON b.ID = e.IBLOCK_ID WHERE b.XML_ID = 'eventhub-events' AND e.XML_ID = 'eventhub-demo'")
[[ "$DEMO_ID" =~ ^[1-9][0-9]*$ ]] || exit 1
UI_CAP=$("${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/acceptance/ui-admin-check.php save-capacity 57 2>&1)
echo "$UI_CAP" | tail -2
check 'вместимость изменена отдельным сохранением (форма → экспорт)' "$(echo "$UI_CAP" | grep -q 'UI-SAVE-CAPACITY OK'; echo $?)"
CAP_EXPORT=$(echo "$UI_CAP" | grep -o 'capacity=57' || true)
SYNC_A=$("${COMPOSE[@]}" exec -T api php bin/console app:events:sync)
echo "$SYNC_A"
case "$SYNC_A" in
    *"Imported events: 3 (applied: 1, stale: 2, invalid: 0)"*) check 'инкрементальный импорт подхватил только правку вместимости' 0 ;;
    *) check 'инкрементальный импорт подхватил только правку вместимости' 1 ;;
esac
CAP_PG=$(pg_query "SELECT capacity FROM event_content WHERE source_id = '${DEMO_ID}'")
PUB_PG=$(pg_query "SELECT CASE WHEN published = true THEN 1 ELSE 0 END FROM event_content WHERE source_id = '${DEMO_ID}'")
echo "export_capacity=${CAP_EXPORT} pg_capacity=${CAP_PG} pg_published=${PUB_PG}"
[ "$CAP_PG" = '57' ] && [ "$PUB_PG" = '1' ] && [ -n "$CAP_EXPORT" ]
check 'сохранение вместимости отражено в экспорте и в PostgreSQL' $?
UI_UNPUB=$("${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/acceptance/ui-admin-check.php unpublish 2>&1)
echo "$UI_UNPUB" | tail -2
check 'снятие публикации отдельным сохранением (форма → экспорт)' "$(echo "$UI_UNPUB" | grep -q 'UI-UNPUBLISH OK'; echo $?)"
SYNC_B=$("${COMPOSE[@]}" exec -T api php bin/console app:events:sync)
echo "$SYNC_B"
case "$SYNC_B" in
    *"Imported events: 3 (applied: 1, stale: 2, invalid: 0)"*) check 'инкрементальный импорт подхватил только снятие публикации' 0 ;;
    *) check 'инкрементальный импорт подхватил только снятие публикации' 1 ;;
esac
PUB_PG=$(pg_query "SELECT CASE WHEN published = false THEN 1 ELSE 0 END FROM event_content WHERE source_id = '${DEMO_ID}'")
CAP_PG=$(pg_query "SELECT capacity FROM event_content WHERE source_id = '${DEMO_ID}'")
echo "pg_published_flag=${PUB_PG} pg_capacity=${CAP_PG}"
[ "$PUB_PG" = '1' ] && [ "$CAP_PG" = '57' ]
check 'снятие публикации отражено в PostgreSQL при сохранённой вместимости' $?

step 'Проекция назначения организатора в Identity'
ORG_USER_ID=$("${COMPOSE[@]}" exec -T bitrix php -r 'require "/opt/eventhub/bootstrap.php"; $row = \Bitrix\Main\Application::getConnection()->query("SELECT ID FROM b_user WHERE LOGIN = '\''organizer'\''")->fetch(); echo (int) ($row["ID"] ?? 0);')
ASSIGNED_ORG=$(pg_query "SELECT organizer_source_id FROM organizer_assignment WHERE event_id = '${DEMO_ID}'")
echo "demo=${DEMO_ID} bitrix_organizer=${ORG_USER_ID} projected=${ASSIGNED_ORG}"
[ -n "$DEMO_ID" ] && [ "$ASSIGNED_ORG" = "$ORG_USER_ID" ] && [ -n "$ASSIGNED_ORG" ]
check 'назначение организатора сохранено в organizer_assignment со стабильным ID из CMS' $?
CAPACITY=$(pg_query "SELECT capacity FROM event_content WHERE source_id = '${DEMO_ID}'")
# PDO returns PG booleans as PHP bools, so compare in SQL and emit an int.
UNPUBLISHED=$(pg_query "SELECT CASE WHEN published = false THEN 1 ELSE 0 END FROM event_content WHERE source_id = '${DEMO_ID}'")
echo "capacity=${CAPACITY} unpublished_flag=${UNPUBLISHED}"
[ "$CAPACITY" = "57" ] && [ "$UNPUBLISHED" = "1" ]
check 'правки организатора (вместимость 57, снятие публикации) дошли до проекции' $?

step 'Публичное API Symfony'
DEMO_RESPONSE=$(api_get "api/v1/ru/events/${DEMO_ID}")
[ "$DEMO_RESPONSE" = '{"error":"event_not_found"}' ]
check 'гостю недоступны детали снятого события' $?

step 'Сбой источника: сохранённые события не считаются снятыми'
UNAVAILABLE=$("${COMPOSE[@]}" run --rm --no-deps -e BITRIX_API_URL=http://bitrix/local/api/missing.php api php bin/console app:events:sync 2>&1)
RC=$?
echo "$UNAVAILABLE" | tail -1
[ "$RC" -ne 0 ] && echo "$UNAVAILABLE" | grep -q 'Previous content preserved' && [ "$(pg_query "SELECT capacity FROM event_content WHERE source_id = '${DEMO_ID}'")" = "57" ]
check 'команда завершается с ошибкой без потери сохранённого контента' $?

step 'PHPUnit (полный набор backend)'
"${COMPOSE[@]}" exec -T api php bin/phpunit
check 'PHPUnit пройден' $?

step 'Восстановление тестовых данных'
# Сценарий организатора вернул демо-событие в состояние seed: вместимость 100
# и публикация, отдельным сохранением через веб-админку.
UI_RESTORE=$("${COMPOSE[@]}" exec -T bitrix php /opt/eventhub/acceptance/ui-admin-check.php restore 2>&1)
echo "$UI_RESTORE" | tail -2
check 'демо-событие возвращено в состояние seed (вместимость 100, публикация)' "$(echo "$UI_RESTORE" | grep -q 'UI-RESTORE OK'; echo $?)"
SYNC_C=$("${COMPOSE[@]}" exec -T api php bin/console app:events:sync)
echo "$SYNC_C"
case "$SYNC_C" in
    *"Imported events: 3 (applied: 1, stale: 2, invalid: 0)"*) check 'проекция Symfony возвращена в состояние seed' 0 ;;
    *) check 'проекция Symfony возвращена в состояние seed' 1 ;;
esac
RESTORED_CAP=$(pg_query "SELECT capacity FROM event_content WHERE source_id = '${DEMO_ID}'")
RESTORED_PUB=$(pg_query "SELECT CASE WHEN published = true THEN 1 ELSE 0 END FROM event_content WHERE source_id = '${DEMO_ID}'")
echo "capacity=${RESTORED_CAP} published_flag=${RESTORED_PUB}"
[ "$RESTORED_CAP" = "100" ] && [ "$RESTORED_PUB" = "1" ]
check 'в проекции восстановлены вместимость 100 и публикация' $?

echo
echo "Итог: PASS=${PASS} FAIL=${FAIL}"
echo "Лог: $LOG"
[ "$FAIL" -eq 0 ]

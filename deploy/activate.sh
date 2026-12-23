#!/usr/bin/env bash
# Активация релиза на сервере. Запускается из CI по ssh под www-root:
#
#   ssh "$REMOTE" "APP=... SHA=... bash -s" < deploy/activate.sh
#
# Код релиза к этому моменту уже лежит в $APP/releases/$SHA. Скрипт подключает
# к нему изменяемые данные из shared, снимает дамп базы, атомарно переключает
# симлинк current, сбрасывает OPcache и убирает устаревшие релизы.
set -euo pipefail

: "${APP:?}" "${SHA:?}"
KEEP_RELEASES="${KEEP_RELEASES:-5}"
KEEP_DUMPS="${KEEP_DUMPS:-20}"

REL="$APP/releases/$SHA"
SHARED="$APP/shared"

say() { echo "==> $*"; }

# Версию сайта показывает движок и по ней же отказывается ставить чужие
# обновления. Она живёт в настройках, то есть в shared, — значит выкат
# обязан её обновить сам, иначе сайт годами показывает версию установки.
set_version() {
    local file="$SHARED/sys/ini/settings.ini" version="$1"

    [ -n "$version" ] || return 0
    [ -f "$file" ] || return 0

    # Настройки движок переписывает сам, поэтому правим ровно одну строку и
    # сохраняем стиль файла: значение в кавычках, всё остальное не трогаем.
    local tmp
    tmp="$(mktemp "$file.XXXXXX")"
    if grep -qE '^[[:space:]]*version[[:space:]]*=' "$file"; then
        sed -E "s|^([[:space:]]*version[[:space:]]*=[[:space:]]*\")[^\"]*(\".*)$|\\1$version\\2|" "$file" > "$tmp"
    else
        cat "$file" > "$tmp"
        printf 'version = "%s";\n' "$version" >> "$tmp"
    fi

    # Права и владельца сохраняем: в файле пароль базы и соль.
    chmod --reference="$file" "$tmp"
    mv -f "$tmp" "$file"
    say "версия сайта: $version"
}

[ -d "$REL" ] || { echo "нет каталога релиза: $REL" >&2; exit 1; }
[ -f "$REL/index.php" ] || { echo "в релизе нет index.php — выкат приехал неполным" >&2; exit 1; }
[ -f "$REL/public/index.php" ] || { echo "в релизе нет public/index.php — выкат приехал неполным" >&2; exit 1; }
# Настроек может не быть: это первый выкат на чистый сервер. Тогда сайт сам
# покажет мастер установки, а тот запишет settings.ini в sys/ini, то есть
# сразу в shared — отдельная подготовка каталога не нужна.
mkdir -p "$SHARED/sys/ini"
NEW_INSTALL=0
[ -f "$SHARED/sys/ini/settings.ini" ] || NEW_INSTALL=1

# ---------------------------------------------------------------------------
# Данные, которые переживают выкат: всё это движок пишет во время работы.
# ---------------------------------------------------------------------------

# Загрузки пользователей, кэш и логи
for d in sys/files sys/tmp sys/logs; do
    mkdir -p "$SHARED/$d"
    rm -rf "${REL:?}/$d"
    ln -sfn "$SHARED/$d" "$REL/$d"
done

# Настройки — каталогом целиком: движок переписывает не только settings.ini,
# но и меню, смайлы и набор виджетов, которые правятся из админки. Файлы,
# появившиеся в релизе впервые, досыпаем в shared — иначе новый ini никогда
# не доедет до сайта; существующие не трогаем, там правки владельца.
cp -n "$REL/sys/ini"/* "$SHARED/sys/ini/" 2>/dev/null || true
rm -rf "${REL:?}/sys/ini"
ln -sfn "$SHARED/sys/ini" "$REL/sys/ini"

# Публичные файлы, которые пишет сам сайт: превью и загруженные из админки
# смайлы. Лежат в shared, а в public/ релиза на них ведут ссылки — то же, что
# storage:link в Laravel. Штатные смайлы копируются один раз, при создании
# каталога: иначе удалённый владельцем смайл возвращался бы каждым выкатом.
for d in public/sys/tmp public/sys/images/smiles; do
    if [ ! -d "$SHARED/$d" ]; then
        mkdir -p "$SHARED/$(dirname "$d")"
        cp -a "$REL/$d" "$SHARED/$d"
    fi
    rm -rf "${REL:?}/$d"
    ln -sfn "$SHARED/$d" "$REL/$d"
done

# Спрайты иконок до переезда статики в public/ лежали в shared/sys/themes
for f in icons.css icons.png; do
    if [ -e "$SHARED/sys/themes/.common/$f" ] && [ ! -e "$SHARED/public/sys/themes/.common/$f" ]; then
        mkdir -p "$SHARED/public/sys/themes/.common"
        cp -a "$SHARED/sys/themes/.common/$f" "$SHARED/public/sys/themes/.common/$f"
    fi
done

# Файлы, которые создаёт сам сайт: словарь непереведённых строк и спрайты иконок
for f in sys/languages/for_translate.lng public/sys/themes/.common/icons.css public/sys/themes/.common/icons.png; do
    [ -e "$SHARED/$f" ] || continue
    mkdir -p "$(dirname "$REL/$f")"
    rm -f "$REL/$f"
    ln -sfn "$SHARED/$f" "$REL/$f"
done

# Подтверждения прав на домен: в репозитории их нет, а потерять нельзя
shopt -s nullglob
for f in "$SHARED"/yandex_*.html "$SHARED"/google*.html; do
    ln -sfn "$f" "$REL/public/$(basename "$f")"
done
shopt -u nullglob

say "изменяемые данные подключены из shared"

set_version "${VERSION:-}"

# ---------------------------------------------------------------------------
# Дамп базы до переключения: откат кода мгновенный, откат данных — только отсюда
# ---------------------------------------------------------------------------
BACKUPS="$APP/backups"
mkdir -p "$BACKUPS"

if [ "$NEW_INSTALL" = 1 ]; then
    say "настроек ещё нет — снимать нечего, откройте /install/ после выката"
else

    # Параметры подключения читаем тем же парсером, что и движок: своя регулярка
    # по ini-файлу рано или поздно разойдётся с ним.
    creds="$(php -r '
        $i = parse_ini_file($argv[1]);
        foreach (array("mysql_host", "mysql_base", "mysql_user", "mysql_pass") as $k)
            printf("%s\n", isset($i[$k]) ? $i[$k] : "");
    ' "$SHARED/sys/ini/settings.ini")"
    { read -r DB_HOST; read -r DB_BASE; read -r DB_USER; read -r DB_PASS; } <<< "$creds"
    [ -n "$DB_BASE" ] || { echo "в settings.ini не задана база" >&2; exit 1; }

    DUMP="$BACKUPS/db-$(date +%Y%m%d-%H%M%S)-before-$SHA.sql.gz"
    say "снимаю дамп базы «$DB_BASE»"
    # Пароль уходит переменной окружения: в списке процессов MYSQL_PWD не виден
    MYSQL_PWD="$DB_PASS" mysqldump \
        --single-transaction --routines --events --default-character-set=utf8mb4 \
        -h "$DB_HOST" -u "$DB_USER" "$DB_BASE" | gzip > "$DUMP"

    # gzip в конвейере молчит об оборванном дампе, поэтому проверяем явно
    gzip -t "$DUMP"
    tables="$(zcat "$DUMP" | grep -c '^CREATE TABLE' || true)"
    [ "$tables" -gt 0 ] || { echo "в дампе нет ни одной таблицы: $DUMP" >&2; exit 1; }
    say "таблиц в дампе: $tables, размер: $(du -h "$DUMP" | cut -f1)"

    # shellcheck disable=SC2012
    ls -1t "$BACKUPS"/db-*.sql.gz 2>/dev/null | tail -n "+$((KEEP_DUMPS + 1))" | xargs -r rm -f
fi

# ---------------------------------------------------------------------------
# Переключение
# ---------------------------------------------------------------------------

# Прежний релиз запоминаем до переключения — по нему работает deploy/rollback.sh
if [ -L "$APP/current" ]; then
    readlink -f "$APP/current" > "$APP/.previous-release"
fi

# Панель ispmanager проверяет docroot при сохранении настроек сайта и создаёт
# отсутствующие каталоги. Если current оказался реальным каталогом, mv -T не
# сможет положить на его место симлинк — убираем.
if [ -d "$APP/current" ] && [ ! -L "$APP/current" ]; then
    rm -rf "$APP/current"
fi

rm -f "$APP/current.new"
ln -sfn "$REL" "$APP/current.new"
mv -T "$APP/current.new" "$APP/current"
say "current -> $(readlink -f "$APP/current")"

# ---------------------------------------------------------------------------
# Сброс OPcache. Путь current/public/index.php между релизами не меняется, поэтому
# воркеры php-fpm продолжают исполнять код прошлого релиза из кеша. Под www-root
# перезапустить php-fpm нельзя, а до сокета пула не достать по правам — остаётся
# одноразовый запрос через веб.
# ---------------------------------------------------------------------------
SITE="$(basename "$APP")"
TOKEN="$(head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n')"
RESET="$APP/current/public/__opcache-$TOKEN.php"
trap 'rm -f "$RESET"' EXIT

printf '%s' '<?php if (function_exists("opcache_reset")) { opcache_reset(); } clearstatcache(true); echo "ok";' > "$RESET"

RESET_OUT="$(curl -sS --max-time 20 "https://$SITE/__opcache-$TOKEN.php" 2>&1 || true)"
rm -f "$RESET"
trap - EXIT

if [ "$RESET_OUT" != "ok" ]; then
    # При первом выкате docroot сайта ещё указывает на старый каталог, и запрос
    # уходит мимо только что собранного релиза — это не сбой, а ожидаемое
    # состояние до переключения docroot в панели.
    if [ "${OPCACHE_OPTIONAL:-0}" = "1" ]; then
        echo "OPcache не сброшен (ответ: $RESET_OUT) — ожидаемо, пока docroot не переключён на current/public" >&2
    else
        echo "не удалось сбросить OPcache (ответ: $RESET_OUT)" >&2
        echo "сайт будет отдавать прошлый релиз, пока кеш не сброшен" >&2
        exit 1
    fi
else
    say "OPcache сброшен"
fi

# Кэш движка от прошлого релиза остаётся в shared/sys/tmp и может содержать
# структуры, которых в новом коде уже нет. Превью лежат отдельно, в
# shared/public/sys/tmp, и не страдают: на них ссылаются отданные наружу адреса.
find "$SHARED/sys/tmp" -maxdepth 1 -type f -delete 2>/dev/null || true
say "кэш движка очищен"

# Оставляем последние релизы; текущий и предыдущий не трогаем в любом случае
KEEP_PATHS=("$(readlink -f "$APP/current")")
[ -f "$APP/.previous-release" ] && KEEP_PATHS+=("$(cat "$APP/.previous-release")")
# shellcheck disable=SC2012
for old in $(ls -1dt "$APP"/releases/*/ 2>/dev/null | tail -n "+$((KEEP_RELEASES + 1))"); do
    old="${old%/}"
    skip=0
    for k in "${KEEP_PATHS[@]}"; do
        [ "$(readlink -f "$old")" = "$k" ] && skip=1
    done
    [ "$skip" = 1 ] && continue
    say "убираю старый релиз $(basename "$old")"
    rm -rf "$old"
done

echo "активирован релиз $SHA"

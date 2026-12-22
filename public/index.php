<?php

/**
 * Единая точка входа. Корень сайта в веб-сервере — каталог public/, поэтому
 * настройки, исходники и загрузки, лежащие уровнем выше, снаружи недоступны.
 *
 * Сами страницы о роутере не знают: перед запуском он выставляет им то же
 * окружение, какое было при прямом вызове, — корень сайта, SCRIPT_NAME и
 * текущий каталог (страницы подключают движок как ../sys/inc/start.php).
 *
 * Стили, картинки и скрипты из sys/ отдаёт nginx, см. deploy/nginx-public.conf.
 */

/**
 * Находит страницу по адресу запроса.
 * @param string $root корень движка
 * @param string $uri адрес запроса вместе с параметрами
 * @return string|null путь страницы от корня движка, null — такой страницы нет
 */
function dcms_route($root, $uri)
{
    $sections = 'chat_mini|dpanel|files|forum|install|news|pages|photos';
    $path = preg_replace('#/{2,}#', '/', rawurldecode(explode('?', $uri, 2)[0]));

    // Служебные файлы лежат и в хранилище обменника (sys/files/.htaccess), а он
    // отдаёт всё, что найдёт. Запретить все имена с точки нельзя: так названы
    // сами разделы — /files/.obmen/, /files/.downloads/.
    if (preg_match('#/(\.\.?|\.htaccess|\.htpasswd|\.user\.ini|\.git|\.env)(/|$)#', $path)) {
        return null;
    }

    if ($path === '/' || $path === '/index.php') {
        return '/index.php';
    }

    if (preg_match('#^/[^/]+\.php$#', $path)) {
        // ссылки сайта ведут на /login.php, а страницы лежат в pages/
        $path = '/pages' . $path;
    } elseif (preg_match('#^/pages/bad_?browser(\.html?|\.php)$#', $path)) {
        // ссылки на эту страницу встречаются в трёх написаниях
        $path = '/pages/badbrowser.php';
    } elseif (preg_match("#^/($sections)/$#", $path)) {
        $path .= 'index.php';
    }

    // Ровно один уровень вложенности: в inc/ разделов лежат подключаемые файлы
    $is_page = preg_match("#^/($sections)/[^/]+\.php$#", $path)
        || in_array($path, ['/sys/api.php', '/sys/cron.php', '/sys/widgets/feed/feed.php'], true);
    if ($is_page && is_file($root . $path)) {
        return $path;
    }

    // Остальные адреса обменника — это разделы и файлы хранилища
    if (strpos($path, '/files/') === 0) {
        $_GET += ['path' => substr($path, strlen('/files/'))];
        return '/files/index.php';
    }

    return null;
}

// Корень сайта смотрит не в public/ — страницы открываются напрямую, без роутера
if (realpath($_SERVER['DOCUMENT_ROOT']) !== __DIR__) {
    http_response_code(404);
    exit;
}

// /forum -> /forum/
if (preg_match('#^/(chat_mini|dpanel|files|forum|install|news|photos)(\?.*)?$#', $_SERVER['REQUEST_URI'], $m)) {
    header('Location: /' . $m[1] . '/' . ($m[2] ?? ''), true, 301);
    exit;
}

// Корень движка берётся от DOCUMENT_ROOT, а не от __DIR__: на боевом сайт
// открывается через ссылку current, и __DIR__ раскрыл бы её в каталог релиза.
$_SERVER['DOCUMENT_ROOT'] = dirname($_SERVER['DOCUMENT_ROOT']);
$_SERVER['SCRIPT_NAME'] = dcms_route($_SERVER['DOCUMENT_ROOT'], $_SERVER['REQUEST_URI']);

if ($_SERVER['SCRIPT_NAME'] === null) {
    http_response_code(404);
    $_GET = ['err' => 404];
    $_SERVER['SCRIPT_NAME'] = '/pages/error.php';
}

unset($m);
$_SERVER['SCRIPT_FILENAME'] = $_SERVER['DOCUMENT_ROOT'] . $_SERVER['SCRIPT_NAME'];
chdir(dirname($_SERVER['SCRIPT_FILENAME']));
require $_SERVER['SCRIPT_FILENAME'];

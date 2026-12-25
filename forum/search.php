<?php

include_once '../sys/inc/start.php';
$doc = new document();

// результаты
$searched = & $_SESSION['search']['result'];
// маркеры (выделение найденых слов)
$searched_mark = & $_SESSION['search']['mark'];
// запрос
$search_query = & $_SESSION['search']['query'];
$doc->title = __('Поиск');

if ($dcms->forum_search_reg && !$user->group) {
    $doc->err(__('Поиск по форуму доступен только зарегистрированым пользователям'));
    $doc->ret(__('К категориям'), './');
    exit;
}

if (!isset($_GET['cache']) || empty($searched)) {
    $searched = array();
    $search_query = null;
    $searched_mark = array();
}
if (!empty($_POST['query'])) {
    if ($dcms->forum_search_captcha && (empty($_POST['captcha']) || empty($_POST['captcha_session']) || !Dcms\Helpers\Captcha::check($_POST['captcha'], $_POST['captcha_session'])))
        $doc->err(__('Код с картинки введен неверно'));
    else {
        $stemmer = new stemmer();
        $searched = array();
        $search_query = text::input_text($_POST['query']);
        $search_query_sql = array();
        $searched_mark = array();
        // массив всех слов
        $search_array = preg_split('#\s+#u', text::input_text($_POST['query']));
        // текст запроса без лишних пробелов
        $search_query = implode(' ', $search_array);
        // слова для поиска делим так же, как полнотекстовый индекс: остальные знаки для него — операторы
        $words = array_unique(preg_split('#[^\pL\pN_]+#u', $search_query, -1, PREG_SPLIT_NO_EMPTY));
        foreach (array_slice($words, 0, 10) as $i => $word) {
            $st = $stemmer->stem_word($word);
            // пропускаем слова, состоящие менее чем из 3-х символов
            if (text::strlen($st) < 3)
                continue;
            // составляем регулярки для подсведки найденных слов
            $searched_mark[$i] = '#([^\[].*)(' . preg_quote($st, '#') . '[a-zа-я0-9]*)([^\]].*)#ui';
            $search_query_sql[$i] = $st . '*';
        }
        if ($search_query_sql) {
            // каждое слово должно быть в названии темы или в сообщении. Индекс у каждой таблицы свой,
            // одним MATCH по обеим сразу искать нельзя
            $where = '';
            $params = array($user->group, $user->group, $user->group, $user->group);
            foreach ($search_query_sql as $word) {
                $where .= "\nAND (MATCH (`th`.`name`) AGAINST (? IN BOOLEAN MODE) OR MATCH (`msg`.`message`) AGAINST (? IN BOOLEAN MODE))";
                $params[] = $word;
                $params[] = $word;
            }
            // от каждой темы — первое подходящее сообщение. Права те же, что при открытии темы
            $q = $db->prepare("SELECT `th`.`id`, `th`.`name`, `msg`.`message`, `msg`.`id` AS `id_message`
FROM (SELECT `th`.`id`, MIN(`msg`.`id`) AS `id_message`
FROM `forum_themes` AS `th`
JOIN `forum_categories` AS `cat` ON `cat`.`id` = `th`.`id_category`
JOIN `forum_topics` AS `tp` ON `tp`.`id` = `th`.`id_topic`
JOIN `forum_messages` AS `msg` ON `msg`.`id_theme` = `th`.`id`
WHERE `th`.`group_show` <= ? AND `tp`.`group_show` <= ? AND `cat`.`group_show` <= ? AND `msg`.`group_show` <= ?$where
GROUP BY `th`.`id`) AS `found`
JOIN `forum_themes` AS `th` ON `th`.`id` = `found`.`id`
JOIN `forum_messages` AS `msg` ON `msg`.`id` = `found`.`id_message`
ORDER BY `th`.`time_last` DESC");
            $q->execute($params);
            $searched = $q->fetchAll();
        }
    }
}

$listing = new listing();
$pages = new pages;
$pages->posts = count($searched);
// конец цикла
$end = min($pages->items_per_page * $pages->this_page, $pages->posts);
$start = $pages->my_start();
for ($i = $start; $i < $end; $i++) {
    $post = $listing->post();


    $theme = $searched[$i];
    $title = preg_replace($searched_mark, '\1<span class="DCMS_mark">\2</span>\3', text::toValue($theme['name']));
    $post->content = text::toOutput(preg_replace($searched_mark, '\1[mark]\2[/mark]\3', $theme['message']));

    $post->title = $title;
    $post->url = 'theme.php?id=' . $theme['id'];


    if ($post->content) {
        $post->content .= "<br /><a href='message.php?id_message=$theme[id_message]&amp;return=" . urlencode('search.php?cache&page=' . $pages->this_page) . "'>К сообщению</a>";
    }
}

$listing->display($search_query ? __('Результаты по запросу "%s" отсутствуют', $search_query) : false);

$pages->display('?cache&amp;'); // вывод страниц

$form = new form('?' . passgen());
$form->text('query', __('Что ищем'), $search_query, $dcms->forum_search_captcha);
if ($dcms->forum_search_captcha)
    $form->captcha();
$form->button(__('Поиск'));
$form->display();

$doc->ret(__('Форум'), './');

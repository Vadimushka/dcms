<?php
if (defined('DCMS')) {
    $cron_pseudo = true;
} else {
    $cron_pseudo = false;
    require_once dirname(__FILE__).'/inc/start.php';
}

function execute_cron_file($path)
{
    global $db, $dcms, $log_of_visits, $cron_pseudo;
    require $path;
}

// Время последнего запуска хранится час: по нему start.php решает, не пора ли
// выполнить задания в запросе посетителя (cron не вызывался больше 3 минут).
// Чаще раза в 10 секунд задания не запускаются.
if ((int) cache_events::get('cron') < TIME - 10) {
    cache_events::set('cron', TIME, 3600);
    
    misc::log('CRON start', 'cron');

    $cron_files = (array) @glob(H.'/sys/inc/cron/*.php');
    foreach ($cron_files as $path) {
        $name = basename($path, '.php');
        misc::log('start - '.$name, 'cron');
        execute_cron_file($path);
        misc::log('end - '.$name, 'cron');
        misc::log('-----------------------'."\r\n", 'cron');
    }
    
    misc::log('CRON finish'."\r\n"."\r\n", 'cron');
}

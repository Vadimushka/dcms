<?php

/**
 * Запись посещений
 */
class log_of_visits
{

    private $db;

    function __construct()
    {
        global $dcms;
        $this->db = DB::me();
        if (!cache_log_of_visits::get($dcms->ip_long)) {
            $res = $this->db->prepare("INSERT INTO `log_of_visits_today` (`time`, `browser_type`, `id_browser`, `iplong`) VALUES (?, ?, ?, ?)");
            $res->execute(Array(DAY_TIME, browser::getIsRobot()?'robot':browser::getType(), $dcms->browser_id, $dcms->ip_long));
            cache_log_of_visits::set($dcms->ip_long, true, 1);
        }
    }

    /**
     * Подведение итогов посещений по дням. Вызывается по cron, где посетителя нет,
     * поэтому объект не нужен: его создание записывает посещение
     */
    static function tally()
    {
        $db = DB::me();
        // итоги и удаление подсчитанного — одно целое: после сбоя на середине день посчитается заново
        $db->beginTransaction();
        // запрашиваем дни, которые есть в базе исключая текущий.
        // FOR UPDATE: одновременный второй запуск дождётся конца первого и ничего не найдёт
        $q = $db->prepare("SELECT DISTINCT `time`  FROM `log_of_visits_today` WHERE `time` <> ? FOR UPDATE");
        $q->execute(Array(DAY_TIME));
        $res_hits = $db->prepare("SELECT COUNT(*) FROM `log_of_visits_today` WHERE `time` = ? AND `browser_type` = ?");
        $res_hosts = $db->prepare("SELECT COUNT(DISTINCT `iplong` , `id_browser`) FROM `log_of_visits_today` WHERE `time` = ? AND `browser_type` = ?");
        // день уже подсчитан, если посещение записалось после полуночи вчерашним числом: добавляем к итогам
        $res_insert = $db->prepare("INSERT INTO `log_of_visits_for_days` (`time_day`, `hits_full`,`hosts_full`,`hits_light`,`hosts_light`,`hits_mobile`,`hosts_mobile`,`hits_robot`,`hosts_robot`) VALUES (?,?,?,?,?,?,?,?,?)
ON DUPLICATE KEY UPDATE `hits_full` = `hits_full` + VALUES(`hits_full`), `hosts_full` = `hosts_full` + VALUES(`hosts_full`),
`hits_light` = `hits_light` + VALUES(`hits_light`), `hosts_light` = `hosts_light` + VALUES(`hosts_light`),
`hits_mobile` = `hits_mobile` + VALUES(`hits_mobile`), `hosts_mobile` = `hosts_mobile` + VALUES(`hosts_mobile`),
`hits_robot` = `hits_robot` + VALUES(`hits_robot`), `hosts_robot` = `hosts_robot` + VALUES(`hosts_robot`)");
        while ($day = $q->fetch()) {
            $res_hits->execute(Array($day['time'], 'light'));
            $hits['light'] = $res_hits->fetchColumn();
            $res_hits->execute(Array($day['time'], 'mobile'));
            $hits['mobile'] = $res_hits->fetchColumn();
            $res_hits->execute(Array($day['time'], 'full'));
            $hits['full'] = $res_hits->fetchColumn();
            $res_hits->execute(Array($day['time'], 'robot'));
            $hits['robot'] = $res_hits->fetchColumn();
            $res_hosts->execute(Array($day['time'], 'light'));
            $hosts['light'] = $res_hosts->fetchColumn();
            $res_hosts->execute(Array($day['time'], 'mobile'));
            $hosts['mobile'] = $res_hosts->fetchColumn();
            $res_hosts->execute(Array($day['time'], 'full'));
            $hosts['full'] = $res_hosts->fetchColumn();
            $res_hosts->execute(Array($day['time'], 'robot'));
            $hosts['robot'] = $res_hosts->fetchColumn();

            $res_insert->execute(Array($day['time'], $hits['full'], $hosts['full'], $hits['light'], $hosts['light'], $hits['mobile'], $hosts['mobile'], $hits['robot'], $hosts['robot']));
        }
        $res = $db->prepare("DELETE FROM `log_of_visits_today` WHERE `time` <> ?");
        $res->execute(Array(DAY_TIME));
        $db->commit();
        // оптимизация таблиц после удаления данных
        $db->query("OPTIMIZE TABLE `log_of_visits_today`");
    }
}

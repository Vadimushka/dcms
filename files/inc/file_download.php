<?php
defined('DCMS') or die;

$pathinfo = pathinfo($abs_path);
$dir = new files($pathinfo['dirname']);

if ($dir->group_show > $user->group)$doc->access_denied(__('У Вас нет прав для просмотра файлов в данной папке'));

$file = new files_file($pathinfo['dirname'], $pathinfo['basename']);

if ($file->group_show > $user->group)$doc->access_denied(__('У Вас нет прав для просмотра данного файла'));

$doc->clean();
$f = new download($abs_path, $abs_path);
$downloaded = $f->output();

// файл могут скачивать по частям: каждая добавляет к счётчику свою долю
if ($file->size) $file->downloads += round($downloaded / $file->size, 7);
exit;
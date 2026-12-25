<?php

/**
 * Отдача файла скриптом с поддержкой докачки. Используется для работы счетчиков скачиваний.
 */
class download {

    public $path;
    public $name;
    public $mime = 'application/octet-stream';

    /**
     * 
     * @param string $name Название файла для отображения в браузере
     * @param string $path Абсолютный путь к файлу на сервере
     */
    function __construct($name, $path) {
        $this->path = $path;
        $this->name = $name;
    }

    /**
     * Существует ли файл на сервере
     * @return bool
     */
    function exists() {
        return is_file($this->path);
    }

    /**
     * Отправляет запрошенное содержимое в браузер
     * @return int кол-во отправленных байт
     */
    function output() {
        $this->mime = $this->get_mime();
        @ob_end_clean();
        $size = filesize($this->path);
        $range = isset($_SERVER['HTTP_RANGE']) ? self::parse_range($_SERVER['HTTP_RANGE'], $size) : null;

        if ($range === false) {
            header('HTTP/1.1 416 Range Not Satisfiable');
            header('Content-Range: bytes */' . $size);
            return 0;
        }

        if ($range) {
            list($from, $to) = $range;
            header('HTTP/1.1 206 Partial Content');
            header('Content-Range: bytes ' . $from . '-' . $to . '/' . $size);
        } else {
            $from = 0;
            $to = $size - 1;
            header('HTTP/1.1 200 Ok');
        }
        $length = $to - $from + 1; // последний байт отрезка тоже отдаётся
        $etag = md5($this->path);
        $etag = substr($etag, 0, 8) . '-' . substr($etag, 8, 7) . '-' . substr($etag, 15, 8);
        header('ETag: "' . $etag . '"');
        header('Accept-Ranges: bytes');
        header('Content-Length: ' . $length);
        header('Connection: close');
        header('Content-Type: ' . $this->mime);
        header('Last-Modified: ' . gmdate('r', filemtime($this->path)));
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', filemtime($this->path)) . ' GMT');
        header('Expires: ' . gmdate('D, d M Y H:i:s', TIME + 3600) . ' GMT');
        $f = fopen($this->path, 'rb');

        if (!preg_match('#^image/#i', $this->mime)) {
            // если файл не является изображением, то его отображать в браузере не нужно
            header('Content-Disposition: attachment; filename=' . convert::of_utf8(basename($this->name)));
        }


        if (@function_exists('ini_set')) {
            // при использовании встроенного сжатия возникали проблемы со скачиванием файлов
            ini_set('zlib.output_compression', 'Off');
        }

        fseek($f, $from, SEEK_SET);
        $downloaded = 0;
        while (!feof($f) and !connection_status() and ($downloaded < $length)) {
            $block = min(1024 * 8, $length - $downloaded);
            echo fread($f, $block);
            $downloaded += $block;
            flush();
        }
        fclose($f);
        return $downloaded; // возвращаем кол-во скачаных байт
    }

    /**
     * Разбор заголовка Range
     * @param string $header например "bytes=0-1023", "bytes=1024-" или "bytes=-500"
     * @param int $size размер файла
     * @return array|null|false первый и последний байт отрезка;
     * null - отдать файл целиком, false - такого отрезка в файле нет
     */
    static function parse_range($header, $size) {
        // несколько отрезков сразу не поддерживаются: по стандарту такой заголовок можно не учитывать
        if (!preg_match('#^bytes=(\d*)-(\d*)$#i', trim($header), $m) || $m[1] . $m[2] === '') {
            return null;
        }

        $last = $size - 1;

        if ($m[1] === '') { // отрезок от конца файла
            $from = max(0, $size - (int) $m[2]);
            $to = $last;
        } else {
            $from = (int) $m[1];
            $to = $m[2] === '' ? $last : (int) $m[2];
            if ($m[2] !== '' && $to < $from) {
                return null; // конец раньше начала
            }
            $to = min($to, $last);
        }

        return $from <= $to ? array($from, $to) : false;
    }

    /**
     * получение mime-типа файла по расширению
     * @return string
     */
    function get_mime() {
        return files_types::get_mime($this->name);
    }

}
<?php

/**
 * Получение скриншота при помощи ffmpeg (CLI)
 */
class files_screen_ff {

    /**
     * Предел на один запуск ffprobe/ffmpeg, секунд. Время внешней программы не входит
     * в max_execution_time: без предела зависший на битом файле ffmpeg держит процесс PHP
     */
    const TIMEOUT = 20;

    protected $_path_abs;

    function __construct($path_abs) {
        $this->_path_abs = $path_abs;
    }

    /**
     * Проверка доступности ffmpeg
     * @return bool
     */
    public static function isAvailable() {
        // через timeout, как и остальные вызовы: без него кадры не снимаются вовсе
        exec(self::_limited('ffmpeg -version') . ' 2>&1', $output, $code);
        return $code === 0;
    }

    /**
     * Команда с пределом времени; -k добивает процесс, если он не завершился по сигналу TERM
     * @param string $cmd
     * @return string
     */
    protected static function _limited($cmd) {
        return 'timeout -k 5 ' . self::TIMEOUT . ' ' . $cmd;
    }

    /**
     * Получение длительности видео в секундах
     * @return float|false
     */
    protected function _getDuration() {
        $path = escapeshellarg($this->_path_abs);
        $cmd = self::_limited("ffprobe -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 $path") . ' 2>/dev/null';
        $duration = trim(shell_exec($cmd));
        return is_numeric($duration) ? (float)$duration : false;
    }

    /**
     * Получение массива скриншотов из видео
     * @return boolean|array
     */
    public function getScreen() {
        if (!self::isAvailable())
            return false;

        $duration = $this->_getDuration();
        if (!$duration || $duration <= 0)
            return false;

        $screens = array();
        $k_kadr = 6;
        $path = escapeshellarg($this->_path_abs);

        for ($i = 1; $i <= $k_kadr; $i++) {
            $time = ($duration / ($k_kadr + 1)) * $i;
            // tempnam создаёт пустой файл: он держит имя занятым, пока ffmpeg пишет кадр рядом в .png
            $tmp_reserved = tempnam(sys_get_temp_dir(), 'ffscreen_');
            $tmp = $tmp_reserved . '.png';
            $tmp_escaped = escapeshellarg($tmp);

            $cmd = self::_limited("ffmpeg -nostdin -ss $time -i $path -frames:v 1 -y $tmp_escaped") . ' 2>/dev/null';
            exec($cmd, $output, $code);
            unlink($tmp_reserved);

            // 124 — истёк предел, 137 — добит по KILL: файл тяжёлый или битый,
            // остальные кадры упрутся в то же самое
            if ($code === 124 || $code === 137) {
                if (is_file($tmp)) {
                    unlink($tmp);
                }
                break;
            }

            if ($code === 0 && is_file($tmp)) {
                $gd_image = @imagecreatefrompng($tmp);
                unlink($tmp);
                if ($gd_image) {
                    $screens[] = $gd_image;
                }
            } elseif (is_file($tmp)) {
                unlink($tmp);
            }
        }

        return !empty($screens) ? $screens : false;
    }

}
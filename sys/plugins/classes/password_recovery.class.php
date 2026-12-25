<?php

/**
 * Код восстановления пароля из письма.
 *
 * В базе хранится только хэш кода: содержимое таблицы не позволяет сменить
 * чужой пароль. Время выдачи записано в начале самого кода, подменить его
 * нельзя — хэш не сойдётся.
 */
abstract class password_recovery {

    /** Срок действия кода, секунд */
    const TTL = 3600;

    /**
     * Выдача нового кода. Предыдущий перестаёт действовать
     * @param user $user
     * @return string Код для ссылки в письме
     */
    public static function create($user) {
        $code = sprintf('%08x', TIME) . bin2hex(random_bytes(16));
        $user->recovery_password = self::hash($code);
        return $code;
    }

    /**
     * Проверка кода из ссылки
     * @param user $user
     * @param mixed $code
     * @return bool
     */
    public static function check($user, $code) {
        if (!is_string($code) || !$user->recovery_password)
            return false;
        if (!hash_equals($user->recovery_password, self::hash($code)))
            return false;
        return hexdec(substr($code, 0, 8)) > TIME - self::TTL;
    }

    /**
     * Хэш для поля recovery_password, в нём помещается 32 символа
     */
    private static function hash($code) {
        return substr(hash('sha256', $code), 0, 32);
    }

}

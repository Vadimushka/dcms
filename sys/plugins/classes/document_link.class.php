<?php

class document_link
{
    public
        $url,
        $name,
        $selected;

    /**
     *
     * @param string $name
     * @param string|url $url Адрес, готовый для вставки в HTML. Небезопасный заменяется на главную страницу
     * @param bool $selected
     */
    function __construct($name, $url, $selected = false)
    {
        $this->name = $name;
        $url = (string)$url;
        $this->url = url::isSafe(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ? $url : '/';
        $this->selected = $selected;
    }
}

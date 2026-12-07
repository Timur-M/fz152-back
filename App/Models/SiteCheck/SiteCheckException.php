<?php

namespace App\Models\SiteCheck;

use Exception;

/**
 * Ошибка проверки, текст которой можно показать пользователю:
 * «Укажите адрес сайта», «Сайт не отвечает», «Проверка внутренних адресов запрещена» и т. п.
 */
class SiteCheckException extends Exception
{
    /** Код временной ошибки GigaChat (нет связи, 429, 5xx): запрос можно повторить. */
    public const RETRY = 1;
}
